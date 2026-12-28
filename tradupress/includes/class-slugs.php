<?php
/**
 * Translated slugs (free). Generated from the translated title, editable, with history:
 * when a translated slug changes, the old URL 301-redirects to the new one.
 *
 * @package Tradu
 */

defined( 'ABSPATH' ) || exit;

class TraduPress_Slugs {

	/** @var array lang => [ original => translated ] */
	private static $maps = array();

	/** @var array lang => [ translated => original ] */
	private static $rev = array();

	/** @var int auto generations this request */
	private static $generated = 0;

	/** @var float While many slugs are made at once (see bulk()): the moment to stop. 0: not now. */
	private static $until = 0.0;

	/** @var array lang => true: languages that got slugs during bulk(). */
	private static $fresh = array();

	/** Longest path, in segments, whose slugs are translated: no real address of a site is deeper. */
	const MAX_DEPTH = 16;

	/** Longest slug WordPress stores (posts.post_name and terms.slug are 200 characters). */
	const MAX_LENGTH = 200;

	/**
	 * Is a path too long to be an address of the site? Such a path is passed on as it is:
	 * its segments are not looked up, so the work for one request does not grow with the
	 * length of the address somebody typed.
	 *
	 * @param string[] $segments Path segments.
	 * @return bool
	 */
	public static function too_long( array $segments ) {
		if ( count( $segments ) > self::MAX_DEPTH ) {
			return true;
		}
		foreach ( $segments as $seg ) {
			if ( strlen( (string) $seg ) > 3 * self::MAX_LENGTH ) {
				return true; // 3 bytes per character: the percent-encoded form of a UTF-8 slug.
			}
		}
		return false;
	}

	/** @var array negative cache */
	private static $miss = array();

	private static function table() {
		return TraduPress_Installer::table( 'slugs' );
	}

	public static function map( $lang ) {
		if ( isset( self::$maps[ $lang ] ) ) {
			return self::$maps[ $lang ];
		}
		$key = 'tradupress_slugmap_' . $lang;
		$map = get_transient( $key );
		if ( ! is_array( $map ) ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a custom table, read or changed with a prepared statement.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT original, slug FROM %i WHERE lang = %s AND is_current = 1 ORDER BY id ASC', self::table(), $lang ), ARRAY_A );
			$map  = array();
			foreach ( (array) $rows as $r ) {
				if ( ! isset( $map[ $r['original'] ] ) ) {
					$map[ $r['original'] ] = $r['slug'];
				}
			}
			set_transient( $key, $map, DAY_IN_SECONDS );
		}
		// URL bases (/product/ → /produit/): posts/terms win if they really use that slug.
		foreach ( self::bases( $lang ) as $orig => $tr ) {
			if ( ! isset( $map[ $orig ] ) && ! in_array( $tr, $map, true ) ) {
				$map[ $orig ] = $tr;
			}
		}
		self::$maps[ $lang ] = $map;
		self::$rev[ $lang ]  = array_flip( $map );
		return $map;
	}

	/**
	 * Translated permalink bases for a language: manual overrides (Settings → URLs & SEO)
	 * plus WordPress / WooCommerce's own slug translations from the official language packs.
	 * Computed after plugins load and cached, so routing never needs gettext.
	 *
	 * @return array original base => translated base
	 */
	public static function bases( $lang ) {
		$cached = get_transient( 'tradupress_bases_' . $lang );
		$out    = is_array( $cached ) ? $cached : array();
		foreach ( tradupress()->settings->lines( 'url_bases' ) as $line ) {
			// "fr: product = produit"
			if ( preg_match( '/^([a-z\-]+)\s*:\s*([^=\s]+)\s*=\s*(\S+)$/i', $line, $m ) && strtolower( $m[1] ) === $lang ) {
				$out[ sanitize_title( $m[2] ) ] = sanitize_title( $m[3] );
			}
		}
		return $out;
	}

