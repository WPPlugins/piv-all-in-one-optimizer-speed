<?php
namespace Lumen\Modules\Preload\Warm;

defined( 'ABSPATH' ) || exit;

// Queue claims and status changes must read and write current custom-table state.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * Cache warm-up queue: URLs with the statuses pending | in-progress | completed | failed.
 */
final class Queue {

	private const OPT_VERSION = 'lumen_preload_db';
	private const VERSION     = '1';
	public const STATE        = 'lumen_preload_state';

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'lumen_preload';
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta( "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			url_hash char(32) NOT NULL,
			url text NOT NULL,
			status varchar(12) NOT NULL DEFAULT 'pending',
			attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
			http_code smallint(5) unsigned NOT NULL DEFAULT 0,
			duration_ms int(10) unsigned NOT NULL DEFAULT 0,
			cache_state varchar(16) NOT NULL DEFAULT '',
			modified datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY url_hash (url_hash),
			KEY status (status)
		) {$charset};" );
		update_option( self::OPT_VERSION, self::VERSION );
	}

	public static function maybe_install(): void {
		if ( get_option( self::OPT_VERSION ) !== self::VERSION ) {
			self::install();
		}
	}

	public static function drop(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::table() ) ); // phpcs:ignore WordPress.DB
		delete_option( self::OPT_VERSION );
		delete_option( self::STATE );
	}

	/** Adds URLs (new ones are pending; existing ones are kept). @return int number of new ones */
	public static function add( array $urls ): int {
		global $wpdb;
		$added = 0;
		$now   = gmdate( 'Y-m-d H:i:s' );
		// One multi-row INSERT per 100 URLs instead of one query per URL (a site map can hold thousands).
		foreach ( array_chunk( array_values( $urls ), 100 ) as $chunk ) {
			$place  = [];
			$values = [];
			foreach ( $chunk as $url ) {
				$place[]  = '(%s, %s, %s, %s)';
				$values[] = md5( (string) $url );
				$values[] = (string) $url;
				$values[] = 'pending';
				$values[] = $now;
			}
			$sql    = 'INSERT IGNORE INTO ' . esc_sql( self::table() ) . ' (url_hash, url, status, modified) VALUES ' . implode( ', ', $place );
			$added += (int) $wpdb->query( $wpdb->prepare( $sql, $values ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Placeholders are generated above; the table name is escaped.
		}
		return $added;
	}

	/** Completely replaces the queue with a list of URLs: everything becomes pending, missing URLs are removed. */
	public static function replace( array $urls ): void {
		global $wpdb;
		$now = gmdate( 'Y-m-d H:i:s' );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', self::table() ) ); // phpcs:ignore WordPress.DB
		self::add( $urls );
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'pending', attempts = 0, modified = %s", self::table(), $now ) ); // phpcs:ignore WordPress.DB
	}

	public static function clear(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', self::table() ) ); // phpcs:ignore WordPress.DB
	}

	/** @return array<int,array<string,mixed>> */
	public static function pending( int $limit ): array {
		global $wpdb;
		// Stuck in-progress rows (an interrupted cron) are returned to the queue after 10 minutes.
		$stale = gmdate( 'Y-m-d H:i:s', time() - 10 * MINUTE_IN_SECONDS );
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'pending' WHERE status = 'in-progress' AND modified < %s", self::table(), $stale ) ); // phpcs:ignore WordPress.DB
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, url, attempts FROM %i WHERE status = 'pending' ORDER BY id ASC LIMIT %d", self::table(), max( 1, $limit ) ), ARRAY_A ); // phpcs:ignore WordPress.DB
	}

	public static function mark( int $id, string $status, array $extra = [] ): void {
		global $wpdb;
		$wpdb->update( self::table(), array_merge( [ 'status' => $status, 'modified' => gmdate( 'Y-m-d H:i:s' ) ], $extra ), [ 'id' => $id ] );
	}

	public static function has_pending(): bool {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(id) FROM %i WHERE status IN ('pending','in-progress')", self::table() ) ) > 0; // phpcs:ignore WordPress.DB
	}

	public static function status(): array {
		global $wpdb;
		$counts   = [ 'pending' => 0, 'in-progress' => 0, 'completed' => 0, 'failed' => 0 ];
		$suppress = $wpdb->suppress_errors( true );
		$rows     = $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(id) AS n FROM %i GROUP BY status', self::table() ), ARRAY_A ); // phpcs:ignore WordPress.DB
		$wpdb->suppress_errors( $suppress );
		foreach ( (array) $rows as $row ) {
			$counts[ $row['status'] ] = (int) $row['n'];
		}
		$state = get_option( self::STATE, [] );
		$total = array_sum( $counts );
		return [
			'state'     => is_array( $state ) ? (string) ( $state['status'] ?? 'idle' ) : 'idle',
			'total'     => $total,
			'pending'   => $counts['pending'] + $counts['in-progress'],
			'completed' => $counts['completed'],
			'failed'    => $counts['failed'],
			'started'   => is_array( $state ) ? (int) ( $state['started'] ?? 0 ) : 0,
		];
	}

	public static function set_state( string $status ): void {
		update_option( self::STATE, [ 'status' => $status, 'started' => time() ], true );
	}
}
