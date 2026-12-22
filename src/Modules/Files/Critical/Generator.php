<?php
namespace Lumen\Modules\Files\Critical;

use Lumen\Modules\Files\Rucss\Engine;
use Lumen\Modules\Files\Rucss\Vocabulary;

defined( 'ABSPATH' ) || exit;

/**
 * Cuts critical CSS out of the page's own stylesheets: keeps the rules that can match the elements seen
 * above the fold (strict vocabulary), preserving the original order so the cascade does not change.
 */
final class Generator {

	private const MAX_INPUT = 3145728; // 3 MB of source CSS in total

	/**
	 * @param array<int,array{file:string,base:string,media:string}> $sheets In document order.
	 * @return string|null CSS, or null when the budget or the size limit was exceeded.
	 */
	public static function build( array $sheets, Vocabulary $vocab ): ?string {
		$deadline = microtime( true ) + 6;
		$total    = 0;
		$out      = '';
		try {
			foreach ( $sheets as $sheet ) {
				$css    = (string) file_get_contents( $sheet['file'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				$total += strlen( $css );
				if ( $total > self::MAX_INPUT || microtime( true ) > $deadline ) {
					return null;
				}
				$part = Engine::run( $css, $vocab, $sheet['base'] );
				if ( '' === trim( $part ) ) {
					continue;
				}
				$out .= '' !== $sheet['media'] ? '@media ' . $sheet['media'] . '{' . $part . '}' : $part;
			}
		} catch ( \Throwable $e ) {
			return null;
		}
		$max = (int) apply_filters( 'lumen_critical_css_max_bytes', 150000 );
		return strlen( $out ) <= $max ? $out : null;
	}

	/** A media attribute that is safe to put after "@media ". '' means "always"; null means "do not handle". */
	public static function media( string $media ): ?string {
		$media = trim( $media );
		if ( '' === $media || 'all' === strtolower( $media ) ) {
			return '';
		}
		return preg_match( '#^[\w\s,():.\-<>=/]{1,200}$#', $media ) ? $media : null;
	}
}
