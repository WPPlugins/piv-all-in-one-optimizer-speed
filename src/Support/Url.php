<?php
namespace Lumen\Support;

defined( 'ABSPATH' ) || exit;

final class Url {

	/** Turns a relative URL into an absolute one relative to $base. Returns '' for empty/service values. */
	public static function resolve( string $url, string $base ): string {
		$url = trim( $url );
		if ( $url === '' || $url[0] === '#' || preg_match( '#^(?:data|blob|javascript|about):#i', $url ) ) {
			return '';
		}
		if ( preg_match( '#^https?://#i', $url ) ) {
			return $url;
		}
		$b = wp_parse_url( $base );
		if ( empty( $b['host'] ) ) {
			return $url;
		}
		$scheme = ( $b['scheme'] ?? 'https' ) . '://';
		$origin = $scheme . $b['host'] . ( isset( $b['port'] ) ? ':' . $b['port'] : '' );

		if ( strpos( $url, '//' ) === 0 ) {
			return ( $b['scheme'] ?? 'https' ) . ':' . $url;
		}
		if ( $url[0] === '/' ) {
			return $origin . $url;
		}

		$dir   = preg_replace( '#[^/]*$#', '', (string) ( $b['path'] ?? '/' ) );
		$path  = $dir . $url;
		$query = '';
		if ( ( $q = strpos( $path, '?' ) ) !== false ) {
			$query = substr( $path, $q );
			$path  = substr( $path, 0, $q );
		}
		$out = [];
		foreach ( explode( '/', $path ) as $seg ) {
			if ( $seg === '..' ) {
				array_pop( $out );
			} elseif ( $seg !== '.' ) {
				$out[] = $seg;
			}
		}
		return $origin . '/' . ltrim( implode( '/', $out ), '/' ) . $query;
	}
}
