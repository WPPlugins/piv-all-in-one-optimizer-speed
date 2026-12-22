<?php
namespace Lumen\Modules\Media\ImageOptimize;

use Lumen\Modules\Media\CssBackgrounds;
use Lumen\Support\Buffer;
use Lumen\Support\Files;
use Lumen\Support\Html;
use Lumen\Support\Url;

defined( 'ABSPATH' ) || exit;

/**
 * Next-gen formats (WebP/AVIF) for CSS background images: duplicates each background /
 * background-image declaration right after the original with an image-set() version that
 * lists the local WebP/AVIF sibling(s), keeping the original url() as the last item so a
 * browser that understands image-set() but lacks a given decoder still has something to show.
 * A browser that does not support image-set() at all treats that second declaration as
 * invalid and keeps the first (original) declaration in effect — no JS or <picture> needed.
 *
 * Covers three places a background-image can live:
 *  - inline style="" attributes
 *  - <style> blocks printed in the page
 *  - local external stylesheets linked via <link rel="stylesheet"> (e.g. page-builder CSS,
 *    such as Elementor's per-post files) — read once, rewritten, cached under
 *    wp-content/uploads/piv-all-in-one-optimizer-speed/bg-webp/, and the <link href> is pointed at the cached copy so the
 *    original theme/plugin file on disk is never touched. Minify (which runs after this, at a
 *    higher priority) then minifies that cached copy like any other local stylesheet.
 */
final class BackgroundNextGen {

	private const URL_RE  = '#url\(\s*(?:"([^"]*)"|\'([^\']*)\'|([^)"\'\s][^)]*?))\s*\)#i';
	private const DECL_RE = '#(background(?:-image)?\s*:\s*)([^;{}]+)(;|(?=[}])|$)#i';

	/** @var array<string,true> paths already checked this request and found to need no change. */
	private array $unchanged = [];

	public static function dir(): string {
		return \Lumen\Support\Paths::dir( 'bg-webp' );
	}

	public static function url(): string {
		return \Lumen\Support\Paths::url( 'bg-webp' );
	}

	public static function clear(): int {
		return Files::clear_dir( self::dir() );
	}

	public function boot(): void {
		if ( ! Store::on( 'img_nextgen_enabled' ) || ! Store::on( 'img_nextgen_backgrounds' ) ) {
			return;
		}
		Buffer::init();
		add_filter( Buffer::HOOK, [ $this, 'process' ], 17 ); // after NextGen (16), before Minify (20).
	}

	public function process( string $html ): string {
		if ( stripos( $html, 'url(' ) === false && stripos( $html, '<link' ) === false ) {
			return $html;
		}
		$store  = [];
		$masked = Html::mask( $html, $store, 'script' ); // keeps <style> content reachable, hides <script>.
		// CSS shown as text (code samples, textareas) must not be rewritten like real declarations.
		$guarded = preg_replace_callback(
			'#<(pre|code|textarea)\b[^>]*>.*?</\1>#is',
			static function ( $m ) use ( &$store ) {
				$key           = "\x00LMNT" . count( $store ) . "\x00";
				$store[ $key ] = $m[0];
				return $key;
			},
			$masked
		);
		$masked = null !== $guarded ? $guarded : $masked;
		$masked = $this->links( $masked );
		$masked = \Lumen\Support\Rx::callback( self::DECL_RE, function ( $m ) {
			return $this->rewrite_declaration( $m );
		}, $masked );
		return Html::unmask( $masked, $store );
	}

	/** Rewrites background-image url()s inside local linked stylesheets, same as the inline pass. */
	private function links( string $html ): string {
		if ( stripos( $html, '<link' ) === false ) {
			return $html;
		}
		return \Lumen\Support\Rx::callback( '#<link\b[^>]*>#i', function ( $m ) {
			$atts = Html::atts( \Lumen\Support\Rx::replace( '#^<link#i', '', rtrim( $m[0], '>' ) ) );
			$rel  = strtolower( (string) ( $atts['rel'] ?? '' ) );
			$href = (string) ( $atts['href'] ?? '' );
			if ( $href === '' || ! in_array( 'stylesheet', preg_split( '#\s+#', $rel ), true ) ) {
				return $m[0];
			}
			$new = $this->rewritten_stylesheet_url( $href );
			return $new ? str_replace( $href, esc_url( $new ), $m[0] ) : $m[0];
		}, $html );
	}

