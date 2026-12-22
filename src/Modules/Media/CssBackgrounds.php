<?php
namespace Lumen\Modules\Media;

use Lumen\Support\Url;

defined( 'ABSPATH' ) || exit;

/**
 * Finding and replacing background images in CSS.
 * url() in background / background-image properties is replaced with var(--lmn-bg-HASH);
 * the variable is defined later by the rule `selector{--lmn-bg-HASH:url('…')}` that JS adds when the element approaches.
 */
final class CssBackgrounds {

	private const SKIP_AT = [ 'font-face', 'keyframes', '-webkit-keyframes', '-moz-keyframes', 'property', 'page', 'counter-style', 'font-feature-values', 'viewport', 'color-profile' ];
	private const PSEUDO  = [ ':first-letter', ':focus-visible', ':focus-within', ':first-line', ':visited', ':before', ':active', ':after', ':focus', ':hover' ];

	private const URL_RE = '#url\(\s*(?:"([^"]*)"|\'([^\']*)\'|([^)"\'\s][^)]*?))\s*\)#i';

	/**
	 * @return array{css:string,pairs:array<int,array{selector:string,style:string,hash:string,url:string}>}
	 */
	public static function transform( string $css, string $base, string $seed ): array {
		if ( stripos( $css, 'url(' ) === false ) {
			return [ 'css' => $css, 'pairs' => [] ];
		}
		$tokens = [];
		preg_match_all( '#/\*.*?\*/|"(?:[^"\\\\\n]|\\\\.)*"|\'(?:[^\'\\\\\n]|\\\\.)*\'|[{};]#s', $css, $tokens, PREG_OFFSET_CAPTURE );

		$stack   = [];
		$pairs   = [];
		$edits   = [];
		$counter = 0;
		$start   = 0;

		foreach ( $tokens[0] as [ $tok, $off ] ) {
			$c = $tok[0];
			if ( $c === '/' || $c === '"' || $c === "'" ) {
				continue;
			}
			if ( $c === '{' ) {
				$prelude = trim( \Lumen\Support\Rx::replace( '#/\*.*?\*/#s', '', substr( $css, $start, $off - $start ) ) );
				$parent  = $stack ? $stack[ count( $stack ) - 1 ] : null;
				$skip    = $parent && $parent['type'] === 'skip';
				if ( $parent && $parent['type'] === 'rule' ) {
					$stack[ count( $stack ) - 1 ]['nested'] = true;
					$skip                                   = true;
				}
				if ( $prelude !== '' && $prelude[0] === '@' ) {
					preg_match( '#^@([\w-]+)#', $prelude, $nm );
					$type = $skip || in_array( strtolower( $nm[1] ?? '' ), self::SKIP_AT, true ) ? 'skip' : 'at';
				} else {
					$type = $skip ? 'skip' : 'rule';
				}
				$stack[] = [ 'type' => $type, 'open' => $off, 'selector' => $prelude, 'nested' => false ];
				$start   = $off + 1;
			} elseif ( $c === '}' ) {
				$entry = array_pop( $stack );
				if ( $entry && $entry['type'] === 'rule' && ! $entry['nested'] && $entry['selector'] !== '' ) {
					$body = substr( $css, $entry['open'] + 1, $off - $entry['open'] - 1 );
					self::process_body( $body, $entry['open'] + 1, $entry['selector'], $base, $seed, $counter, $pairs, $edits );
				}
				$start = $off + 1;
			} elseif ( $c === ';' && ( ! $stack || $stack[ count( $stack ) - 1 ]['type'] === 'at' ) ) {
				$start = $off + 1;
			}
		}

		usort( $edits, static fn( $a, $b ) => $b[0] <=> $a[0] );
		foreach ( $edits as [ $pos, $len, $replacement ] ) {
			$css = substr_replace( $css, $replacement, $pos, $len );
		}
		return [ 'css' => $css, 'pairs' => $pairs ];
	}

	/**
	 * For a style="…" attribute (no selector in CSS): returns the new style string and pairs.
	 *
	 * @return array{style:string,pairs:array}
	 */
	public static function inline( string $style, string $selector, string $base, string $seed ): array {
		$pairs   = [];
		$edits   = [];
		$counter = 0;
		self::process_body( $style, 0, $selector, $base, $seed, $counter, $pairs, $edits );
		usort( $edits, static fn( $a, $b ) => $b[0] <=> $a[0] );
		foreach ( $edits as [ $pos, $len, $replacement ] ) {
			$style = substr_replace( $style, $replacement, $pos, $len );
		}
		return [ 'style' => $style, 'pairs' => $pairs ];
	}

