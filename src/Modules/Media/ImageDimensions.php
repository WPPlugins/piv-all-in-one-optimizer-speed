<?php
namespace Lumen\Modules\Media;

use Lumen\Support\Buffer;
use Lumen\Support\Files;
use Lumen\Support\Html;
use Lumen\Support\Options;
use Lumen\Support\Tags;

defined( 'ABSPATH' ) || exit;

/**
 * Adds missing width/height to local images (fewer layout shifts).
 * External images and <picture> are skipped. Sizes are cached in a single option.
 */
final class ImageDimensions {

	private const CACHE = 'lumen_dim_cache';
	private const LIMIT = 3000;

	private array $cache = [];
	private bool $dirty  = false;

	public function boot(): void {
		if ( ! Options::is_on( 'media', 'image_dimensions' ) ) {
			return;
		}
		Buffer::init();
		add_filter( Buffer::HOOK, [ $this, 'process' ], 12 );
	}

	public function process( string $html ): string {
		$store = [];
		$m     = Html::mask( $html, $store, true );
		$m     = \Lumen\Support\Rx::callback( '#<picture\b.*?</picture>#is', static function ( $x ) use ( &$store ) {
			$key           = "\x00LMNP" . count( $store ) . "\x00";
			$store[ $key ] = $x[0];
			return $key;
		}, $m );

		$this->cache = (array) get_option( self::CACHE, [] );
		$done        = null;
		if ( Tags::available() ) {
			try {
				$done = $this->process_api( $m );
			} catch ( \Throwable $e ) {
				$done = null; // fall back to the regular-expression path below
			}
		}
		$m = $done ?? \Lumen\Support\Rx::callback( '#<img\b' . Html::ATTRS . '>#i', [ $this, 'image' ], $m );
		if ( $this->dirty ) {
			update_option( self::CACHE, array_slice( $this->cache, -self::LIMIT, null, true ), false );
		}
		return Html::unmask( $m, $store );
	}

	/** HTML API path: attributes are read and written by the tokenizer, so ">" or odd quoting inside a tag cannot confuse it. */
	private function process_api( string $html ): string {
		$p = new \WP_HTML_Tag_Processor( $html );
		while ( $p->next_tag( 'img' ) ) {
			$src = $p->get_attribute( 'src' );
			$src = is_string( $src ) ? trim( $src ) : '';
			if ( $src === '' || stripos( $src, 'data:' ) === 0 ) {
				continue;
			}
			$w    = $p->get_attribute( 'width' );
			$h    = $p->get_attribute( 'height' );
			$size = $this->dimensions( is_string( $w ) ? $w : null, is_string( $h ) ? $h : null, $src );
			if ( $size ) {
				$p->set_attribute( 'width', (string) $size[0] );
				$p->set_attribute( 'height', (string) $size[1] );
			}
		}
		return $p->get_updated_html();
	}

	/**
	 * Width and height to write for an image, or null when nothing should change.
	 *
	 * @return array{0:int,1:int}|null
	 */
	private function dimensions( ?string $w, ?string $h, string $src ): ?array {
		$has_w = $w !== null && $w !== '';
		$has_h = $h !== null && $h !== '';
		if ( $has_w && $has_h && is_numeric( $w ) && (int) $w > 0 && is_numeric( $h ) && (int) $h > 0 ) {
			return null;
		}
		if ( ( $has_w && ! is_numeric( $w ) ) || ( $has_h && ! is_numeric( $h ) ) ) {
			return null; // values such as 100% are left alone
		}
		$size = $this->natural_size( $src );
		if ( ! $size ) {
			return null;
		}
		[ $nw, $nh ] = $size;
		if ( $has_h && (int) $h > 0 ) {
			return [ (int) round( $nw * ( (int) $h / $nh ) ), (int) $h ];
		}
		if ( $has_w && (int) $w > 0 ) {
			return [ (int) $w, (int) round( $nh * ( (int) $w / $nw ) ) ];
		}
		return [ $nw, $nh ];
	}

	/** Regular-expression fallback (used when the HTML API is unavailable). */
	private function image( array $m ): string {
		$atts = Html::atts( \Lumen\Support\Rx::replace( '#^<img#i', '', rtrim( $m[0], '>' ) ) );
		$src  = html_entity_decode( trim( (string) ( $atts['src'] ?? '' ) ), ENT_QUOTES );
		if ( $src === '' || stripos( $src, 'data:' ) === 0 ) {
			return $m[0];
		}
		$size = $this->dimensions( isset( $atts['width'] ) ? (string) $atts['width'] : null, isset( $atts['height'] ) ? (string) $atts['height'] : null, $src );
		if ( ! $size ) {
			return $m[0];
		}
		unset( $atts['width'], $atts['height'] );
		return '<img ' . Html::atts_string( [ 'width' => (string) $size[0], 'height' => (string) $size[1] ] + $atts ) . '>';
	}

	/** @return array{0:int,1:int}|null */
	private function natural_size( string $url ): ?array {
		$file = Files::from_url( $url );
		if ( ! $file ) {
			return null;
		}
		$key = md5( $file . '|' . filemtime( $file ) . '|' . filesize( $file ) );
		if ( isset( $this->cache[ $key ] ) ) {
			return $this->cache[ $key ] ?: null;
		}

		$size = null;
		if ( strtolower( pathinfo( $file, PATHINFO_EXTENSION ) ) === 'svg' ) {
			$size = $this->svg_size( $file );
		} else {
			$info = @getimagesize( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( $info && $info[0] > 0 && $info[1] > 0 ) {
				$size = [ (int) $info[0], (int) $info[1] ];
			}
		}
		$this->cache[ $key ] = $size ?: 0;
		$this->dirty         = true;
		return $size;
	}

	private function svg_size( string $file ): ?array {
		$head = (string) file_get_contents( $file, false, null, 0, 4096 ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! preg_match( '#<svg\b[^>]*>#i', $head, $tag ) ) {
			return null;
		}
		$w = preg_match( '#\swidth\s*=\s*["\']([\d.]+)(?:px)?["\']#i', $tag[0], $mw ) ? (float) $mw[1] : 0;
		$h = preg_match( '#\sheight\s*=\s*["\']([\d.]+)(?:px)?["\']#i', $tag[0], $mh ) ? (float) $mh[1] : 0;
		if ( ( ! $w || ! $h ) && preg_match( '#viewBox\s*=\s*["\']\s*[\d.\-]+[\s,]+[\d.\-]+[\s,]+([\d.]+)[\s,]+([\d.]+)#i', $tag[0], $vb ) ) {
			$w = (float) $vb[1];
			$h = (float) $vb[2];
		}
		return $w > 0 && $h > 0 ? [ (int) round( $w ), (int) round( $h ) ] : null;
	}
}
