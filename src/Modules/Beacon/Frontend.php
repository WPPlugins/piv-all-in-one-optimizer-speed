<?php
namespace Lumen\Modules\Beacon;

use Lumen\Support\Buffer;
use Lumen\Support\Context;
use Lumen\Support\Html;
use Lumen\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Applies beacon data: preload and fetchpriority for LCP, excludes above-the-fold images from lazyload,
 * preloads fonts. If there is no data for the page yet, injects the measuring script for guests.
 */
final class Frontend {

	private ?array $row = null;
	private bool $loaded = false;

	public static function font_exclusions(): array {
		return array_values( (array) apply_filters( 'lumen_preload_fonts_exclusions', [ 'api.fontshare.com', 'cdn.fontshare.com' ] ) );
	}

	public function boot(): void {
		if ( ! Options::is_on( 'media', 'optimize_lcp' ) && ! Options::is_on( 'media', 'preload_fonts' ) ) {
			return;
		}
		Buffer::init();
		add_filter( Buffer::HOOK, [ $this, 'apply' ], 14 );
		add_filter( Buffer::HOOK, [ $this, 'inject' ], 60 );
		add_filter( 'lumen_lazyload_exclusions', [ $this, 'exclusions' ] );
	}

	/**
	 * With the page cache on and one shared file for phones and desktops, the HTML cannot differ per device.
	 * Device-specific data (LCP image, above-the-fold sizes) then comes from the desktop row only, so the cached
	 * page does not depend on which kind of visitor happened to generate it.
	 */
	private static function shared_cache(): bool {
		return \Lumen\Cache\Config::enabled() && Options::is_on( 'cache', 'cache_mobile' ) && ! Options::is_on( 'cache', 'cache_mobile_separate' );
	}

	private static function device(): string {
		return self::shared_cache() ? 'desktop' : Context::device();
	}

	private function row(): ?array {
		if ( ! $this->loaded ) {
			$this->loaded = true;
			$this->row    = Table::get( Table::current_key(), self::device() );
		}
		return $this->row;
	}

	/* ---------- Applying data ---------- */

	public function apply( string $html ): string {
		$row = $this->row();
		if ( ! $row ) {
			return $html;
		}
		$store = [];
		$m     = Html::mask( $html, $store );
		$tags  = [];

		if ( Options::is_on( 'media', 'optimize_lcp' ) && is_array( $row['lcp'] ) ) {
			foreach ( $this->lcp_tags( $row['lcp'] ) as $href => $tag ) {
				if ( ! $this->preloaded( $m, $href ) ) {
					$tags[] = $tag;
				}
			}
			$m = $this->prioritise( $m, $row['lcp'] );
		}
		if ( Options::is_on( 'media', 'preload_fonts' ) && ! empty( $row['fonts'] ) && is_array( $row['fonts'] ) ) {
			foreach ( $row['fonts'] as $font ) {
				if ( $this->preloaded( $m, $font ) ) {
					continue;
				}
				$ext  = strtolower( pathinfo( (string) wp_parse_url( $font, PHP_URL_PATH ), PATHINFO_EXTENSION ) );
				$mime = [ 'woff2' => 'font/woff2', 'woff' => 'font/woff', 'ttf' => 'font/ttf', 'otf' => 'font/otf' ][ $ext ] ?? '';
				$tags[] = '<link rel="preload" href="' . esc_url( $font ) . '" as="font"' . ( $mime ? ' type="' . esc_attr( $mime ) . '"' : '' ) . ' crossorigin />';
			}
		}
		if ( $tags ) {
			$m = Html::insert_in_head( $m, "\n" . implode( "\n", $tags ) . "\n" );
		}
		return Html::unmask( $m, $store );
	}

	private function preloaded( string $html, string $href ): bool {
		return (bool) preg_match( '#<link[^>]+rel=["\']preload["\'][^>]+href=["\']' . preg_quote( esc_url( $href ), '#' ) . '["\']#i', $html );
	}

	/** @return array<string,string> href => tag */
	private function lcp_tags( array $lcp ): array {
		$tags = [];
		$make = static function ( string $href, array $extra = [] ) use ( &$tags ) {
			$attrs = '';
			foreach ( $extra as $name => $value ) {
				if ( $value !== '' ) {
					$attrs .= ' ' . $name . '="' . esc_attr( $value ) . '"';
				}
			}
			$tags[ $href . ( $attrs !== '' ? '|' . $attrs : '' ) ] = '<link rel="preload" as="image" href="' . esc_url( $href ) . '"' . $attrs . ' fetchpriority="high" />';
		};

		switch ( $lcp['type'] ?? '' ) {
			case 'img':
			case 'bg-img':
				$make( $lcp['src'] );
				break;
			case 'img-srcset':
				$make( $lcp['src'], [ 'imagesrcset' => $lcp['srcset'] ?? '', 'imagesizes' => $lcp['sizes'] ?? '' ] );
				break;
			case 'picture':
				foreach ( $lcp['sources'] ?? [] as $source ) {
					$first = trim( explode( ' ', trim( explode( ',', $source['srcset'] )[0] ) )[0] );
					$make( $first, [ 'imagesrcset' => $source['srcset'], 'imagesizes' => $source['sizes'] ?? '', 'media' => $source['media'] ?? '', 'type' => $source['type'] ?? '' ] );
				}
				break;
		}
		// Keys contain a service suffix for uniqueness; only the href matters for duplicate checks.
		$out = [];
		foreach ( $tags as $key => $tag ) {
			$out[ explode( '|', $key )[0] ] = $tag;
		}
		return $out;
	}

