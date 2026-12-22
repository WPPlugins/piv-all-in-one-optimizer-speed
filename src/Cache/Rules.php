<?php
namespace Lumen\Cache;

defined( 'ABSPATH' ) || exit;

/**
 * Caching rules without WordPress dependencies: used both by the advanced-cache.php drop-in
 * (before WP loads) and by the plugin itself, so both always give the same result.
 */
final class Rules {

	public const IGNORED_PARAMS = [
		'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'utm_id', 'fbclid', 'gclid', 'gclsrc', 'dclid',
		'msclkid', 'mc_cid', 'mc_eid', '_ga', '_gl', 'yclid', 'ysclid', 'twclid', 'ttclid',
	];

	/** Name of the proof cookie issued at login (HMAC of the WordPress auth cookie). */
	public const PROOF_COOKIE = 'lumen_uc';

	/** Limits for cache-key variants created from query strings (protects the disk from being filled with junk). */
	public const MAX_QUERY_PARAMS = 8;
	public const MAX_QUERY_VALUE  = 128;

	/** Stable, non-reversible per-user cache key. */
	public static function user_hash( string $login, string $secret ): string {
		return substr( hash_hmac( 'sha256', $login, $secret ), 0, 24 );
	}

	/** Proof that the "wordpress_logged_in_*" cookie was issued by this server to this browser. */
	public static function auth_proof( string $auth_cookie, string $secret ): string {
		return hash_hmac( 'sha256', 'lumen-uc|' . $auth_cookie, $secret );
	}

	/**
	 * Verifies a logged-in cookie WITHOUT touching WordPress or the database.
	 *
	 * The cookie itself cannot be trusted at this stage (advanced-cache.php runs before authentication),
	 * so it is only accepted together with a proof cookie signed with a server-side secret. An attacker
	 * who merely knows a user name can therefore neither read nor poison that user's cached pages.
	 *
	 * @return string|null User login or null when the cookie is missing, expired or not proven.
	 */
	public static function verified_login( string $auth_cookie, string $proof, string $secret ): ?string {
		$parts = explode( '|', $auth_cookie );
		if ( $secret === '' || $proof === '' || count( $parts ) < 4 || $parts[0] === '' ) {
			return null;
		}
		if ( (int) $parts[1] < time() ) {
			return null; // expired cookie: WordPress would not accept it either
		}
		return hash_equals( self::auth_proof( $auth_cookie, $secret ), $proof ) ? $parts[0] : null;
	}

	public static function is_mobile( string $ua ): bool {
		return (bool) preg_match( '#Mobile|Android|Silk/|Kindle|BlackBerry|Opera Mini|Opera Mobi#', $ua );
	}

	/**
	 * @param bool $trust_forwarded Honour X-Forwarded-Proto. Callers pass false for sites whose home URL is plain
	 *                              http, so a spoofed header cannot create a separate "-https" cache variant.
	 */
	public static function is_https( array $server, bool $trust_forwarded = true ): bool {
		return ( ! empty( $server['HTTPS'] ) && strtolower( (string) $server['HTTPS'] ) !== 'off' )
			|| ( isset( $server['SERVER_PORT'] ) && (string) $server['SERVER_PORT'] === '443' )
			|| ( $trust_forwarded && isset( $server['HTTP_X_FORWARDED_PROTO'] ) && strtolower( (string) $server['HTTP_X_FORWARDED_PROTO'] ) === 'https' );
	}

	/** Host: safe characters only (the port becomes a "-port" suffix). */
	public static function host( array $server ): string {
		$host = strtolower( (string) ( $server['HTTP_HOST'] ?? $server['SERVER_NAME'] ?? '' ) );
		if ( $host === '' || $host[0] === '.' || ! preg_match( '#^[a-z0-9.-]+(?::\d{1,5})?$#', $host ) || strpos( $host, '..' ) !== false ) {
			return '';
		}
		return str_replace( ':', '-', $host );
	}

