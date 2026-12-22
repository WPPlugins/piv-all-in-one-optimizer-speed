<?php
namespace Lumen\Modules\Beacon;

defined( 'ABSPATH' ) || exit;

/**
 * Strict validation of data from the beacon (public endpoint): known fields only, allowed hosts and extensions, limited sizes.
 */
final class Validator {

	private const IMAGE_EXT = [ 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg', 'bmp' ];
	private const FONT_EXT  = [ 'woff2', 'woff', 'ttf', 'otf' ];

	private static ?array $hosts = null;

	private static function hosts(): array {
		if ( self::$hosts === null ) {
			$uploads     = wp_get_upload_dir();
			$hosts       = [ wp_parse_url( home_url(), PHP_URL_HOST ), wp_parse_url( site_url(), PHP_URL_HOST ), wp_parse_url( content_url(), PHP_URL_HOST ), wp_parse_url( (string) ( $uploads['baseurl'] ?? '' ), PHP_URL_HOST ) ];
			$hosts       = array_merge( $hosts, (array) apply_filters( 'lumen_beacon_allowed_hosts', [] ) );
			self::$hosts = array_values( array_unique( array_map( 'strtolower', array_filter( $hosts ) ) ) );
		}
		return self::$hosts;
	}

	/** Returns a safe URL or ''. */
	public static function url( $value, array $extensions ): string {
		if ( ! is_string( $value ) || $value === '' || strlen( $value ) > 2000 || preg_match( '#[\s"\'<>\\\\]#', $value ) ) {
			return '';
		}
		$parts = wp_parse_url( $value );
		if ( ! $parts || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return '';
		}
		if ( isset( $parts['host'] ) ) {
			if ( ! in_array( strtolower( (string) ( $parts['scheme'] ?? '' ) ), [ 'http', 'https' ], true ) || ! in_array( strtolower( $parts['host'] ), self::hosts(), true ) ) {
				return '';
			}
		} elseif ( strpos( $value, '/' ) !== 0 || strpos( $value, '//' ) === 0 ) {
			return '';
		}
		$ext = strtolower( pathinfo( (string) ( $parts['path'] ?? '' ), PATHINFO_EXTENSION ) );
		return in_array( $ext, $extensions, true ) ? $value : '';
	}

	private static function srcset( $value ): string {
		if ( ! is_string( $value ) || strlen( $value ) > 6000 ) {
			return '';
		}
		$out = [];
		foreach ( explode( ',', $value ) as $candidate ) {
			$bits = preg_split( '#\s+#', trim( $candidate ) );
			$url  = self::url( $bits[0] ?? '', self::IMAGE_EXT );
			if ( $url === '' ) {
				continue;
			}
			$desc  = $bits[1] ?? '';
			$out[] = $url . ( preg_match( '#^\d+(?:\.\d+)?[wx]$#', $desc ) ? ' ' . $desc : '' );
			if ( count( $out ) >= 20 ) {
				break;
			}
		}
		return implode( ', ', $out );
	}

	private static function text( $value, int $max = 400 ): string {
		return is_string( $value ) ? substr( trim( \Lumen\Support\Rx::replace( '#[^\w\s,()\-.%*+/:]#u', '', $value ) ), 0, $max ) : '';
	}

	/** @return array<string,mixed>|null */
	public static function image( $raw ): ?array {
		if ( ! is_array( $raw ) ) {
			return null;
		}
		$type = $raw['type'] ?? '';
		$src  = self::url( $raw['src'] ?? '', self::IMAGE_EXT );

		switch ( $type ) {
			case 'img':
			case 'bg-img':
				return $src !== '' ? [ 'type' => $type, 'src' => $src ] : null;

			case 'img-srcset':
				$set = self::srcset( $raw['srcset'] ?? '' );
				return $src !== '' && $set !== '' ? [ 'type' => $type, 'src' => $src, 'srcset' => $set, 'sizes' => self::text( $raw['sizes'] ?? '' ) ] : null;

			case 'picture':
				$sources = [];
				foreach ( array_slice( is_array( $raw['sources'] ?? null ) ? $raw['sources'] : [], 0, 6 ) as $s ) {
					$set = is_array( $s ) ? self::srcset( $s['srcset'] ?? '' ) : '';
					if ( $set === '' ) {
						continue;
					}
					$mime      = is_string( $s['type'] ?? null ) && preg_match( '#^image/[\w.+-]{1,20}$#', $s['type'] ) ? $s['type'] : '';
					$sources[] = [ 'srcset' => $set, 'sizes' => self::text( $s['sizes'] ?? '' ), 'media' => self::text( $s['media'] ?? '', 200 ), 'type' => $mime ];
				}
				return $src !== '' && $sources ? [ 'type' => 'picture', 'src' => $src, 'sources' => $sources ] : null;
		}
		return null;
	}

	/** Clamps a reported LCP time (ms) to a sane range; 0 means "not available". */
	private static function lcp_ms( $value ): int {
		if ( ! is_numeric( $value ) ) {
			return 0;
		}
		$ms = (int) round( (float) $value );
		return $ms > 0 && $ms <= 120000 ? $ms : 0; // 120s ceiling: anything past that is not a real paint time
	}

	/**
	 * @param array $results Parsed JSON from the beacon.
	 * @return array{0:mixed,1:int,2:array,3:array} [lcp|'not found', lcp_ms, viewport[], fonts[]]
	 */
	public static function results( array $results, array $font_exclusions = [] ): array {
		$lcp      = 'not found';
		$lcp_ms   = 0;
		$viewport = [];
		$max      = max( 1, (int) apply_filters( 'lumen_atf_images_number', 20 ) );

		foreach ( array_slice( is_array( $results['lcp'] ?? null ) ? $results['lcp'] : [], 0, 60 ) as $item ) {
			$image = self::image( $item );
			$label = is_array( $item ) ? ( $item['label'] ?? '' ) : '';
			if ( ! $image ) {
				continue;
			}
			if ( $label === 'lcp' && $lcp === 'not found' ) {
				$lcp = $image;
			} elseif ( $label === 'above-the-fold' && count( $viewport ) < $max ) {
				$viewport[] = $image;
			}
		}
		if ( $lcp !== 'not found' ) {
			$lcp_ms = self::lcp_ms( $results['lcp_ms'] ?? null );
		}

		$fonts     = [];
		$max_fonts = max( 1, (int) apply_filters( 'lumen_preload_fonts_number', 6 ) );
		foreach ( array_slice( is_array( $results['fonts'] ?? null ) ? $results['fonts'] : [], 0, 30 ) as $font ) {
			$url = self::url( $font, self::FONT_EXT );
			if ( $url === '' || in_array( $url, $fonts, true ) ) {
				continue;
			}
			foreach ( $font_exclusions as $needle ) {
				if ( $needle !== '' && stripos( $url, $needle ) !== false ) {
					continue 2;
				}
			}
			$fonts[] = $url;
			if ( count( $fonts ) >= $max_fonts ) {
				break;
			}
		}
		return [ $lcp, $lcp_ms, $viewport, $fonts ];
	}
}
