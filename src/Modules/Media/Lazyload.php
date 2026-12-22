<?php
namespace Lumen\Modules\Media;

use Lumen\Support\Buffer;
use Lumen\Support\Html;
use Lumen\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Lazy loading of images, iframes and YouTube (replaced with a preview).
 * Images get an SVG placeholder and data-lazy-src; loading is done by assets/lazyload.js.
 */
final class Lazyload {

	private const EXCLUDED_ATTRIBUTES = [
		'data-src=', 'data-no-lazy=', 'data-lazy-original=', 'data-lazy-src=', 'data-lazysrc=', 'data-lazyload=',
		'data-bgposition=', 'data-envira-src=', 'fullurl=', 'lazy-slider-img=', 'data-srcset=', 'class="ls-l',
		'class="ls-bg', 'soliloquy-image', 'loading="eager"', 'swatch-img', 'data-height-percentage',
		'data-large_image', 'avia-bg-style-fixed', 'data-skip-lazy', 'skip-lazy', 'image-compare__',
		'data-lumen-preload', 'fetchpriority="high"',
	];
	private const EXCLUDED_SRC     = [ '/wpcf7_captcha/', 'timthumb.php?src', 'woocommerce/assets/images/placeholder.png' ];
	private const EXCLUDED_IFRAMES = [ 'gform_ajax_frame', 'data-no-lazy=', 'recaptcha/api/fallback', 'loading="eager"', 'data-skip-lazy', 'skip-lazy', 'google_ads_iframe_' ];

	private bool $images;
	private bool $iframes;
	private bool $youtube;
	private array $user;
	private array $dynamic = [];

	public function boot(): void {
		$this->images  = Options::is_on( 'media', 'lazyload_images' );
		$this->iframes = Options::is_on( 'media', 'lazyload_iframes' );
		$this->youtube = $this->iframes && Options::is_on( 'media', 'lazyload_youtube' );
		if ( ! $this->images && ! $this->iframes ) {
			return;
		}
		$user       = Options::get( 'media', 'exclude_lazyload', [] );
		$this->user = is_array( $user ) ? array_values( array_filter( $user, 'strlen' ) ) : [];

		Buffer::init();
		add_filter( Buffer::HOOK, [ $this, 'process' ], 18 );
		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue' ] );
		add_filter( 'style_loader_tag', [ $this, 'noscript_tag' ], 10, 2 );
	}

