<?php
/**
 * Change one word in all existing translations: find them, show what would change, change the chosen ones.
 *
 * Works on this site only: nothing is sent anywhere. The earlier wording of every changed
 * translation stays in its history (TraduPress_History).
 *
 * @package Tradu
 */

defined( 'ABSPATH' ) || exit;

class TraduPress_Word_Change {

	/** So many translations are shown, and changed, at once. */
	const MAX = 200;

	/** Transient of a user: glossary entries whose existing translations may use another word. */
	const SUGGESTED = 'tradupress_word_change_';

	/** Scripts written without spaces: there, a word has no visible edges. */
	const NO_SPACES = '\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}';

	/** Regular expression (without delimiters) for a whole word or phrase, not a part of a longer word. */
	private static function word( $word ) {
		$spaceless = '/^[' . self::NO_SPACES . ']$/u';
		$re        = preg_replace( '/(?:\\\\?\s)+/u', '[\s\x{00A0}\x{202F}]+', preg_quote( $word, '/' ) );
		return ( preg_match( $spaceless, mb_substr( $word, 0, 1, 'UTF-8' ) ) ? '' : '(?<![\p{L}\p{N}\p{M}])' )
			. $re
			. ( preg_match( $spaceless, mb_substr( $word, -1, 1, 'UTF-8' ) ) ? '' : '(?![\p{L}\p{N}\p{M}])' );
	}

	/** Is this word in a text? Placeholders (<1>…</1>) are not part of the text. */
	public static function has( $text, $word, $case = false ) {
		return '' !== $word && 1 === preg_match( '/' . self::word( $word ) . '/u' . ( $case ? '' : 'i' ), (string) preg_replace( '/<\/?\d+\/?>/', "\n", $text ) );
	}

	/**
	 * A text cut into what stays and what changes.
	 *
	 * A new word written in small letters follows the old one: "Voiture" becomes "Automobile", "VOITURE"
	 * "AUTOMOBILE". One with capitals of its own (a name) is used as it is.
	 *
	 * @return array List of [ text, new text ], or [ text ] for a part that stays.
	 */
	public static function parts( $text, $from, $to ) {
		$parts = array();
		$small = mb_strtolower( $to, 'UTF-8' ) === $to;
		$same  = mb_strtolower( $to, 'UTF-8' ) === mb_strtolower( $from, 'UTF-8' );
		$find  = self::word( $from );
		if ( ! $same && self::has( $to, $from ) ) {
			$find = self::word( $to ) . '|' . $find; // "car" => "car rental": where it says "car rental" already, nothing is added.
		}
		foreach ( preg_split( '/(<\/?\d+\/?>)/', (string) $text, -1, PREG_SPLIT_DELIM_CAPTURE ) as $i => $piece ) {
			if ( $i % 2 ) {
				$parts[] = array( $piece );
				continue;
			}
			foreach ( (array) preg_split( '/(' . $find . ')/ui', $piece, -1, PREG_SPLIT_DELIM_CAPTURE ) as $k => $p ) {
				if ( '' === $p ) {
					continue;
				}
				$new = $p;
				if ( $k % 2 && ( $same || mb_strtolower( $p, 'UTF-8' ) !== mb_strtolower( $to, 'UTF-8' ) ) ) {
					$new = $to;
					if ( $small && $p !== $from ) {
						$first = mb_substr( $p, 0, 1, 'UTF-8' );
						if ( mb_strlen( $p, 'UTF-8' ) > 1 && mb_strtoupper( $p, 'UTF-8' ) === $p && mb_strtolower( $p, 'UTF-8' ) !== $p ) {
							$new = mb_strtoupper( $to, 'UTF-8' );
						} elseif ( mb_strtolower( $first, 'UTF-8' ) !== $first ) {
							$new = mb_strtoupper( mb_substr( $to, 0, 1, 'UTF-8' ), 'UTF-8' ) . mb_substr( $to, 1, null, 'UTF-8' );
						}
					}
				}
				$parts[] = $new === $p ? array( $p ) : array( $p, $new );
			}
		}
		return $parts;
	}

	/** The text with the new word. */
	public static function change( $text, $from, $to ) {
		$out = '';
		foreach ( self::parts( $text, $from, $to ) as $p ) {
			$out .= end( $p );
		}
		return $out;
	}

	/** Languages to look in: the given one, or all for ''. */
	private static function langs( $lang ) {
		$all = TraduPress_Roles::allowed_langs();
		return '' === $lang ? $all : array_values( array_intersect( $all, array( $lang ) ) );
	}

	/**
	 * Go through the translations that may have a word (or whose original may).
	 *
	 * @param string   $column 's.source' or 't.translation'.
	 * @param string   $word   The word.
	 * @param string   $lang   Language code, '' for all.
	 * @param callable $each   Gets each row.
	 */
	private static function walk( $column, $word, $lang, $each ) {
		global $wpdb;
		$langs = self::langs( $lang );
		if ( ! $langs || '' === $word ) {
			return;
		}
		$like  = '%' . implode( '%', array_map( array( $wpdb, 'esc_like' ), preg_split( '/\s+/u', $word ) ) ) . '%';
		$where = 's.source' === $column ? 's.source' : 't.translation';
		$after = 0;
		do {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names via %i; the concatenated parts are one of two fixed column names and one %s per language, all values passed to prepare().
			$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT t.id, t.string_id, t.lang, t.translation, t.status, t.engine, s.source FROM %i t JOIN %i s ON s.id = t.string_id WHERE t.id > %d AND ' . $where . ' LIKE %s AND t.lang IN (' . implode( ',', array_fill( 0, count( $langs ), '%s' ) ) . ') ORDER BY t.id ASC LIMIT 1000', array_merge( array( TraduPress_Installer::table( 'translations' ), TraduPress_Installer::table( 'strings' ), $after, $like ), $langs ) ), ARRAY_A );
			foreach ( $rows as $row ) {
				$after = (int) $row['id'];
				$each( $row );
			}
		} while ( 1000 === count( $rows ) );
	}

