<?php
namespace Lumen\Modules\Media;

use Lumen\Support\Buffer;
use Lumen\Support\Files;
use Lumen\Support\Html;
use Lumen\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Self-host Google Fonts: CSS and font files are downloaded once into wp-content/uploads/piv-all-in-one-optimizer-speed/fonts,
 * and the fonts.googleapis.com link is replaced with a local one. After that preconnect/dns-prefetch to Google are removed.
 */
final class GoogleFonts {

	private const UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36';

	private float $deadline = 0;

	public static function dir(): string {
		return \Lumen\Support\Paths::dir( 'fonts' );
	}

	public static function url(): string {
		return \Lumen\Support\Paths::url( 'fonts' );
	}

	public static function clear(): int {
		return Files::clear_dir( self::dir() );
	}

	public function boot(): void {
		// Registered even if the option is off, so an already-queued background fetch (scheduled while
		// the option was on) still finishes instead of leaving an orphaned cron event.
		add_action( 'lumen_gf_fetch', [ self::class, 'cron_fetch' ] );

		if ( ! Options::is_on( 'media', 'self_host_google_fonts' ) ) {
			return;
		}
		Buffer::init();
		add_filter( Buffer::HOOK, [ $this, 'process' ], 4 );
	}

	/** Runs off the visitor's request, via WP-Cron: downloads and caches one font stylesheet + its files. */
	public static function cron_fetch( string $url ): void {
		( new self() )->localize( $url, false );
	}

	public function process( string $html ): string {
		if ( stripos( $html, 'fonts.googleapis.com' ) === false ) {
			return $html;
		}
		$found          = 0;
		$changed        = 0;
		$store          = [];
		$m              = Html::mask( $html, $store );

		$m = \Lumen\Support\Rx::callback( '#<link\b[^>]*>#i', function ( $x ) use ( &$found, &$changed ) {
			$atts = Html::atts( \Lumen\Support\Rx::replace( '#^<link#i', '', rtrim( $x[0], '>' ) ) );
			$href = html_entity_decode( (string) ( $atts['href'] ?? '' ), ENT_QUOTES );
			$rel  = strtolower( (string) ( $atts['rel'] ?? '' ) );
			// A stylesheet, or the "preload as style" variant that is switched to a stylesheet by a script.
			$is_style = $rel === 'stylesheet' || ( $rel === 'preload' && strtolower( (string) ( $atts['as'] ?? '' ) ) === 'style' );
			if ( ! $is_style || ! preg_match( '#^(?:https?:)?//fonts\.googleapis\.com/css2?[?/]#i', $href ) ) {
				return $x[0];
			}
			$found++;
			$local = $this->localize( $href, true );
			if ( ! $local ) {
				return $x[0];
			}
			$changed++;
			$atts['href']              = $local;
			$atts['data-lumen-hosted'] = null;
			return '<link ' . Html::atts_string( $atts ) . ' />';
		}, $m );

		$html_masked = Html::unmask( $m, $store );
		// @import url(fonts.googleapis.com/...) inside inline <style> blocks.
		$html_masked = \Lumen\Support\Rx::callback( '#<style\b[^>]*>.*?</style>#is', function ( $block ) use ( &$found, &$changed ) {
			if ( stripos( $block[0], 'fonts.googleapis.com' ) === false ) {
				return $block[0];
			}
			return preg_replace_callback(
				'#@import\s+(?:url\(\s*)?(["\']?)((?:https?:)?//fonts\.googleapis\.com/css2?[^"\')\s;]+)\1\s*\)?#i',
				function ( $imp ) use ( &$found, &$changed ) {
					$found++;
					$local = $this->localize( html_entity_decode( $imp[2], ENT_QUOTES ), true );
					if ( ! $local ) {
						return $imp[0];
					}
					$changed++;
					return '@import url(' . $local . ')';
				},
				$block[0]
			);
		}, $html_masked );
		$store = [];
		$m     = Html::mask( $html_masked, $store );

		if ( $found > 0 && $found === $changed ) {
			$m = \Lumen\Support\Rx::replace( '#<link\b(?=[^>]*\brel=["\'](?:preconnect|dns-prefetch)["\'])(?=[^>]*\bhref=["\'](?:https?:)?//fonts\.(?:googleapis|gstatic)\.com/?["\'])[^>]*>\s*#i', '', $m );
		}
		return Html::unmask( $m, $store );
	}

