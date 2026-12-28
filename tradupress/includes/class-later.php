<?php
/**
 * Text that is not in a page when it is built, but that visitors see on it a moment later: what the
 * owner wrote for the block checkout (names of shipping and payment methods, headings) and the
 * messages of forms ("Thank you…", "Please fill in this field").
 *
 * A page is read on the server, where this text does not appear. So it is taken from where the owner
 * wrote it, and recorded as text of the page. It is then listed and translated like the page's other
 * text, and the script for dynamic text (class-dynamic.php) shows the translation. Nothing a visitor
 * types is ever read here.
 *
 * @package Tradu
 */

defined( 'ABSPATH' ) || exit;

class TraduPress_Later {

	/** Post meta: the hashes of a page's later text, so that its translations can be sent along with the page. */
	const META = '_tradupress_later';

	/** @var bool Is the checkout read again at the end of this request? */
	private static $shop_changed = false;

	/** Contact Form 7: messages every form can show, and those that need a certain field. */
	const CF7_ALWAYS = array( 'mail_sent_ok', 'mail_sent_ng', 'validation_error', 'spam', 'invalid_required' );
	const CF7_FIELDS = array(
		'acceptance' => array( 'accept_terms' ),
		'email'      => array( 'invalid_email' ),
		'url'        => array( 'invalid_url' ),
		'tel'        => array( 'invalid_tel' ),
		'number'     => array( 'invalid_number', 'number_too_small', 'number_too_large' ),
		'range'      => array( 'invalid_number', 'number_too_small', 'number_too_large' ),
		'date'       => array( 'invalid_date', 'date_too_early', 'date_too_late' ),
		'file'       => array( 'upload_failed', 'upload_file_type_invalid', 'upload_file_too_large', 'upload_failed_php_error' ),
		'quiz'       => array( 'quiz_answer_not_correct' ),
	);

	/** WPForms: the same, by the names in the settings its script gets. */
	const WPFORMS_FIELDS = array(
		'email'       => array( 'val_email' ),
		'number'      => array( 'val_number' ),
		'url'         => array( 'val_url' ),
		'phone'       => array( 'val_phone' ),
		'file-upload' => array( 'val_fileextension', 'val_filesize' ),
	);

	public static function hooks() {
		add_action( 'updated_option', array( __CLASS__, 'on_option' ) );
		add_action( 'added_option', array( __CLASS__, 'on_option' ) );
		foreach ( array( 'woocommerce_shipping_zone_method_added', 'woocommerce_shipping_zone_method_deleted', 'woocommerce_shipping_zone_method_status_toggled' ) as $a ) {
			add_action( $a, array( __CLASS__, 'shop_changed' ), 10, 0 );
		}
	}

	/** Settings of a shipping or payment method were saved: the checkout has other text now. */
	public static function on_option( $name ) {
		if ( is_string( $name ) && ( 'pickup_location_pickup_locations' === $name || preg_match( '/^woocommerce_.+_settings$/', $name ) ) ) {
			self::shop_changed();
		}
	}

	public static function shop_changed() {
		if ( ! self::$shop_changed && function_exists( 'wc_get_page_id' ) ) {
			self::$shop_changed = true;
			add_action( 'shutdown', array( __CLASS__, 'read_shop' ), 1 );
		}
	}

	/** Read the cart and checkout pages. Visitors without a cart never open the checkout, so it is not read by itself. */
	public static function read_shop() {
		self::$shop_changed = false;
		if ( ! function_exists( 'wc_get_page_id' ) || ! tradupress()->settings->extra_langs() ) {
			return;
		}
		try {
			foreach ( array( 'cart', 'checkout' ) as $page ) {
				$post = get_post( max( 0, (int) wc_get_page_id( $page ) ) );
				if ( $post && 'publish' === $post->post_status ) {
					tradupress()->queue->enqueue_missing( TraduPress_Content_Watcher::read( $post ), TraduPress_Queue::PRIORITY_BULK, TraduPress_Translator::excluded_langs( $post->ID ) );
				}
			}
		} catch ( Throwable $e ) {
			TraduPress_Log::error( 'checkout text: ' . $e->getMessage() );
		}
	}

