<?php
namespace Lumen\Modules\Database;

use Lumen\Support\Options;

defined( 'ABSPATH' ) || exit;

// Database cleanup requires fresh table counts and batched DELETE/OPTIMIZE operations.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * Database optimization: scanning, batch cleanup in the background (WP-Cron), schedule.
 */
final class Optimizer {

	public const ITEMS = [
		'post_revisions', 'post_auto_drafts', 'trashed_posts', 'spam_comments',
		'trashed_comments', 'expired_transients', 'all_transients',
		'orphan_postmeta', 'orphan_commentmeta', 'orphan_termmeta', 'oembed_postmeta',
		'as_finished', 'wc_sessions', 'tables',
	];

	/** Auto-drafts younger than this are left alone (core does the same): they may be open in an editor right now. */
	private const AUTO_DRAFT_MIN_AGE_DAYS = 7;

	/** Transient rows that must survive "delete all transients": cron lock and this plugin's own transients. */
	private const KEEP_TRANSIENTS = [ '_transient_doing_cron', '_transient_timeout_doing_cron' ];

	/** OPTIMIZE TABLE is only worth running when a table has at least this much reclaimable space (bytes). */
	private const MIN_OVERHEAD = 1048576;

	private const LOCK_TTL  = 120;
	private const SQL_BATCH = 500;

	private const JOB   = 'lumen_db_job';
	private const LAST  = 'lumen_db_last';
	private const BATCH = 100;

	public function boot(): void {
		add_filter( 'cron_schedules', static function ( $schedules ) {
			// Prefixed key: a generic "monthly" registered by another plugin would silently override this interval.
			$schedules['lumen_monthly'] = [ 'interval' => 30 * DAY_IN_SECONDS, 'display' => __( 'Once a month', 'piv-all-in-one-optimizer-speed' ) ];
			return $schedules;
		} );
		add_action( 'init', [ self::class, 'sync_schedule' ] );
		add_action( 'lumen_db_scheduled', [ $this, 'run_scheduled' ] );
		add_action( 'lumen_db_tick', [ self::class, 'tick' ] );
		add_action( 'lumen_settings_saved', static function ( $tab ) {
			if ( $tab === 'database' ) {
				wp_clear_scheduled_hook( 'lumen_db_scheduled' );
				self::sync_schedule();
			}
		} );

		if ( is_admin() && wp_doing_ajax() ) {
			add_action( 'wp_ajax_lumen_db_scan', [ $this, 'ajax_scan' ] );
			add_action( 'wp_ajax_lumen_db_optimize', [ $this, 'ajax_optimize' ] );
			add_action( 'wp_ajax_lumen_db_cancel', [ $this, 'ajax_cancel' ] );
			add_action( 'wp_ajax_lumen_db_status', [ $this, 'ajax_status' ] );
		}
	}

	/* ---------- Schedule ---------- */

	public static function sync_schedule(): void {
		$wanted = (string) Options::get( 'database', 'optimize_schedule', '' );
		if ( ! in_array( $wanted, [ 'daily', 'weekly', 'monthly' ], true ) ) {
			wp_clear_scheduled_hook( 'lumen_db_scheduled' );
			return;
		}
		$recurrence = $wanted === 'monthly' ? 'lumen_monthly' : $wanted;
		if ( wp_next_scheduled( 'lumen_db_scheduled' ) && wp_get_schedule( 'lumen_db_scheduled' ) === $recurrence ) {
			return;
		}
		wp_clear_scheduled_hook( 'lumen_db_scheduled' );
		wp_schedule_event( time() + HOUR_IN_SECONDS, $recurrence, 'lumen_db_scheduled' );
	}

	public function run_scheduled(): void {
		$items = array_values( array_filter( self::ITEMS, static fn( $i ) => Options::is_on( 'database', $i ) ) );
		// "All transients" also removes active transients that other plugins use to keep state; running it
		// unattended on a schedule is opt-in via the filter. Manual runs from the screen are unaffected.
		if ( ! apply_filters( 'lumen_db_scheduled_all_transients', false ) ) {
			$items = array_values( array_diff( $items, [ 'all_transients' ] ) );
		}
		if ( $items ) {
			self::start( $items );
		}
	}

	/* ---------- AJAX ---------- */

