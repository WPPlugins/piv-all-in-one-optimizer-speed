<?php
/**
 * Request helpers.
 *
 * @package PIV_All_In_One_Optimizer
 */

namespace Lumen\Support;

defined( 'ABSPATH' ) || exit;

final class Request {

	/** Published Cloudflare edge ranges (https://www.cloudflare.com/ips/). CF-Connecting-IP is trusted only from these. */
	private const CLOUDFLARE = [
		'173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18', '108.162.192.0/18',
		'190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
		'104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
		'2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
	];

	/** Whether $ip lies inside the CIDR range $cidr (IPv4 or IPv6). */
	public static function in_range( string $ip, string $cidr ): bool {
		[ $net, $bits ] = array_pad( explode( '/', $cidr, 2 ), 2, '' );
		$a = @inet_pton( $ip );  // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$b = @inet_pton( $net ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( false === $a || false === $b || strlen( $a ) !== strlen( $b ) ) {
			return false;
		}
		$bits  = '' === $bits ? strlen( $a ) * 8 : max( 0, min( strlen( $a ) * 8, (int) $bits ) );
		$bytes = intdiv( $bits, 8 );
		if ( $bytes > 0 && substr( $a, 0, $bytes ) !== substr( $b, 0, $bytes ) ) {
			return false;
		}
		$rest = $bits % 8;
		if ( 0 === $rest ) {
			return true;
		}
		$mask = ( 0xFF << ( 8 - $rest ) ) & 0xFF;
		return ( ord( $a[ $bytes ] ) & $mask ) === ( ord( $b[ $bytes ] ) & $mask );
	}

	private static function remote_addr(): string {
		$remote = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return false !== filter_var( $remote, FILTER_VALIDATE_IP ) ? $remote : '';
	}

	/** Proxies whose forwarded headers are accepted without the opt-in: Cloudflare plus the `lumen_trusted_proxies` filter (CIDR list). */
	private static function is_known_proxy( string $remote ): bool {
		if ( '' === $remote ) {
			return false;
		}
		$ranges = array_merge( self::CLOUDFLARE, array_map( 'strval', (array) apply_filters( 'lumen_trusted_proxies', [] ) ) );
		foreach ( $ranges as $cidr ) {
			if ( self::in_range( $remote, $cidr ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * IP address of the visitor.
	 *
	 * Behind a CDN or reverse proxy REMOTE_ADDR is the proxy's address, so per-IP limits would hit everybody at once.
	 * Forwarded headers are accepted when
	 *  - the request really comes from a Cloudflare edge address (CF-Connecting-IP; it cannot be forged from elsewhere), or
	 *  - the site owner opts in:  define( 'LUMEN_TRUST_PROXY_HEADERS', true );  or  add_filter( 'lumen_trust_proxy_headers', '__return_true' );
	 *    With several proxies in a row set define( 'LUMEN_TRUSTED_PROXY_COUNT', 2 ); (default 1): the client address is then
	 *    taken that many entries from the right of X-Forwarded-For.
	 * Otherwise a client could forge the headers, so REMOTE_ADDR is used.
	 */
	public static function ip(): string {
		$remote = self::remote_addr();

		if ( '' !== $remote && ! empty( $_SERVER['HTTP_CF_CONNECTING_IP'] ) && self::is_known_proxy( $remote ) ) {
			$cf = trim( sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) );
			if ( false !== filter_var( $cf, FILTER_VALIDATE_IP ) ) {
				return $cf;
			}
		}

		$trust = ( defined( 'LUMEN_TRUST_PROXY_HEADERS' ) && LUMEN_TRUST_PROXY_HEADERS ) || apply_filters( 'lumen_trust_proxy_headers', false );
		if ( $trust ) {
			$depth = defined( 'LUMEN_TRUSTED_PROXY_COUNT' ) ? max( 1, (int) LUMEN_TRUSTED_PROXY_COUNT ) : 1;
			foreach ( [ 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR' ] as $header ) {
				if ( empty( $_SERVER[ $header ] ) ) {
					continue;
				}
				// X-Forwarded-For is a list "client, proxy1, proxy2". The leftmost entry is client-controlled and can be
				// forged; entries are appended on the right by the trusted proxies, so count from the right.
				$parts     = array_values( array_filter( array_map( 'trim', explode( ',', sanitize_text_field( wp_unslash( $_SERVER[ $header ] ) ) ) ), 'strlen' ) );
				$candidate = 'HTTP_X_FORWARDED_FOR' === $header ? (string) ( $parts[ count( $parts ) - $depth ] ?? '' ) : (string) ( $parts[0] ?? '' );
				if ( false !== filter_var( $candidate, FILTER_VALIDATE_IP ) ) {
					return $candidate;
				}
			}
		}
		return $remote;
	}

	/**
	 * True when forwarded-for headers are present but ignored AND the connecting address is a private/reserved one:
	 * a sign that a reverse proxy sits in front, so every visitor looks like the same IP to per-IP limits.
	 */
	public static function proxy_masks_visitors(): bool {
		$remote = self::remote_addr();
		if ( '' === $remote || ( empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) && empty( $_SERVER['HTTP_X_REAL_IP'] ) && empty( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) ) {
			return false;
		}
		if ( self::ip() !== $remote ) {
			return false; // the real address is already being resolved
		}
		return false === filter_var( $remote, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
	}
}
