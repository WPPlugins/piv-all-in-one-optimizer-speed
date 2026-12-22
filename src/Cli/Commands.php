<?php
/**
 * WP-CLI commands: `wp piv <command>`.
 *
 * @package PIV_All_In_One_Optimizer
 */

namespace Lumen\Cli;

use Lumen\Admin\Transfer;
use Lumen\Cache\Purge;
use Lumen\Modules\Database\Optimizer;
use Lumen\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Manage the All-in-One Optimizer from the command line.
 */
final class Commands {

	/**
	 * Purges the page cache.
	 *
	 * ## OPTIONS
	 *
	 * [--url=<url>]
	 * : Purge only this URL instead of the whole cache.
	 *
	 * ## EXAMPLES
	 *
	 *     wp piv purge
	 *     wp piv purge --url=https://example.com/about/
	 *
	 * @param array $args  Positional arguments.
	 * @param array $assoc Named arguments.
	 */
	public function purge( array $args, array $assoc ): void {
		if ( ! empty( $assoc['url'] ) ) {
			$n = Purge::url( (string) $assoc['url'], true );
		} else {
			$n = Purge::all();
		}
		\WP_CLI::success( sprintf( 'Cache purged (%d files removed right away; the rest is deleted in the background).', $n ) );
	}

	/**
	 * Shows whether a URL is served from the page cache (reads the X-Lumen-Cache response header).
	 *
	 * ## OPTIONS
	 *
	 * <url>
	 * : Address to check.
	 *
	 * [--insecure]
	 * : Do not verify the TLS certificate (self-signed local/staging sites).
	 *
	 * ## EXAMPLES
	 *
	 *     wp piv cache-status https://example.com/
	 *     wp piv cache-status https://staging.test/ --insecure
	 *
	 * @subcommand cache-status
	 *
	 * @param array $args  Positional arguments.
	 * @param array $assoc Named arguments.
	 */
	public function cache_status( array $args, array $assoc = [] ): void {
		$response = wp_remote_get( $args[0], [ 'timeout' => 20, 'redirection' => 0, 'sslverify' => empty( $assoc['insecure'] ) ] );
		if ( is_wp_error( $response ) ) {
			\WP_CLI::error( $response->get_error_message() );
		}
		$state = wp_remote_retrieve_header( $response, 'x-lumen-cache' );
		\WP_CLI::log( 'HTTP ' . wp_remote_retrieve_response_code( $response ) );
		\WP_CLI::log( 'X-Lumen-Cache: ' . ( $state !== '' ? $state : '(none: the page did not pass through the cache)' ) );
		\WP_CLI::log( 'Vary: ' . (string) wp_remote_retrieve_header( $response, 'vary' ) );
	}

	/**
	 * Counts what the database cleanup would remove (nothing is deleted).
	 *
	 * ## EXAMPLES
	 *
	 *     wp piv db-scan
	 *
	 * @subcommand db-scan
	 */
	public function db_scan(): void {
		$rows = [];
		foreach ( Optimizer::scan() as $item => $count ) {
			$rows[] = [ 'item' => $item, 'found' => $count ];
		}
		\WP_CLI\Utils\format_items( 'table', $rows, [ 'item', 'found' ] );
	}

