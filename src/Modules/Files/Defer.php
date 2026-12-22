<?php
namespace Lumen\Modules\Files;

use Lumen\Support\Buffer;
use Lumen\Support\Html;
use Lumen\Support\Matcher;
use Lumen\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Deferred JavaScript loading: defer for external scripts; inline scripts that depend
 * on jQuery or on a deferred parent script (-js-after) run after DOMContentLoaded.
 */
final class Defer {

	private const JS_TYPES = [ '', 'text/javascript', 'application/javascript', 'text/ecmascript', 'application/ecmascript' ];

	public function boot(): void {
		if ( ! Options::is_on( 'files', 'defer_js' ) ) {
			return;
		}
		Buffer::init();
		add_filter( Buffer::HOOK, [ $this, 'process' ], 30 );
	}

	public function process( string $html ): string {
		$exclude = (array) Options::get( 'files', 'exclude_defer_js', [] );
		$store   = [];
		$masked  = Html::mask( $html, $store );

		$deferred_ids    = [];
		$jquery_deferred = true;

		// 1. External scripts.
		$masked = \Lumen\Support\Rx::callback( '#<script\b([^>]*)>\s*</script>#i', function ( $m ) use ( $exclude, &$deferred_ids, &$jquery_deferred ) {
			$atts = Html::atts( $m[1] );
			$src  = (string) ( $atts['src'] ?? '' );
			if ( $src === '' || ! $this->is_js( $atts ) ) {
				return $m[0];
			}
			$is_jquery = (bool) preg_match( '#/jquery(?:\.min)?\.js|jquery-core#i', $src );
			$skip      = array_key_exists( 'defer', $atts ) || array_key_exists( 'async', $atts )
				|| array_key_exists( 'nomodule', $atts ) || array_key_exists( 'data-no-defer', $atts )
				|| ( $exclude && Matcher::any( html_entity_decode( $m[0], ENT_QUOTES ), $exclude ) );
			if ( $skip ) {
				if ( $is_jquery && ! array_key_exists( 'defer', $atts ) ) {
					$jquery_deferred = false;
				}
				return $m[0];
			}
			if ( ! empty( $atts['id'] ) ) {
				$deferred_ids[ $atts['id'] ] = true;
			}
			return '<script' . $m[1] . ' defer></script>';
		}, $masked );

		// 2. Inline scripts that must run after the deferred ones.
		$masked = \Lumen\Support\Rx::callback( '#<script\b([^>]*)>(.*?)</script>#is', function ( $m ) use ( $exclude, $deferred_ids, $jquery_deferred ) {
			$atts = Html::atts( $m[1] );
			$body = $m[2];
			if ( isset( $atts['src'] ) || ! $this->is_js( $atts ) || array_key_exists( 'data-no-defer', $atts ) || trim( $body ) === '' ) {
				return $m[0];
			}
			if ( $exclude && Matcher::any( $body, $exclude ) ) {
				return $m[0];
			}

			$wrap = false;
			$id   = (string) ( $atts['id'] ?? '' );
			if ( $id !== '' && substr( $id, -9 ) === '-js-after' ) {
				$wrap = isset( $deferred_ids[ substr( $id, 0, -9 ) . '-js' ] );
			}
			if ( ! $wrap && $jquery_deferred && preg_match( '#\bjQuery\b|\$\s*\(|\$\.#', $body ) ) {
				$wrap = true;
			}
			if ( ! $wrap ) {
				return $m[0];
			}

			$json = wp_json_encode( $body, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP );
			// The nonce of the original tag is forwarded so a strict CSP (script-src 'nonce-...') keeps working.
			return '<script' . $m[1] . '>(function(n){document.addEventListener("DOMContentLoaded",function(){var s=document.createElement("script");if(n){s.nonce=n;}s.text=' . $json . ';document.head.appendChild(s);document.head.removeChild(s);});})(document.currentScript&&document.currentScript.nonce);</script>';
		}, $masked );

		return Html::unmask( $masked, $store );
	}

	private function is_js( array $atts ): bool {
		return in_array( strtolower( (string) ( $atts['type'] ?? '' ) ), self::JS_TYPES, true );
	}
}
