<?php
/**
 * Search in the visitor's language.
 *
 * WordPress searches the posts as they were written. On a translated page the visitor types
 * the words of the translation, so posts whose translated title, excerpt or content has those
 * words are found as well. Whatever WordPress (or another plugin) finds stays in the results:
 * names, codes and text that is not translated yet keep working.
 *
 * Nothing the visitor types is stored or sent anywhere.
 *
 * @package Tradu
 */

defined( 'ABSPATH' ) || exit;

class TraduPress_Search {

	/** Most translated texts, and most posts, looked at for one word. */
	const MAX_TEXTS = 3000;
	const MAX_POSTS = 5000;

	/** @var array md5( language, word ) => post ids found in this request. */
	private static $found = array();

	/** @var array Search terms => ids of the posts whose translated title has all of them. */
	private static $titles = array();

	public static function hooks() {
		add_filter( 'posts_search', array( __CLASS__, 'where' ), 20, 2 );
		add_filter( 'posts_search_orderby', array( __CLASS__, 'orderby' ), 20, 2 );
	}

	/** The language to search in, or '' when this search is left to WordPress. */
	private static function lang( $query ) {
		if ( ! $query instanceof WP_Query || ( is_admin() && ! wp_doing_ajax() ) || $query->get( 'exact' ) ) {
			return '';
		}
		$router = tradupress()->router;
		if ( $router->is_default() || ! $query->get( 'search_terms' ) ) {
			return '';
		}
		/**
		 * Filters whether a search also looks in the translations.
		 *
		 * @param bool     $search Default true.
		 * @param WP_Query $query  The query.
		 */
		return apply_filters( 'tradupress_search_translations', true, $query ) ? $router->current() : '';
	}

	/**
	 * Add the posts whose translation has the words.
	 *
	 * @param string   $search The search part of the WHERE clause.
	 * @param WP_Query $query  The query.
	 * @return string
	 */
	public static function where( $search, $query ) {
		$lang = '' === trim( (string) $search ) ? '' : self::lang( $query );
		if ( '' === $lang ) {
			return $search;
		}
		global $wpdb;
		$columns = array( 'post_title', 'post_excerpt', 'post_content' );
		$asked   = array_filter( (array) $query->get( 'search_columns' ) );
		$columns = $asked ? array_values( array_intersect( $columns, $asked ) ) : $columns;
		$titles  = null;
		$any     = false;
		$words   = '';
		$not     = '';
		/** This filter is documented in wp-includes/class-wp-query.php */
		$minus = (string) apply_filters( 'wp_query_search_exclusion_prefix', '-' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core's own filter.
		foreach ( (array) $query->get( 'search_terms' ) as $term ) {
			$term = (string) $term;
			if ( '' !== $minus && 0 === strpos( $term, $minus ) ) {
				$ids  = self::posts_with( substr( $term, strlen( $minus ) ), $lang );
				$ids  = in_array( 'post_content', $columns, true ) ? $ids['all'] : $ids['title'];
				$not .= $ids ? ' AND NOT ' . self::one_of( $ids ) : '';
				continue;
			}
			$ids    = self::posts_with( $term, $lang );
			$titles = null === $titles ? $ids['title'] : array_intersect( $titles, $ids['title'] );
			$ids    = in_array( 'post_content', $columns, true ) ? $ids['all'] : $ids['title'];
			$any    = $any || $ids;
			$or     = array();
			foreach ( $columns as $c ) {
				$or[] = $wpdb->prepare( '%i.%i LIKE %s', $wpdb->posts, $c, '%' . $wpdb->esc_like( $term ) . '%' );
			}
			if ( $ids ) {
				$or[] = self::one_of( $ids );
			}
			$words .= ' AND (' . ( $or ? implode( ' OR ', $or ) : '1=0' ) . ')';
		}
		self::$titles[ self::key( $query, $lang ) ] = array_values( (array) $titles );
		if ( $any ) {
			// A protected post is found only by somebody who is logged in, as in WordPress itself.
			$open   = is_user_logged_in() ? '' : $wpdb->prepare( ' AND (%i.post_password = %s)', $wpdb->posts, '' );
			$search = ' AND ( ( 1=1 ' . $search . ' ) OR ( 1=1 ' . $words . $open . ' ) )';
		}
		return $search . $not;
	}

	/**
	 * Posts whose translated title has the words come first, as WordPress does with the original title.
	 *
	 * @param string   $orderby The ORDER BY for the search.
	 * @param WP_Query $query   The query.
	 * @return string
	 */
	public static function orderby( $orderby, $query ) {
		$lang = '' === trim( (string) $orderby ) ? '' : self::lang( $query );
		$ids  = '' === $lang ? array() : self::$titles[ self::key( $query, $lang ) ] ?? array();
		if ( ! $ids ) {
			return $orderby;
		}
		return self::one_of( $ids ) . ' DESC, ' . $orderby;
	}

	/**
	 * SQL: the post is one of these.
	 *
	 * @param int[] $ids Post ids, at least one.
	 * @return string
	 */
	private static function one_of( array $ids ) {
		global $wpdb;
		$ids = array_values( $ids );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders -- table name via %i; the list is one %d per id.
		return $wpdb->prepare( '(%i.ID IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . '))', array_merge( array( $wpdb->posts ), $ids ) );
	}

