<?php
/**
 * Database access. Batched queries: one lookup per page render.
 *
 * @package Tradu
 */

defined( 'ABSPATH' ) || exit;

class TraduPress_Store {

	const MACHINE  = 1;
	const FUZZY    = 2;
	const REVIEWED = 3;

	/** Origins (the engine column) of text that people wrote, imported, or had approved before the sentence changed. */
	const BY_PEOPLE = array( '', 'human', 'import', 'cli', 'memory' );

	/** Origin of text nobody approved: a machine translation carried over to an edited sentence, or marked "fuzzy" in an imported file. */
	const BY_MACHINE = 'machine';

	/**
	 * Is this a machine translation that nobody has approved? Visitors do not see one while
	 * "Publish machine translations only after a person approves them" is on.
	 *
	 * "Needs review" counts too when a machine wrote the text: it failed a check, or it came from
	 * an unapproved translation of an earlier wording. An approved translation carried over to an
	 * edited sentence is not a draft: it stays on the page.
	 *
	 * @param int    $status Status of the translation.
	 * @param string $engine Its origin: the engine's id, or one of BY_PEOPLE.
	 */
	public static function is_draft( $status, $engine ) {
		return self::MACHINE === (int) $status || ( self::FUZZY === (int) $status && ! in_array( (string) $engine, self::BY_PEOPLE, true ) );
	}

	/** One row of lookup() and lookup_public(). */
	private static function found( array $r ) {
		return array(
			'id'          => (int) $r['id'],
			'translation' => $r['translation'],
			'status'      => (int) $r['status'],
			'draft'       => self::is_draft( $r['status'], $r['engine'] ),
		);
	}

	private function t( $name ) {
		return TraduPress_Installer::table( $name );
	}

	public static function status_label( $status ) {
		switch ( (int) $status ) {
			case self::MACHINE:
				return __( 'Machine', 'tradu' );
			case self::FUZZY:
				return __( 'Needs review', 'tradu' );
			case self::REVIEWED:
				return __( 'Reviewed', 'tradu' );
		}
		return __( 'Untranslated', 'tradu' );
	}

	private static function in_list( array $values, $format = '%s' ) {
		return implode( ',', array_fill( 0, count( $values ), $format ) );
	}

	/**
	 * @param string[] $hashes
	 * @param string   $lang
	 * @return array hash => ['id'=>int,'translation'=>string|null,'status'=>int,'draft'=>bool, see is_draft()]
	 */
	public function lookup( array $hashes, $lang ) {
		global $wpdb;
		$out    = array();
		$hashes = array_values( array_unique( $hashes ) );
		foreach ( array_chunk( $hashes, 500 ) as $chunk ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names via %i; the concatenated part is only %s/%d placeholders (one per value), all values passed to prepare().
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT s.hash, s.id, t.translation, t.status, t.engine FROM %i s LEFT JOIN %i t ON t.string_id = s.id AND t.lang = %s WHERE s.hash IN (' . self::in_list( $chunk ) . ')', array_merge( array( $this->t( 'strings' ), $this->t( 'translations' ), $lang ), $chunk ) ), ARRAY_A );
			foreach ( (array) $rows as $r ) {
				$out[ $r['hash'] ] = self::found( $r );
			}
		}
		return $out;
	}

	/**
	 * Like lookup(), but only for strings that appear on a page anyone may view: a
	 * published post without a password, or a non-singular URL (home, archives).
	 * Used by the public dynamic-text endpoint, so guessing a sentence never reveals
	 * text from private, draft or password-protected content, or from imports.
	 *
	 * Old usage rows are kept as translation memory (see orphans()), so they are not proof
	 * that a string is still public: a string counts only if it was on the page the last
	 * time the page was read (usage.last_seen >= pages.updated, both written with the same
	 * timestamp by record_page()). Text removed from a page stops being returned at once, and
	 * text of a page that nobody has opened yet (note_page()) is not returned.
	 * Text that a post no longer shows to everybody (the post was edited, unpublished, closed
	 * with a password, trashed or deleted) is unlinked from every page, also from the lists
	 * that repeated it: see unlink_everywhere().
	 * Dynamic text is the exception to the "last read" rule: page reads never see it, so it
	 * stays linked to its page (and public only while that page is) until housekeeping drops it.
	 *
	 * @param string[] $hashes
	 * @param string   $lang
	 * @return array hash => ['id'=>int,'translation'=>string|null,'status'=>int]
	 */
	public function lookup_public( array $hashes, $lang ) {
		global $wpdb;
		$out    = array();
		$hashes = array_values( array_unique( $hashes ) );
		foreach ( array_chunk( $hashes, 500 ) as $chunk ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names via %i; the concatenated part is only %s placeholders (one per value), all values passed to prepare().
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT s.hash, s.id, t.translation, t.status, t.engine FROM %i s LEFT JOIN %i t ON t.string_id = s.id AND t.lang = %s WHERE s.hash IN (' . self::in_list( $chunk ) . ') AND EXISTS (SELECT 1 FROM %i u JOIN %i p ON p.page_key = u.page_key LEFT JOIN %i wp ON wp.ID = p.post_id WHERE u.string_id = s.id AND ( u.last_seen >= p.updated OR s.kind = %s ) AND ( p.post_id = 0 OR ( wp.post_status = %s AND wp.post_password = %s ) ))', array_merge( array( $this->t( 'strings' ), $this->t( 'translations' ), $lang ), $chunk, array( $this->t( 'usage' ), $this->t( 'pages' ), $wpdb->posts, 'dynamic', 'publish', '' ) ) ), ARRAY_A );
			foreach ( (array) $rows as $r ) {
				$out[ $r['hash'] ] = self::found( $r );
			}
		}
		return $out;
	}

