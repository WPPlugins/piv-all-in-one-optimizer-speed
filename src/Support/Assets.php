<?php
/**
 * Resolves bundled asset URLs: the minified copy (name.min.js / name.min.css) unless SCRIPT_DEBUG is on.
 *
 * @package PIV_All_In_One_Optimizer
 */

namespace Lumen\Support;

defined( 'ABSPATH' ) || exit;

final class Assets {

	/** @param string $file File name inside assets/, e.g. "lazyload.js". */
	public static function url( string $file ): string {
		return LUMEN_URL . 'assets/' . self::name( $file );
	}

	/** Returns the .min variant when it exists and SCRIPT_DEBUG is off. */
	public static function name( string $file ): string {
		if ( defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ) {
			return $file;
		}
		$min = (string) preg_replace( '#\.(js|css)$#', '.min.$1', $file );
		return $min !== $file && is_file( LUMEN_DIR . 'assets/' . $min ) ? $min : $file;
	}
}
