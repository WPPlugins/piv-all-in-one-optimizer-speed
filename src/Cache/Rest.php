<?php
/**
 * REST endpoint to purge the page cache from deploy scripts: POST /wp-json/piv/v1/purge
 *
 * Needs an administrator (cookie + nonce, or an Application Password over HTTPS).
 *
 * @package PIV_All_In_One_Optimizer
 */

namespace Lumen\Cache;

defined( 'ABSPATH' ) || exit;

final class Rest {

	public function boot(): void {
		add_action( 'rest_api_init', [ $this, 'routes' ] );
	}

	public function routes(): void {
		register_rest_route(
			'piv/v1',
			'/purge',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'purge' ],
				'permission_callback' => static fn() => current_user_can( 'manage_options' ),
				'args'                => [
					'url' => [
						'type'              => 'string',
						'required'          => false,
						'sanitize_callback' => 'esc_url_raw',
						'validate_callback' => static function ( $value ) {
							if ( '' === (string) $value ) {
								return true;
							}
							$home = untrailingslashit( home_url() );
							$url  = (string) $value;
							// Same origin only: "https://example.com.evil.com" must not pass a plain prefix check.
							return 0 === strpos( $url, $home ) && in_array( substr( $url, strlen( $home ), 1 ), [ '', '/', '?', '#' ], true );
						},
						'description'       => 'Purge only this URL of the site (with its pagination); omit to purge everything.',
					],
				],
			]
		);
	}

	public function purge( \WP_REST_Request $request ): \WP_REST_Response {
		$url = (string) $request->get_param( 'url' );
		$n   = '' !== $url ? Purge::url( $url, true ) : Purge::all();
		return new \WP_REST_Response( [ 'purged' => true, 'files_removed_now' => (int) $n, 'scope' => '' !== $url ? $url : 'all' ] );
	}
}