	/** Base slugs the site uses (original language). */
	public static function site_bases() {
		$b = array(
			'category' => trim( (string) get_option( 'category_base' ), '/' ),
			'tag'      => trim( (string) get_option( 'tag_base' ), '/' ),
		);
		$b = array_filter( $b ) + array(
			'category' => 'category',
			'tag'      => 'tag',
		);
		if ( function_exists( 'wc_get_permalink_structure' ) ) {
			$p = wc_get_permalink_structure();
			foreach ( array( 'product_base', 'category_base', 'tag_base', 'attribute_base' ) as $k ) {
				if ( ! empty( $p[ $k ] ) ) {
					$v = trim( preg_replace( '#%[^%]+%#', '', $p[ $k ] ), '/' );
					if ( '' !== $v && false === strpos( $v, '/' ) ) {
						$b[ 'wc_' . $k ] = $v;
					}
				}
			}
		}
		return $b;
	}

	/** (Re)build the cached base maps from the language packs. Runs on wp_loaded when missing. */
	public static function build_bases( $force = false ) {
		$s = tradupress()->settings;
		if ( ! $s->get( 'slug_translation' ) ) {
			return;
		}
		$site = self::site_bases();
		$defs = array(
			'category'         => array( 'category', 'slug', 'default' ),
			'tag'              => array( 'tag', 'slug', 'default' ),
			'wc_product_base'  => array( 'product', 'slug', 'woocommerce' ),
			'wc_category_base' => array( 'product-category', 'slug', 'woocommerce' ),
			'wc_tag_base'      => array( 'product-tag', 'slug', 'woocommerce' ),
		);
		foreach ( $s->extra_langs() as $lang ) {
			if ( ! $force && is_array( get_transient( 'tradupress_bases_' . $lang ) ) ) {
				continue;
			}
			$map    = array();
			$locale = TraduPress_Languages::locale( $lang );
			if ( function_exists( 'switch_to_locale' ) && switch_to_locale( $locale ) ) {
				foreach ( $site as $key => $orig ) {
					if ( ! isset( $defs[ $key ] ) || $orig !== $defs[ $key ][0] ) {
						continue; // Custom base: only manual overrides apply.
					}
					// Read the translation WordPress / WooCommerce ship for their own base slug
					// (these are their strings, not this plugin's, so no gettext call here).
					$tr = sanitize_title( get_translations_for_domain( $defs[ $key ][2] )->translate( $defs[ $key ][0], $defs[ $key ][1] ) );
					if ( '' !== $tr && $tr !== $orig ) {
						$map[ $orig ] = $tr;
					}
				}
				restore_previous_locale();
			}
			set_transient( 'tradupress_bases_' . $lang, $map, WEEK_IN_SECONDS );
			self::flush( $lang );
		}
	}

	public static function flush( $lang = null ) {
		$langs = $lang ? array( $lang ) : tradupress()->settings->extra_langs();
		foreach ( $langs as $l ) {
			delete_transient( 'tradupress_slugmap_' . $l );
			unset( self::$maps[ $l ], self::$rev[ $l ] );
		}
	}

	/**
	 * Canonical form of a path segment: the lowercase percent-encoded UTF-8 form WordPress
	 * uses for post_name / sanitize_title (Google rule #8). "Über" and "%C3%BCber" match.
	 */
	public static function norm( $seg ) {
		$dec = rawurldecode( (string) $seg );
		return preg_match( '/[^ -~]/', $dec ) ? strtolower( rawurlencode( $dec ) ) : $dec;
	}

	/** original slug -> translated slug (or null). */
	public static function translate_segment( $seg, $lang ) {
		$map = self::map( $lang );
		if ( isset( $map[ $seg ] ) ) {
			return $map[ $seg ];
		}
		return self::auto_generate( $seg, $lang );
	}