	/** Safe path segments or null. */
	public static function segments( string $path ): ?array {
		if ( $path === '' || $path[0] !== '/' || strlen( $path ) > 2048 || strpos( $path, "\0" ) !== false ) {
			return null;
		}
		$out = [];
		foreach ( explode( '/', trim( $path, '/' ) ) as $segment ) {
			if ( $segment === '' ) {
				continue;
			}
			$segment = rawurldecode( $segment );
			if ( $segment === '..' || $segment === '.' || strlen( $segment ) > 200 ) {
				return null;
			}
			$segment = (string) preg_replace( '#[^A-Za-z0-9._~!$&\'()*+,;=:@-]#', '_', $segment );
			$out[]   = ltrim( $segment, '.' ) === '' ? '_' : ( $segment[0] === '.' ? '_' . substr( $segment, 1 ) : $segment );
		}
		return $out;
	}

	public static function dir_for( string $cache_dir, string $host, string $path ): ?string {
		$segments = self::segments( $path );
		if ( $segments === null || $host === '' ) {
			return null;
		}
		return rtrim( $cache_dir, '/' ) . '/' . $host . ( $segments ? '/' . implode( '/', $segments ) : '' );
	}

	/** Pattern with (.*) → regular expression. */
	public static function regex( string $pattern, bool $anchor = true ): ?string {
		$pattern = trim( $pattern );
		if ( $pattern === '' ) {
			return null;
		}
		$re = str_replace( '\(\.\*\)', '.*', preg_quote( $pattern, '#' ) );
		return '#' . ( $anchor ? '^' : '' ) . $re . '#i';
	}

	/**
	 * Path and query string of a request URI. Plain PHP on purpose: this runs from advanced-cache.php,
	 * before WordPress has loaded its functions (wp_parse_url() does not exist yet).
	 *
	 * @return array{0:string,1:string}
	 */
	public static function split_uri( string $uri ): array {
		$uri  = (string) preg_replace( '#^[a-z][a-z0-9+.-]*://[^/?\#]*#i', '', $uri ); // absolute-form request target
		$hash = strpos( $uri, '#' );
		if ( $hash !== false ) {
			$uri = substr( $uri, 0, $hash );
		}
		$q = strpos( $uri, '?' );
		return $q === false ? [ $uri, '' ] : [ substr( $uri, 0, $q ), substr( $uri, $q + 1 ) ];
	}

