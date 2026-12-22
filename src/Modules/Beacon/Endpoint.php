<?php
namespace Lumen\Modules\Beacon;

use Lumen\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Public endpoint that stores beacon data. Protection: signed token for a specific (URL, device) pair,
 * size limit, rate limit, strict validation, record count limit.
 */
final class Endpoint {

	private const MAX_BODY = 65536;

	public function boot(): void {
		add_action( 'wp_ajax_nopriv_lumen_beacon', [ $this, 'handle' ] );
		add_action( 'wp_ajax_lumen_beacon', [ $this, 'handle' ] );
		add_action( 'lumen_beacon_cleanup', [ Table::class, 'cleanup' ] );

		if ( Options::is_on( 'media', 'optimize_lcp' ) || Options::is_on( 'media', 'preload_fonts' ) ) {
			add_action( 'init', [ Table::class, 'maybe_install' ], 1 );
			add_action( 'init', [ $this, 'schedule' ] );
			add_action( 'save_post', [ $this, 'on_save' ], 10, 2 );
			add_action( 'switch_theme', [ Table::class, 'clear' ] );
		}
	}

	public function schedule(): void {
		if ( ! wp_next_scheduled( 'lumen_beacon_cleanup' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'lumen_beacon_cleanup' );
		}
	}

	/** Changing a post makes its page data stale. */
	public function on_save( $post_id, $post ): void {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) || ! $post || $post->post_status !== 'publish' ) {
			return;
		}
		$link = get_permalink( $post_id );
		if ( $link ) {
			Table::delete_url( Table::key( $link ) );
		}
	}

	public static function token( string $key, string $device ): string {
		return substr( hash_hmac( 'sha256', $key . '|' . $device, wp_salt( 'auth' ) ), 0, 40 );
	}

	private function fail( string $code, int $status = 400 ): void {
		wp_send_json_error( [ 'code' => $code ], $status );
	}

	public function handle(): void {
		if ( ! Options::is_on( 'media', 'optimize_lcp' ) && ! Options::is_on( 'media', 'preload_fonts' ) ) {
			$this->fail( 'disabled' );
		}
		$key    = isset( $_POST['key'] ) ? esc_url_raw( wp_unslash( $_POST['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- own signed token
		$device = isset( $_POST['device'] ) ? sanitize_key( wp_unslash( $_POST['device'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$token  = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$json   = isset( $_POST['results'] ) ? (string) wp_unslash( $_POST['results'] ) : ''; // phpcs:ignore WordPress.Security

		if ( ! in_array( $device, [ 'mobile', 'desktop' ], true ) || $key === '' || strlen( $json ) > self::MAX_BODY ) {
			$this->fail( 'invalid' );
		}
		if ( ! hash_equals( self::token( $key, $device ), $token ) ) {
			$this->fail( 'token', 403 );
		}
		$host = wp_parse_url( $key, PHP_URL_HOST );
		if ( ! $host || strcasecmp( $host, (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) !== 0 || Table::key( $key ) !== $key ) {
			$this->fail( 'url' );
		}

		if ( ! \Lumen\Support\RateLimit::allow( 'beacon', 20 ) ) {
			$this->fail( 'rate', 429 );
		}
		if ( Table::get( $key, $device ) ) {
			wp_send_json_success( [ 'status' => 'exists' ] );
		}

		$results = json_decode( $json, true );
		if ( ! is_array( $results ) ) {
			$this->fail( 'json' );
		}
		[ $lcp, $lcp_ms, $viewport, $fonts ] = Validator::results( $results, Frontend::font_exclusions() );

		if ( $lcp === 'not found' && ! $viewport && ! $fonts ) {
			// Nothing useful was found, but we still record it so the page is not measured every time.
			$lcp = 'not found';
		}
		// One anonymous visitor must not be able to set the LCP image and fonts for 14 days: the data is stored only
		// after a second, different visitor reports the same result.
		$visitor = md5( \Lumen\Support\Request::ip() . wp_salt( 'nonce' ) );
		$sample  = md5( (string) wp_json_encode( [ $lcp, $fonts ] ) );
		$pending = 'lumen_bp_' . md5( $key . '|' . $device );
		$first   = get_transient( $pending );
		if ( ! is_array( $first ) || ( $first['sample'] ?? '' ) !== $sample ) {
			set_transient( $pending, [ 'sample' => $sample, 'visitor' => $visitor ], HOUR_IN_SECONDS );
			wp_send_json_success( [ 'status' => 'pending' ] );
		}
		if ( hash_equals( (string) ( $first['visitor'] ?? '' ), $visitor ) ) {
			wp_send_json_success( [ 'status' => 'pending' ] );
		}
		delete_transient( $pending );
		if ( ! Table::save( $key, $device, $lcp, $lcp_ms, $viewport, $fonts ) ) {
			$this->fail( 'store', 500 );
		}
		if ( \Lumen\Cache\Config::enabled() ) {
			\Lumen\Cache\Purge::url( $key ); // the cached copy does not contain the optimizations for the new data
		}
		wp_send_json_success( [ 'status' => 'saved' ] );
	}
}
