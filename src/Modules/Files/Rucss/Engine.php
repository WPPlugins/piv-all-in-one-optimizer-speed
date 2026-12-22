<?php
namespace Lumen\Modules\Files\Rucss;

use Lumen\Modules\Media\CssBackgrounds;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps only the rules that potentially apply to the page in the stylesheet.
 */
final class Engine {

	public static function run( string $css, Vocabulary $vocab, string $base_url ): string {
		$css = \Lumen\Support\Rx::replace( '#^\xEF\xBB\xBF#', '', $css );
		$css = CssBackgrounds::absolutize( $css, $base_url );

		$nodes = Parser::parse( $css );
		self::mark( $nodes, $vocab );

		// @keyframes are kept only if their name is mentioned in the remaining rules.
		$kept  = self::serialize( $nodes, null );
		$words = [];
		if ( preg_match_all( '#[\w-]+#', $kept, $m ) ) {
			$words = array_fill_keys( $m[0], true );
		}
		$out = self::serialize( $nodes, $words );

		return self::minify( $out );
	}

	private static function mark( array &$nodes, Vocabulary $vocab ): bool {
		$any = false;
		foreach ( $nodes as &$node ) {
			switch ( $node['t'] ) {
				case 'rule':
					$node['keep'] = $node['nested'] || Selector::any_available( $node['sel'], $vocab );
					break;
				case 'container':
					$node['keep'] = ! ( $vocab->strict && preg_match( '#^@media[^{]*\bprint\b#i', (string) $node['head'] ) ) && self::mark( $node['children'], $vocab );
					break;
				case 'stmt':
					$node['keep'] = stripos( $node['text'], '@charset' ) !== 0 && ( ! $vocab->strict || stripos( $node['text'], '@import' ) !== 0 );
					break;
				case 'raw':
					// Critical CSS: @font-face, @page, @property... are not needed for the first paint.
					$node['keep'] = ! $vocab->strict;
					break;
				default:
					$node['keep'] = true;
			}
			$any = $any || $node['keep'];
		}
		return $any;
	}

	private static function serialize( array $nodes, ?array $words ): string {
		$out = '';
		foreach ( $nodes as $node ) {
			if ( empty( $node['keep'] ) && $node['t'] !== 'keyframes' ) {
				continue;
			}
			switch ( $node['t'] ) {
				case 'container':
					$inner = self::serialize( $node['children'], $words );
					if ( trim( $inner ) !== '' ) {
						$out .= $node['head'] . '{' . $inner . '}';
					}
					break;
				case 'keyframes':
					if ( $words !== null && isset( $words[ $node['name'] ] ) ) {
						$out .= $node['text'];
					}
					break;
				default:
					$out .= $node['text'] . "\n";
			}
		}
		return $out;
	}

	private static function minify( string $css ): string {
		if ( trim( $css ) === '' ) {
			return '';
		}
		try {
			$min = ( new \Lumen\Vendor\MatthiasMullie\Minify\CSS( $css ) )->minify();
			return $min !== '' ? $min : $css;
		} catch ( \Throwable $e ) {
			return $css;
		}
	}
}
