<?php
namespace Lumen\Cache;

use Lumen\Modules\General\LoginUrl;
use Lumen\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Page cache configuration: built from the settings and written as JSON (data only, never executable code)
 * to a folder with a random name. advanced-cache.php reads it before WordPress loads.
 */
final class Config {

	/** Random part of the cache folder name: the folder (and the config inside it) cannot be guessed from outside. */
	public static function token(): string {
		$token = get_option( 'lumen_cache_token' );
		if ( ! is_string( $token ) || ! preg_match( '#^[a-f0-9]{16}$#', $token ) ) {
			$token = bin2hex( random_bytes( 8 ) );
			update_option( 'lumen_cache_token', $token, true );
		}
		return $token;
	}

	/** Page caching is one of the cases where wp-content is the right place (the drop-in lives there too). */
	public static function dir(): string {
		return trailingslashit( WP_CONTENT_DIR ) . 'cache/lumen-pages-' . self::token() . '/';
	}

	/** JSON file the drop-in reads. */
	public static function file(): string {
		return self::dir() . 'config.json';
	}

	public static function enabled(): bool {
		return Options::is_on( 'cache', 'cache_enable' ) && ! is_multisite() && ! ( defined( 'LUMEN_CACHE_DISABLE' ) && LUMEN_CACHE_DISABLE );
	}

	public static function lifespan_seconds(): int {
		$n = max( 0, (int) Options::get( 'cache', 'cache_lifespan', 10 ) );
		$seconds = $n * ( Options::get( 'cache', 'cache_lifespan_unit', 'hours' ) === 'days' ? DAY_IN_SECONDS : HOUR_IN_SECONDS );
		// Pages cached for logged-in users contain nonces, which WordPress keeps valid for 12-24 hours. A longer
		// (or unlimited) lifespan would serve forms and AJAX calls that fail with "link expired".
		if ( Options::is_on( 'cache', 'cache_logged_user' ) ) {
			$cap = (int) apply_filters( 'lumen_cache_logged_user_max_lifespan', 10 * HOUR_IN_SECONDS );
			if ( $cap > 0 && ( $seconds === 0 || $seconds > $cap ) ) {
				$seconds = $cap;
			}
		}
		// Guests get nonces too (comment forms, add-to-cart, contact forms): they stay valid for 12-24 hours, so a cached
		// copy older than 12 hours can hand out a dead nonce. Return 0 from the filter if the site has no forms.
		$guest_cap = (int) apply_filters( 'lumen_cache_max_lifespan', 12 * HOUR_IN_SECONDS );
		if ( $guest_cap > 0 && ( $seconds === 0 || $seconds > $guest_cap ) ) {
			$seconds = $guest_cap;
		}
		return $seconds;
	}

	/** @return string[] paths that are never cached by default */
	private static function default_reject_paths(): array {
		$paths = [ '/wp-admin', '/wp-login.php', '/wp-json', '/wp-cron.php', '/xmlrpc.php', '/wp-comments-post.php', '/wp-signup.php', '/wp-register.php', '/cart', '/checkout', '/my-account' ];

		$login = LoginUrl::slug();
		if ( $login !== '' ) {
			$paths[] = '/' . $login;
		}
		if ( function_exists( 'wc_get_page_permalink' ) ) {
			foreach ( [ 'cart', 'checkout', 'myaccount' ] as $page ) {
				$path = (string) wp_parse_url( wc_get_page_permalink( $page ), PHP_URL_PATH );
				if ( $path !== '' && $path !== '/' ) {
					$paths[] = untrailingslashit( $path );
				}
			}
		}
		return array_values( array_unique( (array) apply_filters( 'lumen_cache_default_reject_uri', $paths ) ) );
	}

	/** Server-side secret used to sign user cache keys and the login proof cookie. */
	public static function secret(): string {
		static $busy = false;
		$secret      = get_option( 'lumen_cache_secret' );
		if ( is_string( $secret ) && strlen( $secret ) >= 32 ) {
			return $secret;
		}
		// Random and stored in the database (not derived from the salts), so it can be replaced by deleting the option.
		$secret = bin2hex( random_bytes( 32 ) );
		update_option( 'lumen_cache_secret', $secret, true );
		if ( ! $busy && self::enabled() ) {
			$busy = true;
			self::write(); // the drop-in reads the secret from config.json
			$busy = false;
		}
		return $secret;
	}

	/**
	 * Host names that may get a cache directory. A request with any other Host header is never cached,
	 * so an attacker cannot fill the disk by cycling through invented host names.
	 *
	 * @return string[] Values in the same normalised form as Rules::host().
	 */
	public static function hosts(): array {
		$hosts = [];
		foreach ( [ home_url(), site_url() ] as $url ) {
			$parts = wp_parse_url( $url );
			if ( empty( $parts['host'] ) ) {
				continue;
			}
			$host = strtolower( (string) $parts['host'] );
			$port = isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '';
			$alt  = strpos( $host, 'www.' ) === 0 ? substr( $host, 4 ) : 'www.' . $host;
			foreach ( [ $host, $alt ] as $candidate ) {
				$hosts[] = Rules::host( [ 'HTTP_HOST' => $candidate . $port ] );
			}
		}
		$hosts = array_map( 'strval', (array) apply_filters( 'lumen_cache_hosts', $hosts ) );
		return array_values( array_unique( array_filter( $hosts ) ) );
	}

