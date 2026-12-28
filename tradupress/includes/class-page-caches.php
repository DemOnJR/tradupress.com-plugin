<?php
/**
 * Page caches of other plugins: clear the pages a changed translation is on.
 *
 * A page cache keeps a finished copy of every page. It renews the copy of a post when the post is
 * edited, but it knows nothing about translations, nor about the addresses of a post in other
 * languages: visitors would go on seeing the old text until the copy expires.
 *
 * What changes is collected while a request runs and cleared once, at its end: the addresses it
 * concerns, or everything when it can be on any page (a word of the menu). Everything is never
 * cleared over and over (see PAUSE), and nobody who visits the site waits for it: what changes in
 * a visitor's request (an order lowers the stock) is cleared by WP-Cron, or by the next visit to
 * the dashboard where WP-Cron does not run.
 *
 * There is nothing to set, and nothing happens on a site without a page cache. Only public
 * functions and hooks of the other plugins are used, and an error in one of them is only logged.
 *
 * @package Tradu
 */

defined( 'ABSPATH' ) || exit;

class TraduPress_Page_Caches {

	/** With more addresses than this, everything is cleared instead. */
	const MAX_ADDRESSES = 1000;

	/** The same where all of them must fit in one line: LiteSpeed gets them in a header, WP-Cron keeps them in an option. */
	const MAX_IN_LINE = 200;

	/** With more changed texts or posts than this, their pages are not even looked up: everything is cleared. */
	const MAX_CHANGES = 2000;

	/** A text on more pages than this belongs to a menu or to the theme. It can also be on pages Tradu has not read yet. */
	const SHARED = 10;

	/** Seconds between two clearings of everything: after a person's change; after a visitor's, or while the background queue is busy. */
	const PAUSE            = 60;
	const PAUSE_BACKGROUND = 600;

	/** When everything was last cleared. */
	const OPTION = 'tradupress_caches_cleared';

	/** WP-Cron events: clear what a visitor's request changed, and everything once the pause is over. */
	const EVENT_PAGES      = 'tradupress_clear_pages';
	const EVENT_EVERYTHING = 'tradupress_clear_everything';

	/** @var array Texts with another translation: language => ( string id => true ). */
	private static $texts = array();

	/** @var array Posts that changed: id => true. */
	private static $posts = array();

	/** @var array Addresses that posts had before they changed, as post_addresses() gives them. */
	private static $before = array();

	/** @var bool Something changed that can be on every page. */
	private static $everything = false;

	/** @var bool The background queue is working in this request. */
	private static $background = false;

	/** @var bool This request clears what a visitor's request changed. */
	private static $by_visitor = false;

	public static function hooks() {
		add_action( 'tradupress_cache_invalidated', array( __CLASS__, 'translations_changed' ), 10, 2 );
		add_action( 'pre_post_update', array( __CLASS__, 'post_will_change' ) );
		add_action( 'wp_trash_post', array( __CLASS__, 'post_will_change' ) ); // Before its address gets the ending "__trashed".
		add_action( 'before_delete_post', array( __CLASS__, 'post_will_change' ) );
		add_action( 'clean_post_cache', array( __CLASS__, 'post_changed' ), 10, 2 );
		add_action( 'edited_term', array( __CLASS__, 'term_changed' ), 10, 3 );
		add_action( 'delete_term', array( __CLASS__, 'term_changed' ), 10, 3 );
		add_action( self::EVENT_PAGES, array( __CLASS__, 'from_visitor' ), 10, 3 );
		add_action( self::EVENT_EVERYTHING, array( __CLASS__, 'clear_everything' ) );
		add_action( 'admin_init', array( __CLASS__, 'run_overdue' ) );
		// First while the answer can still get a header (that is how LiteSpeed is told), then again
		// for what other code changes at the very end of the request.
		add_action( 'shutdown', array( __CLASS__, 'flush' ), 0 );
		add_action( 'shutdown', array( __CLASS__, 'flush' ), 90 );
	}

