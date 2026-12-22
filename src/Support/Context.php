<?php
namespace Lumen\Support;

defined( 'ABSPATH' ) || exit;

final class Context {

	/** Emergency switch: add ?lumen_off to any URL. */
	public static function is_off(): bool {
		return isset( $_GET['lumen_off'] ); // phpcs:ignore WordPress.Security.NonceVerification -- only checks that the flag is present.
	}

	/** Visual builders and preview mode: the output is left untouched. */
	public static function is_builder(): bool {
		static $result = null;
		if ( $result !== null ) {
			return $result;
		}
		$flags = [ 'elementor-preview', 'et_fb', 'fl_builder', 'ct_builder', 'bricks', 'vc_editable', 'brizy-edit', 'oxygen_iframe', 'customize_changeset_uuid', 'preview' ];
		foreach ( $flags as $flag ) {
			if ( isset( $_GET[ $flag ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
				// A public visitor can add ?preview= to any URL; only a logged-in user can really be previewing.
				if ( 'preview' === $flag && function_exists( 'is_user_logged_in' ) && ! is_user_logged_in() ) {
					continue;
				}
				return $result = true;
			}
		}
		if ( class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->preview ) && \Elementor\Plugin::$instance->preview->is_preview_mode() ) {
			return $result = true;
		}
		return $result = false;
	}

	public static function is_woocommerce(): bool {
		return function_exists( 'is_woocommerce' ) && ( is_woocommerce() || ( function_exists( 'is_cart' ) && ( is_cart() || is_checkout() || is_account_page() ) ) );
	}

	public static function device(): string {
		return wp_is_mobile() ? 'mobile' : 'desktop';
	}

	/**
	 * Matches the current request against a comma-separated list of "locations":
	 * front (home page), blog (posts page), or a post/page ID.
	 *
	 * @param string|array $locations
	 */
	public static function location_matches( $locations ): bool {
		$tokens = is_array( $locations ) ? $locations : explode( ',', (string) $locations );
		$tokens = array_values( array_filter( array_map( static fn( $t ) => strtolower( trim( (string) $t ) ), $tokens ), 'strlen' ) );
		if ( ! $tokens ) {
			return false;
		}

		$queried_id = (string) get_queried_object_id();
		if ( is_front_page() ) {
			if ( in_array( 'front', $tokens, true ) ) {
				return true;
			}
			$front_id = (string) (int) get_option( 'page_on_front' );
			if ( $front_id !== '0' && in_array( $front_id, $tokens, true ) ) {
				return true;
			}
		}
		if ( is_singular() ) {
			return $queried_id !== '0' && in_array( $queried_id, $tokens, true );
		}
		if ( is_home() && in_array( 'blog', $tokens, true ) ) {
			return true;
		}
		if ( function_exists( 'is_shop' ) && is_shop() && function_exists( 'wc_get_page_id' ) ) {
			return in_array( (string) wc_get_page_id( 'shop' ), $tokens, true );
		}
		return false;
	}
}
