<?php
namespace Lumen\Modules\Preload;

use Lumen\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Configures the native Speculation Rules of WordPress core (6.8+).
 */
final class Speculative {

	public function boot(): void {
		$mode      = (string) Options::get( 'preload', 'speculative_mode', '' );
		$eagerness = (string) Options::get( 'preload', 'speculative_eagerness', '' );
		if ( $mode === '' && $eagerness === '' ) {
			return;
		}
		if ( $mode === 'disabled' ) {
			add_filter( 'wp_speculation_rules_configuration', '__return_null' );
			return;
		}
		if ( class_exists( 'WooCommerce' ) ) {
			add_filter( 'wp_speculation_rules_href_exclude_paths', static function ( $paths ) {
				$paths   = (array) $paths;
				$paths[] = '/checkout/';
				$paths[] = '/cart/';
				// Real (possibly translated or renamed) WooCommerce pages, plus cart-changing links.
				foreach ( [ 'cart', 'checkout' ] as $page ) {
					$path = function_exists( 'wc_get_page_permalink' ) ? (string) wp_parse_url( (string) wc_get_page_permalink( $page ), PHP_URL_PATH ) : '';
					if ( '' !== $path && '/' !== $path ) {
						$paths[] = $path;
					}
				}
				$account = function_exists( 'wc_get_page_permalink' ) ? (string) wp_parse_url( (string) wc_get_page_permalink( 'myaccount' ), PHP_URL_PATH ) : '';
				$paths[] = ( '' !== $account && '/' !== $account ? untrailingslashit( $account ) : '/my-account' ) . '/*';
				$paths[] = '/*\?*(^|&)add-to-cart=*';
				$paths[] = '/*\?*(^|&)removed_item=*';
				return array_values( array_unique( $paths ) );
			} );
		}
		add_filter( 'wp_speculation_rules_configuration', static function ( $config ) use ( $mode, $eagerness ) {
			if ( is_array( $config ) ) {
				if ( in_array( $mode, [ 'prefetch', 'prerender' ], true ) ) {
					$config['mode'] = $mode;
				}
				if ( in_array( $eagerness, [ 'conservative', 'moderate', 'eager' ], true ) ) {
					$config['eagerness'] = $eagerness;
				}
			}
			return $config;
		} );
	}
}
