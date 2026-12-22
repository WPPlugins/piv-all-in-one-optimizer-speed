<?php
namespace Lumen\Modules\Files;

use Lumen\Modules\Files\Critical\Collector;
use Lumen\Modules\Files\Critical\Endpoint as CriticalEndpoint;
use Lumen\Modules\Files\Critical\Generator;
use Lumen\Modules\Files\Critical\Store as CriticalStore;
use Lumen\Modules\Files\Critical\Template;
use Lumen\Support\Buffer;
use Lumen\Support\Files;
use Lumen\Support\Html;
use Lumen\Support\Matcher;
use Lumen\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Asynchronous CSS loading: stylesheets stop blocking rendering, and manually provided critical CSS
 * is inserted into <head>. Without critical CSS (or with "Remove unused CSS" enabled) nothing changes.
 */
final class AsyncCss {

	public function boot(): void {
		if ( ! Options::is_on( 'files', 'async_css' ) || Options::is_on( 'files', 'remove_unused_css' ) ) {
			return;
		}
		$auto = Options::is_on( 'files', 'critical_css_auto' );
		if ( ! $auto && trim( (string) Options::get( 'files', 'critical_css', '' ) ) === '' ) {
			return;
		}
		Buffer::init();
		add_filter( Buffer::HOOK, [ $this, 'process' ], 55 );
		if ( $auto ) {
			( new Collector() )->boot();
		}
	}

	/**
	 * Stylesheets that process() turns into asynchronous ones. Kept in one place so the critical CSS is cut from
	 * exactly the files that stop being render-blocking.
	 *
	 * @param array<int,string> $exclude Exclusion patterns.
	 */
	private static function eligible( array $atts, array $exclude ): ?array {
		$rel   = array_filter( preg_split( '#\s+#', strtolower( (string) ( $atts['rel'] ?? '' ) ) ) );
		$href  = html_entity_decode( (string) ( $atts['href'] ?? '' ), ENT_QUOTES );
		$media = strtolower( trim( (string) ( $atts['media'] ?? '' ) ) );

		if ( $href === '' || ! in_array( 'stylesheet', $rel, true ) ) {
			return null;
		}
		if ( in_array( 'alternate', $rel, true ) || $media === 'print' || array_key_exists( 'disabled', $atts ) || array_key_exists( 'data-no-async', $atts ) || ( $exclude && Matcher::any( $href, $exclude ) ) ) {
			return null;
		}
		return [ 'href' => $href, 'media' => $media ];
	}

	/**
	 * Critical CSS for this template, cut from the page's own stylesheets using the vocabulary reported by visitors.
	 *
	 * @return array{css:string,skip:array<string,bool>}|null Null while there is no usable vocabulary yet.
	 */
	private function auto( string $masked, array $exclude ): ?array {
		if ( is_user_logged_in() ) {
			return null;
		}
		$key = Template::key();
		if ( '' === $key ) {
			return null;
		}
		$device = Template::device();
		$vocab  = CriticalStore::usable( $key, $device );
		if ( ! $vocab ) {
			return null;
		}

		$sheets = [];
		$skip   = [];
		$sig    = [ LUMEN_VERSION, (string) $vocab['rev'] ];
		if ( preg_match_all( '#<link\b[^>]*>#i', $masked, $m ) ) {
			foreach ( $m[0] as $tag ) {
				$atts = Html::atts( \Lumen\Support\Rx::replace( '#^<link#i', '', rtrim( $tag, '>' ) ) );
				$info = self::eligible( $atts, $exclude );
				if ( ! $info ) {
					continue;
				}
				$file  = Files::from_url( $info['href'] );
				$media = Generator::media( $info['media'] );
				if ( ! $file || ! preg_match( '#\.css$#i', $file ) || null === $media ) {
					// A stylesheet we cannot read (CDN, odd media query) is left render-blocking: async loading it would flash unstyled content.
					$skip[ $info['href'] ] = true;
					continue;
				}
				$base     = strtok( \Lumen\Support\Url::resolve( $info['href'], home_url( '/' ) ), '?' );
				$sheets[] = [ 'file' => $file, 'base' => (string) $base, 'media' => $media ];
				$sig[]    = md5( $file . '|' . filemtime( $file ) . '|' . filesize( $file ) . '|' . $media );
			}
		}
		if ( ! $sheets ) {
			return null;
		}

		$hash = md5( implode( '|', $sig ) );
		$css  = CriticalStore::css_get( $key, $device, $hash );
		if ( null === $css ) {
			$fail = 'lumen_ccss_fail_' . substr( CriticalStore::id( $key, $device ), 0, 12 ) . substr( $hash, 0, 12 );
			if ( get_transient( $fail ) ) {
				return null;
			}
			$css = Generator::build( $sheets, CriticalStore::to_vocabulary( $vocab ) );
			if ( null === $css || '' === trim( $css ) ) {
				set_transient( $fail, 1, 10 * MINUTE_IN_SECONDS ); // too big or out of time: keep the normal CSS and retry later
				return null;
			}
			CriticalStore::css_put( $key, $device, $hash, $css );
		}
		return [ 'css' => $css, 'skip' => $skip ];
	}