	/**
	 * translated slug -> ['original' => ..., 'history' => bool] or null.
	 */
	public static function original_segment( $seg, $lang ) {
		self::map( $lang );
		if ( isset( self::$rev[ $lang ][ $seg ] ) ) {
			return array(
				'original' => self::$rev[ $lang ][ $seg ],
				'history'  => false,
			);
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a custom table, read or changed with a prepared statement.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT original FROM %i WHERE lang = %s AND slug = %s AND is_current = 0 ORDER BY id DESC LIMIT 1', self::table(), $lang, $seg ), ARRAY_A );
		if ( $row ) {
			return array(
				'original' => $row['original'],
				'history'  => true,
			);
		}
		return null;
	}

	/**
	 * Create a translated slug from the translated title, when one exists.
	 */
	private static function neg( $lang ) {
		if ( ! isset( self::$miss[ $lang ] ) ) {
			$n                    = get_transient( 'tradupress_slugneg_' . $lang );
			self::$miss[ $lang ] = is_array( $n ) ? $n : array();
		}
		return self::$miss[ $lang ];
	}

	/** @var array lang => true: languages whose negative cache changed in this request. */
	private static $miss_dirty = array();

	private static function remember_miss( $seg, $lang ) {
		self::neg( $lang );
		if ( count( self::$miss[ $lang ] ) >= 5000 ) {
			return;
		}
		self::$miss[ $lang ][ $seg ] = 1;
		if ( ! self::$miss_dirty ) {
			// Saved once, when the request ends: not once for every slug that was not found.
			add_action( 'shutdown', array( __CLASS__, 'save_misses' ) );
		}
		self::$miss_dirty[ $lang ] = true;
	}

	/** Store the negative lookups of this request (on shutdown). */
	public static function save_misses() {
		foreach ( array_keys( self::$miss_dirty ) as $lang ) {
			if ( isset( self::$miss[ $lang ] ) ) {
				set_transient( 'tradupress_slugneg_' . $lang, self::$miss[ $lang ], HOUR_IN_SECONDS );
			}
		}
		self::$miss_dirty = array();
	}

	/** Forget negative lookups (called when translations change). */
	public static function forget_misses( $lang ) {
		delete_transient( 'tradupress_slugneg_' . $lang );
		unset( self::$miss[ $lang ], self::$miss_dirty[ $lang ] );
	}

	/**
	 * Run something that needs the slugs of very many pages, such as a sitemap. The limit per
	 * page view does not count while it runs; making slugs stops after some seconds, and the
	 * caches are cleared once at the end instead of once per slug.
	 *
	 * @param callable $run     What to run.
	 * @param int      $seconds Longest time in which slugs are made.
	 * @return mixed What it returned.
	 */
	public static function bulk( callable $run, $seconds = 8 ) {
		self::$until = microtime( true ) + $seconds;
		try {
			return $run();
		} finally {
			self::$until = 0.0;
			foreach ( array_keys( self::$fresh ) as $lang ) {
				self::flush( $lang );
				tradupress()->store->bump_gen( $lang, array() );
			}
			self::$fresh = array();
		}
	}

	/** Is the time of bulk() over? Slugs asked for from now on may not be made yet. */
	public static function late() {
		return self::$until && self::enough();
	}

	/** Were enough slugs made for this request? */
	private static function enough() {
		return self::$until ? microtime( true ) > self::$until : self::$generated > 30;
	}

	private static function auto_generate( $seg, $lang ) {
		$neg = self::neg( $lang );
		if ( isset( $neg[ $seg ] ) || self::enough() || strlen( (string) $seg ) > 3 * self::MAX_LENGTH || ! tradupress()->settings->get( 'slug_translation' ) ) {
			return null;
		}
		$obj = self::find_object( $seg );
		if ( ! $obj ) {
			self::remember_miss( $seg, $lang );
			return null;
		}
		$source = self::title_source( $obj );
		if ( '' === $source ) {
			return null;
		}
		$store = tradupress()->store;
		$hash  = TraduPress_Html::hash( $source );
		$found = $store->lookup( array( $hash ), $lang );
		if ( empty( $found[ $hash ]['translation'] ) ) {
			self::remember_miss( $seg, $lang );
			// Make sure the title gets translated so the slug can follow - but never because a bot
			// crawled a link (bots must not create strings or spend machine-translation credits).
			if ( ! ( defined( 'WP_CLI' ) && WP_CLI ) && ! current_user_can( 'edit_posts' ) && TraduPress_Compat::is_bot() ) {
				return null;
			}
			if ( 'post' === $obj['type'] && in_array( $lang, TraduPress_Translator::excluded_langs( $obj['id'] ), true ) ) {
				return null; // The page is left out of this language: so is its title.
			}
			$ids = $store->ensure( array( $hash => $source ) );
			if ( isset( $ids[ $hash ] ) && tradupress()->settings->is_auto_lang( $lang ) ) {
				$store->enqueue( array( $ids[ $hash ] ), $lang );
			}
			return null;
		}
		if ( $found[ $hash ]['draft'] && TraduPress_Translator::review_required( $lang ) ) {
			self::remember_miss( $seg, $lang ); // The title waits for approval: so does its web address.
			return null;
		}
		$slug = sanitize_title( TraduPress_Html::plain( $found[ $hash ]['translation'] ) );
		if ( '' === $slug || $slug === $seg ) {
			self::remember_miss( $seg, $lang );
			return null;
		}
		self::$generated++;
		return self::set( $obj['type'], $obj['id'], $seg, $lang, $slug, 'auto' );
	}

	/** @return array|null ['type'=>'post'|'term','id'=>int] */
	public static function find_object( $slug ) {
		global $wpdb;
		$types = get_post_types( array( 'public' => true ) );
		$placeholders = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name via %i; the concatenated part is only %s placeholders (one per post type), all values passed to prepare().
		$id = $wpdb->get_var( $wpdb->prepare( 'SELECT ID FROM %i WHERE post_name = %s AND post_status = %s AND post_type IN (' . $placeholders . ') LIMIT 1', array_merge( array( $wpdb->posts, $slug, 'publish' ), array_values( $types ) ) ) );
		if ( $id ) {
			return array(
				'type' => 'post',
				'id'   => (int) $id,
			);
		}
		// Only taxonomies with public pages: the name of a menu, or a term of an internal
		// taxonomy, is not the title of a page of the site.
		$taxes = array_values( get_taxonomies( array( 'public' => true ) ) );
		if ( ! $taxes ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names via %i; the concatenated part is only %s placeholders (one per value), all values passed to prepare(). A one-row lookup by slug across the public taxonomies.
		$tid = $wpdb->get_var( $wpdb->prepare( 'SELECT t.term_id FROM %i t JOIN %i tt ON tt.term_id = t.term_id WHERE t.slug = %s AND tt.taxonomy IN (' . implode( ',', array_fill( 0, count( $taxes ), '%s' ) ) . ') LIMIT 1', array_merge( array( $wpdb->terms, $wpdb->term_taxonomy, $slug ), $taxes ) ) );
		if ( $tid ) {
			return array(
				'type' => 'term',
				'id'   => (int) $tid,
			);
		}
		return null;
	}

	/** Normalized source string of an object's title (matches what the page shows). */
	public static function title_source( array $obj ) {
		if ( 'post' === $obj['type'] ) {
			$t = get_the_title( $obj['id'] );
		} else {
			$term = get_term( $obj['id'] );
			$t    = $term && ! is_wp_error( $term ) ? $term->name : '';
		}
		return TraduPress_Html::normalize_ws( html_entity_decode( wp_strip_all_tags( (string) $t ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * Set the translated slug of an object. Previous slug is kept as history (301).
	 *
	 * @param int[] $copies Posts (or terms) that may have the address already: the translations of this one by another plugin.
	 *
	 * @return string The slug actually stored (made unique).
	 */
	public static function set( $type, $id, $original, $lang, $slug, $source = 'manual', array $copies = array() ) {
		global $wpdb;
		$slug = sanitize_title( $slug );
		if ( '' === $slug ) {
			return '';
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a custom table, read or changed with a prepared statement.
		$current = $wpdb->get_row( $wpdb->prepare( 'SELECT id, slug FROM %i WHERE object_type = %s AND object_id = %d AND lang = %s AND is_current = 1', self::table(), $type, $id, $lang ), ARRAY_A );
		if ( $current && $current['slug'] === $slug ) {
			return $slug;
		}
		// Unique within the language (against other objects' current slugs and other originals).
		$base = $slug;
		$n    = 2;
		while ( true ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a custom table, read or changed with a prepared statement.
			$clash = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE lang = %s AND slug = %s AND is_current = 1 AND NOT (object_type = %s AND object_id = %d) LIMIT 1', self::table(), $lang, $slug, $type, $id ) );
			if ( ! $clash && ! self::find_object_other( $slug, $type, $id, $copies ) ) {
				break;
			}
			$slug = $base . '-' . $n++;
		}
		if ( $current && $current['slug'] === $slug ) {
			return $slug;
		}
		if ( $current ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
			$wpdb->update( self::table(), array( 'is_current' => 0 ), array( 'id' => $current['id'] ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$wpdb->delete(
			self::table(),
			array(
				'object_type' => $type,
				'object_id'   => $id,
				'lang'        => $lang,
				'slug'        => $slug,
				'is_current'  => 0,
			)
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$wpdb->insert(
			self::table(),
			array(
				'object_type' => $type,
				'object_id'   => $id,
				'original'    => $original,
				'lang'        => $lang,
				'slug'        => $slug,
				'is_current'  => 1,
				'source'      => $source,
				'created'     => current_time( 'mysql', true ),
			)
		);
		if ( self::$until && ! $current && isset( self::$maps[ $lang ] ) ) {
			self::$maps[ $lang ][ $original ] = $slug;
			self::$rev[ $lang ][ $slug ]      = $original;
			self::$fresh[ $lang ]             = true;
			return $slug;
		}
		self::flush( $lang );
		// Another plugin's page cache can hold the page under the address it had until now.
		tradupress()->store->bump_gen( $lang, $current ? null : array() );
		return $slug;
	}

	/** A different post/term already uses this slug as its original slug? */
	private static function find_object_other( $slug, $type, $id, array $copies ) {
		$o = self::find_object( $slug );
		return $o && ! ( $o['type'] === $type && ( $o['id'] === (int) $id || in_array( $o['id'], $copies, true ) ) );
	}

	public static function get( $type, $id, $lang ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a custom table, read or changed with a prepared statement.
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT slug FROM %i WHERE object_type = %s AND object_id = %d AND lang = %s AND is_current = 1', self::table(), $type, $id, $lang ) );
	}

	/**
	 * The translated slug an original slug has now, whoever it belongs to ('' for none).
	 *
	 * @param string $original Original slug.
	 * @param string $lang     Language code.
	 * @return string
	 */
	public static function current( $original, $lang ) {
		$owner = self::owner( $original, $lang );
		return $owner ? $owner['slug'] : '';
	}

	/**
	 * The post or term that decides how an original slug is translated: the first one, as in map().
	 *
	 * @param string $original Original slug.
	 * @param string $lang     Language code.
	 * @return array|null ['type' => string, 'id' => int, 'slug' => string]
	 */
	public static function owner( $original, $lang ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a custom table, read with a prepared statement.
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT object_type, object_id, slug FROM %i WHERE lang = %s AND original = %s AND is_current = 1 ORDER BY id ASC LIMIT 1', self::table(), $lang, $original ), ARRAY_A );
		return $r ? array(
			'type' => $r['object_type'],
			'id'   => (int) $r['object_id'],
			'slug' => $r['slug'],
		) : null;
	}

	/**
	 * Go back to the automatic slug. The one it had is kept as history, so its address still works.
	 *
	 * @param string $type post or term.
	 * @param int    $id   Object id.
	 * @param string $lang Language code.
	 */
	public static function reset( $type, $id, $lang ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$wpdb->update(
			self::table(),
			array( 'is_current' => 0 ),
			array(
				'object_type' => $type,
				'object_id'   => $id,
				'lang'        => $lang,
			)
		);
		self::flush( $lang );
		self::forget_misses( $lang );
		tradupress()->store->bump_gen( $lang );
	}

	/** Original slug changed: translated URLs stay the same, just remap. */
	public static function original_changed( $type, $id, $new_original ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a custom table, read with a prepared statement.
		if ( ! $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE object_type = %s AND object_id = %d AND original <> %s LIMIT 1', self::table(), $type, $id, $new_original ) ) ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$wpdb->update(
			self::table(),
			array( 'original' => $new_original ),
			array(
				'object_type' => $type,
				'object_id'   => $id,
			)
		);
		self::flush();
	}

	public static function delete_object( $type, $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$wpdb->delete(
			self::table(),
			array(
				'object_type' => $type,
				'object_id'   => $id,
			)
		);
		self::flush();
	}
}
