<?php
namespace Lumen\Modules\Media;

use Lumen\Support\Buffer;
use Lumen\Support\Files;
use Lumen\Support\Html;
use Lumen\Support\Options;
use Lumen\Support\Url;

defined( 'ABSPATH' ) || exit;

/**
 * Lazy loading of CSS background images: local stylesheets (a copy with url() replaced in the cache),
 * inline <style> blocks and style="background-image:url(...)" attributes.
 */
final class LazyloadCss {

	private array $pairs   = [];
	private array $user    = [];
	private array $dynamic = [];
	private int $counter   = 0;

	public static function dir(): string {
		return \Lumen\Support\Paths::dir( 'bg' );
	}

	public static function url(): string {
		return \Lumen\Support\Paths::url( 'bg' );
	}

	public static function clear(): int {
		return Files::clear_dir( self::dir() );
	}

	public function boot(): void {
		if ( ! Options::is_on( 'media', 'lazyload_css_bg' ) ) {
			return;
		}
		$user       = Options::get( 'media', 'exclude_lazyload', [] );
		$this->user = is_array( $user ) ? array_values( array_filter( $user, 'strlen' ) ) : [];
		Buffer::init();
		add_filter( Buffer::HOOK, [ $this, 'process' ], 50 );
	}

	public function process( string $html ): string {
		if ( ( defined( 'DONOTLAZYLOAD' ) && DONOTLAZYLOAD ) || stripos( $html, '</head>' ) === false ) {
			return $html;
		}
		$runtime = $this->runtime();
		if ( $runtime === '' ) {
			return $html;
		}

		$this->dynamic = array_values( array_filter( (array) apply_filters( 'lumen_lazyload_exclusions', [] ), 'strlen' ) );

		$store = [];
		$m     = Html::mask( $html, $store, 'script' );

		$m = \Lumen\Support\Rx::callback( '#<link\b[^>]*>#i', [ $this, 'link' ], $m );
		$m = \Lumen\Support\Rx::callback( '#<style\b([^>]*)>(.*?)</style>#is', [ $this, 'style_block' ], $m );

		$body = stripos( $m, '<body' );
		if ( $body !== false ) {
			$m = substr( $m, 0, $body ) . \Lumen\Support\Rx::callback( '#<([a-z][a-z0-9-]*)\b((?:"[^"]*"|\'[^\']*\'|[^>"\'])*)>#i', [ $this, 'style_attr' ], substr( $m, $body ) );
		}

		if ( ! $this->pairs ) {
			return $html;
		}
		return Html::unmask( $this->emit( $m, $runtime ), $store );
	}

	/* ---------- <link rel=stylesheet> ---------- */

	public function link( array $m ): string {
		$atts = Html::atts( \Lumen\Support\Rx::replace( '#^<link#i', '', rtrim( $m[0], '>' ) ) );
		$rel  = strtolower( (string) ( $atts['rel'] ?? '' ) );
		$href = html_entity_decode( (string) ( $atts['href'] ?? '' ), ENT_QUOTES );
		if ( $href === '' || ! in_array( 'stylesheet', preg_split( '#\s+#', $rel ), true ) || strpos( $href, \Lumen\Support\Paths::marker( 'bg' ) ) !== false ) {
			return $m[0];
		}

		$info = $this->file_info( $href );
		if ( ! $info ) {
			return $m[0];
		}
		foreach ( $info['pairs'] as $pair ) {
			$this->pairs[ $pair['hash'] ] = $pair;
		}
		if ( $info['url'] === null ) {
			return $m[0];
		}
		return str_replace( $atts['href'], esc_url( $info['url'] ), $m[0] );
	}

