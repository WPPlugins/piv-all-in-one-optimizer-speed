<?php
namespace Lumen\Modules\Files\Rucss;

defined( 'ABSPATH' ) || exit;

/**
 * Lightweight parsing of CSS into a node tree without changing rule contents (bodies are kept verbatim).
 *
 * Node: [ 't' => 'rule'|'container'|'raw'|'keyframes'|'stmt', 'text' => original fragment, ... ]
 *  - rule:      'sel', 'nested' (true if nested blocks are inside)
 *  - container: 'head' (@media …), 'children'  (@media, @supports, @layer, @container, @document)
 *  - keyframes: 'name'
 */
final class Parser {

	private const CONTAINERS = [ 'media', 'supports', 'layer', 'container', 'document', '-moz-document' ];
	private const KEYFRAMES  = [ 'keyframes', '-webkit-keyframes', '-moz-keyframes', '-o-keyframes' ];

	public static function parse( string $css ): array {
		$tokens = [];
		preg_match_all( '#/\*.*?\*/|"(?:[^"\\\\\n]|\\\\.)*"|\'(?:[^\'\\\\\n]|\\\\.)*\'|[{};]#s', $css, $tokens, PREG_OFFSET_CAPTURE );

		$root  = [];
		$stack = [];
		$start = 0;

		foreach ( $tokens[0] as [ $tok, $off ] ) {
			$c = $tok[0];
			if ( $c === '/' || $c === '"' || $c === "'" ) {
				continue;
			}

			if ( $c === '{' ) {
				$raw     = substr( $css, $start, $off - $start );
				$prelude = trim( \Lumen\Support\Rx::replace( '#/\*.*?\*/#s', '', $raw ) );
				$top     = $stack ? $stack[ count( $stack ) - 1 ] : null;
				$stmt_at = $start + ( strlen( $raw ) - strlen( ltrim( $raw ) ) );

				if ( $top && in_array( $top['kind'], [ 'rule', 'raw', 'keyframes' ], true ) ) {
					// Nested block inside a rule/raw block: the parent stays verbatim.
					$stack[ count( $stack ) - 1 ]['nested'] = true;
					$kind                                   = 'inner';
				} elseif ( $prelude !== '' && $prelude[0] === '@' ) {
					preg_match( '#^@([\w-]+)#', $prelude, $m );
					$name = strtolower( $m[1] ?? '' );
					if ( in_array( $name, self::CONTAINERS, true ) ) {
						$kind = 'container';
					} elseif ( in_array( $name, self::KEYFRAMES, true ) ) {
						$kind = 'keyframes';
					} else {
						$kind = 'raw';
					}
				} else {
					$kind = 'rule';
				}
				$stack[] = [ 'kind' => $kind, 'prelude' => $prelude, 'open' => $off, 'from' => $stmt_at, 'children' => [], 'nested' => false ];
				$start   = $off + 1;

			} elseif ( $c === '}' ) {
				$node = array_pop( $stack );
				if ( ! $node ) {
					$start = $off + 1;
					continue;
				}
				$text = substr( $css, $node['from'], $off + 1 - $node['from'] );
				if ( $node['kind'] === 'inner' ) {
					// Nothing: the parent text includes this block.
				} else {
					$item = self::finish( $node, $text );
					if ( $stack ) {
						$stack[ count( $stack ) - 1 ]['children'][] = $item;
					} else {
						$root[] = $item;
					}
				}
				$start = $off + 1;

			} elseif ( $c === ';' && ( ! $stack || $stack[ count( $stack ) - 1 ]['kind'] === 'container' ) ) {
				$text = trim( substr( $css, $start, $off + 1 - $start ) );
				$text = trim( \Lumen\Support\Rx::replace( '#^(?:\s*/\*.*?\*/)+#s', '', $text ) );
				if ( $text !== '' && $text !== ';' ) {
					$item = [ 't' => 'stmt', 'text' => $text ];
					if ( $stack ) {
						$stack[ count( $stack ) - 1 ]['children'][] = $item;
					} else {
						$root[] = $item;
					}
				}
				$start = $off + 1;
			}
		}
		if ( $stack ) {
			// An unclosed block (truncated file, a stray '{' left by some upstream tool, …) means every
			// rule from that point on was silently swallowed by the loop above and never reached $root.
			// Fail loudly instead of returning a truncated stylesheet: Engine::run() has no way to tell
			// "parsed cleanly" from "lost half the file" otherwise, and the caller (RemoveUnusedCss::generate())
			// already treats any \Throwable here as "skip optimizing this page, serve the original CSS".
			throw new \RuntimeException( 'Rucss\\Parser: ' . count( $stack ) . ' unclosed block(s) — refusing to return a truncated stylesheet' );
		}
		return $root;
	}

	private static function finish( array $node, string $text ): array {
		switch ( $node['kind'] ) {
			case 'container':
				return [ 't' => 'container', 'head' => $node['prelude'], 'children' => $node['children'], 'text' => $text ];
			case 'keyframes':
				return [ 't' => 'keyframes', 'name' => trim( \Lumen\Support\Rx::replace( '#^@[\w-]+\s*#', '', $node['prelude'] ), " \t\n\r\"'" ), 'text' => $text ];
			case 'raw':
				return [ 't' => 'raw', 'text' => $text ];
			default:
				return [ 't' => 'rule', 'sel' => $node['prelude'], 'nested' => $node['nested'], 'text' => $text ];
		}
	}
}
