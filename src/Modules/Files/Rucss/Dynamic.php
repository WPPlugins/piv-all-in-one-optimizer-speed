<?php
namespace Lumen\Modules\Files\Rucss;

use Lumen\Support\Buffer;
use Lumen\Support\Files;
use Lumen\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Learned safelist for "Remove unused CSS": class names that scripts add AFTER the HTML was delivered
 * (menu, slider, popup states and elements built by JavaScript). A small script on a sample of guest page views
 * reports the new class names it sees; names reported by at least two separate page views are treated as used.
 * Visitors only send names, never CSS, and a name can only keep rules from the site's own stylesheets.
 */
final class Dynamic {

	private const MAX_TOKENS = 4000;
	private const MAX_BODY   = 32768;
	private const MIN_HITS   = 2;

	private static ?array $tokens = null;

	public static function enabled(): bool {
		return Options::is_on( 'files', 'remove_unused_css' ) && Options::is_on( 'files', 'remove_unused_css_learn' );
	}

	private static function file(): string {
		$token = get_option( 'lumen_dyn_token' );
		if ( ! is_string( $token ) || ! preg_match( '/^[a-f0-9]{24}$/', $token ) ) {
			$token = bin2hex( random_bytes( 12 ) );
			update_option( 'lumen_dyn_token', $token, false );
		}
		return \Lumen\Support\Paths::dir( 'dynamic-' . $token ) . 'classes.json'; // unguessable folder, plus the deny rules written in merge()
	}

	public static function clear(): int {
		self::$tokens = null;
		return Files::clear_dir( dirname( self::file() ) );
	}

	public static function cleanup(): void {
		$file = self::file();
		if ( is_file( $file ) && filemtime( $file ) < time() - 90 * DAY_IN_SECONDS ) {
			wp_delete_file( $file );
		}
	}