	/** @return array{url:?string,pairs:array}|null */
	private function file_info( string $href ): ?array {
		if ( ! preg_match( '#\.css$#i', (string) wp_parse_url( $href, PHP_URL_PATH ) ) ) {
			return null;
		}
		$file = Files::from_url( $href );
		if ( ! $file ) {
			return null;
		}
		$key      = md5( $file . '|' . filemtime( $file ) . '|' . filesize( $file ) . '|' . LUMEN_VERSION );
		$css_path = self::dir() . $key . '.css';
		$map_path = self::dir() . $key . '.json';

		if ( is_file( $map_path ) ) {
			Files::touch_fresh( $map_path );
			if ( is_file( $css_path ) ) {
				Files::touch_fresh( $css_path );
			}
			$pairs = json_decode( (string) file_get_contents( $map_path ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			return [ 'url' => is_file( $css_path ) ? self::url() . $key . '.css' : null, 'pairs' => is_array( $pairs ) ? $pairs : [] ];
		}

		$css = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$abs = strtok( Url::resolve( $href, home_url( '/' ) ), '?' );
		$res = CssBackgrounds::transform( $css, (string) $abs, $key );

		if ( ! wp_mkdir_p( self::dir() ) ) {
			return null;
		}
		if ( ! is_file( self::dir() . 'index.php' ) ) {
			@file_put_contents( self::dir() . 'index.php', "<?php\n// Silence is golden.\n" );
		}
		if ( ! $res['pairs'] ) {
			@file_put_contents( $map_path, '[]' );
			return [ 'url' => null, 'pairs' => [] ];
		}

		$out = CssBackgrounds::absolutize( $res['css'], (string) $abs );
		$tmp = $css_path . '.' . wp_generate_password( 6, false ) . '.tmp';
		if ( @file_put_contents( $tmp, $out ) === false || ! @rename( $tmp, $css_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomic same-filesystem replacement keeps readers from seeing partial generated CSS.
			wp_delete_file( $tmp );
			return null;
		}
		@file_put_contents( $map_path, wp_json_encode( $res['pairs'] ) );
		return [ 'url' => self::url() . $key . '.css', 'pairs' => $res['pairs'] ];
	}

	/* ---------- <style> and style="" ---------- */

	public function style_block( array $m ): string {
		if ( stripos( $m[2], 'url(' ) === false || stripos( $m[2], 'background' ) === false ) {
			return $m[0];
		}
		$res = CssBackgrounds::transform( $m[2], home_url( '/' ), 'i' . substr( md5( $m[2] ), 0, 8 ) );
		if ( ! $res['pairs'] ) {
			return $m[0];
		}
		foreach ( $res['pairs'] as $pair ) {
			$this->pairs[ $pair['hash'] ] = $pair;
		}
		return '<style' . $m[1] . '>' . $res['css'] . '</style>';
	}

	public function style_attr( array $m ): string {
		if ( stripos( $m[2], 'style' ) === false || stripos( $m[2], 'url(' ) === false ) {
			return $m[0];
		}
		$atts = Html::atts( $m[2] );
		if ( empty( $atts['style'] ) ) {
			return $m[0];
		}
		$style = html_entity_decode( (string) $atts['style'], ENT_QUOTES );
		if ( stripos( $style, 'background' ) === false ) {
			return $m[0];
		}
		$id  = ++$this->counter;
		$sel = '[data-lmn-bg="' . $id . '"]';
		$res = CssBackgrounds::inline( $style, $sel, home_url( '/' ), 'a' . $id . substr( md5( $style ), 0, 6 ) );
		if ( ! $res['pairs'] ) {
			$this->counter--;
			return $m[0];
		}
		foreach ( $res['pairs'] as $pair ) {
			$this->pairs[ $pair['hash'] ] = $pair;
		}
		$atts['style']        = $res['style'];
		$atts['data-lmn-bg']  = (string) $id;
		return '<' . $m[1] . ' ' . Html::atts_string( $atts ) . '>';
	}

	/* ---------- Output ---------- */

	private function excluded( array $pair ): bool {
		foreach ( array_merge( $this->user, $this->dynamic ) as $needle ) {
			if ( stripos( $pair['selector'], $needle ) !== false || stripos( $pair['style'], $needle ) !== false ) {
				return true;
			}
		}
		return false;
	}

	private function emit( string $html, string $runtime ): string {
		$eager = '';
		$lazy  = '';
		$out   = [];
		foreach ( $this->pairs as $pair ) {
			if ( $this->excluded( $pair ) ) {
				$eager .= $pair['style'];
				continue;
			}
			$lazy .= $pair['style'];
			$out[] = [ 'selector' => $pair['selector'], 'style' => $pair['style'], 'hash' => $pair['hash'] ];
		}

		$nonce = Html::nonce( $html );
		$block = Html::inline_style( 'lmn-bg-exclusion', $eager, $nonce )
			. ( $lazy !== '' ? '<noscript>' . Html::inline_style( 'lmn-bg-nostyle', $lazy, $nonce ) . '</noscript>' : '' );

		if ( $out ) {
			$json   = wp_json_encode( $out, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP );
			$config = wp_json_encode( [ 'threshold' => (int) apply_filters( 'lumen_lazyload_css_threshold', 300 ) ] );
			$block .= wp_get_inline_script_tag( 'window.LumenBgPairs=' . $json . ';window.LumenBgConfig=' . $config . ';' . $runtime, '' !== $nonce ? [ 'nonce' => $nonce ] : [] );
		}

		$pos = strripos( $html, '</head>' );
		return $pos === false ? $html : substr_replace( $html, $block, $pos, 0 );
	}

	private function runtime(): string {
		static $code = null;
		if ( $code === null ) {
			$file = LUMEN_DIR . 'assets/lazyload-css.min.js';
			$code = is_file( $file ) ? trim( (string) file_get_contents( $file ) ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		return $code;
	}
}
