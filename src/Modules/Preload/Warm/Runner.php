<?php
namespace Lumen\Modules\Preload\Warm;

use Lumen\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Warm-up execution: URL discovery, batch processing of the queue via WP-Cron with adaptive rate limiting.
 */
final class Runner {

	public const TICK     = 'lumen_preload_tick';
	public const DISCOVER = 'lumen_preload_discover';

	private const AVG  = 'lumen_preload_avg';

	private const CACHE_HEADERS = [ 'x-litespeed-cache', 'x-lsadc-cache', 'cf-cache-status', 'x-cache', 'x-cache-status', 'x-wp-cf-super-cache' ];

	/** Starts the full cycle: URL discovery → queue → warm-up. */
	public static function start(): void {
		Queue::maybe_install();
		Queue::set_state( 'discovering' );
		wp_clear_scheduled_hook( self::DISCOVER );
		wp_schedule_single_event( time(), self::DISCOVER );
		if ( function_exists( 'spawn_cron' ) ) {
			spawn_cron();
		}
	}

	public static function stop(): void {
		wp_clear_scheduled_hook( self::TICK );
		wp_clear_scheduled_hook( self::DISCOVER );
		Queue::clear();
		Queue::set_state( 'idle' );
	}

	public static function discover(): void {
		if ( ! Options::is_on( 'preload', 'manual_preload' ) ) {
			return;
		}
		Queue::maybe_install();
		Queue::replace( Discovery::urls() );
		self::resume();
	}

	/** Makes sure the processing event is scheduled while there is something to process. */
	public static function resume(): void {
		if ( ! Queue::has_pending() ) {
			Queue::set_state( 'done' );
			wp_clear_scheduled_hook( self::TICK );
			return;
		}
		Queue::set_state( 'running' );
		if ( ! wp_next_scheduled( self::TICK ) ) {
			wp_schedule_event( time() + 30, 'lumen_minute', self::TICK );
		}
	}

	public static function tick(): void {
		if ( ! Options::is_on( 'preload', 'manual_preload' ) ) {
			wp_clear_scheduled_hook( self::TICK );
			return;
		}
		// Atomic mutex (INSERT IGNORE) instead of get_transient()+set_transient(), which two overlapping
		// cron runs can both pass. A stale lock from a crashed run is taken over after two minutes.
		if ( ! \Lumen\Support\Lock::acquire( 'preload', 2 * MINUTE_IN_SECONDS ) ) {
			return;
		}
		try {
			self::run_batch();
		} finally {
			\Lumen\Support\Lock::release( 'preload' );
		}
		self::resume();
	}

	private static function run_batch(): void {
		// The server asked us to slow down (429/503): stay quiet for a few minutes.
		if ( get_transient( 'lumen_preload_backoff' ) ) {
			return;
		}
		$avg      = (float) get_transient( self::AVG );
		$batch    = $avg > 0 ? (int) round( -5 * $avg + 55 ) : 5;
		$batch    = max( 5, min( (int) apply_filters( 'lumen_preload_batch_max', 45 ), $batch ) );
		$deadline = microtime( true ) + (int) apply_filters( 'lumen_preload_tick_seconds', 20 );
		$delay    = (int) apply_filters( 'lumen_preload_delay_between_requests_us', 500000 );

		foreach ( Queue::pending( $batch ) as $row ) {
			if ( microtime( true ) > $deadline ) {
				break;
			}
			Queue::mark( (int) $row['id'], 'in-progress' );
			$result = self::request( $row['url'] );

			if ( in_array( $result['code'], [ 429, 503 ], true ) ) {
				// Overloaded server or rate limiter: put the URL back untouched and pause the whole run.
				Queue::mark( (int) $row['id'], 'pending', [ 'http_code' => $result['code'], 'duration_ms' => $result['ms'] ] );
				set_transient( 'lumen_preload_backoff', 1, (int) apply_filters( 'lumen_preload_backoff_seconds', 5 * MINUTE_IN_SECONDS ) );
				break;
			}

			if ( $result['ok'] ) {
				Queue::mark( (int) $row['id'], 'completed', [ 'http_code' => $result['code'], 'duration_ms' => $result['ms'], 'cache_state' => $result['cache'], 'attempts' => (int) $row['attempts'] + 1 ] );
				self::record_duration( $result['ms'] / 1000 );
			} else {
				$attempts = (int) $row['attempts'] + 1;
				Queue::mark( (int) $row['id'], $attempts >= 2 ? 'failed' : 'pending', [ 'http_code' => $result['code'], 'duration_ms' => $result['ms'], 'attempts' => $attempts ] );
			}
			usleep( max( 0, $delay ) );
		}
	}

	private static function record_duration( float $seconds ): void {
		$avg = (float) get_transient( self::AVG );
		$avg = $avg <= 0 ? $seconds : $avg * 0.7 + $seconds * 0.3;
		set_transient( self::AVG, $avg, 5 * MINUTE_IN_SECONDS );
	}

	/**
	 * Certificates are verified for a public site; development hosts (localhost, an IP, .local/.test, a local
	 * environment) usually have self-signed ones. Filter `lumen_preload_sslverify` overrides the decision.
	 */
	public static function ssl_verify(): bool {
		$host  = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$local = in_array( wp_get_environment_type(), [ 'local', 'development' ], true )
			|| 'localhost' === $host
			|| false !== filter_var( $host, FILTER_VALIDATE_IP )
			|| (bool) preg_match( '#\.(?:local|localhost|test|invalid|example)$#', $host );
		return (bool) apply_filters( 'lumen_preload_sslverify', ! $local );
	}

	/** @return array{ok:bool,code:int,ms:int,cache:string} */
	public static function request( string $url ): array {
		$args = (array) apply_filters( 'lumen_preload_request_args', [
			'timeout'     => 20,
			'redirection' => 0, // a redirect is never a cacheable page; following it only invites requests to other hosts
			'sslverify'   => self::ssl_verify(),
			'headers'     => [
				'Accept'     => 'text/html,application/xhtml+xml',
				'User-Agent' => 'Mozilla/5.0 (compatible; PIVPreload/1.0; +' . home_url( '/' ) . ')',
			],
		], $url );

		$start = microtime( true );
		$res   = wp_remote_get( $url, $args );
		$ms    = (int) round( ( microtime( true ) - $start ) * 1000 );
		if ( is_wp_error( $res ) ) {
			return [ 'ok' => false, 'code' => 0, 'ms' => $ms, 'cache' => '' ];
		}
		$code  = (int) wp_remote_retrieve_response_code( $res );
		$cache = '';
		foreach ( self::CACHE_HEADERS as $name ) {
			$value = wp_remote_retrieve_header( $res, $name );
			if ( is_string( $value ) && $value !== '' ) {
				$cache = strtolower( substr( $value, 0, 16 ) );
				break;
			}
		}

		if ( $code >= 200 && $code < 400 && apply_filters( 'lumen_preload_cache_mobile', \Lumen\Support\Options::is_on( 'cache', 'cache_mobile' ) && \Lumen\Support\Options::is_on( 'cache', 'cache_mobile_separate' ) ) ) {
			$args['headers']['User-Agent'] = 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Mobile Safari/537.36';
			wp_remote_get( $url, $args );
		}
		return [ 'ok' => $code >= 200 && $code < 400, 'code' => $code, 'ms' => $ms, 'cache' => $cache ];
	}
}