	/* ------------------------------------------------------------ what changed */

	/** Nothing to collect: no page cache here, no languages, or another site of the network is being worked on. */
	private static function idle() {
		return ( is_multisite() && ms_is_switched() ) || ! tradupress()->settings->extra_langs() || ! self::in_use();
	}

	/**
	 * Translations of a language changed.
	 *
	 * @param string     $lang Language code.
	 * @param int[]|null $ids  The strings; null when it can be on any page.
	 */
	public static function translations_changed( $lang, $ids = null ) {
		if ( array() === $ids || self::idle() ) {
			return;
		}
		if ( ! is_array( $ids ) ) {
			self::$everything = true;
			return;
		}
		foreach ( $ids as $id ) {
			if ( isset( self::$texts[ $lang ] ) && count( self::$texts[ $lang ] ) > self::MAX_CHANGES ) {
				return; // Too many to look up anyway.
			}
			self::$texts[ $lang ][ (int) $id ] = true;
		}
	}

	/** A post is about to be changed or deleted: note where visitors find it now. */
	public static function post_will_change( $post_id ) {
		if ( count( self::$before ) <= self::MAX_ADDRESSES && ! self::idle() ) {
			self::$before += self::post_addresses( $post_id );
		}
	}

	/** A post changed: its text, its status, its price or stock, its comments. */
	public static function post_changed( $post_id, $post = null ) {
		$type = $post instanceof WP_Post ? $post->post_type : get_post_type( $post_id );
		if ( 'product_variation' === $type ) {
			$post_id = wp_get_post_parent_id( $post_id ); // It is on the page of its product.
			$type    = 'product';
		}
		if ( $post_id && $type && count( self::$posts ) <= self::MAX_CHANGES && is_post_type_viewable( $type ) && ! self::idle() ) {
			self::$posts[ (int) $post_id ] = true;
		}
	}

	/** A category was renamed or deleted: its name is on its own page and with every post in it. */
	public static function term_changed( $term_id, $tt_id, $taxonomy ) {
		if ( is_taxonomy_viewable( $taxonomy ) && ! self::idle() ) {
			self::$everything = true;
		}
	}

	/** The background queue starts to work in this request: it changes many texts, so everything is cleared less often. */
	public static function in_background() {
		self::$background = true;
	}

	/** WP-Cron: what a visitor's request changed. It is cleared at the end of this request. */
	public static function from_visitor( $texts, $posts, $before ) {
		if ( self::idle() ) {
			return;
		}
		self::$by_visitor = true;
		foreach ( (array) $texts as $lang => $ids ) {
			self::translations_changed( $lang, (array) $ids );
		}
		self::$posts  += array_fill_keys( array_map( 'intval', (array) $posts ), true );
		self::$before += (array) $before;
	}

	/** WP-Cron does not run on every host: a visit to the dashboard does what has been waiting for minutes. */
	public static function run_overdue() {
		if ( wp_doing_ajax() || ! current_user_can( 'edit_posts' ) ) {
			return;
		}
		$work = array(
			self::EVENT_PAGES      => 'from_visitor',
			self::EVENT_EVERYTHING => 'clear_everything',
		);
		foreach ( wp_get_ready_cron_jobs() as $time => $events ) {
			foreach ( $time < time() - 2 * MINUTE_IN_SECONDS ? array_intersect_key( $events, $work ) : array() as $event => $times ) {
				foreach ( $times as $one ) {
					wp_unschedule_event( $time, $event, $one['args'] );
					call_user_func_array( array( __CLASS__, $work[ $event ] ), array_values( $one['args'] ) );
				}
			}
		}
	}

	/* ------------------------------------------------------------ at the end of the request */

