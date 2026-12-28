<?php
/**
 * Moving to Tradu from WPML, Polylang or TranslatePress.
 *
 * The other plugin's data is only read, straight from the database, so the import works whether
 * that plugin is active, deactivated or already deleted. It runs in short steps, so a large site
 * never reaches the time limit of its server, and it can be started again at any moment: what
 * Tradu already has is never replaced by an import.
 *
 * @package Tradu
 */

defined( 'ABSPATH' ) || exit;

class TraduPress_Migrate {

	/** Taxonomies whose names no visitor reads. */
	const HIDDEN_TAXONOMIES = array( 'nav_menu', 'link_category', 'post_format', 'product_type', 'product_visibility', 'wp_theme', 'wp_template_part_area', 'wp_pattern_category', 'language', 'term_language', 'post_translations', 'term_translations', 'translation_priority' );

	/** The reports of finished imports. */
	const OPTION = 'tradupress_migrated';

	/** Post types without a page of their own whose text visitors do read. */
	const PARTS_OF_PAGES = array( 'nav_menu_item', 'wp_block', 'wp_navigation', 'wp_template', 'wp_template_part', 'elementor_library' );

	/** @var array|null The report of the run in progress. */
	private static $report = null;

	/* ================================================================ what is there */

	/** @return array<string,string> key => name of each plugin whose translations are in the database. */
	public static function available() {
		$out = array();
		if ( self::has_table( 'icl_translations' ) ) {
			$out['wpml'] = 'WPML';
		}
		if ( get_option( 'polylang' ) ) {
			$out['polylang'] = 'Polylang';
		}
		if ( self::trp_tables() ) {
			$out['translatepress'] = 'TranslatePress';
		}
		return $out;
	}

	/** Is that plugin running at the moment? */
	public static function is_active( $from ) {
		$signs = array(
			'wpml'           => defined( 'ICL_SITEPRESS_VERSION' ),
			'polylang'       => defined( 'POLYLANG_VERSION' ),
			'translatepress' => class_exists( 'TRP_Translate_Press', false ),
		);
		return ! empty( $signs[ $from ] );
	}

