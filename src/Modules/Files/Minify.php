<?php
namespace Lumen\Modules\Files;

use Lumen\Support\Buffer;
use Lumen\Support\Files;
use Lumen\Support\Html;
use Lumen\Support\Matcher;
use Lumen\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Minification of local CSS/JS files. The result is cached in wp-content/uploads/piv-all-in-one-optimizer-speed/min.
 * Already minified (.min.*), external and excluded files are left alone.
 */
final class Minify {

	private array $failed = [];

	public static function dir(): string {
		return \Lumen\Support\Paths::dir( 'min' );
	}

	public static function url(): string {
		return \Lumen\Support\Paths::url( 'min' );
	}

	public static function clear(): int {
		$count = 0;
		// GLOB_BRACE is not defined on every libc (e.g. Alpine/musl), so two plain patterns are used.
		$files = array_merge( glob( self::dir() . '*.css' ) ?: [], glob( self::dir() . '*.js' ) ?: [] );
		foreach ( $files as $file ) {
			if ( @unlink( $file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- The return value is needed to report an accurate number of files removed from the plugin cache.
				$count++;
			}
		}
		return $count;
	}

	public function boot(): void {
		if ( ! Options::is_on( 'files', 'minify_css' ) && ! Options::is_on( 'files', 'minify_js' ) ) {
			return;
		}
		Buffer::init();
		add_filter( Buffer::HOOK, [ $this, 'process' ], 20 );
	}

	public function process( string $html ): string {
		$store  = [];
		$masked = Html::mask( $html, $store );

		if ( Options::is_on( 'files', 'minify_css' ) ) {
			$masked = $this->css( $masked );
		}
		if ( Options::is_on( 'files', 'minify_js' ) ) {
			$masked = $this->js( $masked );
		}
		return Html::unmask( $masked, $store );
	}

	private function css( string $html ): string {
		$exclude = (array) Options::get( 'files', 'exclude_css', [] );

		return \Lumen\Support\Rx::callback( '#<link\b[^>]*>#i', function ( $m ) use ( $exclude ) {
			$atts = Html::atts( \Lumen\Support\Rx::replace( '#^<link#i', '', rtrim( $m[0], '>' ) ) );
			$rel  = strtolower( (string) ( $atts['rel'] ?? '' ) );
			$href = (string) ( $atts['href'] ?? '' );
			// A URL rewrite would break Subresource Integrity, so tags with integrity= are left as they are.
			if ( $href === '' || isset( $atts['integrity'] ) || ! in_array( 'stylesheet', preg_split( '#\s+#', $rel ), true ) ) {
				return $m[0];
			}
			$new = $this->minified_url( $href, 'css', $exclude );
			return $new ? str_replace( $href, esc_url( $new ), $m[0] ) : $m[0];
		}, $html );
	}

	private function js( string $html ): string {
		$exclude = (array) Options::get( 'files', 'exclude_js', [] );

		return \Lumen\Support\Rx::callback( '#<script\b([^>]*)>\s*</script>#i', function ( $m ) use ( $exclude ) {
			$atts = Html::atts( $m[1] );
			$src  = (string) ( $atts['src'] ?? '' );
			$type = strtolower( (string) ( $atts['type'] ?? '' ) );
			if ( $src === '' || isset( $atts['integrity'] ) || array_key_exists( 'data-no-minify', $atts ) || ! in_array( $type, [ '', 'text/javascript', 'application/javascript' ], true ) ) {
				return $m[0];
			}
			$new = $this->minified_url( $src, 'js', $exclude );
			return $new ? str_replace( $src, esc_url( $new ), $m[0] ) : $m[0];
		}, $html );
	}

	private function minified_url( string $url, string $ext, array $exclude ): ?string {
		$plain = html_entity_decode( $url, ENT_QUOTES );
		$path  = (string) wp_parse_url( $plain, PHP_URL_PATH );
		if ( ! preg_match( '#\.' . $ext . '$#i', $path ) || preg_match( '#\.min\.' . $ext . '$#i', $path ) ) {
			return null;
		}
		if ( strpos( $plain, LUMEN_URL ) === 0 || strpos( $plain, \Lumen\Support\Paths::marker( 'min' ) ) !== false ) {
			return null; // we do not minify the plugin's own assets, nor our own minified output
		}
		if ( $exclude && Matcher::any( $plain, $exclude ) ) {
			return null;
		}
		$file = Files::from_url( $plain );
		if ( ! $file || isset( $this->failed[ $file ] ) ) {
			return null;
		}

		$name = md5( $file . '|' . filemtime( $file ) . '|' . filesize( $file ) . '|' . LUMEN_VERSION ) . '.' . $ext;
		$dest = self::dir() . $name;
		if ( ! is_file( $dest ) && ! $this->build( $file, $dest, $ext ) ) {
			$this->failed[ $file ] = true;
			return null;
		}
		Files::touch_fresh( $dest );
		return self::url() . $name;
	}

	/**
	 * The minifier is regex based, so its output is sanity-checked before it replaces a file. A file that fails
	 * stays as it was (the original URL is kept) instead of breaking the page.
	 */
	private static function plausible( string $source, string $result, string $ext ): bool {
		$in  = (string) file_get_contents( $source ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$out = (string) file_get_contents( $result ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( strlen( $in ) > 2000 && strlen( $out ) < strlen( $in ) * 0.15 ) {
			return false; // lost most of the file
		}
		// CSS is left to the length check only: the CSS minifier may inline @import files, which legitimately adds braces.
		$pairs = $ext === 'js' ? [ '`', '{', '}', '(', ')' ] : [];
		foreach ( $pairs as $char ) {
			// Brackets and backticks inside strings, regexes and comments make the absolute numbers unreliable,
			// but the minifier must never change how many of them there are by more than the comments it removed.
			$a = substr_count( $in, $char );
			$b = substr_count( $out, $char );
			if ( $char === '`' ? ( $b !== $a && $b % 2 !== 0 ) : ( $b > $a ) ) {
				return false;
			}
		}
		if ( $ext === 'js' && substr_count( $out, '`' ) % 2 !== 0 ) {
			return false; // an unterminated template literal
		}
		return (bool) apply_filters( 'lumen_minify_plausible', true, $source, $result, $ext );
	}

	private function build( string $file, string $dest, string $ext ): bool {
		if ( ! wp_mkdir_p( self::dir() ) ) {
			return false;
		}
		if ( ! is_file( self::dir() . 'index.php' ) ) {
			@file_put_contents( self::dir() . 'index.php', "<?php\n// Silence is golden.\n" );
		}
		$tmp = $dest . '.' . wp_generate_password( 6, false ) . '.tmp';
		try {
			$minifier = $ext === 'css' ? new \Lumen\Vendor\MatthiasMullie\Minify\CSS( $file ) : new \Lumen\Vendor\MatthiasMullie\Minify\JS( $file );
			$minifier->minify( $tmp );
		} catch ( \Throwable $e ) {
			wp_delete_file( $tmp );
			return false;
		}
		if ( ! is_file( $tmp ) || filesize( $tmp ) === 0 || ! self::plausible( $file, $tmp, $ext ) ) {
			wp_delete_file( $tmp );
			return false;
		}
		return @rename( $tmp, $dest ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomic same-filesystem replacement keeps readers from seeing a partial cache file.
	}
}
