<?php
namespace Lumen\Modules\Preload;

use Lumen\Support\Buffer;
use Lumen\Support\Context;
use Lumen\Support\Html;
use Lumen\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Critical images, the preload list and Fetch Priority rules.
 */
final class Resources {

	private const AS_TYPES = [ 'audio', 'document', 'embed', 'fetch', 'font', 'image', 'object', 'script', 'style', 'track', 'video', 'worker' ];
	private const MIME     = [
		'svg'   => 'image/svg+xml', 'ttf' => 'font/ttf', 'otf' => 'font/otf', 'woff' => 'font/woff',
		'woff2' => 'font/woff2', 'eot' => 'application/vnd.ms-fontobject', 'sfnt' => 'font/sfnt',
	];

	private array $used = [];

	public function boot(): void {
		$critical = (int) Options::get( 'preload', 'critical_images', 0 );
		$preloads = $this->rows( 'preload', 'url' );
		$priority = $this->rows( 'fetch_priority', 'selector' );

		if ( ! $critical && ! $preloads && ! $priority ) {
			return;
		}
		Buffer::init();
		if ( $priority ) {
			add_filter( Buffer::HOOK, fn( $html ) => $this->fetch_priority( $html, $priority ), 10 );
		}
		if ( $critical || $preloads ) {
			add_filter( Buffer::HOOK, fn( $html ) => $this->preloads( $html, $critical, $preloads ), 15 );
		}
	}

	private function rows( string $key, string $required ): array {
		$rows = Options::get( 'preload', $key, [] );
		return is_array( $rows ) ? array_values( array_filter( $rows, static fn( $r ) => is_array( $r ) && ! empty( $r[ $required ] ) ) ) : [];
	}

	private function row_applies( array $row ): bool {
		if ( ! empty( $row['device'] ) && $row['device'] !== Context::device() ) {
			return false;
		}
		if ( ! empty( $row['locations'] ) && ! Context::location_matches( $row['locations'] ) ) {
			return false;
		}
		return true;
	}

	/* ---------- Fetch Priority ---------- */

	private function fetch_priority( string $html, array $rules ): string {
		$plain  = [];
		$parent = [];
		foreach ( $rules as $row ) {
			if ( ! in_array( $row['priority'] ?? '', [ 'high', 'low', 'auto' ], true ) || ! $this->row_applies( $row ) ) {
				continue;
			}
			if ( ! empty( $row['parent'] ) ) {
				$parent[ $row['selector'] ] = $row['priority'];
			} else {
				$plain[ $row['selector'] ] = $row['priority'];
			}
		}

		$store = [];
		$html  = Html::mask( $html, $store );

		foreach ( $parent as $selector => $priority ) {
			$elements = array_reverse( Html::elements( $html, $selector ) ); // from the end so offsets do not shift
			foreach ( $elements as $el ) {
				$chunk = substr( $html, $el['start'], $el['end'] - $el['start'] );
				$chunk = $this->set_priority( $chunk, '#<(?:link|img|script)(\s[^>]*?)>#is', $priority );
				$html  = substr_replace( $html, $chunk, $el['start'], $el['end'] - $el['start'] );
			}
		}

		if ( $plain ) {
			$html = \Lumen\Support\Rx::callback(
				'#<(?:link|img|script)(\s[^>]*?)>#is',
				function ( $m ) use ( $plain ) {
					foreach ( $plain as $selector => $priority ) {
						if ( stripos( $m[1], (string) $selector ) !== false ) {
							return $this->tag_with_priority( $m, $priority );
						}
					}
					return $m[0];
				},
				$html
			);
		}
		return Html::unmask( $html, $store );
	}

	private function set_priority( string $chunk, string $regex, string $priority ): string {
		return \Lumen\Support\Rx::callback( $regex, fn( $m ) => $this->tag_with_priority( $m, $priority ), $chunk );
	}

	private function tag_with_priority( array $m, string $priority ): string {
		$atts                  = Html::atts( $m[1] );
		$atts['fetchpriority'] = $priority;
		return str_replace( $m[1], ' ' . Html::atts_string( $atts ), $m[0] );
	}

	/* ---------- Preload ---------- */