	private static function has_table( $name ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- looks for another translation plugin's table, for the migration.
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . $name ) ) );
	}

	/** @return string[] The tables in which TranslatePress keeps texts. */
	private static function trp_tables() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- looks for another translation plugin's tables, for the migration.
		$tables = (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'trp_' ) . '%' ) );
		return array_values( preg_grep( '/trp_(?:dictionary|gettext)_[a-z]{2,3}(?:_[a-z0-9]+)*$/i', $tables ) );
	}

	/**
	 * The languages of the other plugin, and which Tradu language each one is.
	 *
	 * @param string $from Plugin key.
	 * @return array{code:string,default:string,map:array<string,string>,unknown:string[]} The default (its own code, and Tradu's) is '' when it cannot be told.
	 */
	public static function languages( $from ) {
		global $wpdb;
		$codes   = array(); // The plugin's own code => locale.
		$default = '';
		if ( 'wpml' === $from ) {
			$set     = get_option( 'icl_sitepress_settings' );
			$default = is_array( $set ) && ! empty( $set['default_language'] ) ? (string) $set['default_language'] : '';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- WPML's table, only read.
			foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT language_code FROM %i', $wpdb->prefix . 'icl_translations' ) ) as $code ) {
				if ( $code ) {
					$codes[ $code ] = '';
				}
			}
			if ( self::has_table( 'icl_languages' ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- WPML's table, only read.
				foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT code, default_locale FROM %i', $wpdb->prefix . 'icl_languages' ), ARRAY_A ) as $r ) {
					if ( isset( $codes[ $r['code'] ] ) ) {
						$codes[ $r['code'] ] = (string) $r['default_locale'];
					}
				}
			}
		} elseif ( 'polylang' === $from ) {
			$set     = get_option( 'polylang' );
			$default = is_array( $set ) && ! empty( $set['default_lang'] ) ? (string) $set['default_lang'] : '';
			foreach ( self::pll_languages() as $code => $l ) {
				$codes[ $code ] = $l['locale'];
			}
		} else {
			$set     = get_option( 'trp_settings' );
			$default = is_array( $set ) && ! empty( $set['default-language'] ) ? (string) $set['default-language'] : '';
			foreach ( is_array( $set ) && ! empty( $set['translation-languages'] ) ? (array) $set['translation-languages'] : array() as $locale ) {
				$codes[ (string) $locale ] = (string) $locale;
			}
			if ( ! $codes ) {
				// The settings are gone: the names of the tables still say it.
				foreach ( self::trp_tables() as $t ) {
					if ( preg_match( '/trp_dictionary_([a-z]{2,3}(?:_[a-z]{2})?)_([a-z]{2,3}(?:_[a-z0-9]+)*)$/i', $t, $m ) ) {
						$default        = $m[1];
						$codes[ $m[1] ] = $m[1];
						$codes[ $m[2] ] = $m[2];
					}
				}
			}
		}

		$out   = array(
			'code'    => $default,
			'default' => '',
			'map'     => array(),
			'unknown' => array(),
		);
		$exact = array();
		$loose = array();
		foreach ( $codes as $code => $locale ) {
			$code = (string) $code;
			$lang = self::lang( $locale ? $locale : $code );
			$lang = $lang ? $lang : self::lang( $code );
			$same = strtolower( str_replace( '_', '-', $locale ? $locale : $code ) );
			if ( $code === $default ) {
				$out['default'] = $lang;
				$exact          = array( $code => $lang ) + $exact;
			} elseif ( $lang && in_array( $same, array( $lang, strtolower( str_replace( '_', '-', TraduPress_Languages::locale( $lang ) ) ) ), true ) ) {
				$exact[ $code ] = $lang;
			} else {
				$loose[ $code ] = $lang;
			}
		}
		// Two of its languages can come down to one of Tradu's ("German" and "German, formal"): the closest one gets it.
		foreach ( $exact + $loose as $code => $lang ) {
			if ( $lang && ! in_array( $lang, $out['map'], true ) ) {
				$out['map'][ $code ] = $lang;
			} else {
				$out['unknown'][] = (string) $code;
			}
		}
		return $out;
	}

	/** Tradu's code for a language code or locale of another plugin, or ''. */
	private static function lang( $tag ) {
		$tag   = strtolower( str_replace( '_', '-', (string) $tag ) );
		$known = array(
			'no'    => 'nb',
			'zh-hk' => 'zh-tw',
			'zh-mo' => 'zh-tw',
		);
		return '' === $tag ? '' : TraduPress_Io::lang_from_tag( isset( $known[ $tag ] ) ? $known[ $tag ] : $tag );
	}

	/** @return array<string,array{id:int,locale:string}> Polylang's languages by their code; read from the tables, so Polylang need not be active. */
	private static function pll_languages() {
		global $wpdb;
		$out = array();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the taxonomy only exists while Polylang is active.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT t.term_id, t.slug, x.description FROM %i x JOIN %i t ON t.term_id = x.term_id WHERE x.taxonomy = 'language'", $wpdb->term_taxonomy, $wpdb->terms ), ARRAY_A );
		foreach ( (array) $rows as $r ) {
			$out[ $r['slug'] ] = array(
				'id'     => (int) $r['term_id'],
				'locale' => preg_match( '/"locale";s:\d+:"([A-Za-z0-9_-]+)"/', $r['description'], $m ) ? $m[1] : '',
			);
		}
		return $out;
	}

	/**
	 * What the other plugin has, for the import screen.
	 *
	 * @param string $from Plugin key.
	 * @return array{default:string,right_default:bool,langs:array<string,array<string,int>>,unknown:string[]}
	 */
	public static function preview( $from ) {
		$l   = self::languages( $from );
		$out = array(
			'default'       => $l['default'],
			'right_default' => '' === $l['default'] || tradupress()->settings->default_lang() === $l['default'],
			'langs'         => array(),
			'unknown'       => $l['unknown'],
		);
		foreach ( $l['map'] as $lang ) {
			if ( tradupress()->settings->default_lang() !== $lang ) {
				$out['langs'][ $lang ] = self::zero();
			}
		}
		foreach ( self::counts( $from, $l['map'] ) as $c ) {
			if ( isset( $out['langs'][ $c[0] ] ) ) {
				$out['langs'][ $c[0] ][ $c[1] ] += (int) $c[2];
			}
		}
		$out['langs'] = array_filter( $out['langs'], 'array_sum' );
		return $out;
	}

	private static function zero() {
		return array(
			'posts' => 0,
			'terms' => 0,
			'texts' => 0,
			'slugs' => 0,
		);
	}

	/** @return array[] Rows of [language, posts|terms|texts|slugs, number]. */
	private static function counts( $from, array $map ) {
		global $wpdb;
		$out  = array();
		$note = static function ( $rows, $what, $allowed = null ) use ( &$out, $map ) {
			foreach ( (array) $rows as $r ) {
				if ( isset( $map[ $r['code'] ] ) && ( ! $allowed || call_user_func( $allowed, $r['type'] ) ) ) {
					$out[] = array( $map[ $r['code'] ], $what, (int) $r['n'] );
				}
			}
		};
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the other plugin's data, counted for the import screen.
		if ( 'wpml' === $from ) {
			$t = $wpdb->prefix . 'icl_translations';
			$note( $wpdb->get_results( $wpdb->prepare( "SELECT i.language_code AS code, p.post_type AS type, COUNT(*) AS n FROM %i i JOIN %i p ON p.ID = i.element_id WHERE i.element_type LIKE %s AND p.post_status = 'publish' GROUP BY i.language_code, p.post_type", $t, $wpdb->posts, $wpdb->esc_like( 'post_' ) . '%' ), ARRAY_A ), 'posts', 'is_post_type_viewable' );
			$note( $wpdb->get_results( $wpdb->prepare( 'SELECT i.language_code AS code, x.taxonomy AS type, COUNT(*) AS n FROM %i i JOIN %i x ON x.term_taxonomy_id = i.element_id WHERE i.element_type LIKE %s GROUP BY i.language_code, x.taxonomy', $t, $wpdb->term_taxonomy, $wpdb->esc_like( 'tax_' ) . '%' ), ARRAY_A ), 'terms', array( __CLASS__, 'shown_taxonomy' ) );
			if ( self::has_table( 'icl_string_translations' ) && self::has_table( 'icl_strings' ) ) {
				$note( $wpdb->get_results( $wpdb->prepare( "SELECT language AS code, COUNT(*) AS n FROM %i WHERE value <> '' GROUP BY language", $wpdb->prefix . 'icl_string_translations' ), ARRAY_A ), 'texts' );
			}
		} elseif ( 'polylang' === $from ) {
			$note( $wpdb->get_results( $wpdb->prepare( "SELECT l.slug AS code, p.post_type AS type, COUNT(*) AS n FROM %i lx JOIN %i l ON l.term_id = lx.term_id JOIN %i r ON r.term_taxonomy_id = lx.term_taxonomy_id JOIN %i p ON p.ID = r.object_id JOIN %i r2 ON r2.object_id = p.ID JOIN %i gx ON gx.term_taxonomy_id = r2.term_taxonomy_id AND gx.taxonomy = 'post_translations' WHERE lx.taxonomy = 'language' AND p.post_status = 'publish' GROUP BY l.slug, p.post_type", $wpdb->term_taxonomy, $wpdb->terms, $wpdb->term_relationships, $wpdb->posts, $wpdb->term_relationships, $wpdb->term_taxonomy ), ARRAY_A ), 'posts', 'is_post_type_viewable' );
			$note( $wpdb->get_results( $wpdb->prepare( "SELECT SUBSTRING(l.slug, 5) AS code, x.taxonomy AS type, COUNT(*) AS n FROM %i lx JOIN %i l ON l.term_id = lx.term_id JOIN %i r ON r.term_taxonomy_id = lx.term_taxonomy_id JOIN %i x ON x.term_id = r.object_id JOIN %i r2 ON r2.object_id = x.term_id JOIN %i gx ON gx.term_taxonomy_id = r2.term_taxonomy_id AND gx.taxonomy = 'term_translations' WHERE lx.taxonomy = 'term_language' GROUP BY l.slug, x.taxonomy", $wpdb->term_taxonomy, $wpdb->terms, $wpdb->term_relationships, $wpdb->term_taxonomy, $wpdb->term_relationships, $wpdb->term_taxonomy ), ARRAY_A ), 'terms', array( __CLASS__, 'shown_taxonomy' ) );
			foreach ( self::pll_languages() as $code => $l ) {
				if ( isset( $map[ $code ] ) ) {
					$out[] = array( $map[ $code ], 'texts', count( self::pll_strings( $l['id'] ) ) );
				}
			}
		} else {
			foreach ( self::tasks( $from ) as $t ) {
				if ( 'dictionary' === $t[0] ) {
					$out[] = array( $t[2], 'texts', $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status IN (1,2,3) AND translated <> ''", $t[1] ) ) );
				} elseif ( 'slugs' === $t[0] ) {
					$note( $wpdb->get_results( $wpdb->prepare( "SELECT language AS code, COUNT(*) AS n FROM %i WHERE translated <> '' GROUP BY language", $wpdb->prefix . 'trp_slug_translations' ), ARRAY_A ), 'slugs' );
				}
			}
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
		return $out;
	}

	/** Do visitors read the names of this taxonomy? */
	public static function shown_taxonomy( $taxonomy ) {
		return taxonomy_exists( $taxonomy ) && ! in_array( $taxonomy, self::HIDDEN_TAXONOMIES, true );
	}

	/* ================================================================ the run */

	/** The parts of an import, in order: what comes first wins. */
	private static function tasks( $from ) {
		$l   = self::languages( $from );
		$own = tradupress()->settings->default_lang();
		$out = array();
		if ( 'wpml' === $from ) {
			$out[] = array( 'groups', 'post' );
			$out[] = array( 'groups', 'term' );
			if ( self::has_table( 'icl_string_translations' ) && self::has_table( 'icl_strings' ) ) {
				$out[] = array( 'wpml_strings' );
			}
			return $out;
		}
		if ( 'polylang' === $from ) {
			$out[] = array( 'groups', 'post' );
			$out[] = array( 'groups', 'term' );
			foreach ( self::pll_languages() as $code => $lang ) {
				if ( isset( $l['map'][ $code ] ) && $own !== $l['map'][ $code ] ) {
					$out[] = array( 'pll_strings', $lang['id'], $l['map'][ $code ] );
				}
			}
			return $out;
		}
		foreach ( self::trp_tables() as $table ) {
			foreach ( $l['map'] as $code => $lang ) {
				if ( $own !== $lang && preg_match( '/trp_(?:dictionary_' . ( $l['code'] ? preg_quote( $l['code'], '/' ) : '[a-z0-9_]+' ) . '|gettext)_' . preg_quote( $code, '/' ) . '$/i', $table ) ) {
					$out[] = array( 'dictionary', $table, $lang );
					break;
				}
			}
		}
		$out[] = array( 'sentences_posts' );
		$out[] = array( 'sentences_known' );
		if ( self::has_table( 'trp_slug_translations' ) && self::has_table( 'trp_slug_originals' ) ) {
			$out[] = array( 'slugs' );
		}
		// Where TranslatePress kept addresses before it had tables for them: chosen by a person, then automatic.
		foreach ( array( '_trp_translated_slug_', '_trp_automatically_translated_slug_' ) as $key ) {
			$out[] = array( 'slug_meta', 'post', $key );
			$out[] = array( 'slug_meta', 'term', $key );
		}
		return $out;
	}

	/**
	 * Do some seconds of the import.
	 *
	 * @param string $from    Plugin key.
	 * @param int    $task    Part to go on with (0 starts a new import).
	 * @param int    $after   Last row of that part that is done.
	 * @param int    $seconds Time to spend.
	 * @return array|WP_Error {done, task, after, texts}
	 */
	public static function step( $from, $task = 0, $after = 0, $seconds = 8 ) {
		$known = self::available();
		if ( ! isset( $known[ $from ] ) ) {
			return new WP_Error( 'tradupress_migrate_from', __( 'Nothing to import.', 'tradu' ), array( 'status' => 400 ) );
		}
		$l   = self::languages( $from );
		$own = tradupress()->settings->default_lang();
		if ( '' !== $l['default'] && $own !== $l['default'] ) {
			return new WP_Error( 'tradupress_migrate_default', self::default_text( $known[ $from ], $l['default'] ), array( 'status' => 400 ) );
		}
		$until        = microtime( true ) + $seconds;
		self::$report = $task || $after ? get_transient( self::report_key() ) : null;
		if ( ! is_array( self::$report ) || $from !== self::$report['from'] ) {
			self::$report = array(
				'from'  => $from,
				'done'  => false,
				'langs' => array(),
				'kept'  => 0,
				'parts' => array(),
			);
		}
		$tasks = self::tasks( $from );
		while ( isset( $tasks[ $task ] ) ) {
			$after = (int) call_user_func( array( __CLASS__, 'do_' . $tasks[ $task ][0] ), $from, $tasks[ $task ], $l['map'], (int) $after, $until );
			$task += $after ? 0 : 1;
			if ( microtime( true ) >= $until ) {
				break;
			}
		}
		$done                 = ! isset( $tasks[ $task ] );
		self::$report['done'] = $done;
		if ( $done ) {
			delete_transient( self::report_key() );
			update_option( self::OPTION, array( $from => self::$report ) + self::reports(), false );
		} else {
			set_transient( self::report_key(), self::$report, DAY_IN_SECONDS );
		}
		return array(
			'done'  => $done,
			'task'  => $task,
			'after' => $after,
			'texts' => array_sum( wp_list_pluck( self::$report['langs'], 'texts' ) ),
		);
	}

	/**
	 * Do the whole import at once (WP-CLI, and browsers without JavaScript).
	 *
	 * @return array|WP_Error The report.
	 */
	public static function run( $from ) {
		$s = array(
			'done'  => false,
			'task'  => 0,
			'after' => 0,
		);
		do {
			$s = self::step( $from, $s['task'], $s['after'], 20 );
		} while ( ! is_wp_error( $s ) && ! $s['done'] );
		return is_wp_error( $s ) ? $s : self::$report;
	}

	/** Why an import cannot start: the two plugins disagree about the language the site is written in. */
	public static function default_text( $plugin, $lang ) {
		/* translators: 1: plugin name 2: language 3: another language */
		return sprintf( __( 'In %1$s your site is written in %2$s, but in Tradu it is set to %3$s. Choose the same language in Tradu first, then import.', 'tradu' ), $plugin, TraduPress_Languages::name( $lang ), TraduPress_Languages::name( tradupress()->settings->default_lang() ) );
	}

	private static function report_key() {
		return 'tradupress_migrate_' . get_current_user_id();
	}

	/** @return array<string,array> Plugin key => the report of its last finished import. */
	public static function reports() {
		return array_filter( (array) get_option( self::OPTION, array() ), 'is_array' );
	}

	private static function count_one( $lang, $what ) {
		if ( ! isset( self::$report['langs'][ $lang ] ) ) {
			self::$report['langs'][ $lang ] = self::zero();
		}
		self::$report['langs'][ $lang ][ $what ]++;
	}

	/* ================================================================ writing into Tradu */

	/** Text that can appear on a page as it is: "%s items" never does. */
	private static function useful( $text ) {
		return TraduPress_Html::has_letters( $text ) && ! preg_match( '/%(?:\d+\$)?[sdf]\b|^https?:\/\/\S+$/', $text );
	}

	/**
	 * Store translations. A text approved in Tradu stays, and a machine translation or one that
	 * needs work is only used where there is nothing yet.
	 *
	 * @param array[] $pairs  Rows of [source, translation].
	 * @param string  $lang   Language.
	 * @param int     $status Status of the new translations.
	 */
	private static function store( array $pairs, $lang, $status ) {
		$store = tradupress()->store;
		$src   = array();
		$new   = array();
		foreach ( $pairs as $p ) {
			$s = TraduPress_Html::normalize_ws( $p[0] );
			$h = TraduPress_Html::hash( $s );
			if ( ! isset( $new[ $h ] ) && self::useful( $s ) && '' !== trim( (string) $p[1] ) ) {
				$src[ $h ] = $s;
				$new[ $h ] = $p[1];
			}
		}
		if ( ! $new ) {
			return;
		}
		$store->ensure( $src );
		$has = $store->lookup( array_keys( $new ), $lang );
		foreach ( $new as $h => $text ) {
			if ( ! isset( $has[ $h ] ) ) {
				continue;
			}
			$old = (string) $has[ $h ]['translation'];
			if ( '' !== $old && ( TraduPress_Store::REVIEWED === $has[ $h ]['status'] || TraduPress_Store::REVIEWED !== $status ) ) {
				self::$report['kept'] += TraduPress_Store::clean_text( $text ) === $old ? 0 : 1;
				continue;
			}
			if ( true === $store->save( $has[ $h ]['id'], $lang, $text, $status, 'import', get_current_user_id() ) ) {
				self::count_one( $lang, 'texts' );
			}
		}
	}

	/**
	 * Keep the address a page or category had. One that was chosen in Tradu stays.
	 *
	 * @param int[] $copies The other plugin's own translations of it: one of them still has that address.
	 */
	private static function address( $type, $id, $original, $lang, $slug, array $copies = array() ) {
		global $wpdb;
		$slug = (string) $slug;
		if ( '' === $slug || '' === (string) $original ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$source = $wpdb->get_var( $wpdb->prepare( 'SELECT source FROM %i WHERE object_type = %s AND object_id = %d AND lang = %s AND is_current = 1', TraduPress_Installer::table( 'slugs' ), $type, $id, $lang ) );
		if ( $source && 'auto' !== $source ) {
			return;
		}
		if ( TraduPress_Slugs::set( $type, $id, $original, $lang, $slug, 'import', $copies ) ) {
			self::count_one( $lang, 'slugs' );
		}
	}

	/* ================================================================ pairs of texts */

	/** The texts of a piece of HTML, in order. */
	private static function units_of( $html ) {
		$doc = new TraduPress_Html( $html );
		return $doc->units;
	}

	/**
	 * Pair two lists of texts one by one, when they have the same build.
	 *
	 * @return array[]|null Rows of [source, translation]; null when they differ.
	 */
	private static function pair_units( array $a, array $b ) {
		if ( count( $a ) !== count( $b ) ) {
			return null;
		}
		$out = array();
		foreach ( $a as $i => $u ) {
			if ( $u['kind'] !== $b[ $i ]['kind'] || ( isset( $u['attr'] ) ? $u['attr'] : '' ) !== ( isset( $b[ $i ]['attr'] ) ? $b[ $i ]['attr'] : '' ) ) {
				return null;
			}
			$out[] = array( $u['source'], $b[ $i ]['source'] );
		}
		return $out;
	}

	/** Pair one stored text with its translation; both may hold HTML. */
	private static function pair_html( $orig, $tr ) {
		return (array) self::pair_units( self::units_of( '<p>' . $orig . '</p>' ), self::units_of( '<p>' . $tr . '</p>' ) );
	}

	/**
	 * Pair the texts of a post with those of its translation.
	 *
	 * When the two pages are not built the same way, only what surely belongs together is taken:
	 * the title, the excerpt, and the blocks that are the same on both.
	 *
	 * @return array{0:array[],1:bool} The pairs, and whether it is the whole page.
	 */
	public static function pair_posts( WP_Post $orig, WP_Post $tr ) {
		$titles = array(
			TraduPress_Slugs::title_source( array( 'type' => 'post', 'id' => $orig->ID ) ),
			TraduPress_Slugs::title_source( array( 'type' => 'post', 'id' => $tr->ID ) ),
		);
		$out    = '' !== $titles[0] && '' !== $titles[1] ? array( $titles ) : array();
		$all    = self::pair_units( TraduPress_Content_Watcher::units( $orig ), TraduPress_Content_Watcher::units( $tr ) );
		if ( null !== $all ) {
			return array( array_merge( $out, $all ), true );
		}
		if ( '' !== $orig->post_excerpt && '' !== $tr->post_excerpt ) {
			$out = array_merge( $out, self::pair_html( wpautop( esc_html( $orig->post_excerpt ) ), wpautop( esc_html( $tr->post_excerpt ) ) ) );
		}
		self::pair_blocks( $orig, $tr, parse_blocks( $orig->post_content ), parse_blocks( $tr->post_content ), $out );
		return array( $out, false );
	}

	private static function pair_blocks( WP_Post $orig, WP_Post $tr, array $a, array $b, array &$out, $depth = 0 ) {
		$named = static function ( $blocks ) {
			return array_values(
				array_filter(
					$blocks,
					static function ( $x ) {
						return ! empty( $x['blockName'] );
					}
				)
			);
		};
		$a     = $named( $a );
		$b     = $named( $b );
		if ( wp_list_pluck( $a, 'blockName' ) !== wp_list_pluck( $b, 'blockName' ) ) {
			return;
		}
		foreach ( $a as $i => $block ) {
			$pairs = self::pair_units( self::block_units( $orig, $block ), self::block_units( $tr, $b[ $i ] ) );
			if ( null !== $pairs ) {
				$out = array_merge( $out, $pairs );
			} elseif ( $depth < 8 ) {
				self::pair_blocks( $orig, $tr, $block['innerBlocks'], $b[ $i ]['innerBlocks'], $out, $depth + 1 );
			}
		}
	}

	private static function block_units( WP_Post $post, array $block ) {
		$part               = clone $post;
		$part->post_title   = '';
		$part->post_excerpt = '';
		$part->post_content = serialize_block( $block );
		return TraduPress_Content_Watcher::units( $part );
	}

	/* ================================================================ WPML and Polylang: posts and terms in several languages */

	/**
	 * Posts or terms that are each other's translation.
	 *
	 * @return array[] Row number => [the plugin's language code => ID of the post or term].
	 */
	private static function groups( $from, $type, $after ) {
		global $wpdb;
		$out = array();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the other plugin's data, only read.
		if ( 'polylang' === $from ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT term_taxonomy_id, description FROM %i WHERE taxonomy = %s AND term_taxonomy_id > %d ORDER BY term_taxonomy_id LIMIT 20', $wpdb->term_taxonomy, $type . '_translations', $after ), ARRAY_A );
			foreach ( (array) $rows as $r ) {
				$out[ (int) $r['term_taxonomy_id'] ] = TraduPress_Io::polylang_map( $r['description'] );
			}
			return $out;
		}
		$t    = $wpdb->prefix . 'icl_translations';
		$like = $wpdb->esc_like( 'post' === $type ? 'post_' : 'tax_' ) . '%';
		$ids  = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT trid FROM %i WHERE element_type LIKE %s AND trid > %d ORDER BY trid LIMIT 20', $t, $like, $after ) );
		if ( ! $ids ) {
			return $out;
		}
		$out = array_fill_keys( array_map( 'intval', $ids ), array() );
		if ( 'post' === $type ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT trid, language_code, element_id AS id FROM %i WHERE element_type LIKE %s AND trid > %d AND trid <= %d', $t, $like, $after, end( $ids ) ), ARRAY_A );
		} else {
			// For terms WPML notes the term_taxonomy_id.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT i.trid, i.language_code, x.term_id AS id FROM %i i JOIN %i x ON x.term_taxonomy_id = i.element_id WHERE i.element_type LIKE %s AND i.trid > %d AND i.trid <= %d', $t, $wpdb->term_taxonomy, $like, $after, end( $ids ) ), ARRAY_A );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
		foreach ( (array) $rows as $r ) {
			$out[ (int) $r['trid'] ][ $r['language_code'] ] = (int) $r['id'];
		}
		return $out;
	}

	private static function do_groups( $from, array $task, array $map, $after, $until ) {
		$own = tradupress()->settings->default_lang();
		foreach ( self::groups( $from, $task[1], $after ) as $row => $group ) {
			$ids = array();
			foreach ( $group as $code => $id ) {
				if ( isset( $map[ $code ] ) ) {
					$ids[ $map[ $code ] ] = $id;
				}
			}
			// The text to translate is always the one in the site's own language, whichever was written first.
			if ( ! empty( $ids[ $own ] ) && count( $ids ) > 1 ) {
				$orig = $ids[ $own ];
				unset( $ids[ $own ] );
				if ( 'post' === $task[1] ) {
					self::import_post( $orig, $ids );
				} else {
					self::import_term( $orig, $ids );
				}
			}
			$after = $row;
			if ( microtime( true ) >= $until ) {
				return $after;
			}
		}
		return isset( $row ) ? $after : 0;
	}

	private static function import_post( $id, array $translations ) {
		$orig = get_post( $id );
		if ( ! $orig || in_array( $orig->post_status, array( 'trash', 'auto-draft' ), true ) ) {
			return;
		}
		$page = is_post_type_viewable( $orig->post_type );
		if ( ! $page && ! in_array( $orig->post_type, self::PARTS_OF_PAGES, true ) ) {
			return;
		}
		foreach ( $translations as $lang => $tid ) {
			$tr = get_post( $tid );
			// A translation nobody may read yet (a draft, or behind a password) does not go live through an import.
			if ( ! $tr || ( 'publish' !== $tr->post_status && $orig->post_status !== $tr->post_status ) || ( '' !== $tr->post_password && '' === $orig->post_password ) ) {
				continue;
			}
			list( $pairs, $whole ) = self::pair_posts( $orig, $tr );
			self::store( $pairs, $lang, TraduPress_Store::REVIEWED );
			if ( ! $page ) {
				continue;
			}
			self::count_one( $lang, 'posts' );
			self::address( 'post', $orig->ID, $orig->post_name, $lang, $tr->post_name, array_values( $translations ) );
			if ( ! $whole && count( self::$report['parts'] ) < 200 ) {
				self::$report['parts'][] = array( $orig->ID, $lang );
			}
		}
	}

	/** A term straight from its tables: an active multilingual plugin changes what get_term() returns. */
	private static function term( $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- see above.
		return $wpdb->get_row( $wpdb->prepare( 'SELECT t.term_id, t.name, t.slug, x.taxonomy, x.description FROM %i t JOIN %i x ON x.term_id = t.term_id WHERE t.term_id = %d LIMIT 1', $wpdb->terms, $wpdb->term_taxonomy, $id ), ARRAY_A );
	}

	private static function import_term( $id, array $translations ) {
		$orig = self::term( $id );
		if ( ! $orig || ! self::shown_taxonomy( $orig['taxonomy'] ) ) {
			return;
		}
		foreach ( $translations as $lang => $tid ) {
			$tr = self::term( $tid );
			if ( ! $tr ) {
				continue;
			}
			$pairs = array( array( html_entity_decode( $orig['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8' ), html_entity_decode( $tr['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
			if ( '' !== $orig['description'] && '' !== $tr['description'] ) {
				$pairs = array_merge( $pairs, self::pair_html( wpautop( $orig['description'] ), wpautop( $tr['description'] ) ) );
			}
			self::store( $pairs, $lang, TraduPress_Store::REVIEWED );
			self::count_one( $lang, 'terms' );
			if ( is_taxonomy_viewable( $orig['taxonomy'] ) ) {
				self::address( 'term', (int) $orig['term_id'], $orig['slug'], $lang, $tr['slug'], array_values( $translations ) );
			}
		}
	}

	/**
	 * WPML and Polylang keep every translation as a page of its own. Once they are switched off,
	 * those pages are ordinary pages of the site, next to the translated ones of Tradu. Only
	 * copies whose original has its address in Tradu, so the import has read them, are meant here.
	 *
	 * @param string $from  Plugin key.
	 * @param int    $limit How many to look for.
	 * @return int[] IDs of published copies.
	 */
	public static function copies( $from, $limit ) {
		global $wpdb;
		$l    = self::languages( $from );
		$own  = tradupress()->settings->default_lang();
		$code = array_search( $own, $l['map'], true );
		$out  = array();
		if ( false === $code || ! in_array( $from, array( 'wpml', 'polylang' ), true ) ) {
			return $out;
		}
		foreach ( $l['map'] as $their => $lang ) {
			if ( $own === $lang || count( $out ) >= $limit ) {
				continue;
			}
			// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the other plugin's data, only read.
			if ( 'wpml' === $from ) {
				$ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT p.ID FROM %i i JOIN %i o ON o.trid = i.trid AND o.element_type = i.element_type AND o.language_code = %s JOIN %i p ON p.ID = i.element_id AND p.post_status = 'publish' JOIN %i op ON op.ID = o.element_id AND op.post_status = 'publish' JOIN %i s ON s.object_type = 'post' AND s.object_id = op.ID AND s.lang = %s WHERE i.element_type LIKE %s AND i.language_code = %s LIMIT %d", $wpdb->prefix . 'icl_translations', $wpdb->prefix . 'icl_translations', $code, $wpdb->posts, $wpdb->posts, TraduPress_Installer::table( 'slugs' ), $lang, $wpdb->esc_like( 'post_' ) . '%', $their, $limit ) );
			} else {
				$ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT p.ID FROM %i lx JOIN %i lt ON lt.term_id = lx.term_id AND lt.slug = %s JOIN %i r ON r.term_taxonomy_id = lx.term_taxonomy_id JOIN %i p ON p.ID = r.object_id AND p.post_status = 'publish' JOIN %i g ON g.object_id = p.ID JOIN %i gx ON gx.term_taxonomy_id = g.term_taxonomy_id AND gx.taxonomy = 'post_translations' JOIN %i g2 ON g2.term_taxonomy_id = g.term_taxonomy_id JOIN %i op ON op.ID = g2.object_id AND op.post_status = 'publish' JOIN %i r2 ON r2.object_id = op.ID JOIN %i ox ON ox.term_taxonomy_id = r2.term_taxonomy_id AND ox.taxonomy = 'language' JOIN %i ot ON ot.term_id = ox.term_id AND ot.slug = %s JOIN %i s ON s.object_type = 'post' AND s.object_id = op.ID AND s.lang = %s WHERE lx.taxonomy = 'language' LIMIT %d", $wpdb->term_taxonomy, $wpdb->terms, $their, $wpdb->term_relationships, $wpdb->posts, $wpdb->term_relationships, $wpdb->term_taxonomy, $wpdb->term_relationships, $wpdb->posts, $wpdb->term_relationships, $wpdb->term_taxonomy, $wpdb->terms, $code, TraduPress_Installer::table( 'slugs' ), $lang, $limit ) );
			}
			// phpcs:enable WordPress.DB.DirectDatabaseQuery
			$out = array_merge( $out, array_map( 'intval', (array) $ids ) );
		}
		return array_slice( array_values( array_unique( $out ) ), 0, $limit );
	}

	/**
	 * Make drafts of those copies, on the request of an administrator. Nothing is deleted.
	 *
	 * Only the status is written: saving the whole post again could change its content.
	 *
	 * @return array|WP_Error {done, texts: how many this time}
	 */
	public static function hide_copies( $from, $seconds = 8 ) {
		global $wpdb;
		if ( self::is_active( $from ) ) {
			return new WP_Error( 'tradupress_migrate_active', __( 'Deactivate the other plugin first: it still shows these pages.', 'tradu' ), array( 'status' => 400 ) );
		}
		$until = microtime( true ) + $seconds;
		$n     = 0;
		do {
			$ids = self::copies( $from, 50 );
			foreach ( $ids as $id ) {
				$post = get_post( $id );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- see above; the hooks WordPress runs for a changed status follow.
				$wpdb->update( $wpdb->posts, array( 'post_status' => 'draft' ), array( 'ID' => $id ) );
				clean_post_cache( $id );
				wp_transition_post_status( 'draft', 'publish', $post );
				$n++;
			}
		} while ( $ids && microtime( true ) < $until );
		return array(
			'done'  => ! $ids,
			'texts' => $n,
		);
	}

	/* ================================================================ WPML and Polylang: other texts */

	private static function do_wpml_strings( $from, array $task, array $map, $after ) {
		global $wpdb;
		$own = tradupress()->settings->default_lang();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- WPML's tables, only read.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT t.id, t.language, t.status, t.value AS translated, s.value AS original, s.language AS written, s.name FROM %i t JOIN %i s ON s.id = t.string_id WHERE t.id > %d ORDER BY t.id LIMIT 500', $wpdb->prefix . 'icl_string_translations', $wpdb->prefix . 'icl_strings', $after ), ARRAY_A );
		$sets = array();
		foreach ( $rows as $r ) {
			$after   = (int) $r['id'];
			$lang    = isset( $map[ $r['language'] ] ) ? $map[ $r['language'] ] : '';
			$written = isset( $map[ $r['written'] ] ) ? $map[ $r['written'] ] : $own;
			// "URL slug: …" is a part of an address, not a text.
			if ( ! $lang || $own === $lang || $own !== $written || '' === (string) $r['translated'] || 0 === strpos( (string) $r['name'], 'URL ' ) ) {
				continue;
			}
			// 10 is "complete"; anything else still needs somebody to look at it.
			$status = 10 === (int) $r['status'] ? TraduPress_Store::REVIEWED : TraduPress_Store::FUZZY;
			foreach ( self::pair_html( $r['original'], $r['translated'] ) as $pair ) {
				$sets[ $status ][ $lang ][] = $pair;
			}
		}
		self::store_sets( $sets );
		return count( $rows ) === 500 ? $after : 0;
	}

	/** Approved texts first, so that they win from a draft of the same text. */
	private static function store_sets( array $sets ) {
		krsort( $sets );
		foreach ( $sets as $status => $langs ) {
			foreach ( $langs as $lang => $pairs ) {
				self::store( $pairs, $lang, $status );
			}
		}
	}

	private static function do_pll_strings( $from, array $task, array $map, $after ) {
		$part  = array_slice( self::pll_strings( $task[1] ), $after, 500 );
		$pairs = array();
		foreach ( $part as $p ) {
			$pairs = array_merge( $pairs, self::pair_html( $p[0], $p[1] ) );
		}
		self::store( $pairs, $task[2], TraduPress_Store::REVIEWED );
		return count( $part ) === 500 ? $after + 500 : 0;
	}

	/** Polylang's "Translations" screen for one language: rows of [text, translation], without those left as they were. */
	private static function pll_strings( $language_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- read as text on purpose, see pairs_in().
		$raw = (string) $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM %i WHERE term_id = %d AND meta_key = '_pll_strings_translations' LIMIT 1", $wpdb->termmeta, $language_id ) );
		return array_values(
			array_filter(
				self::pairs_in( $raw ),
				static function ( $p ) {
					return '' !== $p[1] && $p[0] !== $p[1];
				}
			)
		);
	}

	/**
	 * The pairs in a serialized list of [text, translation].
	 *
	 * Read as text, by the lengths written in it, like TraduPress_Io::polylang_map(): nothing is
	 * unserialized, so whatever is stored there can only ever become text.
	 *
	 * @param string $raw Stored value.
	 * @return array[]
	 */
	public static function pairs_in( $raw ) {
		$out  = array();
		$at   = 0;
		$text = static function ( $key ) use ( $raw, &$at ) {
			if ( ! preg_match( '/\Gi:' . $key . ';s:(\d+):"/', $raw, $m, 0, $at ) ) {
				return null;
			}
			$start = $at + strlen( $m[0] );
			$len   = (int) $m[1];
			if ( '";' !== substr( $raw, $start + $len, 2 ) ) {
				return null;
			}
			$at = $start + $len + 2;
			return substr( $raw, $start, $len );
		};
		if ( ! preg_match( '/^a:\d+:\{/', $raw, $m ) ) {
			return $out;
		}
		$at = strlen( $m[0] );
		while ( preg_match( '/\Gi:\d+;a:2:\{/', $raw, $m, 0, $at ) ) {
			$at += strlen( $m[0] );
			$a   = $text( 0 );
			$b   = null === $a ? null : $text( 1 );
			if ( null === $b || '}' !== substr( $raw, $at, 1 ) ) {
				break;
			}
			$at++;
			$out[] = array( $a, $b );
		}
		return $out;
	}

	/* ================================================================ TranslatePress */

	private static function do_dictionary( $from, array $task, array $map, $after ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- TranslatePress's table, only read.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE id > %d AND status IN (1,2,3) AND translated <> '' ORDER BY id LIMIT 500", $task[1], $after ), ARRAY_A );
		$sets = array();
		foreach ( $rows as $r ) {
			$after = (int) $r['id'];
			// Block type 2: a joined text that somebody split up again.
			if ( isset( $r['block_type'] ) && 2 === (int) $r['block_type'] ) {
				continue;
			}
			// 2 is "checked by a person", 1 and 3 are automatic; 4 comes from a WordPress language file and is left out.
			$status = 2 === (int) $r['status'] ? TraduPress_Store::REVIEWED : TraduPress_Store::MACHINE;
			foreach ( self::pair_html( $r['original'], $r['translated'] ) as $pair ) {
				$sets[ $status ][ $task[2] ][] = $pair;
			}
		}
		self::store_sets( $sets );
		return count( $rows ) === 500 ? $after : 0;
	}

	/**
	 * TranslatePress cuts a sentence at every link and bold word ("Read our", "guide", "now");
	 * Tradu keeps it whole. Put the sentences of the site together from the imported pieces.
	 */
	private static function do_sentences_posts( $from, array $task, array $map, $after, $until ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- by ID, whatever the other plugin does to queries.
		$ids = (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM %i WHERE ID > %d AND post_status = 'publish' AND post_type NOT IN ('attachment','nav_menu_item') ORDER BY ID LIMIT 50", $wpdb->posts, $after ) );
		foreach ( $ids as $id ) {
			$after = (int) $id;
			$post  = get_post( $after );
			if ( $post && is_post_type_viewable( $post->post_type ) ) {
				self::join_sentences( TraduPress_Content_Watcher::sources( $post ), $map );
			}
			if ( microtime( true ) >= $until ) {
				return $after;
			}
		}
		return $ids ? $after : 0;
	}

	/** The same for the texts Tradu found elsewhere: menus, footers, widgets. */
	private static function do_sentences_known( $from, array $task, array $map, $after ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, source FROM %i WHERE id > %d AND source LIKE %s ORDER BY id LIMIT 200', TraduPress_Installer::table( 'strings' ), $after, '%<1%' ), ARRAY_A );
		self::join_sentences( wp_list_pluck( $rows, 'source' ), $map );
		return count( $rows ) === 200 ? (int) $rows[199]['id'] : 0;
	}

	private static function join_sentences( array $sources, array $map ) {
		$parts = array();
		$need  = array();
		foreach ( $sources as $s ) {
			if ( ! preg_match( '/<\d+\/?>/', $s ) ) {
				continue;
			}
			// [markup or space, text, markup or space, text, …]
			$parts[ $s ] = preg_split( '/((?:[\s\x{00A0}]|<\/?\d+\/?>)*<\/?\d+\/?>(?:[\s\x{00A0}]|<\/?\d+\/?>)*)/u', $s, -1, PREG_SPLIT_DELIM_CAPTURE );
			foreach ( (array) $parts[ $s ] as $i => $p ) {
				if ( 0 === $i % 2 && TraduPress_Html::has_letters( $p ) ) {
					$need[ TraduPress_Html::hash( TraduPress_Html::normalize_ws( $p ) ) ] = true;
				}
			}
		}
		if ( ! $need ) {
			return;
		}
		foreach ( $map as $lang ) {
			if ( tradupress()->settings->default_lang() === $lang ) {
				continue;
			}
			$has  = tradupress()->store->lookup( array_keys( $need ), $lang );
			$sets = array();
			foreach ( $parts as $s => $list ) {
				$status = TraduPress_Store::REVIEWED;
				$text   = '';
				foreach ( $list as $i => $p ) {
					if ( 0 === $i % 2 && TraduPress_Html::has_letters( $p ) ) {
						$h = TraduPress_Html::hash( TraduPress_Html::normalize_ws( $p ) );
						if ( ! isset( $has[ $h ] ) || '' === (string) $has[ $h ]['translation'] ) {
							continue 2;
						}
						$status = min( $status, $has[ $h ]['status'] );
						$p      = $has[ $h ]['translation'];
					}
					$text .= $p;
				}
				$sets[ $status ][ $lang ][] = array( $s, $text );
			}
			self::store_sets( $sets );
		}
	}

	private static function do_slugs( $from, array $task, array $map, $after ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- TranslatePress's tables, only read.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT t.id, t.translated, t.language, o.original, o.type FROM %i t JOIN %i o ON o.id = t.original_id WHERE t.id > %d AND t.translated <> '' ORDER BY t.id LIMIT 100", $wpdb->prefix . 'trp_slug_translations', $wpdb->prefix . 'trp_slug_originals', $after ), ARRAY_A );
		foreach ( $rows as $r ) {
			$after = (int) $r['id'];
			$lang  = isset( $map[ $r['language'] ] ) ? $map[ $r['language'] ] : '';
			$slug  = sanitize_title( $r['original'] );
			if ( ! $lang || '' === $slug || tradupress()->settings->default_lang() === $lang ) {
				continue;
			}
			// phpcs:disable WordPress.DB.DirectDatabaseQuery -- every page or category with that address.
			if ( 'term' !== $r['type'] ) {
				foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT ID AS id, post_type AS type FROM %i WHERE post_name = %s AND post_status = 'publish'", $wpdb->posts, $slug ), ARRAY_A ) as $o ) {
					if ( is_post_type_viewable( $o['type'] ) ) {
						self::address( 'post', (int) $o['id'], $slug, $lang, $r['translated'] );
					}
				}
			}
			if ( 'post' !== $r['type'] ) {
				foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT t.term_id AS id, x.taxonomy AS type FROM %i t JOIN %i x ON x.term_id = t.term_id WHERE t.slug = %s', $wpdb->terms, $wpdb->term_taxonomy, $slug ), ARRAY_A ) as $o ) {
					if ( self::shown_taxonomy( $o['type'] ) && is_taxonomy_viewable( $o['type'] ) ) {
						self::address( 'term', (int) $o['id'], $slug, $lang, $r['translated'] );
					}
				}
			}
			// phpcs:enable WordPress.DB.DirectDatabaseQuery
		}
		return count( $rows ) === 100 ? $after : 0;
	}

	private static function do_slug_meta( $from, array $task, array $map, $after ) {
		global $wpdb;
		$post = 'post' === $task[1];
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- TranslatePress's meta, only read.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT meta_id AS row_id, %i AS id, meta_key, meta_value FROM %i WHERE meta_key LIKE %s AND meta_id > %d ORDER BY meta_id LIMIT 100', $post ? 'post_id' : 'term_id', $post ? $wpdb->postmeta : $wpdb->termmeta, $wpdb->esc_like( $task[2] ) . '%', $after ), ARRAY_A );
		foreach ( $rows as $r ) {
			$after = (int) $r['row_id'];
			$code  = substr( $r['meta_key'], strlen( $task[2] ) );
			$lang  = isset( $map[ $code ] ) ? $map[ $code ] : '';
			if ( ! $lang || tradupress()->settings->default_lang() === $lang ) {
				continue;
			}
			if ( $post ) {
				$o = get_post( (int) $r['id'] );
				if ( $o && is_post_type_viewable( $o->post_type ) ) {
					self::address( 'post', $o->ID, $o->post_name, $lang, $r['meta_value'] );
				}
			} else {
				$o = self::term( (int) $r['id'] );
				if ( $o && self::shown_taxonomy( $o['taxonomy'] ) && is_taxonomy_viewable( $o['taxonomy'] ) ) {
					self::address( 'term', (int) $o['term_id'], $o['slug'], $lang, $r['meta_value'] );
				}
			}
		}
		return count( $rows ) === 100 ? $after : 0;
	}
}
