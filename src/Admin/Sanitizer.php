<?php
namespace Lumen\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Sanitizes tab data according to the schema. Unknown keys are dropped.
 */
final class Sanitizer {

	public static function tab( array $def, array $input, array $old = [] ): array {
		$out = [];
		foreach ( $def['sections'] as $section ) {
			foreach ( $section['fields'] as $field ) {
				if ( in_array( $field['type'], [ 'action', 'info' ], true ) ) {
					continue;
				}
				$key        = $field['key'];
				$out[ $key ] = self::field( $field, $input[ $key ] ?? null, $old[ $key ] ?? null );
			}
		}
		return $out;
	}

	public static function field( array $field, $value, $old = null ) {
		switch ( $field['type'] ) {
			case 'toggle':
				return ! empty( $value ) && $value !== 'false' && $value !== '0';

			case 'select':
				$value = is_scalar( $value ) ? (string) $value : '';
				return array_key_exists( $value, $field['options'] ) ? $value : (string) array_key_first( $field['options'] );

			case 'number':
				$n = is_numeric( $value ) ? (int) $value : (int) ( $field['default'] ?? 0 );
				return max( (int) ( $field['min'] ?? PHP_INT_MIN ), min( (int) ( $field['max'] ?? PHP_INT_MAX ), $n ) );

			case 'text':
				$text = self::text( $value );
				if ( ( $field['sanitize'] ?? '' ) === 'slug' ) {
					return trim( \Lumen\Support\Rx::replace( '#[^a-z0-9-]#', '', strtolower( $text ) ), '-' );
				}
				if ( ( $field['sanitize'] ?? '' ) === 'path' ) {
					return trim( \Lumen\Support\Rx::replace( '#[^a-z0-9/_-]#', '', strtolower( $text ) ), '/' );
				}
				return $text;

			case 'code':
				$code = is_string( $value ) ? str_replace( [ "\r\n", "\r" ], "\n", $value ) : '';
				// Strip until nothing changes: a single pass can be bypassed with nested tags such as "</sty<style>le>".
				for ( $i = 0; $i < 10; $i++ ) {
					$before = $code;
					$code   = \Lumen\Support\Rx::replace( '#</?(?:style|script)\b[^>]*>?#i', '', $code );
					if ( $code === $before ) {
						break;
					}
				}
				// Still contains a tag-like sequence after 10 rounds: refuse the whole value rather than store it.
				if ( preg_match( '#<\s*/?\s*(?:style|script)#i', $code ) ) {
					return '';
				}
				return substr( trim( $code ), 0, 200000 );

			case 'lines':
				return self::lines( $value, $field['sanitize'] ?? 'text' );

			case 'repeater':
				return self::repeater( $field, $value );

			case 'checklist':
				return self::checklist( $field, $value, $old );

			case 'sizes':
				$known = array_keys( $field['options'] );
				$out   = [];
				foreach ( is_array( $value ) ? $value : [] as $v ) {
					if ( is_string( $v ) && in_array( $v, $known, true ) ) {
						$out[] = $v;
					}
				}
				return array_values( array_unique( $out ) );
		}
		return null;
	}

	private static function text( $value ): string {
		return is_scalar( $value ) ? trim( sanitize_text_field( (string) $value ) ) : '';
	}

	private static function lines( $value, string $mode ): array {
		$raw = is_array( $value ) ? $value : preg_split( '#\R#', is_scalar( $value ) ? (string) $value : '' );
		$out = [];
		foreach ( (array) $raw as $line ) {
			$line = trim( wp_strip_all_tags( (string) $line ) );
			if ( $line === '' ) {
				continue;
			}
			$out[] = $mode === 'url' ? ( esc_url_raw( $line ) ?: sanitize_text_field( $line ) ) : $line;
		}
		return array_values( array_unique( $out ) );
	}

	/** Known IDs only. Previously selected IDs that are not shown in the UI now (inactive plugin) are kept. */
	private static function checklist( array $field, $value, $old ): array {
		$known = array_flip( \Lumen\Modules\Files\DelayLists::known_ids() );
		$shown = array_flip( \Lumen\Modules\Files\DelayLists::shown_ids( $field['groups'] ?? [] ) );
		$out   = [];
		foreach ( is_array( $value ) ? $value : [] as $id ) {
			if ( is_string( $id ) && isset( $known[ $id ] ) ) {
				$out[] = $id;
			}
		}
		foreach ( is_array( $old ) ? $old : [] as $id ) {
			if ( is_string( $id ) && isset( $known[ $id ] ) && ! isset( $shown[ $id ] ) ) {
				$out[] = $id;
			}
		}
		return array_values( array_unique( $out ) );
	}

	private static function repeater( array $field, $value ): array {
		$rows = [];
		foreach ( is_array( $value ) ? $value : [] as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$clean = [];
			foreach ( $field['columns'] as $col ) {
				$cell = $row[ $col['name'] ] ?? ( $col['default'] ?? null );
				if ( $col['type'] === 'toggle' ) {
					$clean[ $col['name'] ] = ! empty( $cell ) && $cell !== 'false';
				} elseif ( $col['type'] === 'select' ) {
					$cell                  = is_scalar( $cell ) ? (string) $cell : '';
					$clean[ $col['name'] ] = array_key_exists( $cell, $col['options'] ) ? $cell : (string) array_key_first( $col['options'] );
				} else {
					$clean[ $col['name'] ] = self::text( $cell );
				}
			}
			if ( ! empty( $field['required'] ) && $clean[ $field['required'] ] === '' ) {
				continue;
			}
			$rows[] = $clean;
		}
		return $rows;
	}
}
