<?php
/**
 * E-mails to visitors that WordPress and forms send, in the visitor's language. Off until the owner
 * switches it on (Settings > Advanced).
 *
 *  - WordPress's own e-mails about an account (new password, new account, changed password): WordPress
 *    is told the visitor's language and uses its official translation. Nothing is sent anywhere.
 *  - The answer a form sends to the visitor (Contact Form 7, WPForms): the text the owner wrote is
 *    translated before the form plugin fills in the visitor's details. A field such as [your-name]
 *    stays a placeholder, so what a visitor typed is never stored by Tradu nor sent to be translated.
 *
 * E-mails to the owner of the site stay as they are.
 *
 * @package Tradu
 */

defined( 'ABSPATH' ) || exit;

class TraduPress_Visitor_Email {

	const CF7_FIELD     = '/\[[^\]\r\n]+\]/';
	const WPFORMS_FIELD = '/\{[^}\r\n]+\}/';

	/** @var array Users whose e-mail is being written: id => locale. */
	private static $locale = array();

	/** @var bool Is it the e-mail about a changed password or address? */
	private static $changed = false;

	public static function on() {
		return (bool) tradupress()->settings->get( 'translate_visitor_emails' );
	}

	public static function hooks() {
		if ( ! self::on() ) {
			return;
		}
		add_action( 'lostpassword_post', array( __CLASS__, 'lost_password' ), 10, 2 );
		add_filter( 'retrieve_password_notification_email', array( __CLASS__, 'done' ), PHP_INT_MAX );
		add_action( 'register_new_user', array( __CLASS__, 'new_user' ), 9 );
		add_action( 'register_new_user', array( __CLASS__, 'done' ), 11 );
		add_filter( 'send_password_change_email', array( __CLASS__, 'changed' ), 10, 2 );
		add_filter( 'send_email_change_email', array( __CLASS__, 'changed' ), 10, 2 );
		add_action( 'wp_update_user', array( __CLASS__, 'saved' ) );
		add_filter( 'get_user_metadata', array( __CLASS__, 'user_locale' ), 10, 3 );
		foreach ( array( 'login_url', 'lostpassword_url', 'register_url' ) as $f ) {
			add_filter( $f, array( __CLASS__, 'login_link' ), 99 );
		}
		add_action( 'wpcf7_before_send_mail', array( __CLASS__, 'cf7' ), 5 );
		add_filter( 'wpforms_process_before_form_data', array( __CLASS__, 'wpforms' ), 99 );
	}

	/* ------------------------------------------------------------ WordPress */

	/**
	 * The language of the visitor who is here, as far as this request tells. '' when it does not: a
	 * login screen has no language in its address, only what WordPress remembers for it.
	 */
	public static function request_lang() {
		$r = tradupress()->router;
		if ( ! $r->is_default() ) {
			return $r->current();
		}
		if ( isset( $GLOBALS['pagenow'] ) && 'wp-login.php' === $GLOBALS['pagenow'] ) {
			$locale = determine_locale();
			foreach ( tradupress()->settings->extra_langs() as $lang ) {
				if ( TraduPress_Languages::locale( $lang ) === $locale ) {
					return $lang;
				}
			}
		}
		return '';
	}

	/** Write the next e-mail to this user in their language, unless they chose one in their profile. */
	private static function begin( $user_id ) {
		if ( ! $user_id || ! self::on() || get_user_meta( $user_id, 'locale', true ) ) {
			return;
		}
		// In the admin somebody else is at work: only what is known about the user counts.
		$lang = is_admin() && ! wp_doing_ajax() ? '' : self::request_lang();
		if ( ! $lang ) {
			$lang = (string) get_user_option( 'tradupress_lang', $user_id );
		}
		if ( in_array( $lang, tradupress()->settings->extra_langs(), true ) ) {
			self::$locale[ $user_id ] = TraduPress_Languages::locale( $lang );
		}
	}

	/** Filter and action: the e-mail is written. */
	public static function done( $value = null ) {
		self::$locale  = array();
		self::$changed = false;
		return $value;
	}

	/** A user was saved. WordPress also does that while it makes the link for a new password: that e-mail is still to be written. */
	public static function saved() {
		if ( self::$changed ) {
			self::done();
		}
	}

	public static function user_locale( $value, $user_id, $key ) {
		return 'locale' === $key && isset( self::$locale[ $user_id ] ) ? array( self::$locale[ $user_id ] ) : $value;
	}

	public static function lost_password( $errors, $user = null ) {
		self::done();
		if ( $user instanceof WP_User ) {
			self::begin( (int) $user->ID );
		}
	}

	public static function new_user( $user_id ) {
		$lang = self::request_lang();
		if ( $lang ) {
			update_user_option( (int) $user_id, 'tradupress_lang', $lang );
		}
		self::begin( (int) $user_id );
	}

	public static function changed( $send, $user = array() ) {
		if ( $send && is_array( $user ) && ! empty( $user['ID'] ) ) {
			self::$changed = true;
			self::begin( (int) $user['ID'] );
		}
		return $send;
	}

	/** From a translated page to the login screen in the same language. WordPress remembers it there. */
	public static function login_link( $url ) {
		$r = tradupress()->router;
		if ( $r->is_default() || ( is_admin() && ! wp_doing_ajax() ) || false === strpos( (string) $url, 'wp-login.php' ) ) {
			return $url;
		}
		$locale = TraduPress_Languages::locale( $r->current() );
		return in_array( $locale, get_available_languages(), true ) ? add_query_arg( 'wp_lang', $locale, $url ) : $url;
	}

