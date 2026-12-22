<?php
namespace Lumen\Modules\Files\Critical;

use Lumen\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Public endpoint that receives the above-the-fold vocabulary of a template. Protections: signed token per
 * (template, device), body size limit, rate limit, strict token format, hard caps on stored tokens. Visitors
 * cannot supply CSS: they only name classes/ids/tags, and the CSS is cut from the site's own files.
 */
final class Endpoint {

	private const MAX_BODY = 131072;

	public static function enabled(): bool {
		return Options::is_on( 'files', 'async_css' ) && Options::is_on( 'files', 'critical_css_auto' ) && ! Options::is_on( 'files', 'remove_unused_css' );
	}

	public function boot(): void {
		add_action( 'wp_ajax_nopriv_lumen_ccss', [ $this, 'handle' ] );
		add_action( 'wp_ajax_lumen_ccss', [ $this, 'handle' ] );
		add_action( 'lumen_ccss_cleanup', [ Store::class, 'cleanup' ] );
		if ( self::enabled() ) {
			add_action(
				'init',
				static function () {
					if ( ! wp_next_scheduled( 'lumen_ccss_cleanup' ) ) {
						wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'lumen_ccss_cleanup' );
					}
				}
			);
			add_action( 'save_post', [ $this, 'on_save' ], 10, 2 );
			add_action( 'switch_theme', [ Store::class, 'clear' ] );
		}
	}

	/** A page-builder or single page has its own entry; editing it makes the stored vocabulary stale. */
	public function on_save( $post_id, $post ): void {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) || ! $post ) {
			return;
		}
		Store::forget( 'post-' . (int) $post_id );
	}

	public static function token( string $key, string $device ): string {
		return \Lumen\Modules\Beacon\Endpoint::token( 'ccss:' . $key, $device );
	}

	private function fail( string $code, int $status = 400 ): void {
		wp_send_json_error( [ 'code' => $code ], $status );
	}

	/**
	 * Keeps only plain identifiers: no whitespace, quotes, angle brackets, backslashes or control characters.
	 *
	 * @param mixed $list   Reported names.
	 * @param int   $limit  Maximum number of names kept.
	 * @param bool  $is_tag True for element names (letters, digits, hyphen, colon; lower-cased).
	 * @return string[]
	 */
	private static function names( $list, int $limit, bool $is_tag ): array {
		$out = [];
		foreach ( is_array( $list ) ? $list : [] as $name ) {
			if ( ! is_string( $name ) || '' === $name || strlen( $name ) > 80 ) {
				continue;
			}
			if ( $is_tag ) {
				$name = strtolower( $name );
				if ( ! preg_match( '#^[a-z][a-z0-9:_-]*$#', $name ) ) {
					continue;
				}
			} elseif ( ! preg_match( '#^[^\s"\'<>\\\\\x00-\x1f]+$#', $name ) ) {
				continue;
			}
			$out[] = $name;
			if ( count( $out ) >= $limit ) {
				break;
			}
		}
		return $out;
	}

	public function handle(): void {
		if ( ! self::enabled() ) {
			$this->fail( 'disabled' );
		}
		$key    = isset( $_POST['key'] ) ? sanitize_text_field( wp_unslash( $_POST['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- own signed token
		$device = isset( $_POST['device'] ) ? sanitize_key( wp_unslash( $_POST['device'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$token  = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$url    = isset( $_POST['url'] ) ? esc_url_raw( wp_unslash( $_POST['url'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$json   = isset( $_POST['results'] ) ? sanitize_textarea_field( wp_unslash( $_POST['results'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- own signed token

		if ( ! in_array( $device, [ 'mobile', 'desktop' ], true ) || ! preg_match( '#^[a-z0-9_-]{1,80}$#', $key ) || strlen( $json ) > self::MAX_BODY ) {
			$this->fail( 'invalid' );
		}
		if ( ! hash_equals( self::token( $key, $device ), $token ) ) {
			$this->fail( 'token', 403 );
		}
		if ( ! Store::wants_samples( $key, $device ) ) {
			wp_send_json_success( [ 'status' => 'enough' ] );
		}
		if ( ! \Lumen\Support\RateLimit::allow( 'ccss', 30 ) ) {
			$this->fail( 'rate', 429 );
		}
		$data = json_decode( $json, true );
		if ( ! is_array( $data ) ) {
			$this->fail( 'json' );
		}
		$clean = [];
		foreach ( [ 'classes' => 4000, 'ids' => 1000, 'tags' => 150 ] as $field => $limit ) {
			$clean[ $field ] = self::names( $data[ $field ] ?? null, $limit, 'tags' === $field );
		}
		$before = Store::vocab( $key, $device );
		if ( ! Store::merge( $key, $device, $clean, \Lumen\Support\RateLimit::visitor() ) ) {
			$this->fail( 'store', 500 );
		}

		// Once the vocabulary becomes usable (and when it is complete) the page that reported it is rebuilt
		// without its cached copy, so the optimization shows up right away.
		$after = Store::vocab( $key, $device );
		if ( $after && $after['samples'] > (int) ( $before['samples'] ?? 0 ) && \Lumen\Cache\Config::enabled() && in_array( $after['samples'], [ Store::MIN_SAMPLES, Store::MAX_SAMPLES ], true ) ) {
			$host = wp_parse_url( $url, PHP_URL_HOST );
			if ( $host && 0 === strcasecmp( (string) $host, (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) ) {
				\Lumen\Cache\Purge::url( $url );
			}
		}
		wp_send_json_success( [ 'status' => 'saved' ] );
	}
}
