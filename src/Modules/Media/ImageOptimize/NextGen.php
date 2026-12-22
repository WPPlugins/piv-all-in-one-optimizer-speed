<?php
namespace Lumen\Modules\Media\ImageOptimize;

use Lumen\Support\Buffer;
use Lumen\Support\Files;
use Lumen\Support\Html;

defined( 'ABSPATH' ) || exit;

/**
 * Serves local WebP/AVIF siblings: wraps eligible <img> tags in <picture>, with matching
 * <source srcset> for every responsive candidate (not just the fallback src). A source is
 * added only when EVERY candidate in the tag's src+srcset has a next-gen sibling file, so a
 * <source type="image/webp"> never mixes formats (mixing would be invalid and unpredictable
 * across browsers). Runs before Lazyload (which already understands <picture> markup) so the
 * two features compose correctly; pre-existing <picture> tags from elsewhere are left alone.
 */
final class NextGen {

	public function boot(): void {
		if ( ! Store::on( 'img_nextgen_enabled' ) ) {
			return;
		}
		Buffer::init();
		add_filter( Buffer::HOOK, [ $this, 'process' ], 16 );
		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_fallback' ] );
	}

	/** Client-side swap for images added after the response was generated (AJAX content, CSS backgrounds). */
	public function enqueue_fallback(): void {
		$format = Store::get( 'img_nextgen_format', 'webp' );
		wp_enqueue_script( 'lumen-img-nextgen', \Lumen\Support\Assets::url( 'img-nextgen.js' ), [], LUMEN_VERSION, true );
		wp_localize_script( 'lumen-img-nextgen', 'LumenNextgen', [
			'baseUrl' => wp_get_upload_dir()['baseurl'],
			'format'  => in_array( $format, [ 'webp', 'avif', 'both' ], true ) ? $format : 'webp',
		] );
	}

	public function process( string $html ): string {
		if ( stripos( $html, '<img' ) === false ) {
			return $html;
		}
		$store  = [];
		$masked = Html::mask( $html, $store, 'script' );
		$masked = \Lumen\Support\Rx::callback(
			'#<picture\b.*?</picture>|<img\b[^>]*>#is',
			fn( $m ) => strncasecmp( $m[0], '<picture', 8 ) === 0 ? $m[0] : $this->wrap( $m[0] ),
			$masked
		);
		return Html::unmask( $masked, $store );
	}

	private function wrap( string $tag ): string {
		$atts = Html::atts( \Lumen\Support\Rx::replace( '#^<img#i', '', rtrim( $tag, '>' ) ) );
		$src  = html_entity_decode( (string) ( $atts['src'] ?? '' ), ENT_QUOTES );
		if ( $src === '' || stripos( $src, 'data:' ) === 0 || array_key_exists( 'data-no-nextgen', $atts ) ) {
			return $tag;
		}

		$candidates = $this->candidates( $src, (string) ( $atts['srcset'] ?? '' ) );
		if ( ! $candidates ) {
			return $tag;
		}

		$format  = Store::get( 'img_nextgen_format', 'webp' );
		$wants   = [ 'avif' => in_array( $format, [ 'avif', 'both' ], true ), 'webp' => in_array( $format, [ 'webp', 'both' ], true ) ];
		$sources = '';
		foreach ( [ 'avif', 'webp' ] as $type ) {
			if ( ! $wants[ $type ] ) {
				continue;
			}
			$have = $this->count_siblings( $candidates, $type );
			// Sizes without a converted copy keep their original URL inside the same <source>, so one missing
			// size (for example a thumbnail size that is switched off) no longer drops WebP/AVIF for the image.
			if ( 0 === $have || ( $have < count( $candidates ) && ! apply_filters( 'lumen_nextgen_allow_partial', true ) ) ) {
				continue;
			}
			$srcset = $this->rewrite_srcset( (string) ( $atts['srcset'] ?? '' ), $src, $type );
			$sources .= '<source type="image/' . $type . '" srcset="' . esc_attr( $srcset ) . '"' . ( isset( $atts['sizes'] ) ? ' sizes="' . esc_attr( (string) $atts['sizes'] ) . '"' : '' ) . '>';
		}
		return $sources === '' ? $tag : '<picture>' . $sources . $tag . '</picture>';
	}

	/** @return string[] absolute local file paths for src + every srcset URL; [] if any candidate is not a local upload. */
	private function candidates( string $src, string $srcset ): array {
		$urls  = [ $src ];
		foreach ( explode( ',', $srcset ) as $part ) {
			$url = trim( (string) preg_split( '#\s+#', trim( $part ) )[0] ?? '' );
			if ( $url !== '' ) {
				$urls[] = $url;
			}
		}
		$paths = [];
		foreach ( array_unique( $urls ) as $url ) {
			if ( ! preg_match( '#\.(?:jpe?g|png)$#i', (string) wp_parse_url( $url, PHP_URL_PATH ) ) ) {
				return [];
			}
			$path = Files::from_url( html_entity_decode( $url, ENT_QUOTES ) );
			if ( ! $path ) {
				return [];
			}
			$paths[] = $path;
		}
		return $paths;
	}

	/** Per-request memo: the same file is checked for every <img> that references it. */
	private array $sibling_memo = [];

	private function count_siblings( array $paths, string $type ): int {
		$n = 0;
		foreach ( $paths as $path ) {
			if ( $this->sibling_is_fresh( $path, $type ) ) {
				++$n;
			}
		}
		return $n;
	}

	/** A sibling is used only when it is not older than its source (a replaced image must not serve a stale .webp/.avif). */
	private function sibling_is_fresh( string $path, string $type ): bool {
		$id = $path . '|' . $type;
		if ( isset( $this->sibling_memo[ $id ] ) ) {
			return $this->sibling_memo[ $id ];
		}
		$sibling = $path . '.' . $type;
		$fresh   = false;
		if ( is_file( $sibling ) ) {
			$source_time  = (int) @filemtime( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			$sibling_time = (int) @filemtime( $sibling ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			$fresh        = $source_time <= 0 || $sibling_time + 2 >= $source_time;
		}
		return $this->sibling_memo[ $id ] = $fresh;
	}

	/** Points every srcset entry that has a fresh converted copy to it; other entries are left untouched. */
	private function rewrite_srcset( string $srcset, string $src, string $type ): string {
		if ( trim( $srcset ) === '' ) {
			return esc_url( $src ) . '.' . $type;
		}
		$out = [];
		foreach ( explode( ',', $srcset ) as $part ) {
			$part = trim( $part );
			if ( $part === '' ) {
				continue;
			}
			$bits   = preg_split( '#\s+#', $part, 2 );
			$path   = Files::from_url( html_entity_decode( $bits[0], ENT_QUOTES ) );
			$suffix = $path && $this->sibling_is_fresh( $path, $type ) ? '.' . $type : '';
			$out[]  = esc_url( $bits[0] ) . $suffix . ( isset( $bits[1] ) ? ' ' . $bits[1] : '' );
		}
		return implode( ', ', $out );
	}
}