	private function rewritten_stylesheet_url( string $href ): ?string {
		$plain = html_entity_decode( $href, ENT_QUOTES );
		if ( strpos( $plain, self::url() ) === 0 || strpos( $plain, LUMEN_URL ) === 0 ) {
			return null; // our own output, or the plugin's own assets — nothing to do.
		}
		$file = Files::from_url( $plain );
		if ( ! $file || isset( $this->unchanged[ $file ] ) ) {
			return null;
		}
		$css = file_get_contents( $file );
		if ( $css === false || stripos( $css, 'url(' ) === false || stripos( $css, 'background' ) === false ) {
			$this->unchanged[ $file ] = true;
			return null;
		}

		$base      = Url::resolve( $plain, home_url( '/' ) );
		$base      = $base !== '' ? $base : $plain;
		// Relative url()/@import (relative to the stylesheet's own folder) must become absolute
		// before the file is relocated into our cache folder, or they'd resolve to the wrong path.
		$css       = CssBackgrounds::absolutize( $css, $base );
		$rewritten = \Lumen\Support\Rx::callback( self::DECL_RE, [ $this, 'rewrite_declaration' ], $css );

		if ( $rewritten === $css ) {
			$this->unchanged[ $file ] = true;
			return null;
		}

		$name = md5( $file . '|' . filemtime( $file ) . '|' . filesize( $file ) . '|' . LUMEN_VERSION ) . '.css';
		$dest = self::dir() . $name;
		if ( ! is_file( $dest ) && ! $this->write( $dest, $rewritten ) ) {
			$this->unchanged[ $file ] = true;
			return null;
		}
		\Lumen\Support\Files::touch_fresh( $dest );
		return self::url() . $name;
	}

	private function write( string $dest, string $content ): bool {
		if ( ! wp_mkdir_p( self::dir() ) ) {
			return false;
		}
		if ( ! is_file( self::dir() . 'index.php' ) ) {
			@file_put_contents( self::dir() . 'index.php', "<?php\n// Silence is golden.\n" );
		}
		$tmp = $dest . '.' . wp_generate_password( 6, false ) . '.tmp';
		if ( @file_put_contents( $tmp, $content ) === false ) {
			wp_delete_file( $tmp );
			return false;
		}
		return @rename( $tmp, $dest ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomic same-filesystem replacement prevents partially written next-generation images from being served.
	}

	/** Rewritten CSS reaching here always has absolute (or root-relative) url()s — either
	 *  because the page HTML already had them that way, or because rewritten_stylesheet_url()
	 *  ran CssBackgrounds::absolutize() first for a linked file being relocated to our cache. */
	private function rewrite_declaration( array $m ): string {
		$prop  = $m[1];
		$value = $m[2];

		if ( stripos( $value, 'url(' ) === false || stripos( $value, 'image-set(' ) !== false ) {
			return $m[0];
		}
		if ( ! preg_match( self::URL_RE, $value, $um ) ) {
			return $m[0];
		}
		$raw = '';
		foreach ( [ 1, 2, 3 ] as $g ) {
			if ( isset( $um[ $g ] ) && $um[ $g ] !== '' ) {
				$raw = trim( $um[ $g ] );
				break;
			}
		}
		if ( $raw === '' || stripos( $raw, 'data:' ) === 0 ) {
			return $m[0];
		}
		$mime = preg_match( '#\.png(?:[?\#].*)?$#i', $raw ) ? 'image/png' : ( preg_match( '#\.jpe?g(?:[?\#].*)?$#i', $raw ) ? 'image/jpeg' : '' );
		if ( $mime === '' ) {
			return $m[0];
		}
		$path = Files::from_url( html_entity_decode( $raw, ENT_QUOTES ) );
		if ( ! $path ) {
			return $m[0];
		}

		$format  = Store::get( 'img_nextgen_format', 'webp' );
		$sources = [];
		if ( in_array( $format, [ 'avif', 'both' ], true ) && is_file( $path . '.avif' ) ) {
			$sources[] = 'url(' . self::quote( $raw . '.avif' ) . ') type("image/avif")';
		}
		if ( in_array( $format, [ 'webp', 'both' ], true ) && is_file( $path . '.webp' ) ) {
			$sources[] = 'url(' . self::quote( $raw . '.webp' ) . ') type("image/webp")';
		}
		if ( ! $sources ) {
			return $m[0];
		}
		$sources[] = 'url(' . self::quote( $raw ) . ') type("' . $mime . '")';

		// Always terminate both declarations with ';' ourselves — the original match's
		// trailing ';' may be empty (end of style="" attribute, or right before '}'),
		// and a missing separator between the two declarations would break both.
		return $prop . rtrim( $value ) . ';' . $prop . 'image-set(' . implode( ', ', $sources ) . ');';
	}

	private static function quote( string $url ): string {
		return '"' . str_replace( [ '\\', '"', "\n", "\r" ], [ '%5C', '%22', '', '' ], $url ) . '"';
	}
}