	/** All paths (without domain) of the URLs of a data item: src, srcset candidates, picture sources. */
	private function paths( array $item ): array {
		$urls = [];
		if ( ! empty( $item['src'] ) ) {
			$urls[] = $item['src'];
		}
		$sets = [];
		if ( ! empty( $item['srcset'] ) ) {
			$sets[] = $item['srcset'];
		}
		foreach ( $item['sources'] ?? [] as $source ) {
			$sets[] = $source['srcset'] ?? '';
		}
		foreach ( $sets as $set ) {
			foreach ( explode( ',', (string) $set ) as $candidate ) {
				$url = trim( explode( ' ', trim( $candidate ) )[0] );
				if ( $url !== '' ) {
					$urls[] = $url;
				}
			}
		}
		$paths = [];
		foreach ( $urls as $url ) {
			$path = (string) wp_parse_url( $url, PHP_URL_PATH );
			if ( $path !== '' ) {
				$paths[] = $path;
			}
		}
		return array_values( array_unique( $paths ) );
	}

	/** Adds fetchpriority=high to the first LCP <img> and removes loading=lazy. */
	private function prioritise( string $html, array $lcp ): string {
		if ( ! in_array( $lcp['type'] ?? '', [ 'img', 'img-srcset', 'picture' ], true ) ) {
			return $html;
		}
		$paths = $this->paths( $lcp );
		if ( ! $paths ) {
			return $html;
		}
		return \Lumen\Support\Rx::callback( '#<img\b[^>]*>#i', static function ( $m ) use ( $paths ) {
			static $done = false;
			if ( $done ) {
				return $m[0];
			}
			foreach ( $paths as $path ) {
				if ( strpos( $m[0], $path ) === false ) {
					continue;
				}
				$done  = true;
				$atts  = Html::atts( \Lumen\Support\Rx::replace( '#^<img#i', '', rtrim( $m[0], '>' ) ) );
				$atts['fetchpriority'] = 'high';
				$atts['data-lumen-preload'] = null;
				if ( ( $atts['loading'] ?? '' ) === 'lazy' ) {
					unset( $atts['loading'] );
				}
				return '<img ' . Html::atts_string( $atts ) . '>';
			}
			return $m[0];
		}, $html, -1 );
	}

	/** LCP and above-the-fold image paths are added to the lazyload exclusions. */
	public function exclusions( $list ): array {
		$list = is_array( $list ) ? $list : [];
		$row  = $this->row();
		if ( ! $row || ! Options::is_on( 'media', 'optimize_lcp' ) ) {
			return $list;
		}
		if ( is_array( $row['lcp'] ) ) {
			$list = array_merge( $list, $this->paths( $row['lcp'] ) );
		}
		foreach ( is_array( $row['viewport'] ) ? $row['viewport'] : [] as $item ) {
			$list = array_merge( $list, $this->paths( $item ) );
		}
		return array_values( array_unique( $list ) );
	}

	/* ---------- Measuring script ---------- */

	private function collect_allowed(): bool {
		if ( is_user_logged_in() || is_404() || is_search() || is_feed() || is_preview() || is_customize_preview() || post_password_required() ) {
			return false;
		}
		if ( function_exists( 'http_response_code' ) && (int) http_response_code() !== 200 ) {
			return false;
		}
		return (bool) apply_filters( 'lumen_beacon_allowed', true );
	}

	public function inject( string $html ): string {
		if ( $this->row() || ! $this->collect_allowed() ) {
			return $html;
		}
		if ( self::shared_cache() && 'mobile' === Context::device() ) {
			return $html; // mobile measurements would never be used with a shared cache file
		}
		$file = LUMEN_DIR . 'assets/beacon.min.js';
		$code = is_file( $file ) ? trim( (string) file_get_contents( $file ) ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions
		$pos  = strripos( $html, '</body>' );
		if ( $code === '' || $pos === false ) {
			return $html;
		}
		$key    = Table::current_key();
		$device = self::device();
		$config = wp_json_encode( [
			'ajax'   => admin_url( 'admin-ajax.php' ),
			'key'    => $key,
			'device' => $device,
			'token'  => Endpoint::token( $key, $device ),
			'delay'  => (int) apply_filters( 'lumen_beacon_delay', 2000 ),
		], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP );

		$nonce = preg_match( '#<script\b[^>]*\snonce\s*=\s*["\']([^"\']+)["\']#i', $html, $nm ) ? ' nonce="' . esc_attr( $nm[1] ) . '"' : '';

		return substr_replace( $html, '<script' . $nonce . '>window.LumenBeacon=' . $config . ';' . $code . '</script>', $pos, 0 );
	}
}