	/**
	 * @param array $cfg     Configuration (see Config::build()).
	 * @param array $server  $_SERVER
	 * @param array $cookies $_COOKIE
	 * @return array{ok:bool,reason?:string,dir?:string,file?:string,suffix?:string,user_hash?:string,login?:string}
	 */
	public static function resolve( array $cfg, array $server, array $cookies ): array {
		if ( empty( $cfg['enabled'] ) ) {
			return [ 'ok' => false, 'reason' => 'disabled' ];
		}
		if ( ( $server['REQUEST_METHOD'] ?? 'GET' ) !== 'GET' ) {
			return [ 'ok' => false, 'reason' => 'method' ];
		}
		$host = self::host( $server );
		$uri  = (string) ( $server['REQUEST_URI'] ?? '/' );
		[ $path, $query ] = self::split_uri( $uri );
		if ( $host === '' || $path === '' ) {
			return [ 'ok' => false, 'reason' => 'url' ];
		}
		// Only the site's own host names get a cache directory (a forged Host header must not create files).
		if ( ! empty( $cfg['hosts'] ) && ! in_array( $host, (array) $cfg['hosts'], true ) ) {
			return [ 'ok' => false, 'reason' => 'host' ];
		}
		$decoded = rawurldecode( $path );

		// The trailing slash must match the permalink structure (otherwise WP redirects).
		if ( ! empty( $cfg['trailing_slash'] ) && substr( $decoded, -1 ) !== '/' && ! preg_match( '#\.[a-z0-9]{2,5}$#i', $decoded ) ) {
			return [ 'ok' => false, 'reason' => 'slash' ];
		}
		if ( empty( $cfg['trailing_slash'] ) && $decoded !== '/' && substr( $decoded, -1 ) === '/' ) {
			return [ 'ok' => false, 'reason' => 'slash' ];
		}
		foreach ( (array) ( $cfg['reject_uri'] ?? [] ) as $re ) {
			if ( @preg_match( $re, $decoded ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
				return [ 'ok' => false, 'reason' => 'uri' ];
			}
		}

		$ua = (string) ( $server['HTTP_USER_AGENT'] ?? '' );
		foreach ( (array) ( $cfg['reject_ua'] ?? [] ) as $re ) {
			if ( @preg_match( $re, $ua ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
				return [ 'ok' => false, 'reason' => 'user-agent' ];
			}
		}
		$mobile = self::is_mobile( $ua );
		if ( $mobile && empty( $cfg['mobile'] ) ) {
			return [ 'ok' => false, 'reason' => 'mobile' ];
		}

		// Cookies
		$suffix    = '';
		$user      = '';
		$user_hash = '';
		$login     = '';
		$vary      = (array) ( $cfg['vary_cookies'] ?? [] );
		$varied    = [];
		foreach ( $cookies as $name => $value ) {
			$name = (string) $name;
			if ( ! is_string( $value ) ) {
				continue;
			}
			if ( strncmp( $name, 'wordpress_logged_in_', 20 ) === 0 && $value !== '' ) {
				$user = stripslashes( $value );
				continue;
			}
			if ( $vary && in_array( $name, $vary, true ) ) {
				// One cache variant per value (currency, language ...). Only short, plain values are accepted so the disk cannot be filled with junk variants.
				if ( ! preg_match( '/^[A-Za-z0-9_.-]{1,32}$/D', $value ) ) {
					return [ 'ok' => false, 'reason' => 'vary-cookie' ];
				}
				$varied[ $name ] = $value;
				continue;
			}
			foreach ( (array) ( $cfg['reject_cookies'] ?? [] ) as $prefix ) {
				if ( $prefix !== '' && strpos( $name, $prefix ) === 0 ) {
					return [ 'ok' => false, 'reason' => 'cookie' ];
				}
			}
		}
		if ( $user !== '' ) {
			if ( empty( $cfg['logged_user'] ) ) {
				return [ 'ok' => false, 'reason' => 'logged-in' ];
			}
			$proof = isset( $cookies[ self::PROOF_COOKIE ] ) && is_string( $cookies[ self::PROOF_COOKIE ] ) ? stripslashes( $cookies[ self::PROOF_COOKIE ] ) : '';
			$login = self::verified_login( $user, $proof, (string) ( $cfg['secret'] ?? '' ) );
			if ( $login === null ) {
				return [ 'ok' => false, 'reason' => 'logged-in-unverified' ];
			}
			$user_hash = self::user_hash( $login, (string) ( $cfg['secret'] ?? '' ) );
			$suffix   .= '-user-' . $user_hash;
		}

		// Query parameters
		if ( $query !== '' ) {
			parse_str( $query, $params );
			$ignored = array_merge( self::IGNORED_PARAMS, (array) ( $cfg['query_ignore'] ?? [] ) );
			foreach ( array_keys( $params ) as $key ) {
				if ( in_array( (string) $key, $ignored, true ) ) {
					unset( $params[ $key ] );
				}
			}
			if ( $params ) {
				if ( count( $params ) > self::MAX_QUERY_PARAMS ) {
					return [ 'ok' => false, 'reason' => 'query-string' ];
				}
				$allowed = (array) ( $cfg['query_allow'] ?? [] );
				foreach ( $params as $key => $param_value ) {
					if ( ! in_array( (string) $key, $allowed, true ) || ! is_string( $param_value ) || strlen( $param_value ) > self::MAX_QUERY_VALUE ) {
						return [ 'ok' => false, 'reason' => 'query-string' ];
					}
				}
				ksort( $params );
				$suffix .= '-qs-' . substr( md5( http_build_query( $params ) ), 0, 12 );
			}
		}

		if ( $varied ) {
			ksort( $varied );
			$suffix .= '-vc-' . substr( md5( http_build_query( $varied ) ), 0, 12 );
		}
		if ( self::is_https( $server, ! empty( $cfg['https_site'] ) || ! array_key_exists( 'https_site', $cfg ) ) ) {
			$suffix = '-https' . $suffix;
		}
		if ( $mobile && ! empty( $cfg['mobile_separate'] ) ) {
			$suffix .= '-mobile';
		}

		$dir = self::dir_for( (string) ( $cfg['cache_dir'] ?? '' ), $host, $decoded );
		if ( $dir === null || ( $cfg['cache_dir'] ?? '' ) === '' ) {
			return [ 'ok' => false, 'reason' => 'url' ];
		}
		return [
			'ok'        => true,
			'dir'       => $dir,
			'file'      => $dir . '/index' . $suffix . '.html',
			'suffix'    => $suffix,
			'user_hash' => $user_hash,
			'login'     => $login,
		];
	}
}
