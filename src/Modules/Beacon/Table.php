<?php
namespace Lumen\Modules\Beacon;

defined( 'ABSPATH' ) || exit;

// This class maintains a small custom table; direct queries provide current counters and cleanup state.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * Data collected by the browser beacon: for each (URL, device) pair, the LCP, above-the-fold images and fonts.
 */
final class Table {

	public const VERSION    = '3';
	private const OPT       = 'lumen_db_version';
	private const MAX_ROWS  = 5000;
	private const STALE_DAYS = 14;

	private static array $cache = [];

	public static function name(): string {
		global $wpdb;
		return $wpdb->prefix . 'lumen_beacon';
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::name();
		$charset = $wpdb->get_charset_collate();
		dbDelta( "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			url_hash char(32) NOT NULL,
			device varchar(7) NOT NULL,
			url text NOT NULL,
			lcp longtext NULL,
			lcp_ms int(10) unsigned NOT NULL DEFAULT 0,
			viewport longtext NULL,
			fonts longtext NULL,
			created datetime NOT NULL,
			last_accessed datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY url_device (url_hash,device),
			KEY last_accessed (last_accessed),
			KEY lcp_ms (lcp_ms)
		) {$charset};" );
		update_option( self::OPT, self::VERSION );
	}

	public static function maybe_install(): void {
		if ( get_option( self::OPT ) !== self::VERSION ) {
			self::install();
		}
	}

	public static function drop(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::name() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		delete_option( self::OPT );
	}

	/** Page key: URL without parameters (for plain permalinks only the query is kept). */
	public static function key( string $url ): string {
		$parts = wp_parse_url( $url );
		$path  = (string) ( $parts['path'] ?? '/' );
		// When the site lives in a sub-directory (https://example.com/blog), the incoming path already
		// contains that prefix; strip it so the key is built from the home URL exactly once (idempotent).
		$base = rtrim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );
		if ( '' !== $base && ( $path === $base || str_starts_with( $path, $base . '/' ) ) ) {
			$path = (string) substr( $path, strlen( $base ) );
		}
		$key = untrailingslashit( home_url() ) . '/' . ltrim( $path, '/' );
		if ( get_option( 'permalink_structure' ) === '' && ! empty( $parts['query'] ) ) {
			parse_str( $parts['query'], $q );
			$keep = array_intersect_key( $q, array_flip( [ 'p', 'page_id', 'cat', 'tag', 'paged', 'post_type' ] ) );
			ksort( $keep );
			if ( $keep ) {
				$key .= '?' . http_build_query( $keep );
			}
		}
		return untrailingslashit( $key );
	}

	public static function current_key(): string {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
		// REQUEST_URI is relative to the server root (it already contains the sub-directory), so it is
		// combined with the origin only; key() removes the sub-directory prefix itself.
		$home   = (string) wp_parse_url( home_url(), PHP_URL_SCHEME ) . '://' . (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$port   = wp_parse_url( home_url(), PHP_URL_PORT );
		$origin = $port ? $home . ':' . $port : $home;
		return self::key( $origin . '/' . ltrim( (string) $uri, '/' ) );
	}

	public static function get( string $key, string $device ): ?array {
		global $wpdb;
		$hash = md5( $key );
		$id   = $hash . '|' . $device;
		if ( array_key_exists( $id, self::$cache ) ) {
			return self::$cache[ $id ];
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE url_hash = %s AND device = %s', self::name(), $hash, $device ), ARRAY_A ); // phpcs:ignore WordPress.DB
		if ( ! $row ) {
			return self::$cache[ $id ] = null;
		}

		$now = time();
		if ( strtotime( $row['created'] . ' UTC' ) < $now - self::STALE_DAYS * DAY_IN_SECONDS ) {
			$wpdb->delete( self::name(), [ 'id' => $row['id'] ] ); // stale data: collect again
			return self::$cache[ $id ] = null;
		}
		if ( strtotime( $row['last_accessed'] . ' UTC' ) < $now - DAY_IN_SECONDS ) {
			$wpdb->update( self::name(), [ 'last_accessed' => gmdate( 'Y-m-d H:i:s' ) ], [ 'id' => $row['id'] ] );
		}
		$row['lcp']      = json_decode( (string) $row['lcp'], true );
		$row['lcp_ms']   = (int) ( $row['lcp_ms'] ?? 0 );
		$row['viewport'] = json_decode( (string) $row['viewport'], true );
		$row['fonts']    = json_decode( (string) $row['fonts'], true );
		return self::$cache[ $id ] = $row;
	}

	public static function save( string $key, string $device, $lcp, int $lcp_ms, array $viewport, array $fonts ): bool {
		global $wpdb;
		if ( self::count() >= self::MAX_ROWS ) {
			self::cleanup( true );
			if ( self::count() >= self::MAX_ROWS ) {
				return false;
			}
		}
		$now = gmdate( 'Y-m-d H:i:s' );
		$res = $wpdb->insert( self::name(), [
			'url_hash'      => md5( $key ),
			'device'        => $device,
			'url'           => $key,
			'lcp'           => wp_json_encode( $lcp ),
			'lcp_ms'        => max( 0, min( 4294967295, $lcp_ms ) ),
			'viewport'      => wp_json_encode( $viewport ),
			'fonts'         => wp_json_encode( $fonts ),
			'created'       => $now,
			'last_accessed' => $now,
		] );
		unset( self::$cache[ md5( $key ) . '|' . $device ] );
		if ( $res ) {
			return true;
		}
		// A duplicate-key error means another concurrent beacon for the same (URL, device) already won
		// the race and inserted the row first — the data exists, so this is a success, not a failure.
		return (bool) preg_match( '/Duplicate entry/i', (string) $wpdb->last_error );
	}

	public static function delete_url( string $key ): void {
		global $wpdb;
		$wpdb->delete( self::name(), [ 'url_hash' => md5( $key ) ] );
		foreach ( [ 'mobile', 'desktop' ] as $device ) {
			unset( self::$cache[ md5( $key ) . '|' . $device ] );
		}
	}

	public static function count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(id) FROM %i', self::name() ) ); // phpcs:ignore WordPress.DB
	}

	public static function clear(): int {
		global $wpdb;
		$n = self::count();
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', self::name() ) ); // phpcs:ignore WordPress.DB
		self::$cache = [];
		return $n;
	}

	/** Removes records that have not been accessed for 30 days (or the oldest ones if the table is full). */
	public static function cleanup( bool $force = false ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE last_accessed < %s', self::name(), gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB
		if ( $force && self::count() >= self::MAX_ROWS ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i ORDER BY last_accessed ASC LIMIT 500', self::name() ) ); // phpcs:ignore WordPress.DB
		}
	}
}