	/* ------------------------------------------------------------ forms */

	/** Contact Form 7: the form is changed in memory only, for this one message. */
	public static function cf7( $form ) {
		$lang = tradupress()->router->current();
		if ( tradupress()->router->is_default() || ! is_object( $form ) || ! method_exists( $form, 'set_properties' ) ) {
			return;
		}
		try {
			foreach ( self::cf7_mails( $form ) as $name => $mail ) {
				$mail['subject'] = self::translate( $mail['subject'], $lang, false, self::CF7_FIELD );
				$mail['body']    = self::translate( $mail['body'], $lang, ! empty( $mail['use_html'] ), self::CF7_FIELD );
				$form->set_properties( array( $name => $mail ) );
			}
		} catch ( Throwable $e ) {
			TraduPress_Log::error( 'form e-mail: ' . $e->getMessage() );
		}
	}

	/** The mails of a form that go to an address the visitor typed in. */
	private static function cf7_mails( $form ) {
		$out = array();
		foreach ( array( 'mail', 'mail_2' ) as $name ) {
			$mail = $form->prop( $name );
			if ( ! is_array( $mail ) || ( 'mail_2' === $name && empty( $mail['active'] ) ) || ! isset( $mail['recipient'], $mail['subject'], $mail['body'] ) ) {
				continue;
			}
			// [your-email] is a field of the form; [_site_admin_email] is the owner.
			if ( preg_match( '/\[[^_\]][^\]]*\]/', $mail['recipient'] ) ) {
				$out[ $name ] = $mail;
			}
		}
		return $out;
	}

	public static function wpforms( $form ) {
		$lang = tradupress()->router->current();
		if ( tradupress()->router->is_default() || ! is_array( $form ) ) {
			return $form;
		}
		try {
			foreach ( self::wpforms_mails( $form ) as $k => $mail ) {
				$form['settings']['notifications'][ $k ]['subject'] = self::translate( $mail['subject'], $lang, false, self::WPFORMS_FIELD );
				$form['settings']['notifications'][ $k ]['message'] = self::translate( $mail['message'], $lang, false !== strpos( $mail['message'], '<' ), self::WPFORMS_FIELD );
			}
		} catch ( Throwable $e ) {
			TraduPress_Log::error( 'form e-mail: ' . $e->getMessage() );
		}
		return $form;
	}

	private static function wpforms_mails( array $form ) {
		$out = array();
		foreach ( isset( $form['settings']['notifications'] ) ? (array) $form['settings']['notifications'] : array() as $k => $mail ) {
			if ( is_array( $mail ) && isset( $mail['email'], $mail['subject'], $mail['message'] ) && preg_match( '/\{field_(?:id|value_id|html_id)=/', (string) $mail['email'] ) ) {
				$out[ $k ] = $mail;
			}
		}
		return $out;
	}

	/** Store the text of a form's answer when its page is read, so that it is translated before it is needed. */
	public static function prepare_cf7( $form ) {
		foreach ( self::on() ? self::cf7_mails( $form ) : array() as $mail ) {
			self::prepare( array( array( $mail['subject'], false ), array( $mail['body'], ! empty( $mail['use_html'] ) ) ), self::CF7_FIELD );
		}
	}

	public static function prepare_wpforms( array $form ) {
		foreach ( self::on() ? self::wpforms_mails( $form ) : array() as $mail ) {
			self::prepare( array( array( $mail['subject'], false ), array( $mail['message'], false !== strpos( $mail['message'], '<' ) ) ), self::WPFORMS_FIELD );
		}
	}

	private static function prepare( array $texts, $field ) {
		$src = array();
		foreach ( $texts as $t ) {
			$src += TraduPress_Html::extract( self::to_html( $t[0], $t[1], $field ), tradupress()->settings->lines( 'excluded_selectors' ) );
		}
		if ( $src ) {
			tradupress()->queue->enqueue_missing( tradupress()->store->ensure( $src, 'email' ) );
		}
	}

	/** The text as HTML, one paragraph for each line of a plain text, with every field marked as "never translate". */
	private static function to_html( $text, $is_html, $field ) {
		$text = (string) $text;
		if ( ! $is_html ) {
			$text = '<p>' . implode( "</p>\n<p>", array_map( 'esc_html', preg_split( '/\r\n|\r|\n/', $text ) ) ) . '</p>';
		}
		$out = '';
		foreach ( TraduPress_Html::tokenize( $text ) as $t ) {
			$out .= 'text' === $t['t'] ? preg_replace( $field, '<span class="notranslate tdp-field">$0</span>', $t['s'] ) : $t['s'];
		}
		return $out;
	}

	/**
	 * Translate a text the owner wrote for an e-mail. Its fields stay exactly as they are; when one went
	 * missing, the original text is used.
	 */
	public static function translate( $text, $lang, $is_html, $field ) {
		$text = (string) $text;
		$out  = TraduPress_Email::translate_html( self::to_html( $text, $is_html, $field ), $lang, $is_html, true );
		$out  = preg_replace( '/<span class="notranslate tdp-field">(.*?)<\/span>/s', '$1', $out );
		if ( ! $is_html ) {
			$out = html_entity_decode( preg_replace( '/<\/?p>/', '', $out ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}
		preg_match_all( $field, $text, $m );
		foreach ( array_unique( $m[0] ) as $f ) {
			if ( substr_count( $out, $f ) !== substr_count( $text, $f ) ) {
				return $text;
			}
		}
		return $out;
	}
}
