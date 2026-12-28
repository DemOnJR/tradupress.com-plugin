<?php
/**
 * Earlier translations of a text, so that a replaced or deleted one can be restored.
 *
 * TraduPress_Store calls add() before it replaces or deletes a translation. Restoring is an
 * ordinary save of the earlier text by the person who chose it, so it can be undone the same way.
 *
 * @package Tradu
 */

defined( 'ABSPATH' ) || exit;

class TraduPress_History {

	/** So many earlier translations are kept for one text in one language. */
	const KEEP = 10;

	private static function table() {
		return TraduPress_Installer::table( 'history' );
	}

	/**
	 * The translation of a text is about to be replaced or deleted: keep it.
	 *
	 * The history has the other translations the text had, the latest first and each one once. A
	 * translation that comes back into use leaves it.
	 *
	 * @param int         $string_id String.
	 * @param string      $lang      Language code.
	 * @param array|null  $old       Its row in the translations table; null when it has no translation.
	 * @param string|null $new       The translation that comes instead; null when it is deleted.
	 */
	public static function add( $string_id, $lang, $old, $new = null ) {
		global $wpdb;
		if ( ! TraduPress_Installer::has_history() || ( $old && $old['translation'] === $new ) ) {
			return;
		}
		$drop = array();
		$kept = $old ? 1 : 0;
		foreach ( self::rows( array( $string_id ), $lang ) as $row ) {
			if ( $row['translation'] === $new || ( $old && $row['translation'] === $old['translation'] ) || $kept >= self::KEEP ) {
				$drop[] = (int) $row['id'];
			} else {
				$kept++;
			}
		}
		if ( $old ) {
			unset( $old['id'] );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
			$wpdb->insert( self::table(), $old );
		}
		if ( $drop ) {
			self::delete( 'id', $drop );
		}
	}

	/** Strings were deleted: their earlier translations go too. */
	public static function forget( array $string_ids ) {
		if ( TraduPress_Installer::has_history() ) {
			self::delete( 'string_id', $string_ids );
		}
	}

	/**
	 * @param string $column The column "id" or "string_id".
	 * @param int[]  $ids    Values of the rows to delete.
	 */
	private static function delete( $column, array $ids ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table and column names via %i; the concatenated part is only %d placeholders (one per value), all values passed to prepare().
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE %i IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( self::table(), $column ), $ids ) ) );
	}

	/** Rows of these strings, the latest first; the columns are those of the translations table. */
	private static function rows( array $string_ids, $lang ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names via %i; the concatenated part is only %d placeholders (one per value), all values passed to prepare().
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE lang = %s AND string_id IN (' . implode( ',', array_fill( 0, count( $string_ids ), '%d' ) ) . ') ORDER BY id DESC', array_merge( array( self::table(), $lang ), $string_ids ) ), ARRAY_A );
	}

	/**
	 * Earlier translations as the screens show them.
	 *
	 * @param int[]  $string_ids Strings.
	 * @param string $lang       Language code.
	 * @return array String id => list of [ 'text' => the translation, 'info' => "Reviewed · Maria · 3 days ago" ],
	 *               the latest first; strings without earlier translations are left out.
	 */
	public static function versions( array $string_ids, $lang ) {
		$out        = array();
		$string_ids = array_values( array_filter( array_map( 'intval', $string_ids ) ) );
		if ( ! TraduPress_Installer::has_history() ) {
			return $out;
		}
		foreach ( array_chunk( $string_ids, 500 ) as $chunk ) {
			$rows = self::rows( $chunk, $lang );
			cache_users( array_unique( array_filter( array_map( 'intval', wp_list_pluck( $rows, 'updated_by' ) ) ) ) );
			foreach ( $rows as $row ) {
				$out[ (int) $row['string_id'] ][] = array(
					'text' => $row['translation'],
					'info' => implode( ' · ', array_filter( array( TraduPress_Store::status_label( $row['status'] ), self::origin( $row ), self::when( $row['updated'] ) ) ) ),
				);
			}
		}
		return $out;
	}

	/**
	 * Where a translation comes from, in words: "Maria", "Tradu Cloud", or "Tradu Cloud · Maria"
	 * when Maria approved it.
	 *
	 * @param array $row A row with the columns engine and updated_by.
	 */
	public static function origin( array $row ) {
		$user   = empty( $row['updated_by'] ) ? false : get_userdata( (int) $row['updated_by'] );
		$engine = (string) $row['engine'];
		$names  = array(
			''                           => '',
			'human'                      => $user ? '' : __( 'By hand', 'tradu' ),
			'import'                     => __( 'Import', 'tradu' ),
			'cli'                        => 'WP-CLI',
			'memory'                     => __( 'Earlier wording', 'tradu' ),
			TraduPress_Store::BY_MACHINE => __( 'Machine', 'tradu' ),
		) + TraduPress_Engines::labels();
		return implode( ' · ', array_filter( array( isset( $names[ $engine ] ) ? $names[ $engine ] : $engine, $user ? $user->display_name : '' ) ) );
	}

	/** The question before a machine translation replaces one that a person approved. */
	public static function replace_question( $lang ) {
		$text = __( 'A person approved this translation. Replace it with a machine translation? You can bring it back later under “Earlier versions”.', 'tradu' );
		if ( TraduPress_Translator::review_required( $lang ) ) {
			$text .= ' ' . __( 'Visitors see the original text until a person approves the new one.', 'tradu' );
		}
		return $text;
	}

	/** "3 days ago", or the date when it is more than a week. */
	private static function when( $gmt ) {
		$time = (int) strtotime( $gmt . ' UTC' );
		if ( time() - $time > WEEK_IN_SECONDS ) {
			return (string) wp_date( get_option( 'date_format' ), $time );
		}
		/* translators: %s: a duration, e.g. "3 days" */
		return sprintf( __( '%s ago', 'tradu' ), human_time_diff( $time ) );
	}
}