	public function enqueue(): void {
		if ( is_customize_preview() || is_preview() ) {
			return;
		}
		wp_enqueue_script( 'lumen-lazyload', \Lumen\Support\Assets::url( 'lazyload.js' ), [], LUMEN_VERSION, [ 'in_footer' => true, 'strategy' => 'defer' ] );
		$config = apply_filters( 'lumen_lazyload_config', [
			'threshold' => 300,
			'youtube'   => $this->youtube,
			'ytQuality' => 'hqdefault',
		] );
		wp_add_inline_script( 'lumen-lazyload', 'window.LumenLazy=' . wp_json_encode( $config ) . ';', 'before' );

		$this->enqueue_noscript_style();
		wp_register_style( 'lumen-lazyload', false, [], LUMEN_VERSION ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- no src; used only as a handle for wp_add_inline_style()
		wp_enqueue_style( 'lumen-lazyload' );
		if ( $this->youtube ) {
			wp_add_inline_style( 'lumen-lazyload', '.lmn-yt{position:relative;display:block;max-width:100%;overflow:hidden;background:#000 center/cover no-repeat;cursor:pointer;aspect-ratio:16/9}'
				. '.lmn-yt::after{content:"";position:absolute;left:50%;top:50%;width:68px;height:48px;margin:-24px 0 0 -34px;border-radius:14px;background:rgba(31,31,31,.82)}'
				. '.lmn-yt::before{content:"";position:absolute;z-index:1;left:50%;top:50%;margin:-11px 0 0 -7px;border-style:solid;border-width:11px 0 11px 20px;border-color:transparent transparent transparent #fff}'
				. '.lmn-yt:hover::after,.lmn-yt:focus-visible::after{background:#c00}'
				. '.wp-has-aspect-ratio .wp-block-embed__wrapper .lmn-yt{position:absolute;inset:0;width:100%;height:100%;aspect-ratio:auto}' );
		}
	}

	/** Only for browsers without JavaScript: hides the lazy placeholders that lazyload.js would otherwise fill. */
	private function enqueue_noscript_style(): void {
		wp_enqueue_style( 'lumen-lazyload-noscript', LUMEN_URL . 'assets/lazyload-noscript.css', [], LUMEN_VERSION );
	}

	/**
	 * The rule must apply only when scripts cannot run (otherwise placeholders would be hidden for everybody before
	 * lazyload.js runs), so the stylesheet link is wrapped in <noscript>; browsers with JavaScript never download it.
	 *
	 * @param string $tag    Link tag.
	 * @param string $handle Style handle.
	 */
	public function noscript_tag( $tag, $handle ) {
		return 'lumen-lazyload-noscript' === $handle ? '<noscript>' . trim( (string) $tag ) . '</noscript>' . "\n" : $tag;
	}

	private function excluded( string $haystack, array $extra = [] ): bool {
		foreach ( array_merge( $extra, $this->user, $this->dynamic ) as $needle ) {
			if ( $needle !== '' && stripos( $haystack, $needle ) !== false ) {
				return true;
			}
		}
		return false;
	}

	public function process( string $html ): string {
		if ( defined( 'DONOTLAZYLOAD' ) && DONOTLAZYLOAD ) {
			return $html;
		}
		$body = stripos( $html, '<body' );
		if ( $body === false ) {
			return $html;
		}
		$this->dynamic = array_values( array_filter( (array) apply_filters( 'lumen_lazyload_exclusions', [] ), 'strlen' ) );
		$store = [];
		$head  = substr( $html, 0, $body );
		$rest  = Html::mask( substr( $html, $body ), $store, true );

		if ( $this->iframes ) {
			$rest = $this->iframes( $rest );
		}
		if ( $this->images ) {
			$rest = \Lumen\Support\Rx::callback( '#<picture\b.*?</picture>|<img\b' . Html::ATTRS . '>#is', function ( $m ) {
				return strncasecmp( $m[0], '<picture', 8 ) === 0 ? $this->picture( $m[0] ) : $this->image( $m[0] );
			}, $rest );
		}
		return $head . Html::unmask( $rest, $store );
	}

	/* ---------- Images ---------- */

	private function strip_native( string $tag ): string {
		return \Lumen\Support\Rx::replace( '#\sloading\s*=\s*(["\'])(?:lazy|auto)\1#i', '', $tag );
	}

	private function placeholder( array $atts ): string {
		$w = isset( $atts['width'] ) && ctype_digit( (string) $atts['width'] ) ? (int) $atts['width'] : 0;
		$h = isset( $atts['height'] ) && ctype_digit( (string) $atts['height'] ) ? (int) $atts['height'] : 0;
		// An all-zero viewBox is invalid SVG; fall back to a neutral 1x1 when the tag has no usable dimensions.
		if ( $w <= 0 || $h <= 0 ) {
			$w = 1;
			$h = 1;
		}
		return "data:image/svg+xml,%3Csvg%20xmlns='http://www.w3.org/2000/svg'%20viewBox='0%200%20{$w}%20{$h}'%3E%3C/svg%3E";
	}

	private function image( string $tag ): string {
		$atts = Html::atts( \Lumen\Support\Rx::replace( '#^<img#i', '', rtrim( $tag, '>' ) ) );
		$src  = trim( (string) ( $atts['src'] ?? '' ) );

		if ( $this->excluded( $tag, self::EXCLUDED_ATTRIBUTES ) || $src === '' || $this->excluded( $src, self::EXCLUDED_SRC ) ) {
			return $this->strip_native( $tag );
		}
		if ( stripos( $src, 'data:' ) === 0 ) {
			return $tag;
		}

		$new = [];
		foreach ( $atts as $name => $value ) {
			if ( $name === 'src' ) {
				$new['src']           = $this->placeholder( $atts );
				$new['data-lazy-src'] = $src;
			} elseif ( $name === 'srcset' ) {
				$new['data-lazy-srcset'] = $value;
			} elseif ( $name === 'sizes' ) {
				$new['data-lazy-sizes'] = $value;
			} elseif ( $name === 'loading' && in_array( strtolower( (string) $value ), [ 'lazy', 'auto' ], true ) ) {
				continue;
			} else {
				$new[ $name ] = $value;
			}
		}
		return '<img ' . Html::atts_string( $new ) . '>' . '<noscript>' . $tag . '</noscript>';
	}

	private function picture( string $html ): string {
		if ( $this->excluded( $html, array_merge( self::EXCLUDED_ATTRIBUTES, self::EXCLUDED_SRC ) ) ) {
			return \Lumen\Support\Rx::callback( '#<img\b' . Html::ATTRS . '>#i', fn( $m ) => $this->strip_native( $m[0] ), $html );
		}
		$html = \Lumen\Support\Rx::replace( '#(<source\b[^>]*?[\s"\'])srcset(\s*=)#i', '$1data-lazy-srcset$2', $html );
		$html = \Lumen\Support\Rx::replace( '#(<source\b[^>]*?[\s"\'])sizes(\s*=)#i', '$1data-lazy-sizes$2', $html );
		return \Lumen\Support\Rx::callback( '#<img\b' . Html::ATTRS . '>#i', fn( $m ) => $this->image( $m[0] ), $html );
	}

	/* ---------- Iframes and YouTube ---------- */

	private function iframes( string $html ): string {
		return \Lumen\Support\Rx::callback( '#<iframe\b(' . Html::ATTRS . ')>.*?</iframe>#is', function ( $m ) {
			if ( $this->excluded( $m[0], self::EXCLUDED_IFRAMES ) ) {
				return $m[0];
			}
			$atts = Html::atts( $m[1] );
			$src  = trim( (string) ( $atts['src'] ?? '' ) );
			if ( $src === '' || stripos( $src, 'about:blank' ) === 0 || isset( $atts['data-lazy-src'] ) ) {
				return $m[0];
			}
			if ( $this->youtube ) {
				$yt = $this->youtube_player( $atts, $src, $m[0] );
				if ( $yt !== '' ) {
					return $yt;
				}
			}
			$new = [];
			foreach ( $atts as $name => $value ) {
				if ( $name === 'src' ) {
					$new['src']           = 'about:blank';
					$new['data-lazy-src'] = $src;
				} else {
					$new[ $name ] = $value;
				}
			}
			if ( ! isset( $new['loading'] ) ) {
				$new['loading'] = 'lazy';
			}
			return '<iframe ' . Html::atts_string( $new ) . '></iframe><noscript>' . $m[0] . '</noscript>';
		}, $html );
	}

	private function youtube_id( string $url ): string {
		if ( ! preg_match( '#^(?:https?:)?//(?:www\.)?(?:youtu\.be|youtube\.com|youtube-nocookie\.com)/(?:embed/|v/|watch/?\?v=)?([\w-]{11})#i', html_entity_decode( $url ), $m ) ) {
			return '';
		}
		return $m[1] === 'videoseries' ? '' : $m[1];
	}

	private function youtube_player( array $atts, string $src, string $original ): string {
		$id = $this->youtube_id( $src );
		if ( $id === '' ) {
			return '';
		}
		$clean = html_entity_decode( $src );
		$query = (string) wp_parse_url( $clean, PHP_URL_QUERY );
		$host  = (string) wp_parse_url( $clean, PHP_URL_HOST );
		$embed = ( stripos( $host, 'youtu.be' ) !== false ) ? 'https://www.youtube.com/embed/' . $id : preg_replace( '#\?.*$#', '', $clean );
		if ( strpos( $embed, '//' ) === 0 ) {
			$embed = 'https:' . $embed;
		}

		$keep = $atts;
		unset( $keep['src'], $keep['loading'] );
		$style = (string) ( $atts['style'] ?? '' );
		$w     = isset( $atts['width'] ) && ctype_digit( (string) $atts['width'] ) ? (int) $atts['width'] : 0;
		$h     = isset( $atts['height'] ) && ctype_digit( (string) $atts['height'] ) ? (int) $atts['height'] : 0;
		if ( $w && $h ) {
			$style .= ( $style !== '' && substr( rtrim( $style ), -1 ) !== ';' ? ';' : '' ) . "width:{$w}px;aspect-ratio:{$w}/{$h}";
		}
		$classes = trim( 'lmn-yt ' . (string) ( $atts['class'] ?? '' ) );
		$title   = (string) ( $atts['title'] ?? '' );

		return '<div class="' . esc_attr( $classes ) . '" data-id="' . esc_attr( $id ) . '" data-src="' . esc_url( $embed ) . '" data-query="' . esc_attr( $query ) . '"'
			. ' data-atts="' . esc_attr( wp_json_encode( $keep ) ) . '" role="button" tabindex="0"'
			. ' aria-label="' . esc_attr( $title !== '' ? $title : __( 'Play video', 'piv-all-in-one-optimizer-speed' ) ) . '"'
			. ( $style !== '' ? ' style="' . esc_attr( $style ) . '"' : '' ) . '></div><noscript>' . $original . '</noscript>';
	}
}