	public static function flush() {
		if ( ! self::$everything && ! self::$texts && ! self::$posts && ! self::$before ) {
			return;
		}
		$everything = self::$everything;
		$texts      = self::$texts;
		$posts      = self::$posts;
		$before     = self::$before;
		self::forget();
		try {
			if ( self::is_visitor() ) {
				self::leave_to_cron( $everything, $texts, $posts, $before );
				return;
			}
			if ( $everything && self::everything_soon() ) {
				return;
			}
			$urls = self::addresses( $texts, $posts, $before );
			if ( null === $urls ) {
				self::everything_soon();
			} elseif ( $urls ) {
				self::clear( $urls );
			}
			if ( self::$background && wp_next_scheduled( self::EVENT_EVERYTHING ) && ! tradupress()->store->queue_count() ) {
				self::schedule_everything( self::PAUSE ); // The queue is done: no need to wait for the end of the long pause.
			}
		} catch ( Throwable $e ) {
			TraduPress_Log::error( 'page caches: ' . $e->getMessage() );
		}
	}

	/** Start collecting anew. */
	private static function forget() {
		self::$everything = false;
		self::$texts      = array();
		self::$posts      = array();
		self::$before     = array();
	}

	/** Is this the request of somebody who only visits the site (or buys something on it)? */
	private static function is_visitor() {
		if ( self::$background || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return false;
		}
		return ! current_user_can( 'edit_posts' ) && ! TraduPress_Roles::can_translate();
	}

	private static function leave_to_cron( $everything, array $texts, array $posts, array $before ) {
		if ( $everything || count( $texts, COUNT_RECURSIVE ) + count( $posts ) + count( $before ) > self::MAX_IN_LINE ) {
			self::schedule_everything( self::PAUSE_BACKGROUND );
			return;
		}
		wp_schedule_single_event( time(), self::EVENT_PAGES, array( array_map( 'array_keys', $texts ), array_keys( $posts ), $before ) );
	}

	/**
	 * Clear everything now, or once the pause since the last time is over.
	 *
	 * @return bool Whether it was cleared now.
	 */
	private static function everything_soon() {
		// While the queue is busy the next texts will be there in a minute. When it is empty, the work is done.
		$busy  = ( self::$background || wp_doing_cron() ) && tradupress()->store->queue_count();
		$pause = $busy || self::$by_visitor ? self::PAUSE_BACKGROUND : self::PAUSE;
		if ( time() - (int) get_option( self::OPTION, 0 ) >= $pause ) {
			self::clear_everything();
			return true;
		}
		self::schedule_everything( $pause );
		return false;
	}

	/** Clear everything by WP-Cron, $pause seconds after the last time (an event for an earlier time stays). */
	private static function schedule_everything( $pause ) {
		$when = max( time(), (int) get_option( self::OPTION, 0 ) + $pause );
		$next = wp_next_scheduled( self::EVENT_EVERYTHING );
		if ( $next && $next <= $when ) {
			return;
		}
		if ( $next ) {
			wp_unschedule_event( $next, self::EVENT_EVERYTHING );
		}
		wp_schedule_single_event( $when, self::EVENT_EVERYTHING );
	}

	/* ------------------------------------------------------------ which addresses */

	/**
	 * The addresses, in every language concerned, of what changed.
	 *
	 * @param array $texts  Language => ( string id => true ).
	 * @param array $posts  Post id => true.
	 * @param array $before Addresses in the original language, as post_addresses() gives them.
	 * @return array|null The same for the other languages; null when they are too many, or cannot be cleared one by one.
	 */
	private static function addresses( array $texts, array $posts, array $before ) {
		foreach ( array_keys( $posts ) as $id ) {
			if ( count( $before ) > self::MAX_ADDRESSES ) {
				break;
			}
			$before += self::post_addresses( $id );
			TraduPress_Translator::read_again( '', $id );
		}
		array_map( array( 'TraduPress_Translator', 'read_again' ), array_keys( $before ) );
		if ( array( 'LiteSpeed Cache' ) === self::found() && ! has_action( 'tradupress_clear_page_caches' ) ) {
			// It knows pages by their post, not only by their address: it clears a changed post, and the
			// lists with it, in every language by itself.
			$posts  = array();
			$before = array();
		}
		if ( count( $posts ) > self::MAX_CHANGES || count( $before ) > self::MAX_ADDRESSES ) {
			return null;
		}
		if ( ( $texts || $before ) && TraduPress_Router::plain_permalinks() ) {
			return null; // "?lang=fr": page caches do not look at addresses with parameters one by one.
		}
		$out = array();
		foreach ( $texts as $lang => $ids ) {
			$pages = count( $ids ) > self::MAX_CHANGES ? null : self::pages_with( array_keys( $ids ) );
			if ( null === $pages || ! self::add( $out, $pages, array( (string) $lang ) ) ) {
				return null;
			}
		}
		return self::add( $out, $before, tradupress()->settings->extra_langs() ) ? $out : null;
	}

