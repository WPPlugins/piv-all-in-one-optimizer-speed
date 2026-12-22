<?php
namespace Lumen\Modules\Files\Critical;

use Lumen\Support\Buffer;
use Lumen\Support\Context;

defined( 'ABSPATH' ) || exit;

/** Adds the small measuring script to guest pages of templates that still need samples. */
final class Collector {

	public function boot(): void {
		if ( ! Endpoint::enabled() ) {
			return;
		}
		Buffer::init();
		add_filter( Buffer::HOOK, [ $this, 'inject' ], 61 );
	}

	private function allowed(): bool {
		if ( is_user_logged_in() || is_404() || is_search() || is_feed() || is_preview() || is_customize_preview() || post_password_required() ) {
			return false;
		}
		if ( function_exists( 'http_response_code' ) && (int) http_response_code() !== 200 ) {
			return false;
		}
		return (bool) apply_filters( 'lumen_critical_collect_allowed', true );
	}

	public function inject( string $html ): string {
		if ( ! $this->allowed() ) {
			return $html;
		}
		$key = Template::key();
		if ( '' === $key ) {
			return $html;
		}
		$device = Template::device();
		if ( Context::device() !== $device || ! Store::wants_samples( $key, $device ) ) {
			return $html; // with one shared cache file only desktop visits are measured
		}
		$file = LUMEN_DIR . 'assets/critical.min.js';
		$code = is_file( $file ) ? trim( (string) file_get_contents( $file ) ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions
		$pos  = strripos( $html, '</body>' );
		if ( '' === $code || false === $pos ) {
			return $html;
		}
		$nonce  = preg_match( '#<script\b[^>]*\snonce\s*=\s*["\']([^"\']+)["\']#i', $html, $nm ) ? ' nonce="' . esc_attr( $nm[1] ) . '"' : '';
		$config = wp_json_encode(
			[
				'ajax'   => admin_url( 'admin-ajax.php' ),
				'key'    => $key,
				'device' => $device,
				'token'  => Endpoint::token( $key, $device ),
				'delay'  => (int) apply_filters( 'lumen_critical_delay', 2500 ),
			],
			JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP
		);
		return substr_replace( $html, '<script' . $nonce . '>window.LumenCritical=' . $config . ';' . $code . '</script>', $pos, 0 );
	}
}
