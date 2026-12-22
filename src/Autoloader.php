<?php
namespace Lumen;

defined( 'ABSPATH' ) || exit;

final class Autoloader {

	/**
	 * Order matters: the first matching prefix wins. The bundled libraries live in a private namespace
	 * (Lumen\Vendor\...), so they can never collide with a different version loaded by another plugin.
	 */
	private const MAP = [
		'Lumen\\Vendor\\MatthiasMullie\\Minify\\'        => 'vendor/minify/src/',
		'Lumen\\Vendor\\MatthiasMullie\\PathConverter\\' => 'vendor/path-converter/src/',
		'Lumen\\'                                        => 'src/',
	];

	public static function register(): void {
		spl_autoload_register( [ self::class, 'load' ] );
	}

	public static function load( string $class ): void {
		foreach ( self::MAP as $prefix => $dir ) {
			if ( strncmp( $class, $prefix, strlen( $prefix ) ) !== 0 ) {
				continue;
			}
			$file = LUMEN_DIR . $dir . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require $file;
			}
			return;
		}
	}
}
