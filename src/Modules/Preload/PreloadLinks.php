<?php
namespace Lumen\Modules\Preload;

use Lumen\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Preloads links on hover (link rel=prefetch).
 */
final class PreloadLinks {

	private const IMAGE_EXT = 'jpg|jpeg|gif|png|tiff|bmp|webp|avif|pdf|doc|docx|xls|xlsx|php';

	public function boot(): void {
		if ( ! Options::is_on( 'preload', 'preload_links' ) ) {
			return;
		}
		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue' ] );
	}

	public function enqueue(): void {
		if ( is_customize_preview() || is_preview() ) {
			return;
		}
		wp_enqueue_script( 'lumen-preload-links', \Lumen\Support\Assets::url( 'preload-links.js' ), [], LUMEN_VERSION, [ 'in_footer' => true, 'strategy' => 'defer' ] );
		wp_add_inline_script(
			'lumen-preload-links',
			'window.LumenPreloadLinks=' . wp_json_encode( $this->config() ) . ';',
			'before'
		);
	}

	private function config(): array {
		$config = [
			'excludeUris'       => $this->excluded_uris(),
			'usesTrailingSlash' => substr( (string) get_option( 'permalink_structure' ), -1 ) === '/',
			'imageExt'          => self::IMAGE_EXT,
			'fileExt'           => self::IMAGE_EXT . '|html|htm',
			'siteUrl'           => untrailingslashit( home_url() ),
			'onHoverDelay'      => 100,
			'rateThrottle'      => 3,
		];
		$filtered = apply_filters( 'lumen_preload_links_config', $config );
		return is_array( $filtered ) ? array_merge( $config, $filtered ) : $config;
	}

	private function excluded_uris(): string {
		$uris = [ '/refer/', '/go/', '/recommend/', '/recommends/', '/wp-admin', '/wp-json', '/wp-login.php', '/logout', '/feed' ];

		$login = (string) wp_parse_url( wp_login_url(), PHP_URL_PATH );
		if ( $login !== '' ) {
			$uris[] = $login;
		}
		if ( function_exists( 'wc_get_page_permalink' ) ) {
			foreach ( [ 'cart', 'checkout', 'myaccount' ] as $page ) {
				$path = (string) wp_parse_url( wc_get_page_permalink( $page ), PHP_URL_PATH );
				if ( $path !== '' && $path !== '/' ) {
					$uris[] = $path;
				}
			}
		}
		$uris = array_unique( array_filter( array_map( 'trim', (array) apply_filters( 'lumen_preload_links_exclusions', $uris ) ) ) );
		return implode( '|', array_map( static fn( $u ) => preg_quote( $u, '/' ), $uris ) );
	}
}