	/**
	 * Record that strings appear on a page, without touching the page's fingerprint.
	 *
	 * @param string $page_key Page key.
	 * @param string $url      Page URL.
	 * @param int    $post_id  Post ID, 0 when not a single post.
	 * @param int[]  $string_ids String IDs.
	 */
	public function link_strings( $page_key, $url, $post_id, array $string_ids ) {
		global $wpdb;
		$now = current_time( 'mysql', true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (page_key,url,post_id,fingerprint,updated) VALUES (%s,%s,%d,%s,%s)', $this->t( 'pages' ), $page_key, substr( $url, 0, 500 ), $post_id, '', $now ) );
		foreach ( array_chunk( array_unique( array_map( 'intval', $string_ids ) ), 300 ) as $chunk ) {
			$vals = array();
			$args = array();
			foreach ( $chunk as $id ) {
				$vals[] = '(%s,%d,%s)';
				array_push( $args, $page_key, $id, $now );
			}
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names via %i; the concatenated part is only %s/%d placeholders (one per value), all values passed to prepare().
			$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (page_key,string_id,last_seen) VALUES ' . implode( ',', $vals ) . ' ON DUPLICATE KEY UPDATE last_seen = VALUES(last_seen)', array_merge( array( $this->t( 'usage' ) ), $args ) ) );
		}
	}

	/**
	 * Forget that strings appear on a page. The strings and their translations stay.
	 *
	 * @param string $page_key   Page key.
	 * @param int[]  $string_ids String IDs.
	 */
	public function unlink_strings( $page_key, array $string_ids ) {
		global $wpdb;
		foreach ( array_chunk( array_unique( array_map( 'intval', $string_ids ) ), 300 ) as $chunk ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names via %i; the concatenated part is only %d placeholders (one per value), all values passed to prepare().
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE page_key = %s AND string_id IN (' . self::in_list( $chunk, '%d' ) . ')', array_merge( array( $this->t( 'usage' ), $page_key ), $chunk ) ) );
		}
	}

	/**
	 * Forget that strings appear anywhere on the site: the text of a post that is no longer
	 * public (or that was edited out of it) must stop counting as public on its own page and
	 * on every page that repeated it (the front page, archives, "recent posts" lists).
	 * The strings and their translations stay.
	 *
	 * A page that loses a string is read again at its next visit (its fingerprint is cleared),
	 * so text that is still shown there for another reason is linked again.
	 *
	 * @param int[] $string_ids Strings to unlink from every page.
	 * @param int[] $title_ids  Strings that tell which pages listed the post (its title): on
	 *                          those pages nothing counts as public until the page was read
	 *                          again, because they may show the post's text in another
	 *                          wording (a shortened excerpt).
	 */
	public function unlink_everywhere( array $string_ids, array $title_ids = array() ) {
		global $wpdb;
		$usage = $this->t( 'usage' );
		$pages = $this->t( 'pages' );
		// One second ahead of every row written so far: usage.last_seen >= pages.updated fails
		// for all of them until record_page() reads the page again.
		$stale = gmdate( 'Y-m-d H:i:s', time() + 1 );
		foreach ( array_chunk( array_values( array_unique( array_filter( array_map( 'intval', $title_ids ) ) ) ), 300 ) as $chunk ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names via %i; the concatenated part is only %d placeholders (one per value), all values passed to prepare().
			$wpdb->query( $wpdb->prepare( 'UPDATE %i p JOIN %i u ON u.page_key = p.page_key SET p.updated = %s, p.fingerprint = %s WHERE u.string_id IN (' . self::in_list( $chunk, '%d' ) . ')', array_merge( array( $pages, $usage, $stale, '' ), $chunk ) ) );
		}
		foreach ( array_chunk( array_values( array_unique( array_filter( array_map( 'intval', $string_ids ) ) ) ), 300 ) as $chunk ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names via %i; the concatenated part is only %d placeholders (one per value), all values passed to prepare().
			$wpdb->query( $wpdb->prepare( 'UPDATE %i p JOIN %i u ON u.page_key = p.page_key SET p.fingerprint = %s WHERE u.string_id IN (' . self::in_list( $chunk, '%d' ) . ')', array_merge( array( $pages, $usage, '' ), $chunk ) ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name via %i; the concatenated part is only %d placeholders (one per value), all values passed to prepare().
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE string_id IN (' . self::in_list( $chunk, '%d' ) . ')', array_merge( array( $usage ), $chunk ) ) );
		}
	}

	/**
	 * Ids of the strings that already exist. Nothing is created.
	 *
	 * @param string[] $hashes Hashes.
	 * @return array hash => id
	 */
	public function ids( array $hashes ) {
		global $wpdb;
		$ids = array();
		foreach ( array_chunk( array_values( array_unique( array_map( 'strval', $hashes ) ) ), 500 ) as $chunk ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names via %i; the concatenated part is only %s/%d placeholders (one per value), all values passed to prepare().
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT hash, id FROM %i WHERE hash IN (' . self::in_list( $chunk ) . ')', array_merge( array( $this->t( 'strings' ) ), $chunk ) ), ARRAY_A );
			foreach ( (array) $rows as $r ) {
				$ids[ $r['hash'] ] = (int) $r['id'];
			}
		}
		return $ids;
	}

	/**
	 * Make sure strings exist. Returns hash => id for all given.
	 *
	 * @param array $sources hash => source.
	 */
	public function ensure( array $sources, $kind = 'text' ) {
		global $wpdb;
		if ( ! $sources ) {
			return array();
		}
		$now = current_time( 'mysql', true );
		foreach ( array_chunk( $sources, 200, true ) as $chunk ) {
			$vals = array();
			$args = array();
			foreach ( $chunk as $hash => $src ) {
				$vals[] = '(%s,%s,%s,%d,%d,%s,%s)';
				array_push( $args, $hash, $src, $kind, TraduPress_Html::words( $src ), mb_strlen( TraduPress_Html::plain( $src ), 'UTF-8' ), $now, $now );
			}
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names via %i; the concatenated part is only %s/%d placeholders (one per value), all values passed to prepare().
			$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (hash,source,kind,words,chars,created,last_seen) VALUES ' . implode( ',', $vals ) . ' ON DUPLICATE KEY UPDATE last_seen = VALUES(last_seen)', array_merge( array( $this->t( 'strings' ) ), $args ) ) );
		}
		return $this->ids( array_keys( $sources ) );
	}

	public function get_string( $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $this->t( 'strings' ), $id ), ARRAY_A );
	}

	public function get_strings( array $ids ) {
		global $wpdb;
		$ids = array_map( 'intval', $ids );
		if ( ! $ids ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names via %i; the concatenated part is only %s/%d placeholders (one per value), all values passed to prepare().
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE id IN (' . self::in_list( $ids, '%d' ) . ')', array_merge( array( $this->t( 'strings' ) ), $ids ) ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[ (int) $r['id'] ] = $r;
		}
		return $out;
	}

	public function get_translation( $string_id, $lang ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE string_id = %d AND lang = %s', $this->t( 'translations' ), $string_id, $lang ), ARRAY_A );
	}

	/**
	 * Save a translation. Validates placeholders so a typo cannot break the page.
	 *
	 * @return true|WP_Error
	 */
	public function save( $string_id, $lang, $translation, $status, $engine = '', $user = 0 ) {
		global $wpdb;
		$string = $this->get_string( $string_id );
		if ( ! $string ) {
			return new WP_Error( 'tradupress_no_string', __( 'Unknown string.', 'tradu' ) );
		}
		$given       = TraduPress_Html::normalize_ws( $translation );
		$translation = self::clean_text( $translation );
		if ( '' === $translation ) {
			if ( '' !== $given ) {
				return new WP_Error( 'tradupress_bad_text', __( 'The translation is not valid text.', 'tradu' ), array( 'status' => 400 ) );
			}
			return $this->delete_translation( array( $string_id ), $lang );
		}
		$translation = self::sanitize_placeholders( $translation, $string['source'] );
		TraduPress_History::add( $string_id, $lang, $this->get_translation( $string_id, $lang ), $translation );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (string_id,lang,translation,status,engine,updated,updated_by) VALUES (%d,%s,%s,%d,%s,%s,%d)
				ON DUPLICATE KEY UPDATE translation = VALUES(translation), status = VALUES(status), engine = VALUES(engine), updated = VALUES(updated), updated_by = VALUES(updated_by)',
				$this->t( 'translations' ),
				$string_id,
				$lang,
				$translation,
				$status,
				$engine,
				current_time( 'mysql', true ),
				$user
			)
		);
		if ( self::REVIEWED === (int) $status || self::MACHINE === (int) $status ) {
			$this->dequeue( $string_id, $lang );
		}
		$this->bump_gen( $lang, array( $string_id ) );
		do_action( 'tradupress_translation_saved', $string_id, $lang, $translation, $status );
		return true;
	}

	/**
	 * Sanitize a translation. A translation is plain text with numbered placeholders
	 * (<1>…</1>): valid UTF-8, no control characters, whitespace collapsed. It is never
	 * printed as markup: the renderer escapes every character of it
	 * (TraduPress_Html::render_text() and set_attr()), so characters such as < and & are
	 * kept as the text they are.
	 *
	 * @param string $text Text from the editor, a file, the command line or an engine.
	 * @return string Clean text; '' when it is not valid UTF-8.
	 */
	public static function clean_text( $text ) {
		$text = wp_check_invalid_utf8( (string) $text );
		$text = (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text );
		return TraduPress_Html::normalize_ws( $text );
	}

	/**
	 * Keep only placeholders that exist in the source; drop unknown ones.
	 */
	public static function sanitize_placeholders( $translation, $source ) {
		$allowed = array_flip( TraduPress_Html::placeholders( $source ) );
		return preg_replace_callback(
			'/<\/?\d+\/?>/',
			static function ( $m ) use ( $allowed ) {
				return isset( $allowed[ $m[0] ] ) ? $m[0] : '';
			},
			$translation
		);
	}

	public function delete_translation( array $ids, $lang ) {
		global $wpdb;
		$ids = array_map( 'intval', $ids );
		if ( $ids ) {
			foreach ( $ids as $id ) {
				TraduPress_History::add( $id, $lang, $this->get_translation( $id, $lang ) );
			}
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names via %i; the concatenated part is only %s/%d placeholders (one per value), all values passed to prepare().
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE lang = %s AND string_id IN (' . self::in_list( $ids, '%d' ) . ')', array_merge( array( $this->t( 'translations' ), $lang ), $ids ) ) );
			$this->bump_gen( $lang, $ids );
		}
		return true;
	}

	public function delete_strings( array $ids ) {
		global $wpdb;
		$ids = array_map( 'intval', $ids );
		if ( ! $ids ) {
			return;
		}
		$in   = self::in_list( $ids, '%d' );
		$gone = array();
		TraduPress_History::forget( $ids );
		foreach ( array( 'translations', 'usage', 'queue' ) as $t ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names via %i; the concatenated part is only %s/%d placeholders (one per value), all values passed to prepare().
			$gone[ $t ] = (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE string_id IN (' . $in . ')', array_merge( array( $this->t( $t ) ), $ids ) ) );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names via %i; the concatenated part is only %s/%d placeholders (one per value), all values passed to prepare().
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id IN (' . $in . ')', array_merge( array( $this->t( 'strings' ) ), $ids ) ) );
		foreach ( tradupress()->settings->extra_langs() as $lang ) {
			$this->bump_gen( $lang, $gone['translations'] ? null : array() ); // Text without a translation: pages look the same without it.
		}
	}

	/**
	 * Change the status of translations, by the current user: "Reviewed" is an approval.
	 */
	public function set_status( array $ids, $lang, $status ) {
		global $wpdb;
		$ids = array_map( 'intval', $ids );
		if ( ! $ids ) {
			return;
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names via %i; the concatenated part is only %s/%d placeholders (one per value), all values passed to prepare().
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET status = %d, updated = %s, updated_by = %d WHERE lang = %s AND status <> %d AND string_id IN (' . self::in_list( $ids, '%d' ) . ')', array_merge( array( $this->t( 'translations' ), $status, current_time( 'mysql', true ), get_current_user_id(), $lang, $status ), $ids ) ) );
		// Visitors see a difference only where approval decides what is shown, or a note tells what is not reviewed.
		$this->bump_gen( $lang, TraduPress_Translator::review_required( $lang ) || tradupress()->settings->get( 'mt_notice' ) ? $ids : array() );
	}

	/* ------------------------------------------------------------ pages / usage */

	public function page_fingerprint( $page_key ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT fingerprint FROM %i WHERE page_key = %s', $this->t( 'pages' ), $page_key ) );
	}

	/**
	 * Was the page last read so long ago that its dates must be renewed? Housekeeping drops
	 * what nobody has seen for 180 days, so an unchanged page is recorded again once a month.
	 */
	public function page_needs_refresh( $page_key ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$updated = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT updated FROM %i WHERE page_key = %s', $this->t( 'pages' ), $page_key ) );
		return $updated < gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS );
	}

	/**
	 * Record the strings of a page. A full read of the page has a fingerprint; a partial
	 * record (main content only, from a content scan) has an empty one: it refreshes its own
	 * strings and forces the next full read, but does not move the page's "last read" time,
	 * so the rest of the page (theme, widgets) is not treated as gone (see lookup_public()).
	 */
	public function record_page( $page_key, $url, $post_id, $fingerprint, array $string_ids ) {
		global $wpdb;
		$now = current_time( 'mysql', true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (page_key,url,post_id,fingerprint,updated) VALUES (%s,%s,%d,%s,%s)
				ON DUPLICATE KEY UPDATE url = VALUES(url), post_id = VALUES(post_id), updated = IF(VALUES(fingerprint) = \'\', updated, VALUES(updated)), fingerprint = VALUES(fingerprint)',
				$this->t( 'pages' ),
				$page_key,
				substr( $url, 0, 500 ),
				$post_id,
				$fingerprint,
				$now
			)
		);
		foreach ( array_chunk( array_unique( $string_ids ), 300 ) as $chunk ) {
			$vals = array();
			$args = array();
			foreach ( $chunk as $id ) {
				$vals[] = '(%s,%d,%s)';
				array_push( $args, $page_key, $id, $now );
			}
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names via %i; the concatenated part is only %s/%d placeholders (one per value), all values passed to prepare().
			$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (page_key,string_id,last_seen) VALUES ' . implode( ',', $vals ) . ' ON DUPLICATE KEY UPDATE last_seen = VALUES(last_seen)', array_merge( array( $this->t( 'usage' ) ), $args ) ) );
		}
	}

	/**
	 * Note the strings of a page before anybody has opened it, or since it was edited. They are known to
	 * be on it, but do not count as public (see lookup_public()) until a visitor has seen them there:
	 * their date is one second older than the last full read of the page.
	 */
	public function note_page( $page_key, $url, $post_id, array $string_ids ) {
		global $wpdb;
		$url = substr( $url, 0, 500 );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (page_key,url,post_id,fingerprint,updated) VALUES (%s,%s,%d,%s,%s) ON DUPLICATE KEY UPDATE url = VALUES(url), post_id = VALUES(post_id)', $this->t( 'pages' ), $page_key, $url, $post_id, '', current_time( 'mysql', true ) ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$read = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT updated FROM %i WHERE page_key = %s', $this->t( 'pages' ), $page_key ) );
		$seen = gmdate( 'Y-m-d H:i:s', strtotime( $read . ' UTC' ) - 1 );
		foreach ( array_chunk( array_unique( array_map( 'intval', $string_ids ) ), 300 ) as $chunk ) {
			$vals = array();
			$args = array();
			foreach ( $chunk as $id ) {
				$vals[] = '(%s,%d,%s)';
				array_push( $args, $page_key, $id, $seen );
			}
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name via %i; the concatenated part is only %s/%d placeholders (one per value), all values passed to prepare().
			$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (page_key,string_id,last_seen) VALUES ' . implode( ',', $vals ) . ' ON DUPLICATE KEY UPDATE last_seen = GREATEST(last_seen, VALUES(last_seen))', array_merge( array( $this->t( 'usage' ) ), $args ) ) );
		}
	}

	/**
	 * Strings that used to be on this page (but are not now) and have a translation in $lang.
	 *
	 * @return array id => ['source','translation','status']
	 */
	public function orphans( $page_key, $lang, array $current_ids ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT s.id, s.source, t.translation, t.status, t.engine FROM %i u
				JOIN %i s ON s.id = u.string_id
				JOIN %i t ON t.string_id = s.id AND t.lang = %s
				WHERE u.page_key = %s ORDER BY u.last_seen DESC LIMIT 400',
				$this->t( 'usage' ),
				$this->t( 'strings' ),
				$this->t( 'translations' ),
				$lang,
				$page_key
			),
			ARRAY_A
		);
		$cur = array_flip( $current_ids );
		$out = array();
		foreach ( (array) $rows as $r ) {
			if ( ! isset( $cur[ (int) $r['id'] ] ) ) {
				$out[ (int) $r['id'] ] = $r;
			}
		}
		return $out;
	}

	/**
	 * The pages with any of these strings.
	 *
	 * @return array Rows with string_id, kind, url and post_id (0 for a page that is not a post): one
	 *               for each string on each page, and one without url for a string that is on no known page.
	 */
	public function pages_with( array $ids, $limit ) {
		global $wpdb;
		$ids = array_map( 'intval', $ids );
		if ( ! $ids ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names via %i; the concatenated part is only %d placeholders (one per id), all values passed to prepare().
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT s.id AS string_id, s.kind, p.url, p.post_id FROM %i s LEFT JOIN %i u ON u.string_id = s.id LEFT JOIN %i p ON p.page_key = u.page_key WHERE s.id IN (' . self::in_list( $ids, '%d' ) . ') LIMIT %d', array_merge( array( $this->t( 'strings' ), $this->t( 'usage' ), $this->t( 'pages' ) ), $ids, array( (int) $limit ) ) ), ARRAY_A );
	}

	/** Strings that visitors saw at the last read of this page, and that are on no other page. */
	public function only_on_page( $page_key ) {
		global $wpdb;
		// One second of tolerance: see note_page().
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT u.string_id FROM %i u JOIN %i p ON p.page_key = u.page_key WHERE u.page_key = %s AND u.last_seen >= p.updated - INTERVAL 1 SECOND AND NOT EXISTS (SELECT 1 FROM %i o WHERE o.string_id = u.string_id AND o.page_key <> u.page_key)', $this->t( 'usage' ), $this->t( 'pages' ), $page_key, $this->t( 'usage' ) ) ) );
	}

	/** Which of these strings have no translation in a language, in the order given. */
	public function without_translation( array $ids, $lang ) {
		global $wpdb;
		$ids = array_map( 'intval', array_values( $ids ) );
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name via %i; the concatenated part is only %d placeholders (one per value), all values passed to prepare().
			$ids = array_diff( $ids, array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT string_id FROM %i WHERE lang = %s AND string_id IN (' . self::in_list( $chunk, '%d' ) . ')', array_merge( array( $this->t( 'translations' ), $lang ), $chunk ) ) ) ) );
		}
		return array_values( $ids );
	}

	/* ------------------------------------------------------------ queue */

	/**
	 * Put strings in the queue. One that could not be translated before stays set aside when a
	 * page view or an edit asks for it: it gets another chance after a week, or when a person asks.
	 *
	 * @param int[]  $string_ids String ids.
	 * @param string $lang       Language code.
	 * @param array  $prev       new id => old id (edited sentences).
	 * @param int    $priority   TraduPress_Queue::PRIORITY_* (interactive edits go before the whole-site backlog).
	 * @param bool   $again      A person asked for it: try again at once what failed before.
	 */
	public function enqueue( array $string_ids, $lang, $prev = array(), $priority = 0, $again = false ) {
		global $wpdb;
		$now      = current_time( 'mysql', true );
		$since    = gmdate( 'Y-m-d H:i:s', time() + ( $again ? DAY_IN_SECONDS : -WEEK_IN_SECONDS ) );
		$priority = max( 0, min( 9, (int) $priority ) );
		foreach ( array_chunk( array_unique( array_map( 'intval', $string_ids ) ), 300 ) as $chunk ) {
			$vals = array();
			$args = array();
			foreach ( $chunk as $id ) {
				$vals[] = '(%d,%s,%d,%s,%d,%s)';
				array_push( $args, $id, $lang, isset( $prev[ $id ] ) ? (int) $prev[ $id ] : 0, 'pending', $priority, $now );
			}
			// Unique (string, lang): a string is never queued (or paid for) twice. Queueing it
			// again only revives a row that had failed (attempts reset, state back to pending, and
			// its date renewed) and never lowers its priority. "state" and "created" come last:
			// MySQL assigns from left to right, and the conditions need their old values.
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names via %i; the concatenated part is only %s/%d placeholders (one per value), all values passed to prepare().
			$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (string_id,lang,prev_string_id,state,priority,created) VALUES ' . implode( ',', $vals ) . " ON DUPLICATE KEY UPDATE priority = GREATEST(priority, VALUES(priority)), attempts = IF(state = 'failed' AND created <= %s, 0, attempts), last_error = IF(state = 'failed' AND created <= %s, '', last_error), prev_string_id = IF(VALUES(prev_string_id) > 0, VALUES(prev_string_id), prev_string_id), state = IF(state = 'failed' AND created <= %s, 'pending', state), created = IF(state = 'pending' AND created <= %s, VALUES(created), created)", array_merge( array( $this->t( 'queue' ) ), $args, array_fill( 0, 4, $since ) ) ) );
		}
	}

	public function dequeue( $string_id, $lang ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$wpdb->delete( $this->t( 'queue' ), array( 'string_id' => (int) $string_id, 'lang' => $lang ) );
	}

	/** Of these strings, take the ones out of a language's queue that are only on pages left out of it. */
	public function dequeue_hidden( array $string_ids, $lang ) {
		global $wpdb;
		foreach ( array_chunk( array_map( 'intval', $string_ids ), 300 ) as $chunk ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own table; TO_SEND is a constant with placeholders, all values passed to prepare().
			$wpdb->query( $wpdb->prepare( 'DELETE q FROM %i q JOIN %i s ON s.id = q.string_id WHERE q.lang = %s AND q.string_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ') AND NOT ' . self::TO_SEND, array_merge( array( $this->t( 'queue' ), $this->t( 'strings' ), $lang ), $chunk, $this->to_send_args( $lang ) ) ) );
		}
	}

	/** Which of these strings could not be translated into a language (see enqueue() for their next chance). */
	public function failed_ids( array $string_ids, $lang ) {
		global $wpdb;
		if ( ! $string_ids ) {
			return array();
		}
		$ids = array_map( 'intval', array_values( $string_ids ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own table; one %d per id, all values passed to prepare().
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT string_id FROM %i WHERE state = 'failed' AND lang = %s AND string_id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( $this->t( 'queue' ), $lang ), $ids ) ) ) );
	}

	public function queue_count( $state = 'pending', $lang = '' ) {
		global $wpdb;
		if ( $lang ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
			return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE state = %s AND lang = %s', $this->t( 'queue' ), $state, $lang ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE state = %s', $this->t( 'queue' ), $state ) );
	}

	/* ------------------------------------------------------------ cache generations */

	public function gen( $lang ) {
		$g = get_option( 'tradupress_gen', array() );
		return isset( $g[ $lang ] ) ? (int) $g[ $lang ] : 1;
	}

	/**
	 * What visitors see in this language changed: its cached pages are out of date.
	 *
	 * @param string     $lang Language code.
	 * @param int[]|null $ids  The strings that changed: page caches of other plugins clear only the
	 *                         pages with them. None: they need not clear anything. Null: every page.
	 */
	public function bump_gen( $lang, ?array $ids = null ) {
		$g          = get_option( 'tradupress_gen', array() );
		$g          = is_array( $g ) ? $g : array();
		$g[ $lang ] = ( isset( $g[ $lang ] ) ? (int) $g[ $lang ] : 1 ) + 1;
		update_option( 'tradupress_gen', $g, true );
		TraduPress_Slugs::forget_misses( $lang );
		do_action( 'tradupress_cache_invalidated', $lang, $ids );
	}

	public function bump_gen_all() {
		foreach ( tradupress()->settings->extra_langs() as $l ) {
			$this->bump_gen( $l );
		}
	}

	/* ------------------------------------------------------------ admin listing */

	/**
	 * @param array $q lang, status ('all','untranslated','machine','fuzzy','reviewed'), search, page, per_page, orderby, ids
	 * @return array [rows, total]
	 */
	public function query( array $q ) {
		global $wpdb;
		$q      = wp_parse_args(
			$q,
			array(
				'lang'     => '',
				'status'   => 'all',
				'search'   => '',
				'page'     => 1,
				'per_page' => 50,
				'kind'     => '',
				'page_key' => '',
			)
		);
		$where  = array( '1=1' );
		$args   = array( $this->t( 'translations' ), $q['lang'] );
		$join   = 'LEFT JOIN %i t ON t.string_id = s.id AND t.lang = %s';
		switch ( $q['status'] ) {
			case 'untranslated':
				$where[] = 't.id IS NULL';
				break;
			case 'machine':
				$where[] = 't.status = %d';
				$args[]  = self::MACHINE;
				break;
			case 'fuzzy':
				$where[] = 't.status = %d';
				$args[]  = self::FUZZY;
				break;
			case 'reviewed':
				$where[] = 't.status = %d';
				$args[]  = self::REVIEWED;
				break;
			case 'failed': // Could not be translated automatically; "last_error" is the reason.
				$join .= " JOIN %i f ON f.string_id = s.id AND f.lang = %s AND f.state = 'failed'";
				array_push( $args, $this->t( 'queue' ), $q['lang'] );
				break;
		}
		if ( '' !== $q['search'] ) {
			$like    = '%' . $wpdb->esc_like( $q['search'] ) . '%';
			$where[] = '(s.source LIKE %s OR t.translation LIKE %s)';
			$args[]  = $like;
			$args[]  = $like;
		}
		if ( $q['kind'] ) {
			$where[] = 's.kind = %s';
			$args[]  = $q['kind'];
		}
		if ( $q['page_key'] ) {
			$join = 'JOIN %i u ON u.string_id = s.id AND u.page_key = %s ' . $join;
			$args = array_merge( array( $this->t( 'usage' ), $q['page_key'] ), $args );
		}
		$w      = implode( ' AND ', $where );
		$per    = max( 1, (int) $q['per_page'] );
		$offset = ( max( 1, (int) $q['page'] ) - 1 ) * $per;
		// $join and $w only contain fixed SQL fragments and placeholders built above.
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names via %i; the concatenated part is only %s/%d placeholders (one per value), all values passed to prepare().
		$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i s ' . $join . ' WHERE ' . $w, array_merge( array( $this->t( 'strings' ) ), $args ) ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names via %i; the concatenated part is only %s/%d placeholders (one per value), all values passed to prepare().
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT s.id, s.hash, s.source, s.kind, s.words, s.last_seen, t.translation, t.status, t.engine, t.updated_by' . ( 'failed' === $q['status'] ? ', f.last_error' : '' ) . ' FROM %i s ' . $join . ' WHERE ' . $w . ' ORDER BY s.id DESC LIMIT %d OFFSET %d', array_merge( array( $this->t( 'strings' ) ), $args, array( $per, $offset ) ) ), ARRAY_A );
		return array( (array) $rows, $total );
	}

	/** Counts per language: total strings, words, and per status. */
	/**
	 * Progress per language. Only strings that are on a page of the site today count: text from
	 * deleted posts stays in the database as translation memory, but it is not "to translate".
	 */
	public function stats() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$tot = $wpdb->get_row( $wpdb->prepare( 'SELECT COUNT(*) AS n, COALESCE(SUM(s.words),0) AS w FROM %i s WHERE EXISTS (SELECT 1 FROM %i u JOIN %i p ON p.page_key = u.page_key WHERE u.string_id = s.id)', $this->t( 'strings' ), $this->t( 'usage' ), $this->t( 'pages' ) ), ARRAY_A );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT t.lang, t.status, COUNT(*) AS n FROM %i t JOIN %i s ON s.id = t.string_id WHERE EXISTS (SELECT 1 FROM %i u JOIN %i p ON p.page_key = u.page_key WHERE u.string_id = s.id) GROUP BY t.lang, t.status', $this->t( 'translations' ), $this->t( 'strings' ), $this->t( 'usage' ), $this->t( 'pages' ) ), ARRAY_A );
		$out  = array(
			'strings' => (int) $tot['n'],
			'words'   => (int) $tot['w'],
			'langs'   => array(),
		);
		foreach ( (array) $rows as $r ) {
			$out['langs'][ $r['lang'] ][ (int) $r['status'] ] = (int) $r['n'];
		}
		return $out;
	}

	/**
	 * SQL: string s is on a page that is not left out of a language (the "Translate into" boxes
	 * of the edit screen). Its placeholders take shown_args().
	 */
	const SHOWN = 'EXISTS (SELECT 1 FROM %i u JOIN %i p ON p.page_key = u.page_key LEFT JOIN %i x ON x.post_id = p.post_id AND x.meta_key = %s AND x.meta_value LIKE %s WHERE u.string_id = s.id AND x.meta_id IS NULL)';

	private function shown_args( $lang ) {
		global $wpdb;
		return array( $this->t( 'usage' ), $this->t( 'pages' ), $wpdb->postmeta, '_tradupress_exclude', '%' . $wpdb->esc_like( '"' . $lang . '"' ) . '%' );
	}

	/** SQL: string s is shown, or is on no page that was read (names of categories, menus, e-mails). Its placeholders take to_send_args(). */
	const TO_SEND = '( NOT EXISTS (SELECT 1 FROM %i o WHERE o.string_id = s.id) OR ' . self::SHOWN . ' )';

	/** Values for TO_SEND. */
	public function to_send_args( $lang ) {
		return array_merge( array( $this->t( 'usage' ) ), $this->shown_args( $lang ) );
	}

	/**
	 * Untranslated strings for a language that are on a page of the site today (theme text,
	 * widgets, footers: everything a visitor sees besides the posts themselves). Text that is
	 * only on pages left out of the language is not among them.
	 */
	public function untranslated_live_ids( $lang, $limit = 500, $after_id = 0 ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own table; SHOWN is a constant with placeholders, all values passed to prepare().
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT s.id FROM %i s LEFT JOIN %i t ON t.string_id = s.id AND t.lang = %s WHERE t.id IS NULL AND s.id > %d AND ' . self::SHOWN . ' ORDER BY s.id ASC LIMIT %d', array_merge( array( $this->t( 'strings' ), $this->t( 'translations' ), $lang, $after_id ), $this->shown_args( $lang ), array( $limit ) ) ) ) );
	}

	/** A post was deleted: forget its pages (which strings were on them). The strings stay as memory. */
	public function forget_post( $post_id ) {
		global $wpdb;
		$post_id = (int) $post_id;
		if ( $post_id <= 0 ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$wpdb->query( $wpdb->prepare( 'DELETE u FROM %i u JOIN %i p ON p.page_key = u.page_key WHERE p.post_id = %d', $this->t( 'usage' ), $this->t( 'pages' ), $post_id ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE post_id = %d', $this->t( 'pages' ), $post_id ) );
	}

	/** Untranslated string ids for a language, without text that is only on pages left out of it. */
	public function untranslated_ids( $lang, $limit = 1000, $after_id = 0 ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own table; TO_SEND is a constant with placeholders, all values passed to prepare().
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT s.id FROM %i s LEFT JOIN %i t ON t.string_id = s.id AND t.lang = %s WHERE t.id IS NULL AND s.id > %d AND ' . self::TO_SEND . ' ORDER BY s.id ASC LIMIT %d', array_merge( array( $this->t( 'strings' ), $this->t( 'translations' ), $lang, $after_id ), $this->to_send_args( $lang ), array( $limit ) ) ) ) );
	}

	/**
	 * Housekeeping: keep the database small. Text that a post still shows is kept however long
	 * ago the post was last opened or edited; what is removed is text that left its page, and
	 * addresses without a post (archives, old URLs) nobody has opened for $days.
	 */
	public function gc( $days = 180 ) {
		global $wpdb;
		$cut = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		// The whole page record goes, fingerprint included, so its next visit records it again.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE post_id = 0 AND updated < %s', $this->t( 'pages' ), $cut ) );
		// Old usage rows, except text that was on its page the last time the page was read, or that
		// waits for the next time (see note_page()). Dynamic text is not part of a page read, so only
		// its age counts.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$wpdb->query( $wpdb->prepare( 'DELETE u FROM %i u JOIN %i p ON p.page_key = u.page_key LEFT JOIN %i s ON s.id = u.string_id WHERE u.last_seen < %s AND ( u.last_seen < p.updated - INTERVAL 1 SECOND OR s.id IS NULL OR s.kind = %s )', $this->t( 'usage' ), $this->t( 'pages' ), $this->t( 'strings' ), $cut, 'dynamic' ) );
		// Usage rows of pages that no longer exist.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$wpdb->query( $wpdb->prepare( 'DELETE u FROM %i u LEFT JOIN %i p ON p.page_key = u.page_key WHERE p.page_key IS NULL', $this->t( 'usage' ), $this->t( 'pages' ) ) );
		// Strings nobody has seen for $days, that were never translated and are on no page: drop.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT s.id FROM %i s LEFT JOIN %i t ON t.string_id = s.id LEFT JOIN %i u ON u.string_id = s.id WHERE t.id IS NULL AND u.string_id IS NULL AND s.last_seen < %s LIMIT 5000', $this->t( 'strings' ), $this->t( 'translations' ), $this->t( 'usage' ), $cut ) );
		$this->delete_strings( (array) $ids );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created < %s', $this->t( 'ledger' ), gmdate( 'Y-m-d H:i:s', time() - 400 * DAY_IN_SECONDS ) ) );
		return count( (array) $ids );
	}
}