	/**
	 * The later text of a page.
	 *
	 * @param string $html    The page, or the content of its post.
	 * @param int    $post_id The post, 0 when it is not a single one.
	 * @return array hash => source
	 */
	public static function sources( $html, $post_id ) {
		$texts = array();
		foreach ( array( 'shop', 'shop_fields', 'cf7', 'wpforms', 'fluent' ) as $from ) {
			try {
				$texts = array_merge( $texts, self::$from( (string) $html, (int) $post_id ) );
			} catch ( Throwable $e ) {
				TraduPress_Log::error( "later text ($from): " . $e->getMessage() );
			}
		}
		/**
		 * Filters the text a page shows only after it has loaded, such as the messages of a form.
		 * Only text the owner of the site wrote: it is stored and may be sent to be translated.
		 *
		 * @param string[] $texts   Texts, with or without HTML.
		 * @param string   $html    The page, or the content of its post.
		 * @param int      $post_id The post, 0 when it is not a single one.
		 */
		$texts = (array) apply_filters( 'tradupress_later_texts', $texts, (string) $html, (int) $post_id );
		$out   = array();
		foreach ( $texts as $text ) {
			if ( ! is_string( $text ) || '' === $text ) {
				continue;
			}
			// The script sees one piece of text at a time, as the browser has it.
			foreach ( TraduPress_Html::tokenize( $text ) as $t ) {
				if ( 'text' !== $t['t'] ) {
					continue;
				}
				$s = TraduPress_Html::normalize_ws( html_entity_decode( $t['s'], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
				// Not with a field to be filled in ("Thank you, {name}"): that is different for every visitor.
				if ( mb_strlen( $s ) < 2 || strlen( $s ) > 2000 || preg_match( '/\{[^}]*\}|\[[^\]]*\]|%[sd]/', $s ) || ! TraduPress_Html::has_letters( $s ) || TraduPress_Translator::looks_personal( $s ) ) {
					continue;
				}
				$out[ TraduPress_Html::hash( $s ) ] = $s;
			}
		}
		return $out;
	}

	/** Keep which text is shown later on a post's page. */
	public static function remember( $post_id, array $hashes ) {
		if ( ! $post_id ) {
			return;
		}
		sort( $hashes );
		if ( ! $hashes ) {
			delete_post_meta( $post_id, self::META );
		} elseif ( get_post_meta( $post_id, self::META, true ) !== $hashes ) {
			update_post_meta( $post_id, self::META, $hashes );
		}
	}

	/**
	 * The translations of a page's later text, for a visitor who is looking at that page. (The public
	 * lookup does not know the checkout: nobody can open it without a cart, so it is never read there.)
	 *
	 * @return array Text => translation
	 */
	public static function known( $post_id, $lang ) {
		$hashes = $post_id && ! post_password_required( $post_id ) ? get_post_meta( $post_id, self::META, true ) : array();
		$hashes = is_array( $hashes ) ? array_slice( array_filter( $hashes, 'is_string' ), 0, 200 ) : array();
		if ( ! $hashes ) {
			return array();
		}
		$store  = tradupress()->store;
		$review = TraduPress_Translator::review_required( $lang );
		$ids    = array();
		foreach ( $store->lookup( $hashes, $lang ) as $row ) {
			if ( null !== $row['translation'] && ! ( $review && $row['draft'] ) ) {
				$ids[ (int) $row['id'] ] = TraduPress_Html::plain( $row['translation'] );
			}
		}
		$out = array();
		foreach ( $ids ? $store->get_strings( array_keys( $ids ) ) : array() as $id => $s ) {
			$out[ $s['source'] ] = $ids[ $id ];
		}
		return $out;
	}

	/* ------------------------------------------------------------ where the text comes from */

	/** WooCommerce: what the owner wrote for the cart and the checkout. WooCommerce's own words come from its language pack. */
	private static function shop( $html, $post_id ) {
		if ( ! $post_id || ! function_exists( 'WC' ) || ! function_exists( 'wc_get_page_id' ) ) {
			return array();
		}
		$checkout = (int) wc_get_page_id( 'checkout' ) === $post_id;
		if ( ! $checkout && (int) wc_get_page_id( 'cart' ) !== $post_id ) {
			return array();
		}
		$out   = array();
		$zones = array( 0 );
		foreach ( WC_Shipping_Zones::get_zones() as $z ) {
			$zones[] = (int) $z['id'];
		}
		foreach ( $zones as $id ) {
			$zone = WC_Shipping_Zones::get_zone( $id );
			foreach ( $zone ? $zone->get_shipping_methods( true ) : array() as $m ) {
				$out[] = $m->get_title();
			}
		}
		$pickup = get_option( 'woocommerce_pickup_location_settings', array() );
		if ( is_array( $pickup ) && isset( $pickup['enabled'] ) && 'yes' === $pickup['enabled'] ) {
			$out[] = isset( $pickup['title'] ) ? $pickup['title'] : '';
			foreach ( (array) get_option( 'pickup_location_pickup_locations', array() ) as $l ) {
				if ( is_array( $l ) && ! empty( $l['enabled'] ) ) {
					$out[] = isset( $l['name'] ) ? $l['name'] : '';
					$out[] = isset( $l['details'] ) ? $l['details'] : '';
				}
			}
		}
		if ( wc_tax_enabled() ) {
			foreach ( array_merge( array( '' ), WC_Tax::get_tax_class_slugs() ) as $class ) {
				foreach ( WC_Tax::get_rates_for_tax_class( $class ) as $rate ) {
					$out[] = isset( $rate->tax_rate_name ) ? $rate->tax_rate_name : '';
				}
			}
		}
		if ( $checkout ) {
			foreach ( WC()->payment_gateways()->payment_gateways() as $g ) {
				if ( 'yes' === $g->enabled ) {
					$out[] = $g->get_title();
					$out[] = $g->get_description();
				}
			}
		}
		$post = get_post( $post_id );
		if ( $post && has_blocks( $post->post_content ) ) {
			self::block_texts( parse_blocks( $post->post_content ), $out );
		}
		return $out;
	}

	/** Fields that a plugin or the theme added to the block checkout. */
	private static function shop_fields( $html, $post_id ) {
		$out    = array();
		$fields = 'Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields'; // Exactly the name WooCommerce registers.
		if ( ! $post_id || ! function_exists( 'wc_get_page_id' ) || (int) wc_get_page_id( 'checkout' ) !== $post_id || ! class_exists( $fields ) || ! class_exists( '\Automattic\WooCommerce\Blocks\Package' ) ) {
			return $out;
		}
		foreach ( \Automattic\WooCommerce\Blocks\Package::container()->get( $fields )->get_additional_fields() as $f ) {
			foreach ( array( 'label', 'optionalLabel', 'placeholder' ) as $k ) {
				$out[] = isset( $f[ $k ] ) ? $f[ $k ] : '';
			}
			foreach ( isset( $f['options'] ) ? (array) $f['options'] : array() as $o ) {
				$out[] = isset( $o['label'] ) ? $o['label'] : '';
			}
		}
		return $out;
	}

	/** Headings, buttons and notes the owner changed in the cart and checkout blocks. */
	private static function block_texts( array $blocks, array &$out ) {
		foreach ( $blocks as $b ) {
			if ( 0 === strpos( (string) $b['blockName'], 'woocommerce/' ) ) {
				foreach ( (array) $b['attrs'] as $k => $v ) {
					if ( is_string( $v ) && preg_match( '/(?:title|label|text|description|content|placeholder|message|heading)$/i', $k ) ) {
						$out[] = $v;
					}
				}
			}
			self::block_texts( $b['innerBlocks'], $out );
		}
	}

	/** Form ids in a page. */
	private static function form_ids( $pattern, $html ) {
		return preg_match_all( $pattern, $html, $m ) ? array_slice( array_unique( array_map( 'intval', $m[1] ) ), 0, 20 ) : array();
	}

	private static function cf7( $html ) {
		$out = array();
		if ( ! function_exists( 'wpcf7_contact_form' ) ) {
			return $out;
		}
		foreach ( self::form_ids( '/name="_wpcf7" value="(\d+)"/', $html ) as $id ) {
			$form = wpcf7_contact_form( $id );
			if ( ! $form ) {
				continue;
			}
			$keys = self::CF7_ALWAYS;
			foreach ( $form->scan_form_tags() as $tag ) {
				$keys = array_merge( $keys, isset( self::CF7_FIELDS[ $tag->basetype ] ) ? self::CF7_FIELDS[ $tag->basetype ] : array() );
				foreach ( array( 'maxlength' => 'invalid_too_long', 'minlength' => 'invalid_too_short' ) as $option => $key ) {
					if ( $tag->has_option( $option ) ) {
						$keys[] = $key;
					}
				}
			}
			$out = array_merge( $out, array_values( array_intersect_key( (array) $form->prop( 'messages' ), array_flip( $keys ) ) ) );
			TraduPress_Visitor_Email::prepare_cf7( $form );
		}
		return $out;
	}

	private static function wpforms( $html ) {
		$out = array();
		if ( ! function_exists( 'wpforms' ) ) {
			return $out;
		}
		$keys = array( 'val_required' );
		$ids  = self::form_ids( '/data-formid="(\d+)"/', $html );
		foreach ( $ids as $id ) {
			$form = wpforms()->obj( 'form' )->get( $id, array( 'content_only' => true ) );
			if ( ! is_array( $form ) ) {
				continue;
			}
			foreach ( isset( $form['settings']['confirmations'] ) ? (array) $form['settings']['confirmations'] : array() as $c ) {
				if ( isset( $c['type'], $c['message'] ) && 'message' === $c['type'] ) {
					$out[] = $c['message'];
				}
			}
			foreach ( isset( $form['fields'] ) ? (array) $form['fields'] : array() as $f ) {
				$type = isset( $f['type'] ) ? (string) $f['type'] : '';
				$keys = array_merge( $keys, isset( self::WPFORMS_FIELDS[ $type ] ) ? self::WPFORMS_FIELDS[ $type ] : array() );
			}
			TraduPress_Visitor_Email::prepare_wpforms( $form );
		}
		// What its script says about a field is printed on the page, in the language of the page.
		if ( $ids && preg_match( '/var wpforms_settings = (\{.*\});?\s*$/mU', $html, $m ) ) {
			$js = json_decode( $m[1], true );
			foreach ( is_array( $js ) ? array_intersect_key( $js, array_flip( $keys ) ) : array() as $v ) {
				$out[] = $v;
			}
		}
		return $out;
	}

	private static function fluent( $html ) {
		$out = array();
		if ( ! class_exists( '\FluentForm\App\Models\Form' ) || ! class_exists( '\FluentForm\App\Models\FormMeta' ) ) {
			return $out;
		}
		foreach ( self::form_ids( '/data-form_id="(\d+)"/', $html ) as $id ) {
			$form = \FluentForm\App\Models\Form::find( $id );
			if ( ! $form ) {
				continue;
			}
			$settings = \FluentForm\App\Models\FormMeta::retrieve( 'formSettings', $id );
			if ( isset( $settings['confirmation']['messageToShow'] ) && ( ! isset( $settings['confirmation']['redirectTo'] ) || 'samePage' === $settings['confirmation']['redirectTo'] ) ) {
				$out[] = $settings['confirmation']['messageToShow'];
			}
			self::fluent_rules( json_decode( (string) $form->form_fields, true ), $out );
		}
		return $out;
	}

	private static function fluent_rules( $node, array &$out ) {
		if ( ! is_array( $node ) ) {
			return;
		}
		foreach ( $node as $k => $v ) {
			if ( 'validation_rules' === $k && is_array( $v ) ) {
				foreach ( $v as $rule ) {
					if ( ! empty( $rule['value'] ) && ! empty( $rule['message'] ) ) {
						$out[] = $rule['message'];
					}
				}
			} else {
				self::fluent_rules( $v, $out );
			}
		}
	}
}