	private function preloads( string $html, int $critical, array $rows ): string {
		$store  = [];
		$html   = Html::mask( $html, $store );
		$images = [];
		$others = [];
		$head   = [];

		if ( $critical > 0 ) {
			$html = $this->critical_images( $html, $critical, $head );
		}

		foreach ( $rows as $row ) {
			$as = $row['as'] ?? '';
			if ( ! in_array( $as, self::AS_TYPES, true ) || ! $this->row_applies( $row ) ) {
				continue;
			}
			$url = trim( (string) $row['url'] );
			if ( $as === 'script' || $as === 'style' ) {
				$url = $this->resolve_handle( $url, $as );
				if ( $url === '' ) {
					continue;
				}
			}
			if ( isset( $this->used[ $url ] ) || $this->already_preloaded( $html, $url ) ) {
				continue;
			}
			$this->used[ $url ] = true;

			$ext         = strtolower( pathinfo( (string) wp_parse_url( $url, PHP_URL_PATH ), PATHINFO_EXTENSION ) );
			$mime        = $as === 'font' && isset( self::MIME[ $ext ] ) ? self::MIME[ $ext ] : '';
			$crossorigin = in_array( $as, [ 'font', 'fetch' ], true ) || ! empty( $row['crossorigin'] );

			$tag = '<link rel="preload" href="' . esc_url( $url ) . '" as="' . esc_attr( $as ) . '"'
				. ( $mime ? ' type="' . esc_attr( $mime ) . '"' : '' )
				. ( $crossorigin ? ' crossorigin' : '' ) . ' />';
			if ( $as === 'image' ) {
				$images[] = $tag;
			} else {
				$others[] = $tag;
			}
		}

		$insert = implode( "\n", array_merge( $head, $images, $others ) );
		if ( $insert !== '' ) {
			$html = Html::insert_in_head( $html, "\n" . $insert . "\n" );
		}
		return Html::unmask( $html, $store );
	}

	private function already_preloaded( string $html, string $url ): bool {
		return (bool) preg_match( '#<link[^>]+rel=["\']preload["\'][^>]+href=["\']' . preg_quote( $url, '#' ) . '["\']#i', $html );
	}

	private function resolve_handle( string $value, string $as ): string {
		if ( strpos( $value, '.' ) !== false ) {
			return $value;
		}
		$registry = $as === 'script' ? wp_scripts() : wp_styles();
		if ( empty( $registry->registered[ $value ] ) ) {
			return '';
		}
		$dep = $registry->registered[ $value ];
		$src = (string) $dep->src;
		if ( $src === '' ) {
			return '';
		}
		if ( ! wp_parse_url( $src, PHP_URL_HOST ) ) {
			$src = site_url( $src );
		}
		if ( strpos( $src, '?' ) === false ) {
			$src .= '?ver=' . ( $dep->ver ?: get_bloginfo( 'version' ) );
		}
		return $src;
	}

	/**
	 * WebP/AVIF variant of an image that ImageOptimize\NextGen will serve, or null when none applies.
	 *
	 * @return array{0:string,1:string,2:string}|null [ href, srcset, mime type ]
	 */
	private function nextgen_variant( string $src, string $srcset ): ?array {
		if ( ! \Lumen\Modules\Media\ImageOptimize\Store::on( 'img_nextgen_enabled' ) ) {
			return null;
		}
		$format = (string) \Lumen\Modules\Media\ImageOptimize\Store::get( 'img_nextgen_format', 'webp' );
		$types  = array_values( array_filter( [
			in_array( $format, [ 'avif', 'both' ], true ) ? 'avif' : '',
			in_array( $format, [ 'webp', 'both' ], true ) ? 'webp' : '',
		] ) );

		$urls = [ $src ];
		foreach ( explode( ',', $srcset ) as $part ) {
			$url = trim( (string) ( preg_split( '#\s+#', trim( $part ) )[0] ?? '' ) );
			if ( $url !== '' ) {
				$urls[] = $url;
			}
		}
		$paths = [];
		foreach ( array_unique( $urls ) as $url ) {
			if ( ! preg_match( '#\.(?:jpe?g|png)$#i', (string) wp_parse_url( $url, PHP_URL_PATH ) ) ) {
				return null; // NextGen leaves such an image alone
			}
			$path = \Lumen\Support\Files::from_url( html_entity_decode( $url, ENT_QUOTES ) );
			if ( ! $path ) {
				return null;
			}
			$paths[ $url ] = $path;
		}
		foreach ( $types as $type ) {
			if ( ! is_file( $paths[ $src ] . '.' . $type ) ) {
				continue;
			}
			$new_srcset = '';
			if ( trim( $srcset ) !== '' ) {
				$out = [];
				foreach ( explode( ',', $srcset ) as $part ) {
					$bits = preg_split( '#\s+#', trim( $part ), 2 );
					if ( ! $bits || $bits[0] === '' ) {
						continue;
					}
					$has   = isset( $paths[ $bits[0] ] ) && is_file( $paths[ $bits[0] ] . '.' . $type );
					$out[] = $bits[0] . ( $has ? '.' . $type : '' ) . ( isset( $bits[1] ) ? ' ' . $bits[1] : '' );
				}
				$new_srcset = implode( ', ', $out );
			}
			return [ $src . '.' . $type, $new_srcset, 'image/' . $type ];
		}
		return null;
	}

