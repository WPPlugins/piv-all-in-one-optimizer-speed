<?php
namespace Lumen\Modules\Preload\Warm;

use Lumen\Support\Matcher;
use Lumen\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Finding URLs to warm: sitemaps (robots.txt, WP core, SEO plugins), fallback is the links of the home page.
 */
final class Discovery {

	private const MAX_BODY = 5242880;

	/** Total time budget for discovery: do not block a PHP worker for long. */
	private static float $deadline = 0;

	/** @return string[] filtered URLs of your own site */
	public static function urls(): array {
		self::$deadline = microtime( true ) + (int) apply_filters( 'lumen_preload_discovery_seconds', 45 );
		$max            = max( 1, (int) apply_filters( 'lumen_preload_max_urls', 2000 ) );
		$urls = [ trailingslashit( home_url() ) => true ];

		$seen = [];
		foreach ( self::sitemaps() as $sitemap ) {
			self::read_sitemap( $sitemap, 0, $urls, $seen, $max );
			if ( count( $urls ) >= $max ) {
				break;
			}
		}
		if ( count( $urls ) <= 1 ) {
			foreach ( self::homepage_links() as $link ) {
				$urls[ $link ] = true;
				if ( count( $urls ) >= $max ) {
					break;
				}
			}
		}

		$out = [];
		foreach ( array_keys( $urls ) as $url ) {
			$url = self::normalize( $url );
			if ( $url !== '' && ! self::excluded( $url ) ) {
				$out[ $url ] = true;
			}
		}
		return array_slice( array_keys( $out ), 0, $max );
	}

	/** @return string[] */
	private static function sitemaps(): array {
		$found = [];
		$robots = self::fetch( home_url( '/robots.txt' ), 262144 );
		if ( $robots && preg_match_all( '#^\s*Sitemap:\s*(\S+)#im', $robots, $m ) ) {
			$found = array_merge( $found, $m[1] );
		}
		if ( function_exists( 'wp_sitemaps_get_server' ) && get_option( 'blog_public' ) ) {
			$found[] = home_url( '/wp-sitemap.xml' );
		}
		foreach ( [ '/sitemap_index.xml', '/sitemap.xml', '/sitemaps.xml' ] as $path ) {
			$found[] = home_url( $path );
		}
		$found = (array) apply_filters( 'lumen_preload_sitemaps', $found );
		return array_values( array_unique( array_filter( array_map( 'trim', $found ) ) ) );
	}

	private static function fetch( string $url, int $limit = self::MAX_BODY ): string {
		if ( self::$deadline > 0 && microtime( true ) > self::$deadline ) {
			return '';
		}
		// Redirects are followed by hand so every hop is checked: a redirect must never lead to another host.
		$res = null;
		for ( $hop = 0; $hop <= 3; $hop++ ) {
			if ( ! self::same_host( $url ) ) {
				return '';
			}
			$res = wp_remote_get( $url, [ 'timeout' => 10, 'redirection' => 0, 'limit_response_size' => $limit, 'sslverify' => Runner::ssl_verify(), 'headers' => [ 'Accept' => '*/*' ] ] );
			if ( is_wp_error( $res ) ) {
				return '';
			}
			$code = (int) wp_remote_retrieve_response_code( $res );
			if ( $code >= 300 && $code < 400 ) {
				$next = (string) wp_remote_retrieve_header( $res, 'location' );
				$url  = $next !== '' ? \Lumen\Support\Url::resolve( $next, $url ) : '';
				if ( $url === '' ) {
					return '';
				}
				continue;
			}
			break;
		}
		if ( ! $res || is_wp_error( $res ) || (int) wp_remote_retrieve_response_code( $res ) !== 200 ) {
			return '';
		}
		$body = wp_remote_retrieve_body( $res );
		if ( strncmp( $body, "\x1f\x8b", 2 ) === 0 && function_exists( 'gzdecode' ) ) {
			$body = (string) gzdecode( $body );
		}
		return $body;
	}