	/**
	 * Add the addresses of pages in some languages: with the translated slug, and with the original
	 * one, under which the page was cached before its slug was translated. An address with letters
	 * like "é" or "テ" is added in both spellings: links have "%c3%a9", but some browsers and search
	 * engines ask for "%C3%A9", and many caches keep a copy of each.
	 *
	 * @param array    $out   Addresses so far.
	 * @param array    $urls  Addresses in the original language.
	 * @param string[] $langs Language codes.
	 * @return bool False when they are too many.
	 */
	private static function add( array &$out, array $urls, array $langs ) {
		$max = in_array( 'LiteSpeed Cache', self::found(), true ) ? self::MAX_IN_LINE : self::MAX_ADDRESSES;
		foreach ( $urls as $url => $below ) {
			foreach ( $langs as $lang ) {
				foreach ( array( true, false ) as $slugs ) {
					$there = tradupress()->router->localize_url( $url, $lang, $slugs );
					if ( $there !== $url ) {
						foreach ( array( 'strtolower', 'strtoupper' ) as $case ) {
							$there = preg_replace_callback(
								'/%[0-9a-f]{2}/i',
								static function ( $code ) use ( $case ) {
									return $case( $code[0] );
								},
								$there
							);
							$out[ $there ] = $below;
						}
					}
				}
			}
			if ( count( $out ) > $max ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Addresses (original language) of the pages that show one of these strings, or null when it can
	 * be any page. The lists with a post count too: they show its title, and may not have been read since.
	 */
	private static function pages_with( array $string_ids ) {
		$limit = 5000;
		$rows  = tradupress()->store->pages_with( $string_ids, $limit + 1 );
		$times = array();
		$pages = array();
		foreach ( $rows as $row ) {
			$id           = $row['string_id'];
			$times[ $id ] = isset( $times[ $id ] ) ? $times[ $id ] + 1 : 1;
			if ( null !== $row['url'] ) {
				$pages[ $row['url'] ] = $row;
			} elseif ( ! in_array( $row['kind'], array( 'email', 'dynamic' ), true ) && ! self::$background && ! wp_doing_cron() ) {
				return null; // A person translates it, so it is on some page: one that Tradu has not read yet.
			}
		}
		if ( count( $rows ) > $limit || count( $pages ) > self::MAX_ADDRESSES || ( $times && max( $times ) > self::SHARED ) ) {
			return null;
		}
		_prime_post_caches( array_filter( array_map( 'intval', wp_list_pluck( $pages, 'post_id' ) ) ), true, false );
		$out = array();
		foreach ( $pages as $page ) {
			if ( (int) $page['post_id'] ) {
				$out += self::post_addresses( (int) $page['post_id'] );
			} elseif ( '' !== $page['url'] ) {
				$out[ (string) strtok( $page['url'], '?' ) ] = false;
			}
		}
		return $out;
	}

	/**
	 * Where visitors find a post: its own address and the lists that show it (the front page, the
	 * posts page or archive, its categories and tags).
	 *
	 * @param int|WP_Post $post The post.
	 * @return array Address => whether the pages below it belong to it (the further pages of a long
	 *               text do; below the front page is the whole site). None for a post that visitors cannot open.
	 */
	private static function post_addresses( $post ) {
		$post = get_post( $post );
		if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status || ! is_post_type_viewable( $post->post_type ) ) {
			return array();
		}
		$home = home_url( '/' );
		$urls = array( get_permalink( $post ), $home, get_post_type_archive_link( $post->post_type ) );
		foreach ( get_object_taxonomies( $post->post_type ) as $taxonomy ) {
			$terms = is_taxonomy_viewable( $taxonomy ) ? get_the_terms( $post, $taxonomy ) : array();
			foreach ( is_array( $terms ) ? array_slice( $terms, 0, 10 ) : array() as $term ) {
				$urls[] = get_term_link( $term );
			}
		}
		$out = array();
		foreach ( array_filter( $urls, 'is_string' ) as $i => $url ) {
			$out += array( $url => 0 === $i && untrailingslashit( $url ) !== untrailingslashit( $home ) );
		}
		return $out;
	}

	/* ------------------------------------------------------------ the caches */

	/** Is there a page cache, or other code that wants to know which pages changed? */
	private static function in_use() {
		return has_action( 'tradupress_clear_page_caches' ) || self::found();
	}

	/**
	 * Page caches in use on this site that Tradu can clear.
	 *
	 * @return string[] Their names.
	 */
	public static function found() {
		$cli   = defined( 'WP_CLI' ) && WP_CLI;
		$nginx = isset( $GLOBALS['nginx_helper_admin']->options ) ? (array) $GLOBALS['nginx_helper_admin']->options : array();
		return array_keys(
			array_filter(
				array(
					'WP Rocket'            => function_exists( 'rocket_clean_files' ) && function_exists( 'rocket_clean_domain' ),
					'LiteSpeed Cache'      => defined( 'LSCWP_V' ) && has_action( 'litespeed_purge' ),
					'W3 Total Cache'       => function_exists( 'w3tc_flush_url' ) && function_exists( 'w3tc_flush_posts' ),
					'WP Super Cache'       => function_exists( 'wpsc_delete_url_cache' ) && function_exists( 'wp_cache_clear_cache' ),
					'WP Fastest Cache'     => function_exists( 'wpfc_clear_cache_by_url' ) && function_exists( 'wpfc_clear_all_cache' ),
					'Cache Enabler'        => has_action( 'cache_enabler_clear_page_cache_by_url' ),
					// Its page cache is optional. This constant comes from its drop-in, which WP-CLI does not load.
					'WP-Optimize'          => class_exists( 'WPO_Page_Cache' ) && ( defined( 'WPO_ADVANCED_CACHE' ) || $cli ),
					'SiteGround Optimizer' => function_exists( 'sg_cachepress_purge_cache' ),
					'Breeze'               => has_action( 'breeze_clear_all_cache' ),
					'Hummingbird'          => has_action( 'wphb_clear_page_cache' ),
					'Nginx Helper'         => ! empty( $nginx['enable_purge'] ) && has_action( 'rt_nginx_helper_purge_all' ),
					'Super Page Cache'     => has_action( 'swcfpc_purge_cache' ),
					'Cloudflare'           => class_exists( '\Cloudflare\APO\WordPress\Hooks' ),
				)
			)
		);
	}

	/** Clear every page, now. (Also the WP-Cron event for it.) */
	public static function clear_everything() {
		self::forget();
		if ( ! self::in_use() ) {
			return;
		}
		// First noted, then done: a cache that fails is not asked again every minute.
		update_option( self::OPTION, time(), false );
		wp_clear_scheduled_hook( self::EVENT_EVERYTHING );
		self::clear( null );
	}

	/**
	 * Clear pages in all page caches in use.
	 *
	 * @param array|null $urls Addresses, as addresses() gives them; null for everything.
	 */
	private static function clear( ?array $urls ) {
		foreach ( self::found() as $cache ) {
			try {
				self::clear_in( $cache, $urls );
			} catch ( Throwable $e ) {
				TraduPress_Log::error( $cache . ': ' . $e->getMessage() );
			}
		}
		/**
		 * Fires when pages changed in some languages: clear them in a page cache that Tradu does not know.
		 *
		 * @param string[] $urls Their addresses. Empty: every page of the site.
		 */
		do_action( 'tradupress_clear_page_caches', array_keys( (array) $urls ) );
	}

	/**
	 * Clear pages in one page cache.
	 *
	 * @param string     $cache One of found().
	 * @param array|null $pages Address => with the pages below it; null for everything.
	 */
	private static function clear_in( $cache, ?array $pages ) {
		$all  = null === $pages;
		$urls = array_keys( (array) $pages );
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- the public hooks of the other plugins.
		switch ( $cache ) {
			case 'WP Rocket':
				if ( $all ) {
					rocket_clean_domain();
					break;
				}
				// It deletes the folder of an address, with everything below. Of a list: only its own
				// files, one by one (it knows patterns since 3.19 only), and its further pages.
				$lists = array_keys( $pages, false, true );
				$files = array();
				foreach ( $lists as $url ) {
					$dir     = trailingslashit( $url );
					$files[] = $dir . $GLOBALS['wp_rewrite']->pagination_base . '/';
					$own     = defined( 'WP_ROCKET_CACHE_PATH' ) ? glob( WP_ROCKET_CACHE_PATH . wp_parse_url( $url, PHP_URL_HOST ) . '*' . wp_parse_url( $dir, PHP_URL_PATH ) . 'index*' ) : array();
					foreach ( array_filter( (array) $own ) as $file ) { // Not false, which some servers answer for "none".
						$files[] = $dir . wp_basename( $file );
					}
				}
				rocket_clean_files( array_values( array_unique( $files ) ), null, false );
				rocket_clean_files( array_keys( $pages, true, true ) );
				// Its parts for Varnish and Cloudflare, and the one that opens cleared pages again, go by
				// the address: they hear of a list by its own, not by the names of these files.
				foreach ( $lists as $url ) {
					do_action( 'before_rocket_clean_file', $url );
					do_action( 'after_rocket_clean_file', $url );
				}
				do_action( 'after_rocket_clean_files', $lists );
				break;
			case 'LiteSpeed Cache':
				// By tag, like its own "purge": its action for one address adds a notice for each of them.
				$tags = array();
				foreach ( $urls as $url ) {
					$tags[] = \LiteSpeed\Tag::get_uri_tag( (string) wp_parse_url( $url, PHP_URL_PATH ) );
				}
				do_action( 'litespeed_purge', $all ? '*' : array_filter( $tags ) );
				break;
			case 'W3 Total Cache':
				if ( $all ) {
					w3tc_flush_posts();
				}
				array_map( 'w3tc_flush_url', $urls );
				break;
			case 'WP Super Cache':
				if ( $all ) {
					wp_cache_clear_cache( is_multisite() ? get_current_blog_id() : 0 );
				}
				array_map( 'wpsc_delete_url_cache', $urls );
				break;
			case 'WP Fastest Cache':
				if ( $all ) {
					wpfc_clear_all_cache();
				}
				array_map( 'wpfc_clear_cache_by_url', $urls );
				break;
			case 'Cache Enabler':
				if ( $all ) {
					do_action( 'cache_enabler_clear_site_cache' );
				}
				foreach ( $urls as $url ) {
					do_action( 'cache_enabler_clear_page_cache_by_url', $url );
				}
				break;
			case 'WP-Optimize':
				if ( $all ) {
					WPO_Page_Cache::instance()->purge();
				}
				foreach ( $urls as $url ) {
					WPO_Page_Cache::delete_cache_by_url( $url );
				}
				break;
			case 'SiteGround Optimizer':
				if ( $all ) {
					sg_cachepress_purge_cache();
					break;
				}
				// It would open every page it has cleared once more, while a person waits.
				add_filter( 'pre_option_siteground_optimizer_preheat_cache', '__return_zero' );
				foreach ( $pages as $url => $below ) {
					if ( $below || ! is_callable( array( '\SiteGround_Optimizer\Supercacher\Supercacher', 'purge_cache_request' ) ) ) {
						sg_cachepress_purge_cache( $url );
					} else {
						\SiteGround_Optimizer\Supercacher\Supercacher::purge_cache_request( $url, false );
					}
				}
				remove_filter( 'pre_option_siteground_optimizer_preheat_cache', '__return_zero' );
				$files = array( '\SiteGround_Optimizer\File_Cacher\File_Cacher', 'get_instance' );
				if ( ( wp_doing_cron() || wp_doing_ajax() ) && is_callable( $files ) ) {
					// In these requests it refuses to clear a single address from its files.
					$files = call_user_func( $files );
					foreach ( $urls as $url ) {
						foreach ( array_filter( (array) glob( $files->get_cache_dir() . '*' . wp_parse_url( $url, PHP_URL_PATH ), GLOB_ONLYDIR ) ) as $dir ) {
							$files->purge_dir_cache( $dir );
						}
					}
				}
				break;
			case 'Breeze':
				if ( $all || ! function_exists( 'breeze_purge_local_cache_for_urls' ) ) {
					do_action( 'breeze_clear_all_cache' );
					break;
				}
				breeze_purge_local_cache_for_urls( $urls, breeze_get_cache_base_path() );
				if ( is_callable( array( 'Breeze_PurgeCache', 'purge_varnish_urls' ) ) ) {
					$varnish = array();
					foreach ( $urls as $url ) {
						$varnish[] = untrailingslashit( $url ) . '/?breeze';
					}
					Breeze_PurgeCache::purge_varnish_urls( $varnish );
				}
				if ( is_callable( array( 'Breeze_CloudFlare_Helper', 'purge_cloudflare_cache_urls' ) ) ) {
					Breeze_CloudFlare_Helper::purge_cloudflare_cache_urls( $urls );
				}
				break;
			case 'Hummingbird':
				$module = \Hummingbird\Core\Utils::get_module( 'page_cache' );
				if ( $all || ! is_object( $module ) ) {
					do_action( 'wphb_clear_page_cache' );
					break;
				}
				foreach ( $urls as $url ) {
					$module->clear_cache( trailingslashit( (string) wp_parse_url( $url, PHP_URL_PATH ) ) );
				}
				break;
			case 'Nginx Helper':
				if ( $all ) {
					do_action( 'rt_nginx_helper_purge_all' );
				}
				foreach ( $urls as $url ) {
					$GLOBALS['nginx_purger']->purge_url( $url, false );
				}
				break;
			case 'Super Page Cache':
				do_action( 'swcfpc_purge_cache', $urls ); // No addresses: everything.
				break;
			case 'Cloudflare':
				self::clear_cloudflare( $all, $urls );
				break;
		}
		// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
	}

	/**
	 * Cloudflare's own plugin clears the addresses of a post, and lets other code say which ones
	 * these are: it is asked for any post, and gets the changed addresses.
	 */
	private static function clear_cloudflare( $all, array $urls ) {
		$cloudflare = new \Cloudflare\APO\WordPress\Hooks();
		if ( $all ) {
			$cloudflare->purgeCacheEverything();
			return;
		}
		$posts = get_posts(
			array(
				'post_type'   => array_values( get_post_types( array( 'public' => true ) ) ),
				'post_status' => 'publish',
				'numberposts' => 1,
				'fields'      => 'ids',
			)
		);
		$ours  = static function () use ( $urls ) {
			return $urls;
		};
		add_filter( 'cloudflare_purge_by_url', $ours, PHP_INT_MAX );
		$cloudflare->purgeCacheByRelevantURLs( $posts );
		remove_filter( 'cloudflare_purge_by_url', $ours, PHP_INT_MAX );
	}
}