	public function process( string $html ): string {
		if ( defined( 'DONOTASYNCCSS' ) && DONOTASYNCCSS ) {
			return $html;
		}
		$exclude  = array_values( array_filter( (array) Options::get( 'files', 'async_css_exclusions', [] ), 'strlen' ) );
		$critical = trim( (string) Options::get( 'files', 'critical_css', '' ) );
		$store    = [];
		$masked   = Html::mask( $html, $store );
		$first    = null;
		$skip     = [];
		if ( CriticalEndpoint::enabled() ) {
			$auto = $this->auto( $masked, $exclude );
			if ( $auto ) {
				$critical = trim( $critical . $auto['css'] );
				$skip     = $auto['skip'];
			}
		}
		if ( '' === $critical ) {
			return $html; // nothing to show while the stylesheets load: keep them render-blocking
		}
		// A strict CSP (script-src 'nonce-...') blocks inline onload="" handlers, so the stylesheets would
		// never be activated. When the page uses nonces, a single nonce'd listener replaces the handlers.
		$nonce    = Html::nonce( $html );

		$masked = \Lumen\Support\Rx::callback( '#<link\b[^>]*>#i', function ( $m ) use ( $exclude, &$first, $nonce, $skip ) {
			$atts = Html::atts( \Lumen\Support\Rx::replace( '#^<link#i', '', rtrim( $m[0], '>' ) ) );
			$info = self::eligible( $atts, $exclude );
			if ( ! $info || isset( $skip[ $info['href'] ] ) ) {
				return $m[0];
			}
			$async                 = $atts;
			$async['rel']          = 'preload';
			$async['as']           = 'style';
			if ( $nonce === '' ) {
				$async['onload'] = "this.onload=null;this.rel='stylesheet'";
			}
			$async['data-lumen-async'] = null;
			$tag                   = '<link ' . Html::atts_string( $async ) . ' />';
			if ( $first === null ) {
				$first = true;
				$tag   = "\x01LMN_CRITICAL\x01" . $tag;
			}
			return $tag . '<noscript>' . $m[0] . '</noscript>';
		}, $masked );

		if ( $first === null ) {
			return $html;
		}
		$style  = Html::inline_style( 'lumen-critical', $critical, $nonce );
		if ( $nonce !== '' ) {
			// Capturing 'load' listener on document (load does not bubble, but capture sees every <link>), plus a
			// DOMContentLoaded fallback in case a stylesheet finished loading before the listener existed.
			$style .= wp_get_inline_script_tag(
				'document.addEventListener("load",function(e){var l=e.target;if(l&&l.tagName==="LINK"&&l.rel==="preload"&&l.hasAttribute("data-lumen-async")){l.rel="stylesheet";}},true);document.addEventListener("DOMContentLoaded",function(){var q=document.querySelectorAll("link[data-lumen-async]");for(var i=0;i<q.length;i++){if(q[i].rel==="preload"){q[i].rel="stylesheet";}}});',
				[ 'nonce' => $nonce ]
			);
		}
		$masked = str_replace( "\x01LMN_CRITICAL\x01", $style, $masked );
		return Html::unmask( $masked, $store );
	}
}
