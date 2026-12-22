<?php
/**
 * Site Health tests: page-cache drop-in, WP_CACHE, and whether the plugin's private folders can be downloaded.
 *
 * @package PIV_All_In_One_Optimizer
 */

namespace Lumen\Admin;

use Lumen\Cache\Config;
use Lumen\Cache\Installer;
use Lumen\Modules\Media\ImageOptimize\Store;

defined( 'ABSPATH' ) || exit;

final class SiteHealth {

	private const TRANSIENT = 'lumen_exposure_probe';

	public function register(): void {
		add_filter( 'site_status_tests', [ $this, 'tests' ] );
		add_action( 'lumen_settings_saved', static function () {
			delete_transient( self::TRANSIENT );
		} );
	}

	/** @param array $tests */
	public function tests( $tests ) {
		$tests['direct']['lumen_cache']    = [
			'label' => __( 'Page cache setup', 'piv-all-in-one-optimizer-speed' ),
			'test'  => [ $this, 'test_cache' ],
		];
		$tests['direct']['lumen_exposure'] = [
			'label' => __( 'Private folders are not downloadable', 'piv-all-in-one-optimizer-speed' ),
			'test'  => [ $this, 'test_exposure' ],
		];
		$tests['direct']['lumen_environment'] = [
			'label' => __( 'Server capabilities', 'piv-all-in-one-optimizer-speed' ),
			'test'  => [ $this, 'test_environment' ],
		];
		return $tests;
	}

