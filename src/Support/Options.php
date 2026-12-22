<?php
namespace Lumen\Support;

defined( 'ABSPATH' ) || exit;

/**
 * All settings are stored as one array (autoload=no):
 * [ 'general' => [...], 'files' => [...], 'preload' => [...], 'database' => [...] ]
 */
final class Options {

	public const KEY = 'lumen_settings';

	private static ?array $cache = null;

	public static function all(): array {
		if ( self::$cache === null ) {
			$value       = get_option( self::KEY, [] );
			self::$cache = is_array( $value ) ? $value : [];
		}
		return self::$cache;
	}

	public static function tab( string $tab ): array {
		$all = self::all();
		return isset( $all[ $tab ] ) && is_array( $all[ $tab ] ) ? $all[ $tab ] : [];
	}

	public static function get( string $tab, string $key, $default = null ) {
		$data = self::tab( $tab );
		return array_key_exists( $key, $data ) ? $data[ $key ] : $default;
	}

	public static function is_on( string $tab, string $key ): bool {
		return ! empty( self::get( $tab, $key ) );
	}

	public static function save_tab( string $tab, array $data ): void {
		$all         = self::all();
		$all[ $tab ] = $data;
		// Small arrays are read on every request, so autoload saves a query; a large one (pasted critical CSS,
		// long exclusion lists) must not be loaded into memory on every request.
		$autoload = strlen( (string) wp_json_encode( $all ) ) <= 100000;
		update_option( self::KEY, $all, $autoload );
		self::$cache = $all;
	}

	public static function flush(): void {
		self::$cache = null;
	}
}
