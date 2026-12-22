<?php
namespace Lumen\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Where generated files live: a folder named after the plugin slug inside the uploads directory, resolved at run time
 * with wp_upload_dir() (it follows custom upload locations and multisite).
 */
final class Paths {

	public const FOLDER = 'piv-all-in-one-optimizer-speed';

	/** Absolute path, with trailing slash, of a sub-folder (e.g. "min"). */
	public static function dir( string $sub ): string {
		$uploads = wp_upload_dir( null, false );
		return trailingslashit( (string) $uploads['basedir'] ) . self::FOLDER . '/' . trim( $sub, '/' ) . '/';
	}

	/** Public URL, with trailing slash, of the same sub-folder. */
	public static function url( string $sub ): string {
		$uploads = wp_upload_dir( null, false );
		return trailingslashit( (string) $uploads['baseurl'] ) . self::FOLDER . '/' . trim( $sub, '/' ) . '/';
	}

	/** Path fragment that identifies a generated file inside the given sub-folder (for "already processed" checks). */
	public static function marker( string $sub ): string {
		return '/' . self::FOLDER . '/' . trim( $sub, '/' ) . '/';
	}
}