	/** Cache folder permissions, image libraries and Brotli: things that silently reduce what the plugin can do. */
	public function test_environment(): array {
		$problems = [];
		$dir      = rtrim( Config::dir(), '/' );
		if ( Config::enabled() && is_dir( $dir ) && ! wp_is_writable( $dir ) ) {
			$problems[] = esc_html__( 'The page-cache folder is not writable, so no pages can be cached.', 'piv-all-in-one-optimizer-speed' );
		}
		if ( ! \Lumen\Modules\Media\ImageOptimize\Compressor::is_available() ) {
			$problems[] = esc_html__( 'Neither GD nor Imagick can compress images on this server, so image optimization is unavailable.', 'piv-all-in-one-optimizer-speed' );
		}
		if ( \Lumen\Support\Request::proxy_masks_visitors() ) {
			$problems[] = esc_html__( 'A reverse proxy hides visitor addresses, so the login limit and rate limits treat all visitors as one. Add define( \'LUMEN_TRUST_PROXY_HEADERS\', true ); to wp-config.php (and LUMEN_TRUSTED_PROXY_COUNT if several proxies are chained).', 'piv-all-in-one-optimizer-speed' );
		}
		if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
			$problems[] = esc_html__( 'WP-Cron is disabled. Cache expiry, warm-up and database cleanup only run if a system cron calls wp-cron.php.', 'piv-all-in-one-optimizer-speed' );
		}
		if ( ! $problems ) {
			$note = function_exists( 'brotli_compress' ) ? esc_html__( 'Cache folder, image libraries and Brotli are available.', 'piv-all-in-one-optimizer-speed' ) : esc_html__( 'Cache folder and image libraries are fine. Installing the PHP brotli extension would let cached pages be sent smaller than gzip.', 'piv-all-in-one-optimizer-speed' );
			return $this->result( 'good', __( 'Server capabilities are fine', 'piv-all-in-one-optimizer-speed' ), $note, 'lumen_environment' );
		}
		return $this->result( 'recommended', __( 'Server limitations found', 'piv-all-in-one-optimizer-speed' ), implode( ' ', $problems ), 'lumen_environment' );
	}

	private function result( string $status, string $label, string $description, string $test, string $badge = 'Performance', string $color = 'blue' ): array {
		return [
			'label'       => $label,
			'status'      => $status,
			'badge'       => [ 'label' => $badge, 'color' => $color ],
			'description' => '<p>' . $description . '</p>',
			'actions'     => '',
			'test'        => $test,
		];
	}

	public function test_cache(): array {
		if ( ! Config::enabled() ) {
			return $this->result( 'good', __( 'Page cache is turned off', 'piv-all-in-one-optimizer-speed' ), esc_html__( 'Nothing to check: the page cache is not enabled.', 'piv-all-in-one-optimizer-speed' ), 'lumen_cache' );
		}
		if ( Installer::dropin_status() === 'foreign' ) {
			return $this->result(
				'critical',
				__( 'Another plugin owns advanced-cache.php', 'piv-all-in-one-optimizer-speed' ),
				esc_html__( 'The page cache drop-in belongs to another caching plugin, so the plugin cannot serve cached pages. Deactivate the other caching plugin or turn the Page cache off.', 'piv-all-in-one-optimizer-speed' ),
				'lumen_cache',
				'Performance',
				'red'
			);
		}
		if ( Installer::dropin_status() === 'missing' || ! in_array( Installer::wp_cache_state(), [ 'on', 'added' ], true ) ) {
			return $this->result(
				'recommended',
				__( 'Page cache is not fully installed', 'piv-all-in-one-optimizer-speed' ),
				esc_html__( 'The drop-in file or the WP_CACHE constant is missing, so cached pages are written but not served early. Save the Cache settings once more; if wp-config.php is read-only add define( \'WP_CACHE\', true ); to it manually.', 'piv-all-in-one-optimizer-speed' ),
				'lumen_cache'
			);
		}
		return $this->result( 'good', __( 'Page cache is installed correctly', 'piv-all-in-one-optimizer-speed' ), esc_html__( 'The drop-in and the WP_CACHE constant are in place.', 'piv-all-in-one-optimizer-speed' ), 'lumen_cache' );
	}

	/**
	 * Requests a harmless probe file from each private folder. On Apache/LiteSpeed the .htaccess denies it; Nginx ignores
	 * .htaccess, so this is where an open folder shows up.
	 *
	 * @return string[] URLs that answered with the probe content.
	 */
	private function exposed(): array {
		$cached = get_transient( self::TRANSIENT );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$targets = [];
		if ( Config::enabled() ) {
			$targets[ rtrim( Config::dir(), '/' ) . '/piv-probe.html' ] = content_url( 'cache/' . basename( untrailingslashit( Config::dir() ) ) . '/piv-probe.html' );
		}
		$uploads = wp_get_upload_dir();
		if ( is_dir( Store::backup_root() ) && ! empty( $uploads['baseurl'] ) ) {
			$targets[ Store::backup_root() . 'piv-probe.txt' ] = \Lumen\Support\Paths::url( basename( untrailingslashit( Store::backup_root() ) ) ) . 'piv-probe.txt';
		}
		$open = [];
		foreach ( $targets as $path => $url ) {
			$token = wp_generate_password( 16, false );
			if ( false === @file_put_contents( $path, $token ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents,WordPress.PHP.NoSilencedErrors
				continue;
			}
			$res = wp_remote_get( $url, [ 'timeout' => 5, 'redirection' => 0, 'sslverify' => (bool) apply_filters( 'https_local_ssl_verify', false ) ] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core HTTP API filter.
			if ( ! is_wp_error( $res ) && 200 === (int) wp_remote_retrieve_response_code( $res ) && false !== strpos( (string) wp_remote_retrieve_body( $res ), $token ) ) {
				$open[] = $url;
			}
			wp_delete_file( $path );
		}
		set_transient( self::TRANSIENT, $open, 6 * HOUR_IN_SECONDS );
		return $open;
	}

	public function test_exposure(): array {
		$open = $this->exposed();
		if ( ! $open ) {
			return $this->result( 'good', __( 'Private folders are protected', 'piv-all-in-one-optimizer-speed' ), esc_html__( 'The page-cache folder and the image backup folder cannot be downloaded directly.', 'piv-all-in-one-optimizer-speed' ), 'lumen_exposure', 'Security', 'blue' );
		}
		$snippet = 'location ~* /(cache/lumen-pages[^/]*|uploads/piv-all-in-one-optimizer-speed/(backups|dynamic)-[^/]+)/ { deny all; }';
		return $this->result(
			'critical',
			__( 'Private folders can be downloaded', 'piv-all-in-one-optimizer-speed' ),
			sprintf(
				/* translators: 1: list of URLs, 2: Nginx rule */
				esc_html__( 'These addresses answered with file content: %1$s. This usually means Nginx, which ignores .htaccess. Add this rule to the server configuration and reload Nginx: %2$s', 'piv-all-in-one-optimizer-speed' ),
				esc_html( implode( ', ', $open ) ),
				'<code>' . esc_html( $snippet ) . '</code>'
			),
			'lumen_exposure',
			'Security',
			'red'
		);
	}
}