	private static function same_host( string $url ): bool {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		return $host && strcasecmp( $host, (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) === 0;
	}

	private static function read_sitemap( string $url, int $depth, array &$urls, array &$seen, int $max ): void {
		if ( $depth > 3 || isset( $seen[ $url ] ) || count( $seen ) > 60 || ! self::same_host( $url ) ) {
			return;
		}
		$seen[ $url ] = true;
		$body = self::fetch( $url );
		if ( $body === '' || stripos( $body, '<loc' ) === false ) {
			return;
		}
		$prev = libxml_use_internal_errors( true );
		$xml  = simplexml_load_string( $body, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );
		if ( ! $xml ) {
			return;
		}

		$root = strtolower( $xml->getName() );
		foreach ( $xml->children() as $node ) {
			$loc = trim( (string) $node->loc );
			if ( $loc === '' ) {
				continue;
			}
			if ( $root === 'sitemapindex' ) {
				self::read_sitemap( $loc, $depth + 1, $urls, $seen, $max );
			} elseif ( self::same_host( $loc ) ) {
				$urls[ $loc ] = true;
			}
			if ( count( $urls ) >= $max ) {
				return;
			}
		}
	}

	/** @return string[] */
	private static function homepage_links(): array {
		$html = self::fetch( home_url( '/' ), 2097152 );
		$out  = [];
		if ( $html && preg_match_all( '#<a\b[^>]*\shref\s*=\s*(?:"([^"]+)"|\'([^\']+)\')#i', $html, $m ) ) {
			foreach ( array_merge( $m[1], $m[2] ) as $href ) {
				$abs = \Lumen\Support\Url::resolve( html_entity_decode( $href, ENT_QUOTES ), home_url( '/' ) );
				if ( $abs !== '' && self::same_host( $abs ) ) {
					$out[ $abs ] = true;
				}
				if ( count( $out ) >= 100 ) {
					break;
				}
			}
		}
		return array_keys( $out );
	}

	/** Brings a URL to its canonical form; returns an empty string if the URL does not qualify. */
	public static function normalize( string $url ): string {
		$url = trim( strtok( $url, '#' ) );
		if ( ! preg_match( '#^https?://#i', $url ) || ! self::same_host( $url ) ) {
			return '';
		}
		$parts = wp_parse_url( $url );
		$path  = (string) ( $parts['path'] ?? '/' );
		if ( $path === '' || $path === '/' ) {
			$url = trailingslashit( preg_replace( '#\?.*$#', '', $url ) );
		}
		if ( ! empty( $parts['query'] ) && get_option( 'permalink_structure' ) !== '' ) {
			return ''; // pages with parameters are usually not cached
		}
		if ( preg_match( '#\.(?:xml|pdf|jpe?g|png|gif|webp|avif|svg|zip|gz|css|js|json|txt|mp4|mp3|docx?|xlsx?)$#i', $path ) ) {
			return '';
		}
		return esc_url_raw( $url );
	}

	private static function excluded( string $url ): bool {
		$defaults = (array) apply_filters( 'lumen_preload_default_exclusions', [
			'/wp-admin', '/wp-login.php', '/wp-json', '/xmlrpc.php', '/feed', '/logout', '/cart/', '/checkout/', '/my-account/', '/wp-cron.php',
		] );
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		foreach ( $defaults as $needle ) {
			if ( $needle === '' ) {
				continue;
			}
			// A needle without a trailing slash matches a whole path segment ("/feed" no longer hides "/feedback/").
			$needle_path = untrailingslashit( $needle );
			if ( substr( $needle, -1 ) === '/' ? stripos( $url, $needle ) !== false : preg_match( '#(^|/)' . preg_quote( ltrim( $needle_path, '/' ), '#' ) . '(/|$)#i', $path ) ) {
				return true;
			}
		}
		$user = array_values( array_filter( (array) Options::get( 'preload', 'preload_excluded_uri', [] ), 'strlen' ) );
		// Pages the cache never stores are pointless to warm.
		$never = array_values( array_filter( (array) Options::get( 'cache', 'cache_reject_uri', [] ), 'strlen' ) );
		return ( $user || $never ) && Matcher::any( $url, array_merge( $user, $never ) );
	}
}