	/**
	 * @return array<string,array{0:int,1:string}> name => [ reports from different visitors, last reporter ].
	 *         Files written by older versions hold a plain number per name; they are read as "reporter unknown".
	 */
	private static function load(): array {
		$file = self::file();
		$data = is_file( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : []; // phpcs:ignore WordPress.WP.AlternativeFunctions
		$out  = [];
		foreach ( is_array( $data ) ? $data : [] as $name => $entry ) {
			$out[ (string) $name ] = is_array( $entry ) ? [ (int) ( $entry[0] ?? 0 ), (string) ( $entry[1] ?? '' ) ] : [ (int) $entry, '' ];
		}
		return $out;
	}

	/** Class names trusted as "added by scripts". @return string[] */
	public static function tokens(): array {
		if ( null === self::$tokens ) {
			$min          = (int) apply_filters( 'lumen_rucss_learn_min_hits', self::MIN_HITS );
			self::$tokens = array_map( 'strval', array_keys( array_filter( self::load(), static fn( $entry ) => $entry[0] >= $min ) ) );
		}
		return self::$tokens;
	}

	private static function merge( array $reported, string $visitor = '' ): bool {
		$dir = dirname( self::file() );
		if ( ! wp_mkdir_p( $dir ) ) {
			return false;
		}
		if ( ! is_file( $dir . '/index.php' ) ) {
			@file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions,WordPress.PHP.NoSilencedErrors -- Directory index inside the plugin cache.
		}
		if ( ! is_file( $dir . '/.htaccess' ) ) {
			@file_put_contents( $dir . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions,WordPress.PHP.NoSilencedErrors -- Deny rule for the learned-class data.
		}
		// Exclusive lock around read-modify-write: parallel reports must not overwrite each other.
		$lock = @fopen( $dir . '/.lock', 'c' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( $lock ) {
			flock( $lock, LOCK_EX );
		}
		try {
			$all = self::load();
			if ( count( $all ) >= self::MAX_TOKENS ) {
				// Full: names seen only once are the cheapest to give up (this is what junk reports fill the list with);
				// names confirmed by several visitors stay.
				$all = array_filter( $all, static fn( $entry ) => $entry[0] > 1 );
			}
			foreach ( array_unique( $reported ) as $name ) {
				if ( isset( $all[ $name ] ) ) {
					// A name counts once per visitor in a row: one client repeating itself cannot reach the threshold alone.
					if ( '' === $visitor || $all[ $name ][1] !== $visitor ) {
						$all[ $name ] = [ $all[ $name ][0] + 1, $visitor ];
					}
				} elseif ( count( $all ) < self::MAX_TOKENS ) {
					$all[ $name ] = [ 1, $visitor ];
				}
			}
			$tmp = self::file() . '.' . wp_generate_password( 6, false ) . '.tmp';
			if ( false === @file_put_contents( $tmp, wp_json_encode( $all ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions,WordPress.PHP.NoSilencedErrors -- Plugin-owned cache file.
				return false;
			}
			if ( ! @rename( $tmp, self::file() ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename,WordPress.PHP.NoSilencedErrors -- Atomic replacement.
				wp_delete_file( $tmp );
				return false;
			}
			self::$tokens = null;
			return true;
		} finally {
			if ( $lock ) {
				flock( $lock, LOCK_UN );
				fclose( $lock ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			}
		}
	}

	/* ---------- Endpoint ---------- */

	public static function boot_endpoint(): void {
		add_action( 'wp_ajax_nopriv_lumen_dyn', [ self::class, 'handle' ] );
		add_action( 'wp_ajax_lumen_dyn', [ self::class, 'handle' ] );
	}

	public static function token(): string {
		return \Lumen\Modules\Beacon\Endpoint::token( 'dyn', 'site' );
	}

	public static function handle(): void {
		if ( ! self::enabled() ) {
			wp_send_json_error( [ 'code' => 'disabled' ], 400 );
		}
		$token = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- own signed token
		$json  = isset( $_POST['results'] ) ? (string) wp_unslash( $_POST['results'] ) : ''; // phpcs:ignore WordPress.Security
		if ( strlen( $json ) > self::MAX_BODY ) {
			wp_send_json_error( [ 'code' => 'invalid' ], 400 );
		}
		if ( ! hash_equals( self::token(), $token ) ) {
			wp_send_json_error( [ 'code' => 'token' ], 403 );
		}
		if ( ! \Lumen\Support\RateLimit::allow( 'dyn', 60 ) ) {
			wp_send_json_error( [ 'code' => 'rate' ], 429 );
		}

		$data  = json_decode( $json, true );
		$names = [];
		foreach ( array_slice( is_array( $data['classes'] ?? null ) ? $data['classes'] : [], 0, 300 ) as $name ) {
			if ( is_string( $name ) && '' !== $name && strlen( $name ) <= 80 && preg_match( '#^[^\s"\'<>\\\\\x00-\x1f]+$#', $name ) ) {
				$names[] = $name;
			}
		}
		if ( $names && ! self::merge( $names, \Lumen\Support\RateLimit::visitor() ) ) {
			wp_send_json_error( [ 'code' => 'store' ], 500 );
		}
		wp_send_json_success( [ 'status' => 'saved' ] );
	}

	/* ---------- Page script ---------- */

	public static function boot_frontend(): void {
		if ( ! self::enabled() ) {
			return;
		}
		Buffer::init();
		add_filter( Buffer::HOOK, [ self::class, 'inject' ], 62 );
	}

	public static function inject( string $html ): string {
		if ( is_user_logged_in() || is_404() || is_search() || is_feed() || is_preview() || is_customize_preview() || post_password_required() || ! apply_filters( 'lumen_rucss_learn_allowed', true ) ) {
			return $html;
		}
		$file = LUMEN_DIR . 'assets/dynamic.min.js';
		$code = is_file( $file ) ? trim( (string) file_get_contents( $file ) ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions
		$pos  = strripos( $html, '</body>' );
		if ( '' === $code || false === $pos ) {
			return $html;
		}
		$nonce  = preg_match( '#<script\b[^>]*\snonce\s*=\s*["\']([^"\']+)["\']#i', $html, $nm ) ? ' nonce="' . esc_attr( $nm[1] ) . '"' : '';
		$config = wp_json_encode(
			[
				'ajax'  => admin_url( 'admin-ajax.php' ),
				'token' => self::token(),
				// Share of page views that take part; cached pages carry the script for everyone, so the choice is made in the browser.
				'rate'  => (float) apply_filters( 'lumen_rucss_learn_rate', 0.25 ),
			],
			JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP
		);
		return substr_replace( $html, '<script' . $nonce . '>window.LumenDyn=' . $config . ';' . $code . '</script>', $pos, 0 );
	}
}
