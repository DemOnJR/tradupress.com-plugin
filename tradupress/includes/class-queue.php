<?php
/**
 * Background machine translation.
 *
 * - Page views only add rows to the queue; API calls happen in cron / CLI / admin.
 * - One worker at a time (lock) -> no duplicate API calls.
 * - Each (string, language) is queued once (unique key) and never re-sent once translated.
 * - Budget checked before every call; ledger records every call.
 *
 * @package Tradu
 */

defined( 'ABSPATH' ) || exit;

class TraduPress_Queue {

	const BATCH_ITEMS = 40;
	const BATCH_CHARS = 6000;

	/**
	 * Seconds after which a worker's lock counts as abandoned. It must outlast the longest single
	 * engine request (Tradu Cloud: 120 s timeout), because the lock is refreshed before each one.
	 */
	const LOCK_TTL = 300;

	/** Queue priorities: the whole-site backlog, and edits/publishes an admin is waiting for. */
	const PRIORITY_BULK        = 0;
	const PRIORITY_INTERACTIVE = 1;

	/** @var int Until when this worker may sleep to honour the server's pacing (0 = never sleep). */
	private $sleep_until = 0;

	/** @var array Texts that failed in this run, as "lang id" => true. */
	private $tried = array();

	/** @var bool Whether this request holds the queue lock. */
	private $holds_lock = false;

	private $settings;
	private $store;

	public function __construct( TraduPress_Settings $settings, TraduPress_Store $store ) {
		$this->settings = $settings;
		$this->store    = $store;
	}