	/**
	 * Runs the database cleanup synchronously.
	 *
	 * ## OPTIONS
	 *
	 * [--items=<items>]
	 * : Comma-separated list (default: the items enabled in the plugin settings).
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * ## EXAMPLES
	 *
	 *     wp piv db-clean --items=post_revisions,expired_transients --yes
	 *
	 * @subcommand db-clean
	 *
	 * @param array $args  Positional arguments.
	 * @param array $assoc Named arguments.
	 */
	public function db_clean( array $args, array $assoc ): void {
		$items = isset( $assoc['items'] )
			? array_values( array_intersect( Optimizer::ITEMS, array_map( 'trim', explode( ',', (string) $assoc['items'] ) ) ) )
			: array_values( array_filter( Optimizer::ITEMS, static fn( $i ) => Options::is_on( 'database', $i ) ) );
		if ( ! $items ) {
			\WP_CLI::error( 'Nothing selected. Available items: ' . implode( ', ', Optimizer::ITEMS ) );
		}
		\WP_CLI::confirm( 'Permanently delete data for: ' . implode( ', ', $items ) . '?', $assoc );
		Optimizer::start( $items );
		// Bounded by time rather than by an iteration count. When tick() cannot take the lock (another
		// process, e.g. WP-Cron, is working) it returns at once, so pause instead of hammering the database.
		$deadline  = time() + HOUR_IN_SECONDS;
		$signature = '';
		while ( Optimizer::status()['running'] && time() < $deadline ) {
			Optimizer::tick();
			$state = Optimizer::status();
			$now   = $state['done'] . ':' . $state['current'];
			if ( $now === $signature ) {
				usleep( 250000 );
			}
			$signature = $now;
		}
		if ( Optimizer::status()['running'] ) {
			\WP_CLI::warning( 'Stopped after one hour; the cleanup continues in the background via WP-Cron.' );
		}
		$last = get_option( 'lumen_db_last' );
		\WP_CLI::success( 'Done. ' . wp_json_encode( is_array( $last ) ? ( $last['counts'] ?? [] ) : [] ) );
	}

	/**
	 * Runs the cache warm-up now: discovers URLs, then requests them until the queue is empty.
	 *
	 * Requires "Preload cache" to be enabled in the Preload tab.
	 *
	 * ## EXAMPLES
	 *
	 *     wp piv preload
	 */
	public function preload(): void {
		if ( ! Options::is_on( 'preload', 'manual_preload' ) ) {
			\WP_CLI::error( 'Cache preloading is turned off (Preload tab).' );
		}
		\Lumen\Modules\Preload\Warm\Runner::discover();
		$status = \Lumen\Modules\Preload\Warm\Queue::status();
		\WP_CLI::log( sprintf( 'Queued %d URLs.', (int) $status['total'] ) );
		$last = '';
		while ( \Lumen\Modules\Preload\Warm\Queue::has_pending() ) {
			if ( get_transient( 'lumen_preload_backoff' ) ) {
				\WP_CLI::warning( 'The server answered 429/503; stopping. Run the command again later.' );
				break;
			}
			\Lumen\Modules\Preload\Warm\Runner::tick();
			$status = \Lumen\Modules\Preload\Warm\Queue::status();
			$line   = sprintf( '%d done, %d failed, %d left.', (int) $status['completed'], (int) $status['failed'], (int) $status['pending'] );
			if ( $line === $last ) {
				sleep( 2 ); // no progress: another process (WP-Cron) probably holds the lock, so do not spin
				continue;
			}
			$last = $line;
			\WP_CLI::log( $line );
		}
		\WP_CLI::success( 'Warm-up finished.' );
	}

	/**
	 * Checks the setup: page-cache drop-in, WP_CACHE, writable folders, image libraries, Brotli, cron.
	 *
	 * ## EXAMPLES
	 *
	 *     wp piv doctor
	 */
	public function doctor(): void {
		$rows   = [];
		$status = \Lumen\Cache\Installer::dropin_status();
		$rows[] = [ 'Page cache', \Lumen\Cache\Config::enabled() ? 'on' : 'off', 'ok' ];
		$rows[] = [ 'advanced-cache.php', $status, 'ours' === $status || ! \Lumen\Cache\Config::enabled() ? 'ok' : 'problem' ];
		$wp_cache = \Lumen\Cache\Installer::wp_cache_state();
		$rows[]   = [ 'WP_CACHE constant', $wp_cache, in_array( $wp_cache, [ 'on', 'added' ], true ) || ! \Lumen\Cache\Config::enabled() ? 'ok' : 'problem' ];
		$dir      = rtrim( \Lumen\Cache\Config::dir(), '/' );
		$rows[]   = [ 'Cache folder writable', is_dir( $dir ) ? ( wp_is_writable( $dir ) ? 'yes' : 'no' ) : 'not created yet', is_dir( $dir ) && ! wp_is_writable( $dir ) ? 'problem' : 'ok' ];
		$rows[]   = [ 'Image compression', \Lumen\Modules\Media\ImageOptimize\Compressor::is_available() ? 'available' : 'no GD/Imagick', 'info' ];
		$rows[]   = [ 'AVIF encoding', \Lumen\Modules\Media\ImageOptimize\Compressor::has_avif() ? 'available' : 'not available', 'info' ];
		$rows[]   = [ 'Brotli cache files', function_exists( 'brotli_compress' ) ? 'available' : 'PHP brotli extension missing (gzip is used)', 'info' ];
		$rows[]   = [ 'Object cache', wp_using_ext_object_cache() ? 'persistent' : 'none', 'info' ];
		$rows[]   = [ 'WP-Cron', defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ? 'disabled (a system cron must call wp-cron.php)' : 'enabled', 'info' ];
		\WP_CLI\Utils\format_items( 'table', array_map( static fn( $r ) => [ 'Check' => $r[0], 'Result' => $r[1], 'Status' => $r[2] ], $rows ), [ 'Check', 'Result', 'Status' ] );
		foreach ( $rows as $r ) {
			if ( 'problem' === $r[2] ) {
				\WP_CLI::halt( 1 );
			}
		}
		\WP_CLI::success( 'No problems found.' );
	}

