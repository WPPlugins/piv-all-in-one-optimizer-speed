<?php
namespace Lumen\Support;

defined( 'ABSPATH' ) || exit;

final class Html {

	/** Attributes of a tag up to (not including) the closing ">": a ">" inside a quoted value does not end the tag. Possessive, so it cannot backtrack catastrophically. */
	public const ATTRS = '(?>[^>"\']++|"[^"]*+"|\'[^\']*+\')*+';

	private const VOID = [ 'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr' ];

	/** Hides comments, noscript and template (and also script and style if $scripts === true; only script if 'script') so regular expressions do not touch their content. */
	public static function mask( string $html, array &$store, $scripts = false ): string {
		$store   = [];
		$i       = 0;
		$extra   = $scripts === 'script' ? '|<script\b.*?</script>' : ( $scripts ? '|<script\b.*?</script>|<style\b.*?</style>' : '' );
		$pattern = '#<!--.*?-->|<noscript\b.*?</noscript>|<template\b.*?</template>' . $extra . '#is';
		$out = preg_replace_callback(
			$pattern,
			static function ( $m ) use ( &$store, &$i ) {
				$key           = "\x00LMN" . ( $i++ ) . "\x00";
				$store[ $key ] = $m[0];
				return $key;
			},
			$html
		);
		if ( null === $out ) {
			// Continuing on an unmasked document would touch <noscript>/comments – abort this stage instead.
			throw new \RuntimeException( 'Html::mask failed: ' . esc_html( preg_last_error_msg() ) );
		}
		return $out;
	}

	public static function unmask( string $html, array $store ): string {
		return $store ? strtr( $html, $store ) : $html;
	}

	/** Attribute string → array [name => value|null]. */
	public static function atts( string $string ): array {
		$atts = [];
		if ( preg_match_all( '#([a-zA-Z_:][-a-zA-Z0-9_:.]*)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+)))?#', $string, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $a ) {
				$name = strtolower( $a[1] );
				if ( isset( $a[2] ) && $a[2] !== '' ) {
					$atts[ $name ] = $a[2];
				} elseif ( isset( $a[3] ) && $a[3] !== '' ) {
					$atts[ $name ] = $a[3];
				} elseif ( isset( $a[4] ) ) {
					$atts[ $name ] = $a[4];
				} else {
					$atts[ $name ] = ( strpos( $a[0], '=' ) !== false ) ? '' : null;
				}
			}
		}
		return $atts;
	}

	/** CSP nonce used by the page's own inline scripts/styles ('' when the page does not use nonces). */
	public static function nonce( string $html ): string {
		return preg_match( '#<(?:script|style)\b[^>]*\snonce\s*=\s*["\']([^"\']+)["\']#i', $html, $m ) ? $m[1] : '';
	}

	/**
	 * Builds an inline <style> tag with WordPress's own style API (wp_add_inline_style) instead of a hand-written tag.
	 * The CSS of these blocks depends on the final page markup, so it can only be known while the page output is
	 * filtered, after wp_head has run; the handle is therefore registered, rendered and removed right here.
	 * A CSP nonce is added when the page uses one.
	 */
	public static function inline_style( string $handle, string $css, string $nonce = '' ): string {
		if ( '' === trim( $css ) ) {
			return '';
		}
		$styles = wp_styles();
		wp_deregister_style( $handle );
		wp_register_style( $handle, false, [], null );
		wp_enqueue_style( $handle );
		wp_add_inline_style( $handle, str_ireplace( '</style', '<\/style', $css ) );
		ob_start();
		wp_print_styles( $handle );
		$tag = (string) ob_get_clean();
		wp_dequeue_style( $handle );
		wp_deregister_style( $handle );
		$styles->done = array_values( array_diff( (array) $styles->done, [ $handle ] ) ); // the same handle can be rendered again on the next call
		if ( '' !== $nonce && '' !== $tag ) {
			$tag = preg_replace( '#^<style\b#i', '<style nonce="' . esc_attr( $nonce ) . '"', $tag, 1 );
		}
		return $tag;
	}

	public static function atts_string( array $atts ): string {
		$out = [];
		foreach ( $atts as $name => $value ) {
			$out[] = $value === null ? $name : $name . '="' . esc_attr( (string) $value ) . '"';
		}
		return implode( ' ', $out );
	}

	/** Inserts a string right after </title> or, if there is none, after the opening <head>. */
	public static function insert_in_head( string $html, string $insert ): string {
		if ( $insert === '' ) {
			return $html;
		}
		$pos = stripos( $html, '</title>' );
		if ( $pos !== false ) {
			return substr_replace( $html, $insert, $pos + 8, 0 );
		}
		if ( preg_match( '#<head\b[^>]*>#i', $html, $m, PREG_OFFSET_CAPTURE ) ) {
			return substr_replace( $html, $insert, $m[0][1] + strlen( $m[0][0] ), 0 );
		}
		return $html;
	}

	/**
	 * Elements by a simple selector (tag, #id, .class and combinations of them in one compound).
	 *
	 * @return array<int,array{start:int,end:int}>
	 */
	public static function elements( string $html, string $selector ): array {
		if ( ! preg_match( '#^([a-z][a-z0-9-]*)?(?:\#([\w-]+))?((?:\.[\w-]+)*)$#i', trim( $selector ), $s ) ) {
			return [];
		}
		$tag     = $s[1] ?? '';
		$id      = $s[2] ?? '';
		$classes = array_filter( explode( '.', $s[3] ?? '' ) );
		if ( $tag === '' && $id === '' && ! $classes ) {
			return [];
		}

		$found = [];
		$re    = $tag !== '' ? preg_quote( $tag, '#' ) : '[a-z][a-z0-9-]*';
		if ( ! preg_match_all( '#<(' . $re . ')\b([^>]*)>#i', $html, $m, PREG_OFFSET_CAPTURE | PREG_SET_ORDER ) ) {
			return [];
		}
		foreach ( $m as $open ) {
			$name = strtolower( $open[1][0] );
			if ( in_array( $name, self::VOID, true ) ) {
				continue;
			}
			$atts = self::atts( $open[2][0] );
			if ( $id !== '' && ( $atts['id'] ?? null ) !== $id ) {
				continue;
			}
			if ( $classes ) {
				$have = preg_split( '#\s+#', trim( (string) ( $atts['class'] ?? '' ) ) );
				if ( array_diff( $classes, $have ) ) {
					continue;
				}
			}
			$start = $open[0][1];
			$from  = $start + strlen( $open[0][0] );
			$depth = 1;
			$end   = null;
			$scan  = '#<(/?)' . preg_quote( $name, '#' ) . '\b[^>]*>#i';
			$off   = $from;
			while ( $depth > 0 && preg_match( $scan, $html, $t, PREG_OFFSET_CAPTURE, $off ) ) {
				$depth += $t[1][0] === '/' ? -1 : 1;
				$off    = $t[0][1] + strlen( $t[0][0] );
				if ( $depth === 0 ) {
					$end = $off;
				}
			}
			if ( $end !== null ) {
				$found[] = [ 'start' => $start, 'end' => $end ];
			}
		}
		return $found;
	}
}