	/* ---------- Critical images ---------- */

	private function critical_images( string $html, int $limit, array &$head ): string {
		$skip  = apply_filters( 'lumen_critical_image_exclusions', [ ';base64', 'w3.org', 'data-lumen-skip-preload', 'wpml-ls-flag', 'secure.gravatar.com' ] );
		$count = 0;

		return \Lumen\Support\Rx::callback( '#(<picture\b.*?</picture>)|(<img\b([^>]*)>)#is', function ( $m ) use ( $limit, $skip, &$count, &$head, $html ) {
			if ( $count >= $limit ) {
				return $m[0];
			}
			foreach ( $skip as $needle ) {
				if ( strpos( $m[0], $needle ) !== false ) {
					return $m[0];
				}
			}

			$img_atts = [];
			$src_atts = [];
			if ( ! empty( $m[1] ) ) {
				if ( ! preg_match( '#<img\b([^>]*)>#is', $m[1], $im ) ) {
					return $m[0];
				}
				$img_atts = Html::atts( $im[1] );
				if ( preg_match( '#<source\b([^>]*type=["\']image/(?:avif|webp)["\'][^>]*)>#is', $m[1], $sm ) ) {
					$src_atts = Html::atts( $sm[1] );
				}
			} else {
				$img_atts = Html::atts( $m[3] );
			}

			$src = (string) ( $img_atts['data-src'] ?? $img_atts['src'] ?? '' );
			if ( $src === '' || isset( $this->used[ $src ] ) || strpos( $src, 'data:' ) === 0 ) {
				return $m[0];
			}
			$srcset = (string) ( $src_atts['srcset'] ?? $img_atts['data-srcset'] ?? $img_atts['srcset'] ?? '' );
			$sizes  = (string) ( $src_atts['sizes'] ?? $img_atts['sizes'] ?? '' );

			if ( ! $this->already_preloaded( $html, esc_url( $src ) ) ) {
				$href = $src;
				$type = '';
				// NextGen (runs later) wraps this <img> in <picture> with WebP/AVIF sources. Preloading the JPEG/PNG
				// would download the image twice, so the preload points at the same variant the browser will choose.
				if ( empty( $m[1] ) && ! array_key_exists( 'data-no-nextgen', $img_atts ) ) {
					$variant = $this->nextgen_variant( $src, (string) ( $img_atts['srcset'] ?? '' ) );
					if ( $variant ) {
						[ $href, $srcset, $type ] = $variant;
					}
				}
				$head[] = '<link rel="preload" href="' . esc_url( $href ) . '" as="image"'
					. ( $type !== '' ? ' type="' . esc_attr( $type ) . '"' : '' )
					. ( $srcset !== '' ? ' imagesrcset="' . esc_attr( $srcset ) . '"' : '' )
					. ( $sizes !== '' && $srcset !== '' ? ' imagesizes="' . esc_attr( $sizes ) . '"' : '' )
					. ' fetchpriority="high" />';
			}
			$this->used[ $src ] = true;
			$count++;

			// The image itself: high priority, no lazy.
			return \Lumen\Support\Rx::callback( '#<img\b([^>]*)>#is', static function ( $im ) {
				$a                  = Html::atts( $im[1] );
				$a['fetchpriority'] = 'high';
				$a['data-lumen-preload'] = null;
				if ( ( $a['loading'] ?? '' ) === 'lazy' ) {
					unset( $a['loading'] );
				}
				return '<img ' . Html::atts_string( $a ) . '>';
			}, $m[0], 1 );
		}, $html );
	}
}
