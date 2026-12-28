<?php
/**
 * REST endpoints for the visual editor and the admin string list.
 *
 * @package Tradu
 */

defined( 'ABSPATH' ) || exit;

class TraduPress_Rest {

	const NS = 'tradupress/v1';

	public static function hooks() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function routes() {
		// Public on purpose: Tradu Cloud reads the pending connect proof here (see TraduPress_Engine_Cloud::verify()).
		register_rest_route(
			self::NS,
			'/cloud/verify',
			array(
				'methods'             => 'GET',
				'callback'            => array( 'TraduPress_Engine_Cloud', 'verify' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			self::NS,
			'/translation',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'save' ),
				'permission_callback' => array( __CLASS__, 'can_lang' ),
				'args'                => self::args( 'lang', 'id', 'hash', 'source', 'translation', 'status' ),
			)
		);
		register_rest_route(
			self::NS,
			'/machine',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'machine' ),
				'permission_callback' => array( __CLASS__, 'can_lang' ),
				'args'                => self::args( 'lang', 'ids', 'hash', 'source', 'replace', 'missing' ),
			)
		);
		register_rest_route(
			self::NS,
			'/page-read',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'page_read' ),
				'permission_callback' => array( __CLASS__, 'is_translator' ),
				'args'                => self::args( 'id' ),
			)
		);
		register_rest_route(
			self::NS,
			'/page-words',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'page_words' ),
				'permission_callback' => array( __CLASS__, 'can_translate_post' ),
				'args'                => self::args( 'id' ),
			)
		);
		register_rest_route(
			self::NS,
			'/test-engine',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'test_engine' ),
				'permission_callback' => array( __CLASS__, 'is_admin' ),
				'args'                => self::args( 'engine' ),
			)
		);
		register_rest_route(
			self::NS,
			'/site-job',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'site_job_status' ),
					'permission_callback' => array( __CLASS__, 'is_admin' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'site_job_action' ),
					'permission_callback' => array( __CLASS__, 'is_admin' ),
					'args'                => self::args( 'action', 'langs' ),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/scan',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'scan' ),
				'permission_callback' => array( __CLASS__, 'is_admin' ),
				'args'                => self::args( 'offset' ),
			)
		);
		register_rest_route(
			self::NS,
			'/migrate',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'migrate' ),
				'permission_callback' => array( __CLASS__, 'is_admin' ),
				'args'                => self::args( 'from', 'task', 'after', 'action' ),
			)
		);
	}

	/**
	 * What each request value is, and how it is cleaned when it arrives.
	 *
	 * The two texts are only required to be strings here. The source must match its hash
	 * (see string_id()), and the translation is cleaned by TraduPress_Store::save(), which keeps
	 * the numbered placeholders (<1>…</1>) that sanitize_text_field() would remove.
	 *
	 * @param string ...$names The values a route accepts.
	 * @return array
	 */
	private static function args( ...$names ) {
		$key  = array(
			'type'              => 'string',
			'sanitize_callback' => 'sanitize_key',
		);
		$int  = array(
			'type'              => 'integer',
			'sanitize_callback' => 'absint',
		);
		$bool = array(
			'type'              => 'boolean',
			'sanitize_callback' => 'rest_sanitize_boolean',
		);
		$text = array( 'type' => 'string' );
		$all  = array(
			'lang'        => $key,
			'action'      => $key,
			'engine'      => $key,
			'from'        => $key,
			'hash'        => $key,
			'id'          => $int,
			'status'      => $int,
			'offset'      => $int,
			'task'        => $int,
			'after'       => $int,
			'ids'         => array(
				'type'              => 'array',
				'items'             => array( 'type' => 'integer' ),
				'sanitize_callback' => 'wp_parse_id_list',
			),
			'langs'       => array(
				'type'  => 'array',
				'items' => array( 'type' => 'string' ),
			),
			'source'      => $text,
			'translation' => $text,
			'replace'     => $bool,
			'missing'     => $bool,
		);
		return array_intersect_key( $all, array_flip( $names ) );
	}

	public static function is_admin() {
		return current_user_can( 'manage_options' );
	}

	public static function can_lang( WP_REST_Request $r ) {
		$lang = sanitize_key( (string) $r->get_param( 'lang' ) );
		return in_array( $lang, tradupress()->settings->extra_langs(), true ) && TraduPress_Roles::can_translate( $lang );
	}

	public static function is_translator() {
		return TraduPress_Roles::can_translate();
	}

	public static function can_translate_post( WP_REST_Request $r ) {
		return TraduPress_Roles::can_translate() && current_user_can( 'edit_post', (int) $r->get_param( 'id' ) );
	}

	/** Resolve string id from id, or from hash+source (string seen only in the editor). */
	private static function string_id( WP_REST_Request $r ) {
		$id = (int) $r->get_param( 'id' );
		if ( $id ) {
			return $id;
		}
		$source = (string) $r->get_param( 'source' );
		$hash   = (string) $r->get_param( 'hash' );
		// No longer than a segment the page reader would ever make (TraduPress_Html: 20,000 bytes).
		if ( '' === $source || strlen( $source ) > 20000 || '' === wp_check_invalid_utf8( $source ) || TraduPress_Html::hash( $source ) !== $hash ) {
			return 0;
		}
		$ids = tradupress()->store->ensure( array( $hash => $source ) );
		return isset( $ids[ $hash ] ) ? $ids[ $hash ] : 0;
	}

	public static function save( WP_REST_Request $r ) {
		$lang = sanitize_key( $r->get_param( 'lang' ) );
		$id   = self::string_id( $r );
		if ( ! $id ) {
			return new WP_Error( 'tradupress_bad', __( 'Unknown string.', 'tradu' ), array( 'status' => 400 ) );
		}
		$status = (int) $r->get_param( 'status' );
		$status = in_array( $status, array( TraduPress_Store::MACHINE, TraduPress_Store::FUZZY, TraduPress_Store::REVIEWED ), true ) ? $status : TraduPress_Store::REVIEWED;
		$res    = tradupress()->store->save( $id, $lang, (string) $r->get_param( 'translation' ), $status, 'human', get_current_user_id() );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$now = self::shown( array( $id ), $lang );
		return array( 'id' => $id ) + $now[ $id ];
	}

	/**
	 * What the screens show of these texts after a change.
	 *
	 * @return array String id => translation, status, origin, and the earlier versions that can be restored.
	 */
	private static function shown( array $ids, $lang ) {
		$old = TraduPress_History::versions( $ids, $lang );
		$out = array();
		foreach ( $ids as $id ) {
			$t          = tradupress()->store->get_translation( $id, $lang );
			$out[ $id ] = array(
				'translation' => $t ? $t['translation'] : '',
				'status'      => $t ? (int) $t['status'] : 0,
				'origin'      => $t ? TraduPress_History::origin( $t ) : '',
				'earlier'     => isset( $old[ $id ] ) ? $old[ $id ] : array(),
			);
		}
		return $out;
	}

	public static function machine( WP_REST_Request $r ) {
		$lang = sanitize_key( $r->get_param( 'lang' ) );
		$ids  = array_map( 'intval', (array) $r->get_param( 'ids' ) );
		if ( ! $ids && $r->get_param( 'hash' ) ) {
			$ids = array( self::string_id( $r ) );
		}
		// At most 200 strings per request.
		$ids = array_slice( array_values( array_unique( array_filter( $ids ) ) ), 0, 200 );
		if ( ! $ids ) {
			return new WP_Error( 'tradupress_bad', __( 'Nothing to translate.', 'tradu' ), array( 'status' => 400 ) );
		}
		// Explicit request: translate again what is not reviewed, and with "replace" (the person was
		// asked) also what is, since the earlier text can be restored. The current translation stays
		// until a new one has arrived, so a failed request never leaves the text untranslated.
		// With "missing" (a whole page): only what still has no translation; another tab or the
		// background queue may have been faster.
		$todo    = $r->get_param( 'missing' ) ? tradupress()->store->without_translation( $ids, $lang ) : $ids;
		$replace = $r->get_param( 'replace' ) && TraduPress_Installer::has_history();
		$res     = tradupress()->queue->translate_ids( $todo, $lang, null, array(), 200, true, $replace );
		if ( is_wp_error( $res ) ) {
			return new WP_Error( $res->get_error_code(), $res->get_error_message(), array( 'status' => 400 ) );
		}
		return array(
			'stats'        => $res,
			'translations' => array_map(
				static function ( $now ) {
					return $now['status'] ? $now : null; // null: still without a translation.
				},
				self::shown( $ids, $lang )
			),
		);
	}

	/**
	 * Read a page that nobody has opened yet, for the visual editor: only then can it tell text without a
	 * translation from text that WordPress translated itself. It is a request of its own because it runs in
	 * the site's own language, while the editor's page runs in the other one.
	 */
	public static function page_read( WP_REST_Request $r ) {
		$post = get_post( (int) $r->get_param( 'id' ) );
		if ( ! $post || 'publish' !== $post->post_status || ! is_post_type_viewable( $post->post_type ) ) {
			return new WP_Error( 'tradupress_not_public', __( 'Publish this page first. Text that is not public is never sent.', 'tradu' ), array( 'status' => 400 ) );
		}
		return array( 'ids' => (object) TraduPress_Content_Watcher::read( $post ) );
	}

	/** How many words "Translate this page" would send, for each language. Only counts: nothing is sent. */
	public static function page_words( WP_REST_Request $r ) {
		$post   = get_post( (int) $r->get_param( 'id' ) );
		$engine = TraduPress_Engines::get();
		if ( ! $engine || ! $engine->ready() ) {
			return new WP_Error( 'tradupress_no_engine', __( 'Automatic translation is off. Connect Tradu Cloud in Settings → Automatic translation.', 'tradu' ), array( 'status' => 400 ) );
		}
		if ( ! $post || 'publish' !== $post->post_status ) {
			return new WP_Error( 'tradupress_not_public', __( 'Publish this page first. Text that is not public is never sent.', 'tradu' ), array( 'status' => 400 ) );
		}
		$left = null;
		if ( $engine instanceof TraduPress_Engine_Cloud ) {
			$st   = $engine->status(); // Also tells which languages are covered.
			$left = is_array( $st ) && isset( $st['words_remaining'] ) ? max( 0, (int) $st['words_remaining'] ) : null;
		}
		$langs = array();
		$skip  = array();
		foreach ( array_diff( TraduPress_Roles::allowed_langs(), TraduPress_Translator::excluded_langs( $post->ID ) ) as $l ) {
			if ( $engine instanceof TraduPress_Engine_Cloud && ! TraduPress_Engine_Cloud::supports( $l ) ) {
				$skip[] = TraduPress_Languages::name( $l, true );
			} else {
				$langs[] = $l;
			}
		}
		$out = array();
		foreach ( TraduPress_Content_Watcher::to_translate( $post, $langs ) as $l => $todo ) {
			$out[] = array(
				'code' => $l,
				'name' => TraduPress_Languages::name( $l, true ),
			) + $todo;
		}
		return array(
			'langs'   => $out,
			'left'    => $left,
			'skipped' => $skip,
		);
	}

	public static function test_engine( WP_REST_Request $r ) {
		$engine = TraduPress_Engines::get( sanitize_key( (string) $r->get_param( 'engine' ) ) );
		$langs  = tradupress()->settings->extra_langs();
		if ( ! $engine || ! $engine->ready() ) {
			return new WP_Error( 'tradupress_no_engine', __( 'Engine not configured (save the key first).', 'tradu' ), array( 'status' => 400 ) );
		}
		if ( ! $langs ) {
			return new WP_Error( 'tradupress_no_lang', __( 'Add a language first.', 'tradu' ), array( 'status' => 400 ) );
		}
		$items = array( array( 'text' => 'Read <1>our terms</1> before you buy.' ) );
		$ok    = TraduPress_Budget::can_spend( 40 );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$res = $engine->translate( $items, tradupress()->settings->default_lang(), $langs[0] );
		TraduPress_Budget::record( $engine->id(), $langs[0], 37, 1, '', ! is_wp_error( $res ) );
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'tradupress_engine', $res->get_error_message(), array( 'status' => 400 ) );
		}
		return array(
			'source'      => $items[0]['text'],
			'translation' => $res[0],
			'lang'        => $langs[0],
		);
	}

	public static function site_job_status() {
		return TraduPress_Site_Job::progress();
	}

	public static function site_job_action( WP_REST_Request $r ) {
		$action = sanitize_key( (string) $r->get_param( 'action' ) );
		switch ( $action ) {
			case 'start':
				$res = TraduPress_Site_Job::start( array_map( 'sanitize_key', (array) $r->get_param( 'langs' ) ) );
				if ( is_wp_error( $res ) ) {
					return new WP_Error( $res->get_error_code(), $res->get_error_message(), array( 'status' => 400 ) );
				}
				break;
			case 'pause':
				TraduPress_Site_Job::pause();
				break;
			case 'resume':
				TraduPress_Site_Job::resume();
				break;
			case 'stop':
				TraduPress_Site_Job::stop();
				break;
			default:
				return new WP_Error( 'tradupress_bad_action', __( 'Unknown action.', 'tradu' ), array( 'status' => 400 ) );
		}
		return TraduPress_Site_Job::progress();
	}

	/** Some seconds of the import from another plugin; the browser calls it until it is done. */
	public static function migrate( WP_REST_Request $r ) {
		if ( 'hide' === $r->get_param( 'action' ) ) {
			return TraduPress_Migrate::hide_copies( (string) $r->get_param( 'from' ) );
		}
		return TraduPress_Migrate::step( (string) $r->get_param( 'from' ), (int) $r->get_param( 'task' ), (int) $r->get_param( 'after' ) );
	}

	public static function scan( WP_REST_Request $r ) {
		$offset              = (int) $r->get_param( 'offset' );
		list( $posts, $strs ) = TraduPress_Content_Watcher::scan( null, 25, $offset );
		return array(
			'posts'   => $posts,
			'strings' => $strs,
			'next'    => 25 === $posts ? $offset + 25 : 0,
			'pending' => tradupress()->store->queue_count(),
		);
	}
}