	/**
	 * Lists the largest autoloaded options (they are loaded on every request).
	 *
	 * ## OPTIONS
	 *
	 * [--limit=<n>]
	 * : How many rows to show.
	 * ---
	 * default: 20
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp piv autoload --limit=10
	 *
	 * @param array $args  Positional arguments.
	 * @param array $assoc Named arguments.
	 */
	public function autoload( array $args, array $assoc ): void {
		global $wpdb;
		$limit = max( 1, min( 200, (int) ( $assoc['limit'] ?? 20 ) ) );
		$yes   = function_exists( 'wp_autoload_values_to_autoload' ) ? wp_autoload_values_to_autoload() : [ 'yes', 'on', 'auto-on', 'auto' ];
		$in    = implode( ',', array_fill( 0, count( $yes ), '%s' ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, LENGTH(option_value) AS bytes FROM {$wpdb->options} WHERE autoload IN ($in) ORDER BY bytes DESC LIMIT %d", array_merge( $yes, [ $limit ] ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.DirectDatabaseQuery
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT SUM(LENGTH(option_value)) FROM {$wpdb->options} WHERE autoload IN ($in)", $yes ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.DirectDatabaseQuery
		\WP_CLI\Utils\format_items( 'table', (array) $rows, [ 'option_name', 'bytes' ] );
		\WP_CLI::log( sprintf( 'Total autoloaded: %s', size_format( $total ) ) );
	}

	/**
	 * Writes all plugin settings to a JSON file (settings only: no passwords, no personal data).
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : Target path.
	 *
	 * ## EXAMPLES
	 *
	 *     wp piv settings-export piv-settings.json
	 *
	 * @param array $args Positional arguments.
	 */
	public function settings_export( array $args ): void {
		$json = wp_json_encode( Transfer::export(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $json ) || false === file_put_contents( $args[0], $json ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			\WP_CLI::error( 'Could not write the file.' );
		}
		\WP_CLI::success( 'Settings exported to ' . $args[0] );
	}

	/**
	 * Imports settings from a JSON file made by settings-export (the current settings are backed up first).
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : Source path.
	 *
	 * ## EXAMPLES
	 *
	 *     wp piv settings-import piv-settings.json
	 *
	 * @param array $args Positional arguments.
	 */
	public function settings_import( array $args ): void {
		if ( ! is_readable( $args[0] ) || filesize( $args[0] ) > Transfer::max_size() ) {
			\WP_CLI::error( 'The file is missing, unreadable or too large.' );
		}
		$payload = json_decode( (string) file_get_contents( $args[0] ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! is_array( $payload ) ) {
			\WP_CLI::error( 'The file is not valid JSON.' );
		}
		$res = Transfer::import( $payload );
		if ( is_wp_error( $res ) ) {
			\WP_CLI::error( $res->get_error_message() );
		}
		foreach ( (array) ( $res['warnings'] ?? [] ) as $warning ) {
			\WP_CLI::warning( (string) $warning );
		}
		\WP_CLI::success( sprintf( 'Settings imported (%d sections changed). Use the admin "Undo last import" to roll back.', count( (array) ( $res['changed'] ?? [] ) ) ) );
	}
}
