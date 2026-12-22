<?php
namespace Lumen\Cache;

defined( 'ABSPATH' ) || exit;

/**
 * Serving the cache from advanced-cache.php: runs before plugins and the database load.
 */
final class Serve {

	/** How long (seconds) an expired page may still be served while another request rebuilds it. */
	private const STALE_GRACE = 300;

	/** A regeneration lock older than this is considered abandoned (crashed request). */
	private const LOCK_TTL = 60;

	/** @param string $config_file Absolute path of config.json (written into the drop-in by the Installer). */
	public static function run( string $config_file = '' ): void {
		if ( PHP_SAPI === 'cli' || defined( 'WP_CLI' ) || self::server_value( 'REQUEST_METHOD' ) !== 'GET' || ! defined( 'WP_CONTENT_DIR' ) ) {
			return;
		}
		if ( '' === $config_file || 'config.json' !== basename( $config_file ) || ! is_file( $config_file ) ) {
			return; // an older drop-in without a path: it is rewritten on the next admin page view
		}
		$raw = @file_get_contents( $config_file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Runs before WordPress is loaded.
		$cfg = is_string( $raw ) ? json_decode( $raw, true ) : null;
		if ( ! is_array( $cfg ) || empty( $cfg['enabled'] ) ) {
			return;
		}
		require_once __DIR__ . '/Rules.php';

		$r = Rules::resolve( $cfg, $_SERVER, $_COOKIE );
		if ( empty( $r['ok'] ) || ! is_file( $r['file'] ) ) {
			return;
		}
		$mtime = (int) filemtime( $r['file'] );
		$stale = false;
		if ( ! empty( $cfg['lifespan'] ) && time() - $mtime > (int) $cfg['lifespan'] ) {
			// Expired. Exactly one request rebuilds the page (it takes the lock, the Writer releases it);
			// concurrent requests get the stale copy meanwhile instead of all hitting PHP at once.
			if ( self::lock( $r['file'] . '.lock' ) || time() - $mtime > (int) $cfg['lifespan'] + self::STALE_GRACE ) {
				return;
			}
			$stale = true;
		}
		$suffix = (string) ( $r['suffix'] ?? '' );
		self::send(
			$r['file'],
			$mtime,
			strpos( $suffix, '-user-' ) !== false,
			$stale,
			substr( $suffix, -7 ) === '-mobile',
			(string) ( $cfg['cache_control'] ?? '' ),
			! empty( $cfg['vary_cookies'] )
		);
	}

	/** Atomic "I will regenerate this page" lock (exclusive create). */
	private static function lock( string $lock ): bool {
		$h = @fopen( $lock, 'x' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Runs before WordPress is loaded.
		if ( $h ) {
			fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return true;
		}
		if ( time() - (int) @filemtime( $lock ) > self::LOCK_TTL ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			@unlink( $lock ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions.unlink_unlink
			$h = @fopen( $lock, 'x' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			if ( $h ) {
				fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				return true;
			}
		}
		return false;
	}

	private static function send( string $file, int $mtime, bool $private = false, bool $stale = false, bool $vary_ua = false, string $cache_control = '', bool $vary_cookie = false ): void {
		$size = (int) filesize( $file );
		$etag = '"' . md5( $mtime . '-' . $size . '-' . $file ) . '"';

		header( 'Content-Type: text/html; charset=UTF-8' );
		header( 'Last-Modified: ' . gmdate( 'D, d M Y H:i:s', $mtime ) . ' GMT' );
		header( 'ETag: ' . $etag );
		header( 'Vary: Accept-Encoding' . ( $vary_ua ? ', User-Agent' : '' ) . ( $vary_cookie ? ', Cookie' : '' ) ); // separate mobile cache: shared caches must key on User-Agent
		header( 'X-Lumen-Cache: ' . ( $stale ? 'stale' : 'hit' ) );
		if ( $private ) {
			header( 'Cache-Control: private, no-cache, must-revalidate, max-age=0' ); // a logged-in user page is not meant for shared caches
		} elseif ( $cache_control !== '' ) {
			header( 'Cache-Control: ' . $cache_control ); // always revalidate: browsers must not keep a purged page by heuristics
		}

		$none_match = self::server_value( 'HTTP_IF_NONE_MATCH' );
		if ( $none_match !== '*' && preg_match( '/^(?:W\\/)?"[a-f0-9]{32}"$/iD', $none_match ) !== 1 ) {
			$none_match = '';
		} else {
			$none_match = (string) preg_replace( '/^W\\//i', '', $none_match );
		}
		$since_header = self::server_value( 'HTTP_IF_MODIFIED_SINCE' );
		$since        = $since_header !== '' ? strtotime( $since_header ) : false;
		if ( $none_match === '*' || $none_match === $etag || ( $none_match === '' && $since !== false && $since >= $mtime ) ) {
			http_response_code( 304 );
			exit;
		}

		$gzip = $file . '.gz';
		$br   = $file . '.br';
		$accept_encoding = self::server_value( 'HTTP_ACCEPT_ENCODING' );
		// Brotli (written only when the server has the PHP brotli extension) is smaller than gzip; a copy older than the page is ignored.
		if ( preg_match( '/(?:^|,)\\s*br(?:\\s*;\\s*q=(?:1(?:\\.0+)?|0?\\.\\d*[1-9]\\d*))?\\s*(?:,|$)/i', $accept_encoding ) === 1 && is_file( $br ) && filemtime( $br ) >= $mtime ) {
			header( 'Content-Encoding: br' );
			header( 'Content-Length: ' . filesize( $br ) );
			readfile( $br ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- This drop-in serves a validated local cache file before WordPress and WP_Filesystem are loaded.
			exit;
		}
		$accepts_gzip     = preg_match( '/(?:^|,)\\s*gzip(?:\\s*;\\s*q=(?:1(?:\\.0+)?|0?\\.\\d*[1-9]\\d*))?\\s*(?:,|$)/i', $accept_encoding ) === 1;
		if ( $accepts_gzip && is_file( $gzip ) && filemtime( $gzip ) >= $mtime ) {
			header( 'Content-Encoding: gzip' );
			header( 'Content-Length: ' . filesize( $gzip ) );
			readfile( $gzip ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- This drop-in serves a validated local cache file before WordPress and WP_Filesystem are loaded.
			exit;
		}
		header( 'Content-Length: ' . $size );
		readfile( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- This drop-in serves a validated local cache file before WordPress and WP_Filesystem are loaded.
		exit;
	}

	private static function server_value( string $key ): string {
		if ( ! in_array( $key, [ 'REQUEST_METHOD', 'HTTP_IF_NONE_MATCH', 'HTTP_IF_MODIFIED_SINCE', 'HTTP_ACCEPT_ENCODING' ], true ) ) {
			return '';
		}
		$value = $_SERVER[ $key ] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- advanced-cache.php runs before WordPress loads wp_unslash(); callers validate each value before using it.
		return is_string( $value ) ? stripslashes( $value ) : '';
	}
}