	private static function lines( string $key ): array {
		return array_values( array_filter( array_map( 'trim', (array) Options::get( 'cache', $key, [] ) ), 'strlen' ) );
	}

	public static function build(): array {
		$home = (string) wp_parse_url( home_url(), PHP_URL_PATH );
		$uris = [];
		$defaults = self::default_reject_paths();
		foreach ( array_merge( $defaults, self::lines( 'cache_reject_uri' ) ) as $pattern ) {
			$is_default = in_array( $pattern, $defaults, true );
			// The domain of your own address is stripped automatically.
			$pattern = \Lumen\Support\Rx::replace( '#^(?:https?:)?//[^/]+#i', '', $pattern );
			if ( $home !== '' && strpos( $pattern, $home ) !== 0 && $pattern !== '' && $pattern[0] === '/' ) {
				$pattern = $home . $pattern;
			}
			$re = Rules::regex( $pattern );
			// Built-in paths match a whole path segment: "/cart" must not also reject "/cartoon-guide/".
			if ( $re && $is_default && strpos( $pattern, '(.*)' ) === false && substr( $pattern, -1 ) !== '/' ) {
				$re = '#^' . preg_quote( $pattern, '#' ) . '(?:/|$)#i';
			}
			if ( $re ) {
				$uris[] = $re;
			}
		}
		$uas = [];
		foreach ( self::lines( 'cache_reject_ua' ) as $pattern ) {
			$re = Rules::regex( $pattern, false );
			if ( $re ) {
				$uas[] = $re;
			}
		}
		$cookies = array_merge(
			[ 'wp-postpass_', 'comment_author_', 'woocommerce_items_in_cart', 'woocommerce_cart_hash', 'wp_woocommerce_session_' ],
			self::lines( 'cache_reject_cookies' )
		);
		$structure = (string) get_option( 'permalink_structure' );

		return [
			'enabled'         => self::enabled(),
			'mobile'          => Options::is_on( 'cache', 'cache_mobile' ),
			'mobile_separate' => Options::is_on( 'cache', 'cache_mobile' ) && Options::is_on( 'cache', 'cache_mobile_separate' ),
			'logged_user'     => Options::is_on( 'cache', 'cache_logged_user' ),
			'lifespan'        => self::lifespan_seconds(),
			'trailing_slash'  => $structure === '' || substr( $structure, -1 ) === '/',
			'reject_uri'      => $uris,
			'reject_ua'       => $uas,
			'vary_cookies'    => self::lines( 'cache_vary_cookies' ),
			'reject_cookies'  => array_values( array_unique( (array) apply_filters( 'lumen_cache_reject_cookies', $cookies ) ) ),
			'query_allow'     => self::lines( 'cache_query_strings' ),
			'query_ignore'    => (array) apply_filters( 'lumen_cache_ignored_params', [] ),
			'cache_dir'       => self::dir(),
			'secret'          => self::secret(),
			'https_site'      => 0 === strpos( (string) home_url(), 'https://' ),
			'hosts'           => self::hosts(),
			'cache_control'   => (string) apply_filters( 'lumen_cache_control_header', 'max-age=0, must-revalidate' ),
		];
	}

	private static $current = null;

	public static function current(): array {
		return self::$current ??= self::build();
	}

	/** Writes config.json and the directory helper files. */
	public static function write(): bool {
		$dir = self::dir();
		if ( ! wp_mkdir_p( $dir ) ) {
			return false;
		}
		self::$current = null;
		if ( ! is_file( $dir . 'index.php' ) ) {
			@file_put_contents( $dir . 'index.php', "<?php\n// Silence is golden.\n" );
		}
		$rules = "# piv-cache-protect v4\nOptions -Indexes\n<IfModule mod_authz_core.c>\n\t<FilesMatch \"\\.(html|gz|br|php|json|idx|tmp|lock)$\">\n\t\tRequire all denied\n\t</FilesMatch>\n</IfModule>\n<IfModule !mod_authz_core.c>\n\t<FilesMatch \"\\.(html|gz|br|php|json|idx|tmp|lock)$\">\n\t\tOrder allow,deny\n\t\tDeny from all\n\t</FilesMatch>\n</IfModule>\n";
		if ( ! is_file( $dir . '.htaccess' ) || false === strpos( (string) file_get_contents( $dir . '.htaccess' ), 'piv-cache-protect v4' ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.
			@file_put_contents( $dir . '.htaccess', $rules ); // phpcs:ignore WordPress.WP.AlternativeFunctions,WordPress.PHP.NoSilencedErrors -- Denies direct downloads of cache internals (config, indexes).
		}
		$json = wp_json_encode( self::build() );
		if ( ! is_string( $json ) ) {
			return false;
		}
		$tmp = $dir . 'config.' . wp_generate_password( 6, false ) . '.tmp';
		if ( @file_put_contents( $tmp, $json ) === false ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents,WordPress.PHP.NoSilencedErrors -- Data file for the early page-cache drop-in.
			return false;
		}
		return @rename( $tmp, self::file() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename,WordPress.PHP.NoSilencedErrors -- Atomic same-filesystem replacement prevents the drop-in from reading incomplete configuration.
	}
}
