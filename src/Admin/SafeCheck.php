<?php
/**
 * Safety net for risky optimizations: when a save newly turns one on, the home page is requested before and after.
 * If it loaded before but breaks after (server error, empty or truncated HTML), the save is rolled back.
 *
 * It catches fatal errors and broken output. It cannot see JavaScript or layout problems in a browser, so
 * the usual advice to look at the site after enabling such options still applies.
 *
 * @package PIV_All_In_One_Optimizer
 */

namespace Lumen\Admin;

defined( 'ABSPATH' ) || exit;

final class SafeCheck {

	/** @var array<string,string[]> tab => option keys that rewrite the page output or its scripts/styles. */
	private const RISKY = [
		'files' => [ 'minify_css', 'minify_js', 'remove_unused_css', 'async_css', 'defer_js', 'delay_js', 'critical_css_auto' ],
		'media' => [ 'lazyload_images', 'lazyload_css_bg', 'lazyload_iframes', 'lazyload_youtube', 'self_host_google_fonts', 'image_dimensions', 'optimize_lcp', 'preload_fonts' ],
		'image_optimization' => [ 'img_nextgen_enabled' ],
	];

	/** @return string[] Risky options this save turns on (off before, on now). */
	public static function newly_enabled( string $tab, array $old, array $new ): array {
		$out = [];
		foreach ( self::RISKY[ $tab ] ?? [] as $key ) {
			if ( ! empty( $new[ $key ] ) && empty( $old[ $key ] ) ) {
				$out[] = $key;
			}
		}
		return $out;
	}

	/** True when the home page answers with a complete HTML document. A unique query string skips the page cache. */
	public static function probe(): bool {
		if ( defined( 'LUMEN_SAFE_CHECK_DISABLE' ) && LUMEN_SAFE_CHECK_DISABLE ) {
			return true;
		}
		$url  = add_query_arg( 'lumen_probe', wp_generate_password( 8, false ), home_url( '/' ) );
		$res  = wp_remote_get(
			$url,
			[
				'timeout'     => 15,
				'redirection' => 3,
				'sslverify'   => (bool) apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core HTTP API filter.
				'headers'     => [ 'Cache-Control' => 'no-cache' ],
			]
		);
		if ( is_wp_error( $res ) ) {
			return false;
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$body = (string) wp_remote_retrieve_body( $res );
		return $code >= 200 && $code < 400 && strlen( $body ) > 200 && false !== stripos( $body, '</html>' );
	}
}