	/**
	 * The translations in which a word would change.
	 *
	 * @param array $q from, to, lang ('' = all), and optionally term and case: only where the original has this term.
	 * @return array [ how many, the first MAX of them ]
	 */
	public static function find( array $q ) {
		$n    = 0;
		$rows = array();
		if ( '' !== $q['to'] ) {
			self::walk(
				't.translation',
				$q['from'],
				$q['lang'],
				static function ( $row ) use ( $q, &$n, &$rows ) {
					if ( ! self::applies( $row, $q ) ) {
						return;
					}
					$n++;
					if ( $n <= self::MAX ) {
						$rows[] = $row;
					}
				}
			);
		}
		return array( $n, $rows );
	}

	/** Does this translation change? */
	private static function applies( array $row, array $q ) {
		return ( empty( $q['term'] ) || self::has( $row['source'], $q['term'], ! empty( $q['case'] ) ) )
			&& self::change( $row['translation'], $q['from'], $q['to'] ) !== $row['translation'];
	}

	/**
	 * Change the chosen translations. Each keeps its status: one that waits for approval still waits.
	 *
	 * @param array    $q   As for find().
	 * @param string[] $ids Chosen ones as "language:string id".
	 * @return int How many changed.
	 */
	public static function apply( array $q, array $ids ) {
		$store = tradupress()->store;
		$langs = self::langs( $q['lang'] );
		$n     = 0;
		if ( '' === $q['from'] || '' === $q['to'] ) {
			return 0;
		}
		foreach ( array_slice( array_unique( $ids ), 0, self::MAX ) as $key ) {
			list( $lang, $id ) = array_pad( explode( ':', (string) $key, 2 ), 2, '' );
			$string = in_array( $lang, $langs, true ) ? $store->get_string( (int) $id ) : null;
			$row    = $string ? $store->get_translation( (int) $id, $lang ) : null;
			// It may have changed since the list was shown: what counts is the translation it has now.
			if ( ! $row || ! self::applies( array( 'source' => $string['source'] ) + $row, $q ) ) {
				continue;
			}
			if ( true === $store->save( (int) $id, $lang, self::change( $row['translation'], $q['from'], $q['to'] ), (int) $row['status'], $row['engine'], get_current_user_id() ) ) {
				$n++;
			}
		}
		return $n;
	}

	/* ------------------------------------------------------------ after a change of the glossary */

	/**
	 * The glossary was saved: remember, for this user, which entries are new or different.
	 *
	 * @param array $before Entries before.
	 * @param array $after  Entries now.
	 */
	public static function note_glossary( array $before, array $after ) {
		$key = static function ( $e ) {
			return $e['lang'] . '|' . mb_strtolower( $e['term'], 'UTF-8' );
		};
		$old = array();
		foreach ( $before as $e ) {
			$old[ $key( $e ) ] = $e;
		}
		$changed = array();
		foreach ( $after as $e ) {
			$was = isset( $old[ $key( $e ) ] ) ? $old[ $key( $e ) ] : null;
			$to  = self::wanted( $e );
			if ( $was && self::wanted( $was ) === $to ) {
				continue;
			}
			$changed[] = array(
				'term' => $e['term'],
				'case' => ! empty( $e['case'] ),
				'lang' => $e['lang'],
				'from' => $was ? self::wanted( $was ) : '',
				'to'   => $to,
			);
		}
		set_transient( self::SUGGESTED . get_current_user_id(), array_slice( $changed, 0, 20 ), HOUR_IN_SECONDS );
	}

	/** What a glossary entry wants in a translation: its translation, or the term itself when it is never translated. */
	private static function wanted( array $e ) {
		return '' === $e['translation'] ? $e['term'] : $e['translation'];
	}

	/**
	 * Entries of the last saved glossary that some existing translations do not follow yet.
	 *
	 * @return array Entries with 'count'. 'from' is '' when nobody knows which word the translations use now.
	 */
	public static function suggestions() {
		$out  = array();
		$list = get_transient( self::SUGGESTED . get_current_user_id() );
		foreach ( is_array( $list ) ? $list : array() as $q ) {
			if ( '' !== $q['from'] ) {
				list( $q['count'] ) = self::find( $q );
			}
			if ( empty( $q['count'] ) ) {
				$q['from']  = '';
				$q['count'] = self::count_without( $q );
			}
			if ( $q['count'] ) {
				$out[] = $q;
			}
		}
		return $out;
	}

	/** How many translations of text with the term do not have the wanted word. */
	private static function count_without( array $q ) {
		$n = 0;
		self::walk(
			's.source',
			$q['term'],
			$q['lang'],
			static function ( $row ) use ( $q, &$n ) {
				if ( self::has( $row['source'], $q['term'], $q['case'] ) && ! self::has( $row['translation'], $q['to'] ) ) {
					$n++;
				}
			}
		);
		return $n;
	}
}