	private static function process_body( string $body, int $offset, string $selector, string $base, string $seed, int &$counter, array &$pairs, array &$edits ): void {
		if ( stripos( $body, 'url(' ) === false || stripos( $body, 'background' ) === false ) {
			return;
		}
		$selector = trim( \Lumen\Support\Rx::replace( '#\s+#', ' ', \Lumen\Support\Rx::replace( '#/\*.*?\*/#s', '', $selector ) ) );
		if ( $selector === '' || strlen( $selector ) > 2000 || strpbrk( $selector, '{}' ) !== false ) {
			return;
		}

		foreach ( self::declarations( $body ) as [ $d_start, $text ] ) {
			if ( ! preg_match( '#^\s*(background(?:-image)?)\s*:\s*#i', $text, $dm ) ) {
				continue;
			}
			$value_off = $d_start + strlen( $dm[0] );
			$value     = substr( $text, strlen( $dm[0] ) );
			if ( ! preg_match_all( self::URL_RE, $value, $um, PREG_OFFSET_CAPTURE | PREG_SET_ORDER ) ) {
				continue;
			}
			foreach ( $um as $u ) {
				$raw = '';
				foreach ( [ 1, 2, 3 ] as $g ) {
					if ( isset( $u[ $g ] ) && $u[ $g ][0] !== '' ) {
						$raw = trim( $u[ $g ][0] );
						break;
					}
				}
				if ( $raw === '' || stripos( $raw, 'var(' ) !== false || preg_match( '#\.svg(?:[?\#].*)?$#i', $raw ) ) {
					continue;
				}
				$abs = Url::resolve( $raw, $base );
				if ( $abs === '' ) {
					continue;
				}
				$hash    = substr( md5( $seed . '|' . ( $counter++ ) . '|' . $selector . '|' . $abs ), 0, 10 );
				$safe    = str_replace( [ '\\', "'", "\n", "\r" ], [ '%5C', '%27', '', '' ], $abs );
				$pairs[] = [
					'selector' => self::observe_selector( $selector ),
					'style'    => $selector . '{--lmn-bg-' . $hash . ": url('" . $safe . "');}",
					'hash'     => $hash,
					'url'      => $abs,
				];
				$edits[] = [ $offset + $value_off + $u[0][1], strlen( $u[0][0] ), 'var(--lmn-bg-' . $hash . ')' ];
			}
		}
	}

	/** Splits a rule body into declarations, respecting parentheses and quotes. @return array<int,array{0:int,1:string}> */
	private static function declarations( string $body ): array {
		$out   = [];
		$len   = strlen( $body );
		$depth = 0;
		$quote = '';
		$from  = 0;
		for ( $i = 0; $i < $len; $i++ ) {
			$ch = $body[ $i ];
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
			} elseif ( $ch === '(' ) {
				$depth++;
			} elseif ( $ch === ')' ) {
				$depth = max( 0, $depth - 1 );
			} elseif ( $ch === ';' && $depth === 0 ) {
				$out[] = [ $from, substr( $body, $from, $i - $from ) ];
				$from  = $i + 1;
			}
		}
		if ( $from < $len ) {
			$out[] = [ $from, substr( $body, $from ) ];
		}
		return $out;
	}

	/** Selector for observing: without pseudo-classes/elements that prevent finding the element in the DOM. */
	public static function observe_selector( string $selector ): string {
		$parts = [];
		$depth = 0;
		$cur   = '';
		for ( $i = 0, $n = strlen( $selector ); $i < $n; $i++ ) {
			$ch = $selector[ $i ];
			if ( $ch === '(' || $ch === '[' ) {
				$depth++;
			} elseif ( $ch === ')' || $ch === ']' ) {
				$depth = max( 0, $depth - 1 );
			}
			if ( $ch === ',' && $depth === 0 ) {
				$parts[] = $cur;
				$cur     = '';
				continue;
			}
			$cur .= $ch;
		}
		$parts[] = $cur;

		$clean = [];
		foreach ( $parts as $part ) {
			$part = \Lumen\Support\Rx::replace( '#::[\w-]+#', '', trim( $part ) );
			$part = str_ireplace( self::PSEUDO, '', $part );
			$part = trim( $part );
			if ( $part !== '' && in_array( substr( $part, -1 ), [ '&', '~', '+', '>' ], true ) ) {
				$part .= '*';
			}
			$clean[] = $part !== '' ? $part : 'body';
		}
		return implode( ',', array_values( array_unique( $clean ) ) );
	}

	/** Makes relative url() and @import absolute (the file is moved to another directory). */
	public static function absolutize( string $css, string $base ): string {
		$css = \Lumen\Support\Rx::callback( self::URL_RE, static function ( $m ) use ( $base ) {
			$raw = '';
			foreach ( [ 1, 2, 3 ] as $g ) {
				if ( isset( $m[ $g ] ) && $m[ $g ] !== '' ) {
					$raw = trim( $m[ $g ] );
					break;
				}
			}
			if ( $raw === '' || preg_match( '#^(?:https?:|//|/|data:|\#|var\()#i', $raw ) ) {
				return $m[0];
			}
			$abs = Url::resolve( $raw, $base );
			return $abs === '' ? $m[0] : 'url("' . str_replace( '"', '%22', $abs ) . '")';
		}, $css );

		return \Lumen\Support\Rx::callback( '#@import\s+(["\'])([^"\']+)\1#i', static function ( $m ) use ( $base ) {
			if ( preg_match( '#^(?:https?:|//|/|data:)#i', $m[2] ) ) {
				return $m[0];
			}
			$abs = Url::resolve( $m[2], $base );
			return $abs === '' ? $m[0] : '@import "' . $abs . '"';
		}, $css );
	}
}