	private static function key( $query, $lang ) {
		return md5( $lang . '|' . wp_json_encode( $query->get( 'search_terms' ) ) );
	}

	/**
	 * Posts whose own text (title, excerpt, content) has this word in the translation.
	 *
	 * The menu and footer of a page are not its own text: a word in the menu does not find every page.
	 *
	 * @param string $term A word or a phrase.
	 * @param string $lang Language code.
	 * @return array ['all' => int[], 'title' => int[]] Post ids.
	 */
	public static function posts_with( $term, $lang ) {
		$none = array(
			'all'   => array(),
			'title' => array(),
		);
		if ( '' === trim( $term ) ) {
			return $none;
		}
		$key = md5( $lang . '|' . $term );
		if ( isset( self::$found[ $key ] ) ) {
			return self::$found[ $key ];
		}
		global $wpdb;
		// A straight and a curly apostrophe are the same to the person who types: "l'eau".
		$like = '%' . str_replace( array( "'", "\u{2019}" ), '_', $wpdb->esc_like( $term ) ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own tables, read with a prepared statement; kept for the request.
		$rows   = $wpdb->get_results( $wpdb->prepare( 'SELECT t.string_id, t.status, t.engine, s.hash FROM %i t JOIN %i s ON s.id = t.string_id WHERE t.lang = %s AND t.translation LIKE %s LIMIT %d', TraduPress_Installer::table( 'translations' ), TraduPress_Installer::table( 'strings' ), $lang, $like, self::MAX_TEXTS ), ARRAY_A );
		$review = TraduPress_Translator::review_required( $lang );
		$texts  = array();
		foreach ( (array) $rows as $r ) {
			// A translation that waits for approval is not on the page, so it is not found either.
			if ( ! $review || ! TraduPress_Store::is_draft( $r['status'], $r['engine'] ) ) {
				$texts[ (int) $r['string_id'] ] = $r['hash'];
			}
		}
		$out = $none;
		if ( $texts ) {
			$ids = array();
			foreach ( array_chunk( array_keys( $texts ), 500 ) as $chunk ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders -- table names via %i; IN() is one %d per id.
				$ids += array_flip( array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT p.post_id FROM %i u JOIN %i p ON p.page_key = u.page_key WHERE p.post_id > 0 AND u.string_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ') LIMIT %d', array_merge( array( TraduPress_Installer::table( 'usage' ), TraduPress_Installer::table( 'pages' ) ), $chunk, array( self::MAX_POSTS ) ) ) ) ) );
			}
			$out = self::own_text( array_slice( array_keys( $ids ), 0, self::MAX_POSTS ), $texts );
		}
		self::$found[ $key ] = $out;
		return $out;
	}

	/**
	 * Of these posts, the ones that have one of the texts in their own title, excerpt or content.
	 *
	 * @param int[] $post_ids Posts that show one of the texts somewhere on their page.
	 * @param array $texts    String id => hash.
	 * @return array See posts_with().
	 */
	private static function own_text( array $post_ids, array $texts ) {
		global $wpdb;
		$out    = array(
			'all'   => array(),
			'title' => array(),
		);
		$hashes = array_flip( $texts );
		foreach ( array_chunk( $post_ids, 500 ) as $chunk ) {
			$in = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders -- table names via %i; IN() is one %d per id. One query instead of loading every field of every post.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT p.ID, p.post_title, m.meta_value FROM %i p JOIN %i m ON m.post_id = p.ID AND m.meta_key = %s WHERE p.ID IN (' . $in . ')', array_merge( array( $wpdb->posts, $wpdb->postmeta, '_tradupress_main_ids' ), $chunk ) ), ARRAY_A );
			foreach ( (array) $rows as $r ) {
				// A stored list of numbers, "i:0;i:12;i:1;i:34;": the second of each pair is a string id.
				if ( ! preg_match_all( '/i:\d+;i:(\d+);/', (string) $r['meta_value'], $main ) || ! array_intersect_key( array_flip( $main[1] ), $texts ) ) {
					continue;
				}
				$out['all'][] = (int) $r['ID'];
				$title        = TraduPress_Html::normalize_ws( html_entity_decode( wp_strip_all_tags( wptexturize( $r['post_title'] ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
				if ( isset( $hashes[ TraduPress_Html::hash( $title ) ] ) ) {
					$out['title'][] = (int) $r['ID'];
				}
			}
		}
		return $out;
	}
}