	public function hooks() {
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) );
		add_action( 'tradupress_cron', array( $this, 'cron' ) );
		add_action( 'tradupress_kick', array( $this, 'cron' ) );
		add_action( 'wp_ajax_nopriv_tradupress_queue_run', array( $this, 'handle_kick' ) );
		add_action( 'wp_ajax_tradupress_queue_run', array( $this, 'handle_kick' ) );
		add_action( 'tradupress_daily', array( __CLASS__, 'daily' ) );
		add_action( 'admin_init', array( $this, 'maybe_run_overdue' ) );
		add_action(
			'init',
			static function () {
				if ( ! wp_next_scheduled( 'tradupress_cron' ) ) {
					wp_schedule_event( time() + 60, 'tradupress_minute', 'tradupress_cron' );
				}
				if ( ! wp_next_scheduled( 'tradupress_daily' ) ) {
					wp_schedule_event( time() + 3600, 'daily', 'tradupress_daily' );
				}
			}
		);
	}

	/**
	 * Fallback when WP-Cron cannot run (loopback blocked, DISABLE_WP_CRON without a system cron):
	 * an admin page view works through a short slice of the queue after the page is sent.
	 */
	public function maybe_run_overdue() {
		if ( ! current_user_can( 'manage_options' ) || wp_doing_ajax() || ! $this->store->queue_count() ) {
			return;
		}
		$last = (int) get_option( 'tradupress_queue_last_run', 0 );
		if ( time() - $last < 120 ) {
			return;
		}
		update_option( 'tradupress_queue_last_run', time(), false );
		add_action(
			'shutdown',
			function () {
				if ( function_exists( 'fastcgi_finish_request' ) ) {
					fastcgi_finish_request();
				}
				$this->process( 8 );
			}
		);
	}

	public static function schedules( $s ) {
		$s['tradupress_minute'] = array(
			'interval' => 60,
			'display'  => 'Tradu (every minute)',
		);
		return $s;
	}

	public function cron() {
		if ( get_option( 'tradupress_flush_rewrite' ) ) {
			delete_option( 'tradupress_flush_rewrite' );
		}
		update_option( 'tradupress_queue_last_run', time(), false );
		self::check_skipped_languages();
		TraduPress_Translator::drop_old_generations();
		$this->process( 25 );
	}

	/** Text set aside because the Cloud does not cover its language yet: ask again, at most hourly. */
	private static function check_skipped_languages() {
		global $wpdb;
		if ( get_transient( 'tradupress_cloud_lang_check' ) ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		if ( ! $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM %i WHERE state = 'skipped' LIMIT 1", TraduPress_Installer::table( 'queue' ) ) ) ) {
			return;
		}
		set_transient( 'tradupress_cloud_lang_check', 1, HOUR_IN_SECONDS );
		$engine = TraduPress_Engines::get();
		if ( $engine instanceof TraduPress_Engine_Cloud && $engine->ready() ) {
			$engine->status( true ); // Notes the languages and re-queues what is covered now.
		}
	}

	/** Set aside a language's queued text: not failed, not retried, until the Cloud covers it. */
	public static function skip_lang( $lang ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET state = 'skipped' WHERE state = 'pending' AND lang = %s", TraduPress_Installer::table( 'queue' ), $lang ) );
	}

	/** Back to the queue: set-aside text whose language the Cloud covers now. */
	public static function revive_skipped() {
		global $wpdb;
		$q = TraduPress_Installer::table( 'queue' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT lang FROM %i WHERE state = 'skipped'", $q ) ) as $lang ) {
			if ( TraduPress_Engine_Cloud::supports( $lang ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
				$wpdb->query( $wpdb->prepare( "UPDATE %i SET state = 'pending' WHERE state = 'skipped' AND lang = %s", $q, $lang ) );
			}
		}
	}

	public static function daily() {
		tradupress()->store->gc();
		TraduPress_Translator::gc_cache();
	}

	/** Hourly cap on newly discovered strings (stops crawlers inflating the database). */
	public static function rate_ok( $n ) {
		$limit = (int) tradupress()->settings->get( 'discovery_per_hour', 3000 );
		if ( $limit <= 0 ) {
			return true;
		}
		$hour = gmdate( 'YmdH' );
		$r    = get_option( 'tradupress_rate', array() );
		if ( ! is_array( $r ) || ! isset( $r['h'] ) || $r['h'] !== $hour ) {
			$r = array(
				'h' => $hour,
				'n' => 0,
			);
		}
		if ( $r['n'] + $n > $limit ) {
			return false;
		}
		$r['n'] += $n;
		update_option( 'tradupress_rate', $r, false );
		return true;
	}

	/** At most this many interactive changes per 10 minutes per site; more is treated as bulk. */
	const INTERACTIVE_PER_10_MIN = 30;

	/**
	 * Priority for content that just changed: interactive only when a person made the change in a
	 * normal request, and only a few at a time. Imports, WP-CLI, cron and mass edits are bulk, so
	 * they follow the server's pacing like the whole-site backlog.
	 */
	public static function change_priority() {
		$person = ! ( defined( 'WP_CLI' ) && WP_CLI ) && ! wp_doing_cron() && ! defined( 'WP_IMPORTING' ) && is_user_logged_in();
		return self::priority_for_change( $person );
	}

	/** @param bool $by_person Whether a signed-in person made the change in a normal request. */
	public static function priority_for_change( $by_person ) {
		if ( ! $by_person ) {
			return self::PRIORITY_BULK;
		}
		// Counted once per changed post (the content watcher asks once per post).
		$slot = 'tradupress_interactive_' . (int) floor( time() / 600 );
		$n    = (int) get_transient( $slot ) + 1;
		set_transient( $slot, $n, 600 );
		return $n <= self::INTERACTIVE_PER_10_MIN ? self::PRIORITY_INTERACTIVE : self::PRIORITY_BULK;
	}

	/**
	 * Someone is waiting (a post was just published or edited): run the queue now instead of at
	 * the next minute's cron. After the page is sent, a non-blocking loopback starts a worker
	 * (WP-Cron itself refuses to start again within 60 s); a one-off cron event is the fallback
	 * for hosts that block loopbacks. The queue lock still allows only one worker.
	 */
	public static function kick() {
		static $done = false;
		if ( $done || wp_doing_cron() ) {
			return;
		}
		$done = true;
		if ( ! wp_next_scheduled( 'tradupress_kick' ) ) {
			wp_schedule_single_event( time() + 30, 'tradupress_kick' );
		}
		add_action( 'shutdown', array( __CLASS__, 'loopback' ) );
	}

	public static function loopback() {
		$token = (string) get_option( 'tradupress_worker_token', '' );
		if ( '' === $token ) {
			$token = wp_generate_password( 32, false );
			update_option( 'tradupress_worker_token', $token, false );
		}
		wp_remote_post(
			admin_url( 'admin-ajax.php' ),
			array(
				'timeout'   => 0.01,
				'blocking'  => false,
				'cookies'   => array(),
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core's own loopback filter (as in spawn_cron()).
				'body'      => array(
					'action' => 'tradupress_queue_run',
					'token'  => $token,
				),
			)
		);
	}

	public function handle_kick() {
		$token = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- authenticated by the worker's secret token instead.
		$want  = (string) get_option( 'tradupress_worker_token', '' );
		if ( '' === $want || '' === $token || ! hash_equals( $want, $token ) ) {
			wp_die( '', '', array( 'response' => 403 ) );
		}
		ignore_user_abort( true );
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 180 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- background worker request.
		}
		$this->process( 25 );
		wp_die( '', '', array( 'response' => 200 ) );
	}

	/**
	 * Queue strings (hash => id) that lack a translation in auto-translate languages.
	 *
	 * @param int[]    $ids      hash => string id.
	 * @param int      $priority PRIORITY_*.
	 * @param string[] $skip     Languages the page is left out of: its text is not sent for them.
	 */
	public function enqueue_missing( array $ids, $priority = self::PRIORITY_BULK, array $skip = array() ) {
		if ( ! $ids ) {
			return;
		}
		foreach ( $this->settings->extra_langs() as $lang ) {
			if ( ! $this->settings->is_auto_lang( $lang ) || in_array( $lang, $skip, true ) ) {
				continue;
			}
			$found = $this->store->lookup( array_keys( $ids ), $lang );
			$todo  = array();
			foreach ( $found as $row ) {
				if ( null === $row['translation'] ) {
					$todo[] = $row['id'];
				}
			}
			if ( $todo ) {
				$this->store->enqueue( $todo, $lang, array(), $priority );
				if ( $priority >= self::PRIORITY_INTERACTIVE ) {
					self::kick();
				}
			}
		}
	}

	private function lock() {
		$lock = (int) get_option( 'tradupress_queue_lock', 0 );
		if ( $lock && time() - $lock < self::LOCK_TTL ) {
			return false;
		}
		delete_option( 'tradupress_queue_lock' );
		$this->holds_lock = add_option( 'tradupress_queue_lock', time(), '', 'no' );
		return $this->holds_lock;
	}

	/** Keep the lock fresh while we work, so another worker never takes it over mid-run. */
	private function touch_lock() {
		if ( $this->holds_lock ) {
			update_option( 'tradupress_queue_lock', time(), false );
		}
	}

	private function unlock() {
		$this->holds_lock = false;
		delete_option( 'tradupress_queue_lock' );
	}

	/**
	 * Work through the queue.
	 *
	 * @param int $seconds Time budget.
	 * @return array stats
	 */
	public function process( $seconds = 20, $only_lang = '', $may_sleep = false ) {
		$stats = array(
			'translated' => 0,
			'failed'     => 0,
			'chars'      => 0,
			'stopped'    => '',
		);
		$engine = TraduPress_Engines::get();
		if ( ! $engine || ! $engine->ready() ) {
			$stats['stopped'] = 'no_engine';
			return $stats;
		}
		if ( ! $this->lock() ) {
			$stats['stopped'] = 'locked';
			return $stats;
		}
		TraduPress_Page_Caches::in_background();
		$start             = time();
		$this->sleep_until = $may_sleep ? $start + $seconds : 0;
		$this->tried       = array();
		try {
			while ( time() - $start < $seconds ) {
				$rows = $this->next_rows( $only_lang );
				if ( ! $rows ) {
					break;
				}
				$this->touch_lock();
				$res = $this->run_rows( $engine, $rows );
				if ( is_wp_error( $res ) && 'tradupress_cloud_language' === $res->get_error_code() ) {
					continue; // That language's rows are set aside now; go on with the others.
				}
				if ( is_wp_error( $res ) ) {
					$stats['stopped'] = 'tradupress_pacing' === $res->get_error_code() ? 'tradupress_pacing' : $res->get_error_message();
					break;
				}
				$stats['translated'] += $res['translated'];
				$stats['failed']     += $res['failed'];
				$stats['chars']      += $res['chars'];
			}
		} finally {
			$this->sleep_until = 0;
			$this->unlock();
		}
		$wait = TraduPress_Pacing::wait();
		if ( $wait && 'tradupress_pacing' === $stats['stopped'] ) {
			$stats['wait'] = $wait;
		}
		return $stats;
	}

	/** One attempt per run: a text that failed is tried again later, so a short trouble does not use up its attempts. */
	private function not_tried( array $row ) {
		return ! isset( $this->tried[ $row['lang'] . ' ' . $row['string_id'] ] );
	}

	/**
	 * The next texts to translate: one language, one priority, and those that failed before after
	 * the others. A language in which only texts tried in this run are left does not hold up the rest.
	 */
	private function next_rows( $only_lang = '' ) {
		global $wpdb;
		$q = TraduPress_Installer::table( 'queue' );
		// Interactive work first; the whole-site backlog only while it is not paused.
		$min_prio = TraduPress_Site_Job::bulk_paused() ? self::PRIORITY_INTERACTIVE : self::PRIORITY_BULK;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a custom table, read or changed with a prepared statement.
		$groups = $wpdb->get_results( $wpdb->prepare( "SELECT lang, priority FROM %i WHERE state = 'pending' AND priority >= %d AND ( %s = '' OR lang = %s ) GROUP BY lang, priority ORDER BY priority DESC, MIN(attempts) ASC, MIN(id) ASC", $q, $min_prio, (string) $only_lang, (string) $only_lang ), ARRAY_A );
		foreach ( (array) $groups as $g ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a custom table, read or changed with a prepared statement.
			$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE state = 'pending' AND lang = %s AND priority = %d ORDER BY attempts ASC, id ASC LIMIT %d", $q, $g['lang'], (int) $g['priority'], self::BATCH_ITEMS * 2 + count( $this->tried ) ), ARRAY_A );
			$rows = array_slice( array_filter( $rows, array( $this, 'not_tried' ) ), 0, self::BATCH_ITEMS * 2 );
			if ( $rows ) {
				return $rows;
			}
		}
		return array();
	}

	/**
	 * Translate queue rows of one language (in API-sized batches).
	 *
	 * @return array|WP_Error
	 */
	private function run_rows( TraduPress_Engine $engine, array $rows ) {
		$rows    = array_values( $rows );
		$lang    = $rows[0]['lang'];
		$engine->set_priority( isset( $rows[0]['priority'] ) && (int) $rows[0]['priority'] >= self::PRIORITY_INTERACTIVE ? 'interactive' : 'bulk' );
		$ids     = array_map( 'intval', wp_list_pluck( $rows, 'string_id' ) );
		$prev    = array();
		foreach ( $rows as $r ) {
			if ( (int) $r['prev_string_id'] ) {
				$prev[ (int) $r['string_id'] ] = (int) $r['prev_string_id'];
			}
		}
		$res = $this->translate_ids( $ids, $lang, $engine, $prev, self::BATCH_ITEMS );
		return $res;
	}

	/**
	 * Translate string ids now (used by queue, bulk actions, editor, CLI).
	 *
	 * @param int[] $ids
	 * @param array $prev new_id => old_id (edited sentences: send previous translation as context).
	 * @param int   $max_items At most this many strings.
	 * @param bool  $redo A person asked for these strings: also translate again the ones that have a
	 *                    translation (never a reviewed one). It is only replaced by a usable answer.
	 * @param bool  $reviewed With $redo: also translate reviewed ones again. The person was asked, and
	 *                    the replaced text stays in the history.
	 * @return array|WP_Error stats
	 */
	public function translate_ids( array $ids, $lang, ?TraduPress_Engine $engine = null, array $prev = array(), $max_items = 1000, $redo = false, $reviewed = false ) {
		$engine = $engine ? $engine : TraduPress_Engines::get();
		if ( ! $engine || ! $engine->ready() ) {
			return new WP_Error( 'tradupress_no_engine', __( 'Automatic translation is off. Connect Tradu Cloud in Settings → Automatic translation.', 'tradu' ) );
		}
		if ( $engine instanceof TraduPress_Engine_Cloud && ! TraduPress_Engine_Cloud::supports( $lang ) ) {
			self::skip_lang( $lang ); // Known not covered yet: do not even ask.
			return new WP_Error( 'tradupress_cloud_language', TraduPress_Engine_Cloud::unsupported_message( $lang ) );
		}
		$stats   = array(
			'translated' => 0,
			'failed'     => 0,
			'chars'      => 0,
		);
		$strings = $this->store->get_strings( array_slice( $ids, 0, $max_items ) );

		// Skip strings that got a non-fuzzy translation meanwhile (never pay twice).
		$items    = array();
		$limit    = $engine->max_item_chars();
		$too_long = null;
		$review   = TraduPress_Translator::review_required( $lang );
		foreach ( $strings as $id => $s ) {
			$t        = $this->store->get_translation( $id, $lang );
			$approved = $t && TraduPress_Store::REVIEWED === (int) $t['status'];
			if ( $t && TraduPress_Store::FUZZY !== (int) $t['status'] && ( ! $redo || ( $approved && ! $reviewed ) ) ) {
				$this->store->dequeue( $id, $lang );
				continue;
			}
			if ( $t && $review && ! $redo && ! TraduPress_Store::is_draft( $t['status'], $t['engine'] ) ) {
				// The approved translation of the sentence before it was edited: visitors see it. A new
				// one would wait for approval, and visitors would see the original text meanwhile.
				$this->store->dequeue( $id, $lang );
				continue;
			}
			$length = mb_strlen( $s['source'], 'UTF-8' );
			if ( $limit && $length > $limit ) {
				// The engine would refuse it, and every other text of the same request with it.
				$too_long = new WP_Error(
					'tradupress_too_long',
					sprintf(
						/* translators: 1: number of characters of the text 2: highest possible number of characters */
						__( 'This text is too long for automatic translation: it has %1$s characters, the limit is %2$s. Translate it by hand, or split it into shorter paragraphs.', 'tradu' ),
						number_format_i18n( $length ),
						number_format_i18n( $limit )
					)
				);
				$this->failed_attempt( $id, $lang, $too_long->get_error_message(), 3 ); // Trying again would not help.
				$stats['failed']++;
				continue;
			}
			$item = array(
				'id'   => $id,
				'text' => $s['source'],
				'redo' => (bool) $redo,
				'keep' => $redo && $t, // Has a translation that only a usable answer may replace.
				'same' => $approved ? $t['translation'] : null,
			);
			if ( isset( $prev[ $id ] ) && $engine->supports_revisions() ) {
				$ps = $this->store->get_string( $prev[ $id ] );
				$pt = $this->store->get_translation( $prev[ $id ], $lang );
				if ( $ps && $pt ) {
					$item['prev_source']      = $ps['source'];
					$item['prev_translation'] = $pt['translation'];
				}
			}
			$items[] = $item;
		}
		if ( $too_long && $redo && ! $items ) {
			return $too_long; // A person asked for this text: tell them why it stays as it is.
		}

		// Batches by item count and characters, as the engine asks (the Cloud sizes them by speed).
		list( $max_n, $max_chars ) = $engine->batch_limits();
		$batches = array();
		$cur     = array();
		$chars   = 0;
		foreach ( $items as $it ) {
			$len = mb_strlen( $it['text'], 'UTF-8' ) + ( isset( $it['prev_translation'] ) ? mb_strlen( $it['prev_source'] . $it['prev_translation'], 'UTF-8' ) : 0 );
			if ( $cur && ( count( $cur ) >= $max_n || $chars + $len > $max_chars ) ) {
				$batches[] = array( $cur, $chars );
				$cur       = array();
				$chars     = 0;
			}
			$cur[]  = $it;
			$chars += $len;
		}
		if ( $cur ) {
			$batches[] = array( $cur, $chars );
		}

		$from = $this->settings->default_lang();
		foreach ( $batches as $b ) {
			$res = $this->run_batch( $engine, $b[0], $from, $lang, $stats, 0 );
			if ( is_wp_error( $res ) ) {
				return $stats['translated'] ? $stats : $res;
			}
		}
		return $stats;
	}

	/**
	 * Bulk requests wait for the server's pacing. Sleeps when the wait fits in this worker's time
	 * budget (whole-site job ticks), otherwise stops and lets a later run continue.
	 *
	 * @return true|WP_Error
	 */
	private function pacing_gate( TraduPress_Engine $engine ) {
		if ( ! $engine->paced() ) {
			return true;
		}
		$wait = TraduPress_Pacing::wait( 'interactive' === $engine->priority() );
		if ( ! $wait ) {
			return true;
		}
		if ( $this->sleep_until && time() + $wait <= $this->sleep_until ) {
			$this->touch_lock();
			sleep( $wait );
			$this->touch_lock();
			return true;
		}
		return new WP_Error( 'tradupress_pacing', __( 'Waiting before the next background request, as Tradu Cloud asked.', 'tradu' ) );
	}

	/** Characters an item costs to send (source + revision context). */
	private static function item_chars( array $it ) {
		return mb_strlen( $it['text'], 'UTF-8' ) + ( isset( $it['prev_translation'] ) ? mb_strlen( $it['prev_source'] . $it['prev_translation'], 'UTF-8' ) : 0 );
	}

	/** Same placeholders (as a multiset) in source and translation? */
	public static function placeholders_ok( $source, $translation ) {
		$a = TraduPress_Html::placeholders( $source );
		$b = TraduPress_Html::placeholders( $translation );
		sort( $a );
		sort( $b );
		return $a === $b;
	}

	/**
	 * Send one batch. Real engines (especially small LLMs) sometimes return the wrong
	 * number of items or drop inline markup, so:
	 *  - a count mismatch splits the batch in halves and retries (each half budget-checked);
	 *  - an item that lost placeholders is retried alone once; if still wrong it is saved
	 *    as "Needs review" (never silently published as a finished translation);
	 *  - every call that got an answer is recorded as billed - the provider charged for it.
	 *
	 * @return true|WP_Error WP_Error only for budget stop / transport errors.
	 */
	private function run_batch( TraduPress_Engine $engine, array $batch, $from, $lang, array &$stats, $depth ) {
		global $wpdb;
		$q = TraduPress_Installer::table( 'queue' );
		if ( 'bulk' === $engine->priority() ) {
			// The admin may pause or stop the backlog from another request while this round runs.
			if ( TraduPress_Site_Job::bulk_paused() ) {
				return new WP_Error( 'tradupress_pacing', __( 'The whole-site translation is paused.', 'tradu' ) );
			}
			$ids  = array_map( 'intval', wp_list_pluck( $batch, 'id' ) );
			if ( ! $ids ) {
				return true;
			}
			$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name via %i; the concatenated part is only %d placeholders (one per id), all values passed to prepare().
			$live = array_flip( array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT string_id FROM %i WHERE lang = %s AND state = %s AND string_id IN (' . $placeholders . ')', array_merge( array( $q, $lang, 'pending' ), $ids ) ) ) ) );
			$batch = array_values(
				array_filter(
					$batch,
					function ( $it ) use ( $live ) {
						return isset( $live[ (int) $it['id'] ] );
					}
				)
			);
			if ( ! $batch ) {
				return true; // Stopped (backlog cleared) or done elsewhere: nothing to send.
			}
		}
		if ( $engine->out_of_time() ) {
			return new WP_Error( 'tradupress_time', 'No time left to wait for the translation.' ); // Never shown: see TraduPress_Email::resolve().
		}
		$chars = 0;
		foreach ( $batch as $it ) {
			$chars += self::item_chars( $it );
		}
		$ok = TraduPress_Budget::can_spend( $chars );
		if ( is_wp_error( $ok ) ) {
			TraduPress_Log::error( $ok->get_error_message() );
			update_option( 'tradupress_budget_hit', time(), false );
			return $ok;
		}
		$bh = md5( $engine->id() . '|' . $lang . '|' . implode( ',', wp_list_pluck( $batch, 'id' ) ) . '|' . $depth );
		if ( 0 === $depth && empty( $batch[0]['redo'] ) && TraduPress_Budget::is_duplicate( $bh ) ) {
			// Already paid for this exact batch: never send it again (unless a person asks for it).
			foreach ( $batch as $it ) {
				$this->store->dequeue( $it['id'], $lang );
			}
			return true;
		}
		$paced = $this->pacing_gate( $engine );
		if ( is_wp_error( $paced ) ) {
			return $paced; // Not sent, nothing billed, nothing failed: the rows stay queued.
		}
		$this->touch_lock();
		$result = $engine->translate( $batch, $from, $lang );
		$parse  = is_wp_error( $result ) && 'tradupress_engine_parse' === $result->get_error_code();
		$billed = ! is_wp_error( $result ) || $parse;
		// A call that did not bring every translation is logged without its hash, so a later retry is not mistaken for a duplicate.
		TraduPress_Budget::record( $engine->id(), $lang, $chars, count( $batch ), self::complete( $batch, $result ) ? $bh : '', $billed );
		if ( $billed ) {
			$stats['chars'] += $chars;
		}

		if ( $parse && count( $batch ) > 1 && $depth < 4 ) {
			TraduPress_Log::info( $result->get_error_message() . ' — retrying in smaller batches.' );
			$half = (int) ceil( count( $batch ) / 2 );
			foreach ( array( array_slice( $batch, 0, $half ), array_slice( $batch, $half ) ) as $part ) {
				$r = $this->run_batch( $engine, $part, $from, $lang, $stats, $depth + 1 );
				if ( is_wp_error( $r ) ) {
					return $r;
				}
			}
			return true;
		}
		if ( is_wp_error( $result ) && 'tradupress_cloud_language' === $result->get_error_code() ) {
			// Not an outage: no pause, no failed attempts. The language's rows wait until it is covered.
			self::skip_lang( $lang );
			TraduPress_Log::info( $result->get_error_message() );
			return $result;
		}
		if ( is_wp_error( $result ) && in_array( $result->get_error_code(), TraduPress_Engine_Cloud::PAUSE_CODES, true ) ) {
			// Quota used up, not connected, rate-limited or service down: pause, keep every item queued
			// as it is (no failed attempts), and resume on a later run.
			TraduPress_Log::info( $result->get_error_message() );
			return $result;
		}
		if ( is_wp_error( $result ) ) {
			TraduPress_Log::error( $result->get_error_message() );
			foreach ( $batch as $it ) {
				$this->no_answer( $engine, $it, $lang, $result->get_error_message(), $stats );
			}
			return $parse ? true : $result;
		}

		$flags = $engine->item_flags();
		$retry = array();
		foreach ( $batch as $i => $it ) {
			$text = isset( $result[ $i ] ) ? (string) $result[ $i ] : '';
			if ( '' === trim( $text ) ) {
				$this->no_answer( $engine, $it, $lang, __( 'The translation service sent no translation for this text.', 'tradu' ), $stats );
				continue;
			}
			if ( ! self::placeholders_ok( $it['text'], $text ) ) {
				if ( empty( $it['retried'] ) ) {
					$it['retried'] = true;
					$it['last']    = $text;
					$retry[]       = $it;
					continue;
				}
				if ( ! empty( $it['keep'] ) ) {
					$stats['failed']++; // The translation it has is better than a broken one.
					continue;
				}
				// Second miss: keep it, but a human must look at it.
				$this->store->save( $it['id'], $lang, $text, TraduPress_Store::FUZZY, $engine->id() );
				$this->store->dequeue( $it['id'], $lang );
				$stats['translated']++;
				$stats['review'] = ( isset( $stats['review'] ) ? $stats['review'] : 0 ) + 1;
				continue;
			}
			if ( isset( $it['same'] ) && TraduPress_Store::clean_text( $text ) === $it['same'] ) {
				$this->store->dequeue( $it['id'], $lang );
				continue; // The approved text came back: it stays approved.
			}
			$review = isset( $flags[ $i ] ) && 'review' === $flags[ $i ];
			$this->store->save( $it['id'], $lang, $text, $review ? TraduPress_Store::FUZZY : TraduPress_Store::MACHINE, $engine->id() );
			$this->store->dequeue( $it['id'], $lang );
			$stats['translated']++;
			if ( $review ) {
				// The engine flagged it: keep it for a person to check instead of publishing it as final.
				$stats['review'] = ( isset( $stats['review'] ) ? $stats['review'] : 0 ) + 1;
			}
		}
		foreach ( $retry as $it ) {
			$r = $this->run_batch( $engine, array( $it ), $from, $lang, $stats, $depth + 1 );
			if ( is_wp_error( $r ) ) {
				return $r;
			}
		}
		return true;
	}

	/**
	 * Did every text of the batch get a translation that can be used as it is?
	 *
	 * @param array          $batch
	 * @param array|WP_Error $result
	 */
	private static function complete( array $batch, $result ) {
		if ( is_wp_error( $result ) ) {
			return false;
		}
		foreach ( $batch as $i => $it ) {
			$text = isset( $result[ $i ] ) ? (string) $result[ $i ] : '';
			if ( '' === trim( $text ) || ! self::placeholders_ok( $it['text'], $text ) ) {
				return false;
			}
		}
		return true;
	}

	/** The engine gave no translation for this text: keep its first answer if there is one, or count a failed attempt. */
	private function no_answer( TraduPress_Engine $engine, array $it, $lang, $reason, array &$stats ) {
		if ( ! empty( $it['last'] ) && empty( $it['keep'] ) ) {
			// The retry failed, but the first answer exists: keep it for review.
			$this->store->save( $it['id'], $lang, $it['last'], TraduPress_Store::FUZZY, $engine->id() );
			$this->store->dequeue( $it['id'], $lang );
			$stats['translated']++;
			return;
		}
		$this->failed_attempt( $it['id'], $lang, $reason );
		$stats['failed']++;
	}

	/** After three failed attempts a queued text is set aside: the list of texts shows it with the reason. */
	private function failed_attempt( $id, $lang, $reason, $attempts = 1 ) {
		global $wpdb;
		$this->tried[ $lang . ' ' . $id ] = true;
		// A row that failed for good counts its week until the next chance from now (see enqueue()).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a custom table, read or changed with a prepared statement.
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET attempts = LEAST(attempts + %d, 9), last_error = %s, state = IF(attempts >= 3, 'failed', 'pending'), created = IF(state = 'failed', %s, created) WHERE string_id = %d AND lang = %s", TraduPress_Installer::table( 'queue' ), $attempts, mb_substr( $reason, 0, 250, 'UTF-8' ), current_time( 'mysql', true ), $id, $lang ) );
	}

	/** Queue every untranslated string of a language, for a person (WP-CLI). */
	public function enqueue_all( $lang ) {
		$n     = 0;
		$after = 0;
		do {
			$ids = $this->store->untranslated_ids( $lang, 2000, $after );
			if ( ! $ids ) {
				break;
			}
			$this->store->enqueue( $ids, $lang, array(), self::PRIORITY_BULK, true );
			$n    += count( $ids );
			$after = max( $ids );
		} while ( count( $ids ) === 2000 );
		return $n;
	}

	/**
	 * What translating a language would send. Only counts: nothing is queued or sent.
	 *
	 * @param string $lang Language code.
	 * @param bool   $all  Also count untranslated text that is not queued yet (what enqueue_all() would add).
	 * @return int[] array( texts, characters )
	 */
	public function estimate( $lang, $all = false ) {
		global $wpdb;
		$args = array(
			TraduPress_Installer::table( 'strings' ),
			TraduPress_Installer::table( 'translations' ),
			$lang,
			TraduPress_Installer::table( 'queue' ),
			$lang,
			'pending',
			$all ? 1 : 0,
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders ,PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own tables; TO_SEND is a constant with placeholders, all values passed to prepare().
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT COUNT(*) AS n, COALESCE(SUM(CHAR_LENGTH(s.source)),0) AS chars FROM %i s LEFT JOIN %i t ON t.string_id = s.id AND t.lang = %s LEFT JOIN %i q ON q.string_id = s.id AND q.lang = %s AND q.state = %s WHERE q.id IS NOT NULL OR ( %d = 1 AND t.id IS NULL AND ' . TraduPress_Store::TO_SEND . ' )', array_merge( $args, $this->store->to_send_args( $lang ) ) ), ARRAY_A );
		return $row ? array( (int) $row['n'], (int) $row['chars'] ) : array( 0, 0 );
	}

	public function retry_failed() {
		global $wpdb;
		$q = TraduPress_Installer::table( 'queue' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a custom table, read or changed with a prepared statement.
		return (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET state = 'pending', attempts = 0 WHERE state = 'failed'", $q ) );
	}
}