	private function guard(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( 'You do not have permission to do this.', 'piv-all-in-one-optimizer-speed' ) ], 403 );
		}
	}

	public function ajax_scan(): void {
		check_ajax_referer( 'lumen_admin', 'nonce' );
		$this->guard();
		wp_send_json_success( [ 'message' => __( 'Scan finished.', 'piv-all-in-one-optimizer-speed' ), 'data' => self::scan() ] );
	}

	public function ajax_optimize(): void {
		check_ajax_referer( 'lumen_admin', 'nonce' );
		$this->guard();
		// json_decode() only parses the JSON; the actual sanitization is the array_intersect() below,
		// which keeps nothing that is not literally one of the fixed self::ITEMS whitelist values.
		$posted = isset( $_POST['items'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['items'] ) ) : '[]';
		$raw    = json_decode( $posted, true );
		$items  = array_values( array_intersect( self::ITEMS, is_array( $raw ) ? array_map( 'sanitize_key', array_map( 'strval', $raw ) ) : [] ) );
		if ( ! $items ) {
			wp_send_json_error( [ 'message' => __( 'No items selected for optimization.', 'piv-all-in-one-optimizer-speed' ) ] );
		}
		if ( get_option( self::JOB ) ) {
			wp_send_json_error( [ 'message' => __( 'Optimization is already running.', 'piv-all-in-one-optimizer-speed' ) ] );
		}
		self::start( $items );
		self::tick();
		wp_send_json_success( [ 'message' => __( 'Optimization started.', 'piv-all-in-one-optimizer-speed' ), 'status' => self::status() ] );
	}

	public function ajax_cancel(): void {
		check_ajax_referer( 'lumen_admin', 'nonce' );
		$this->guard();
		delete_option( self::JOB );
		wp_clear_scheduled_hook( 'lumen_db_tick' );
		wp_send_json_success( [ 'message' => __( 'Optimization cancelled.', 'piv-all-in-one-optimizer-speed' ), 'status' => self::status() ] );
	}

	public function ajax_status(): void {
		check_ajax_referer( 'lumen_admin', 'nonce' );
		$this->guard();
		if ( get_option( self::JOB ) ) {
			self::tick(); // while the page is open, we nudge the queue without waiting for WP-Cron
		}
		wp_send_json_success( [ 'status' => self::status() ] );
	}

	/* ---------- Scanning ---------- */

	/** Cut-off for auto-drafts: same rule as WordPress core's wp_delete_auto_drafts(). */
	private static function auto_draft_sql(): string {
		return 'post_status = \'auto-draft\' AND post_date < DATE_SUB( NOW(), INTERVAL ' . (int) self::AUTO_DRAFT_MIN_AGE_DAYS . ' DAY )';
	}

	/**
	 * WHERE clause selecting revisions to delete, honouring "keep the newest N per post"
	 * and "only older than X days" (0 = no limit).
	 */
	private static function revisions_where(): string {
		global $wpdb;
		$keep = max( 0, (int) Options::get( 'database', 'revisions_keep', 0 ) );
		$days = max( 0, (int) Options::get( 'database', 'revisions_days', 0 ) );
		$sql  = "r.post_type = 'revision'";
		if ( $days > 0 ) {
			$sql .= $wpdb->prepare( ' AND r.post_modified_gmt < %s', gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) );
		}
		if ( $keep > 0 ) {
			// Delete a revision only if at least $keep newer revisions of the same post exist.
			$sql .= $wpdb->prepare(
				" AND ( SELECT COUNT(*) FROM {$wpdb->posts} r2 WHERE r2.post_type = 'revision' AND r2.post_parent = r.post_parent AND ( r2.post_date > r.post_date OR ( r2.post_date = r.post_date AND r2.ID > r.ID ) ) ) >= %d",
				$keep
			);
		}
		return $sql;
	}

	private static function transient_where(): string {
		global $wpdb;
		$keep = array_values( self::KEEP_TRANSIENTS );
		$in   = implode( ',', array_fill( 0, count( $keep ), '%s' ) );
		$sql  = '(option_name LIKE %s OR option_name LIKE %s) AND option_name NOT IN (' . $in . ') AND option_name NOT LIKE %s AND option_name NOT LIKE %s AND option_name NOT LIKE %s AND option_name NOT LIKE %s';
		$args = array_merge(
			[ $wpdb->esc_like( '_transient_' ) . '%', $wpdb->esc_like( '_site_transient_' ) . '%' ],
			$keep,
			[
				$wpdb->esc_like( '_transient_lumen_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_lumen_' ) . '%',
				$wpdb->esc_like( '_site_transient_lumen_' ) . '%',
				$wpdb->esc_like( '_site_transient_timeout_lumen_' ) . '%',
			]
		);
		return $wpdb->prepare( $sql, $args ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql holds only literal text and %s placeholders (one per kept transient).
	}

	/** Finished Action Scheduler actions older than this are removed (WooCommerce and many plugins leave thousands behind). */
	private static function as_cutoff(): string {
		$days = max( 1, (int) apply_filters( 'lumen_db_action_scheduler_days', 30 ) );
		return gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
	}

	private static function has_table( string $table ): bool {
		global $wpdb;
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB
	}

	private static function as_count(): int {
		global $wpdb;
		$table = $wpdb->prefix . 'actionscheduler_actions';
		if ( ! self::has_table( $table ) ) {
			return 0;
		}
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(action_id) FROM %i WHERE status IN ('complete','canceled','failed') AND last_attempt_gmt < %s AND last_attempt_gmt > '0000-00-00 00:00:00'", $table, self::as_cutoff() ) ); // phpcs:ignore WordPress.DB
	}

	private static function session_count(): int {
		global $wpdb;
		$table = $wpdb->prefix . 'woocommerce_sessions';
		if ( ! self::has_table( $table ) ) {
			return 0;
		}
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(session_id) FROM %i WHERE session_expiry < %d', $table, time() ) ); // phpcs:ignore WordPress.DB
	}

	public static function scan(): array {
		global $wpdb;
		$now = time();
		$t   = $wpdb->esc_like( '_transient_timeout_' ) . '%';
		$st  = $wpdb->esc_like( '_site_transient_timeout_' ) . '%';

		return [
			'post_revisions'     => (int) $wpdb->get_var( 'SELECT COUNT(r.ID) FROM ' . $wpdb->posts . ' r WHERE ' . self::revisions_where() ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- fragments are prepared above.
			'post_auto_drafts'   => (int) $wpdb->get_var( "SELECT COUNT(ID) FROM {$wpdb->posts} WHERE " . self::auto_draft_sql() ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- constant SQL, integer interpolated.
			'trashed_posts'      => (int) $wpdb->get_var( "SELECT COUNT(ID) FROM {$wpdb->posts} WHERE post_status = 'trash'" ),
			'spam_comments'      => (int) $wpdb->get_var( "SELECT COUNT(comment_ID) FROM {$wpdb->comments} WHERE comment_approved = 'spam'" ),
			'trashed_comments'   => (int) $wpdb->get_var( "SELECT COUNT(comment_ID) FROM {$wpdb->comments} WHERE comment_approved IN ('trash','post-trashed')" ),
			'expired_transients' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(option_name) FROM {$wpdb->options} WHERE (option_name LIKE %s OR option_name LIKE %s) AND option_value < %d", $t, $st, $now ) ),
			'all_transients'     => (int) $wpdb->get_var( "SELECT COUNT(option_id) FROM {$wpdb->options} WHERE " . self::transient_where() ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- fragment is prepared.
			'orphan_postmeta'    => (int) $wpdb->get_var( "SELECT COUNT(pm.meta_id) FROM {$wpdb->postmeta} pm LEFT JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE p.ID IS NULL" ),
			'orphan_commentmeta' => (int) $wpdb->get_var( "SELECT COUNT(cm.meta_id) FROM {$wpdb->commentmeta} cm LEFT JOIN {$wpdb->comments} c ON c.comment_ID = cm.comment_id WHERE c.comment_ID IS NULL" ),
			'orphan_termmeta'    => (int) $wpdb->get_var( "SELECT COUNT(tm.meta_id) FROM {$wpdb->termmeta} tm LEFT JOIN {$wpdb->terms} t ON t.term_id = tm.term_id WHERE t.term_id IS NULL" ),
			'as_finished'        => self::as_count(),
			'wc_sessions'        => self::session_count(),
			'oembed_postmeta'    => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(meta_id) FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $wpdb->esc_like( '_oembed_' ) . '%' ) ),
			'tables'             => count( self::tables() ),
		];
	}

	/** Site tables that have enough reclaimable space (Data_free) to make OPTIMIZE TABLE worthwhile. */
	private static function tables(): array {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		// With innodb_file_per_table=OFF every InnoDB table reports the free space of the one shared tablespace
		// in Data_free, so the "worth optimizing" heuristic would select every table. Only MyISAM is reliable then.
		$per_table = $wpdb->get_row( "SHOW VARIABLES LIKE 'innodb_file_per_table'", ARRAY_A );
		$shared    = is_array( $per_table ) && isset( $per_table['Value'] ) && strtoupper( (string) $per_table['Value'] ) === 'OFF';
		$rows      = $wpdb->get_results( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( $wpdb->base_prefix ) . '%' ), ARRAY_A );
		$wpdb->suppress_errors( $suppress );
		$min = (int) apply_filters( 'lumen_db_min_overhead', self::MIN_OVERHEAD );
		$out = [];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			if ( $shared && strcasecmp( (string) ( $row['Engine'] ?? '' ), 'InnoDB' ) === 0 ) {
				continue;
			}
			if ( ! empty( $row['Name'] ) && (int) ( $row['Data_free'] ?? 0 ) >= $min ) {
				$out[] = (string) $row['Name'];
			}
		}
		// Lets a site exclude tables that belong to another installation sharing the same prefix.
		return array_values( array_filter( (array) apply_filters( 'lumen_db_tables', $out ), 'is_string' ) );
	}

	/* ---------- Queue ---------- */

	public static function start( array $items ): void {
		update_option( self::JOB, [
			'items'   => array_values( array_intersect( self::ITEMS, $items ) ),
			'index'   => 0,
			'counts'  => [],
			'started' => time(),
		], false );
		if ( ! wp_next_scheduled( 'lumen_db_tick' ) ) {
			wp_schedule_single_event( time() + 5, 'lumen_db_tick' );
		}
	}

	public static function status(): array {
		$job  = get_option( self::JOB );
		$last = get_option( self::LAST );
		return [
			'running' => is_array( $job ),
			'current' => is_array( $job ) ? ( $job['items'][ $job['index'] ] ?? '' ) : '',
			'done'    => is_array( $job ) ? (int) $job['index'] : 0,
			'total'   => is_array( $job ) ? count( $job['items'] ) : 0,
			'last'    => is_array( $last ) ? $last : null,
		];
	}

	/** Runs batches within a time budget; schedules a continuation if needed. */
	public static function tick(): void {
		if ( ! is_array( get_option( self::JOB ) ) ) {
			return;
		}
		if ( ! \Lumen\Support\Lock::acquire( 'db', self::LOCK_TTL ) ) {
			return;
		}
		$job = null;
		try {
			// Read the job only AFTER the lock is held: another tick may have advanced or finished it meanwhile.
			$job = get_option( self::JOB );
			if ( ! is_array( $job ) ) {
				return;
			}
			$deadline = microtime( true ) + 5;
			while ( microtime( true ) < $deadline && isset( $job['items'][ $job['index'] ] ) ) {
				$item = $job['items'][ $job['index'] ];
				$offset = (int) ( $job['table_offset'] ?? 0 );
				[ $done, $removed, $offset ] = self::step( $item, $deadline, $offset );
				$job['counts'][ $item ] = ( $job['counts'][ $item ] ?? 0 ) + $removed;
				if ( $done ) {
					$job['index']++;
					unset( $job['table_offset'] );
				} else {
					$job['table_offset'] = $offset; // only used by the 'tables' item, to resume mid-list next tick
				}
				update_option( self::JOB, $job, false );
				\Lumen\Support\Lock::touch( 'db' );
			}
		} finally {
			\Lumen\Support\Lock::release( 'db' );
		}

		if ( ! isset( $job['items'][ $job['index'] ] ) ) {
			update_option( self::LAST, [ 'time' => time(), 'counts' => $job['counts'] ], false );
			delete_option( self::JOB );
			wp_clear_scheduled_hook( 'lumen_db_tick' );
			return;
		}
		if ( ! wp_next_scheduled( 'lumen_db_tick' ) ) {
			wp_schedule_single_event( time() + 5, 'lumen_db_tick' );
		}
	}

	private const TABLES_BATCH = 20;

	/**
	 * @param float $deadline microtime(true) budget shared with the caller's tick() loop; only the
	 *                        'tables' item consults it, to avoid running OPTIMIZE TABLE on every table
	 *                        of a large install inside a single call.
	 * @param int   $offset   resume position within the table list for the 'tables' item (ignored by others)
	 * @return array{0:bool,1:int,2:int} [finished, removed/optimized in this step, next offset]
	 */
	private static function step( string $item, float $deadline = 0.0, int $offset = 0 ): array {
		global $wpdb;

		switch ( $item ) {
			case 'post_revisions':
				$ids = $wpdb->get_col( 'SELECT r.ID FROM ' . $wpdb->posts . ' r WHERE ' . self::revisions_where() . ' ORDER BY r.ID LIMIT ' . (int) self::BATCH ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- fragment is prepared, LIMIT is an integer constant.
				return self::delete_each( $ids, static fn( $id ) => (bool) wp_delete_post_revision( (int) $id ) );

			case 'post_auto_drafts':
				$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE " . self::auto_draft_sql() . ' LIMIT %d', self::BATCH ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- constant SQL.
				return self::delete_each( $ids, static fn( $id ) => (bool) wp_delete_post( (int) $id, true ) );

			case 'trashed_posts':
				$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'trash' LIMIT %d", self::BATCH ) );
				return self::delete_each( $ids, static fn( $id ) => (bool) wp_delete_post( (int) $id, true ) );

			case 'spam_comments':
				$ids = $wpdb->get_col( $wpdb->prepare( "SELECT comment_ID FROM {$wpdb->comments} WHERE comment_approved = 'spam' LIMIT %d", self::BATCH ) );
				return self::delete_each( $ids, static fn( $id ) => (bool) wp_delete_comment( (int) $id, true ) );

			case 'trashed_comments':
				$ids = $wpdb->get_col( $wpdb->prepare( "SELECT comment_ID FROM {$wpdb->comments} WHERE comment_approved IN ('trash','post-trashed') LIMIT %d", self::BATCH ) );
				return self::delete_each( $ids, static fn( $id ) => (bool) wp_delete_comment( (int) $id, true ) );

			case 'expired_transients':
				$names = $wpdb->get_col( $wpdb->prepare(
					"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value < %d LIMIT %d",
					$wpdb->esc_like( '_transient_timeout_' ) . '%', time(), self::BATCH
				) );
				$removed = 0;
				foreach ( $names as $name ) {
					$removed += delete_transient( substr( $name, strlen( '_transient_timeout_' ) ) ) ? 1 : 0;
					$wpdb->delete( $wpdb->options, [ 'option_name' => $name ] ); // orphaned timeout row if the value no longer exists
				}
				$site = $wpdb->get_col( $wpdb->prepare(
					"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value < %d LIMIT %d",
					$wpdb->esc_like( '_site_transient_timeout_' ) . '%', time(), self::BATCH
				) );
				foreach ( $site as $name ) {
					$removed += delete_site_transient( substr( $name, strlen( '_site_transient_timeout_' ) ) ) ? 1 : 0;
					$wpdb->delete( $wpdb->options, [ 'option_name' => $name ] );
				}
				wp_cache_delete( 'alloptions', 'options' );
				return [ ! $names && ! $site, $removed, 0 ];

			case 'all_transients':
				// Batched (a single huge DELETE can lock wp_options for a long time); cron lock and own transients are kept.
				$removed = (int) $wpdb->query( 'DELETE FROM ' . $wpdb->options . ' WHERE ' . self::transient_where() . ' LIMIT ' . (int) self::SQL_BATCH ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- fragment is prepared.
				wp_cache_delete( 'alloptions', 'options' );
				return [ $removed < self::SQL_BATCH, $removed, 0 ];

			case 'orphan_postmeta':
				$ids = $wpdb->get_col( $wpdb->prepare( "SELECT pm.meta_id FROM {$wpdb->postmeta} pm LEFT JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE p.ID IS NULL LIMIT %d", self::SQL_BATCH ) );
				return self::delete_meta_ids( $wpdb->postmeta, $ids );

			case 'orphan_commentmeta':
				$ids = $wpdb->get_col( $wpdb->prepare( "SELECT cm.meta_id FROM {$wpdb->commentmeta} cm LEFT JOIN {$wpdb->comments} c ON c.comment_ID = cm.comment_id WHERE c.comment_ID IS NULL LIMIT %d", self::SQL_BATCH ) );
				return self::delete_meta_ids( $wpdb->commentmeta, $ids );

			case 'orphan_termmeta':
				$ids = $wpdb->get_col( $wpdb->prepare( "SELECT tm.meta_id FROM {$wpdb->termmeta} tm LEFT JOIN {$wpdb->terms} t ON t.term_id = tm.term_id WHERE t.term_id IS NULL LIMIT %d", self::SQL_BATCH ) );
				return self::delete_meta_ids( $wpdb->termmeta, $ids );

			case 'as_finished':
				$actions = $wpdb->prefix . 'actionscheduler_actions';
				$logs    = $wpdb->prefix . 'actionscheduler_logs';
				if ( ! self::has_table( $actions ) ) {
					return [ true, 0, 0 ];
				}
				$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT action_id FROM %i WHERE status IN ('complete','canceled','failed') AND last_attempt_gmt < %s AND last_attempt_gmt > '0000-00-00 00:00:00' LIMIT %d", $actions, self::as_cutoff(), self::SQL_BATCH ) ) ); // phpcs:ignore WordPress.DB
				if ( ! $ids ) {
					return [ true, 0, 0 ];
				}
				if ( self::has_table( $logs ) ) {
					self::delete_by_ids( $logs, 'action_id', $ids );
				}
				$removed = self::delete_by_ids( $actions, 'action_id', $ids );
				return [ count( $ids ) < self::SQL_BATCH || 0 === $removed, $removed, 0 ];

			case 'wc_sessions':
				$table = $wpdb->prefix . 'woocommerce_sessions';
				if ( ! self::has_table( $table ) ) {
					return [ true, 0, 0 ];
				}
				$removed = (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE session_expiry < %d LIMIT %d', $table, time(), self::SQL_BATCH ) ); // phpcs:ignore WordPress.DB
				return [ $removed < self::SQL_BATCH, $removed, 0 ];

			case 'oembed_postmeta':
				// oEmbed HTML cached in post meta: WordPress simply fetches it again when needed.
				$removed = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s LIMIT %d", $wpdb->esc_like( '_oembed_' ) . '%', self::SQL_BATCH ) );
				return [ $removed < self::SQL_BATCH, $removed, 0 ];

			case 'tables':
				$all = self::tables();
				$done = 0;
				$sup  = $wpdb->suppress_errors( true );
				// Batched and deadline-aware: an install with hundreds of tables must not optimize
				// them all inside a single tick() call and risk hitting max_execution_time.
				while ( $offset < count( $all )
					&& ( $done < self::TABLES_BATCH )
					&& ( $deadline <= 0.0 || microtime( true ) < $deadline ) ) {
					$wpdb->query( $wpdb->prepare( 'OPTIMIZE TABLE %i', $all[ $offset ] ) );
					$offset++;
					$done++;
				}
				$wpdb->suppress_errors( $sup );
				return [ $offset >= count( $all ), $done, $offset ];
		}
		return [ true, 0, 0 ];
	}

	/** Deletes rows by integer id using prepared placeholders; returns the number of removed rows. */
	private static function delete_by_ids( string $table, string $column, array $ids ): int {
		global $wpdb;
		$ids = array_map( 'intval', $ids );
		if ( ! $ids ) {
			return 0;
		}
		$in   = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$sql  = 'DELETE FROM %i WHERE %i IN (' . $in . ')';
		$args = array_merge( [ $table, $column ], $ids );
		return (int) $wpdb->query( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql holds only literal text and %i/%d placeholders.
	}

	/** @return array{0:bool,1:int,2:int} */
	private static function delete_meta_ids( string $table, array $ids ): array {
		global $wpdb;
		$ids = array_map( 'intval', $ids );
		if ( ! $ids ) {
			return [ true, 0, 0 ];
		}
		$removed = self::delete_by_ids( $table, 'meta_id', $ids );
		return [ count( $ids ) < self::SQL_BATCH || $removed === 0, $removed, 0 ];
	}

	/** @return array{0:bool,1:int,2:int} */
	private static function delete_each( array $ids, callable $delete ): array {
		$removed = 0;
		foreach ( $ids as $id ) {
			$removed += $delete( $id ) ? 1 : 0;
		}
		// If a batch removed nothing (for example, a hook blocks deletion), finish the item to avoid looping.
		return [ count( $ids ) < self::BATCH || $removed === 0, $removed, 0 ];
	}
}
