<?php
namespace Lumen\Modules\Files\Rucss;

defined( 'ABSPATH' ) || exit;

/**
 * Selector analysis: a rule is needed if all classes, ids and tags of at least one selector from the list
 * are present on the page (or can be added by scripts). Structure (combinators) is not checked. This is
 * deliberately conservative: we never remove a rule that could potentially match.
 */
final class Selector {

	/** Whether the selector list can match on the page. */
	public static function any_available( string $list, Vocabulary $v ): bool {
		foreach ( self::split( $list ) as $selector ) {
			if ( self::available( $selector, $v ) ) {
				return true;
			}
		}
		return false;
	}

	public static function available( string $selector, Vocabulary $v ): bool {
		foreach ( self::tokens( $selector ) as [ $kind, $name ] ) {
			$ok = $kind === 'class' ? $v->has_class( $name ) : ( $kind === 'id' ? $v->has_id( $name ) : $v->has_tag( $name ) );
			if ( ! $ok ) {
				return false;
			}
		}
		return true;
	}

	/** Splits the list by top-level commas. @return string[] */
	public static function split( string $list ): array {
		$out   = [];
		$cur   = '';
		$depth = 0;
		$quote = '';
		for ( $i = 0, $n = strlen( $list ); $i < $n; $i++ ) {
			$ch = $list[ $i ];
			if ( $quote !== '' ) {
				$cur .= $ch;
				if ( $ch === '\\' && $i + 1 < $n ) {
					$cur .= $list[ ++$i ];
				} elseif ( $ch === $quote ) {
					$quote = '';
				}
				continue;
			}
			if ( $ch === '"' || $ch === "'" ) {
				$quote = $ch;
			} elseif ( $ch === '(' || $ch === '[' ) {
				$depth++;
			} elseif ( $ch === ')' || $ch === ']' ) {
				$depth = max( 0, $depth - 1 );
			} elseif ( $ch === ',' && $depth === 0 ) {
				$out[] = $cur;
				$cur   = '';
				continue;
			}
			$cur .= $ch;
		}
		$out[] = $cur;
		return $out;
	}

	/** @return array<int,array{0:string,1:string}> [type, name] */
	public static function tokens( string $selector ): array {
		$s = \Lumen\Support\Rx::replace( '#/\*.*?\*/#s', '', $selector );
		$s = self::strip_balanced( $s );

		$out = [];
		if ( ! preg_match_all( '#([.\#]?)((?:\\\\.|[\w\x{80}-\x{10FFFF}-])+)#u', $s, $m, PREG_SET_ORDER ) ) {
			return $out;
		}
		foreach ( $m as $t ) {
			$name = self::unescape( $t[2] );
			if ( $name === '' || ctype_digit( $name ) ) {
				continue;
			}
			$out[] = [ $t[1] === '.' ? 'class' : ( $t[1] === '#' ? 'id' : 'tag' ), $name ];
		}
		return $out;
	}

	/** Strips functional pseudo-classes, attribute selectors and pseudo-classes/elements. */
	private static function strip_balanced( string $s ): string {
		$out = '';
		$n   = strlen( $s );
		for ( $i = 0; $i < $n; $i++ ) {
			$ch = $s[ $i ];
			if ( $ch === '\\' ) { // an escaped character belongs to the identifier
				$out .= $ch . ( $s[ $i + 1 ] ?? '' );
				$i++;
				continue;
			}
			if ( $ch === '[' ) {
				$i = self::skip_group( $s, $i, '[', ']' );
				$out .= ' ';
				continue;
			}
			if ( $ch === ':' ) {
				$j = $i + 1;
				if ( ( $s[ $j ] ?? '' ) === ':' ) {
					$j++;
				}
				while ( $j < $n && preg_match( '#[\w-]#', $s[ $j ] ) ) {
					$j++;
				}
				if ( ( $s[ $j ] ?? '' ) === '(' ) {
					$j = self::skip_group( $s, $j, '(', ')' ) + 1;
				}
				$i = $j - 1;
				continue;
			}
			$out .= $ch;
		}
		return $out;
	}

	/** Returns the index of the closing character of the group (respecting nesting and quotes). */
	private static function skip_group( string $s, int $i, string $open, string $close ): int {
		$depth = 0;
		$quote = '';
		for ( $n = strlen( $s ); $i < $n; $i++ ) {
			$ch = $s[ $i ];
			if ( $quote !== '' ) {
				if ( $ch === '\\' ) {
					$i++;
				} elseif ( $ch === $quote ) {
					$quote = '';
				}
				continue;
			}
			if ( $ch === '"' || $ch === "'" ) {
				$quote = $ch;
			} elseif ( $ch === $open ) {
				$depth++;
			} elseif ( $ch === $close ) {
				$depth--;
				if ( $depth === 0 ) {
					return $i;
				}
			}
		}
		return $n - 1;
	}

	public static function unescape( string $s ): string {
		if ( strpos( $s, '\\' ) === false ) {
			return $s;
		}
		return \Lumen\Support\Rx::callback( '#\\\\([0-9a-fA-F]{1,6})\s?|\\\\(.)#su', static function ( $m ) {
			if ( isset( $m[2] ) && $m[2] !== '' ) {
				return $m[2];
			}
			$code = hexdec( $m[1] );
			return $code > 0 && $code <= 0x10FFFF ? ( function_exists( 'mb_chr' ) ? (string) mb_chr( $code, 'UTF-8' ) : chr( $code & 0x7F ) ) : '';
		}, $s );
	}
}