	/**
	 * @param bool $defer On a cache miss: true (frontend request) queues a background WP-Cron fetch and
	 *                     returns null without blocking this visitor; the original Google link is kept
	 *                     for this one page view. false (called from the cron job itself) downloads now.
	 */
	private function localize( string $url, bool $defer ): ?string {
		$url  = strpos( $url, '//' ) === 0 ? 'https:' . $url : \Lumen\Support\Rx::replace( '#^http://#i', 'https://', $url );
		$hash = md5( $url );
		$css  = self::dir() . 'css/' . $hash . '.css';

		if ( is_file( $css ) ) {
			return self::url() . 'css/' . $hash . '.css';
		}
		if ( get_transient( 'lumen_gf_fail_' . $hash ) || get_transient( 'lumen_gf_lock_' . $hash ) ) {
			return null;
		}

		if ( $defer ) {
			if ( ! wp_next_scheduled( 'lumen_gf_fetch', [ $url ] ) ) {
				wp_schedule_single_event( time(), 'lumen_gf_fetch', [ $url ] );
			}
			return null;
		}

		set_transient( 'lumen_gf_lock_' . $hash, 1, 60 );
		$this->deadline = microtime( true ) + 20; // this runs off-request (WP-Cron), so a wider budget is fine

		$ok = $this->download( $url, $css );

		delete_transient( 'lumen_gf_lock_' . $hash );
		if ( ! $ok ) {
			set_transient( 'lumen_gf_fail_' . $hash, 1, 10 * MINUTE_IN_SECONDS );
			return null;
		}
		return self::url() . 'css/' . $hash . '.css';
	}

	/** Upper bound for any single download: a stylesheet or font file larger than this is not a Google Font. */
	private const MAX_DOWNLOAD = 3145728;

	private function fetch( string $url, int $timeout = 8 ) {
		$response = wp_safe_remote_get( $url, [ 'timeout' => $timeout, 'user-agent' => self::UA, 'redirection' => 3, 'limit_response_size' => self::MAX_DOWNLOAD ] );
		if ( is_wp_error( $response ) || (int) wp_remote_retrieve_response_code( $response ) !== 200 ) {
			return false;
		}
		$body = wp_remote_retrieve_body( $response );
		return $body !== '' && strlen( $body ) < self::MAX_DOWNLOAD ? $body : false; // a body cut at the limit is unusable
	}

	/** True when the bytes start with a known font signature (WOFF2, WOFF, TrueType, OpenType). */
	private static function is_font_binary( string $body ): bool {
		return in_array( substr( $body, 0, 4 ), [ 'wOF2', 'wOFF', "\x00\x01\x00\x00", 'OTTO', 'true', 'ttcf' ], true );
	}

	private function download( string $url, string $css_path ): bool {
		$css = $this->fetch( $url );
		if ( $css === false || strpos( $css, '@font-face' ) === false ) {
			return false;
		}
		// Text stays visible while the font loads (Google only adds font-display when the request asked for it).
		$display = (string) apply_filters( 'lumen_font_display', 'swap' );
		if ( $display !== '' && preg_match( '#^[a-z]+$#', $display ) ) {
			$css = \Lumen\Support\Rx::callback( '#@font-face\s*\{([^}]*)\}#i', static fn( $m ) => stripos( $m[1], 'font-display' ) === false ? '@font-face{font-display:' . $display . ';' . $m[1] . '}' : $m[0], $css );
		}
		if ( ! wp_mkdir_p( self::dir() . 'css' ) || ! wp_mkdir_p( self::dir() . 'files' ) ) {
			return false;
		}
		if ( ! is_file( self::dir() . 'index.php' ) ) {
			@file_put_contents( self::dir() . 'index.php', "<?php\n// Silence is golden.\n" );
		}

		preg_match_all( '#url\(\s*["\']?(https://fonts\.gstatic\.com/[^)"\']+)["\']?\s*\)#i', $css, $matches );
		$map = [];
		foreach ( array_unique( $matches[1] ) as $font_url ) {
			$ext = strtolower( pathinfo( (string) wp_parse_url( $font_url, PHP_URL_PATH ), PATHINFO_EXTENSION ) );
			$ext = in_array( $ext, [ 'woff2', 'woff', 'ttf', 'otf' ], true ) ? $ext : 'woff2';
			$name = md5( $font_url ) . '.' . $ext;
			$dest = self::dir() . 'files/' . $name;

			if ( ! is_file( $dest ) ) {
				if ( microtime( true ) > $this->deadline ) {
					return false; // stay within the request time; the rest is downloaded next time
				}
				$body = $this->fetch( $font_url, 10 );
				if ( $body === false || ! self::is_font_binary( $body ) ) {
					return false; // not a font file (error page, empty body): never store it
				}
				// Write to a temp file and rename, so an interrupted request cannot leave a truncated font that later counts as downloaded.
				$tmp_font = $dest . '.' . wp_generate_password( 6, false ) . '.tmp';
				if ( @file_put_contents( $tmp_font, $body ) === false ) {
					return false;
				}
				if ( ! @rename( $tmp_font, $dest ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomic same-filesystem replacement.
					@unlink( $tmp_font ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
					return false;
				}
			}
			$map[ $font_url ] = '../files/' . $name;
		}
		if ( ! $map ) {
			return false;
		}

		$local = preg_replace_callback( '#url\(\s*["\']?(https://fonts\.gstatic\.com/[^)"\']+)["\']?\s*\)#i', static fn( $m ) => 'url(' . $map[ $m[1] ] . ')', $css );
		$tmp   = $css_path . '.' . wp_generate_password( 6, false ) . '.tmp';
		if ( @file_put_contents( $tmp, "/* All-in-One Optimizer: local copy of Google Fonts */\n" . $local ) === false ) {
			return false;
		}
		return @rename( $tmp, $css_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomic same-filesystem replacement keeps requests from reading partial font CSS.
	}
}
