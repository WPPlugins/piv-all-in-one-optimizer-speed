<?php
namespace Lumen\Cache;

defined( 'ABSPATH' ) || exit;

/**
 * Installs the advanced-cache.php drop-in and the WP_CACHE constant in wp-config.php.
 */
final class Installer {

	private const MARK_DROPIN = 'LUMEN_CACHE_DROPIN';
	private const MARK_CONFIG = 'Added by PIV All-in-One Optimizer';
	private const LEGACY_MARK_CONFIG = 'Added by Lumen Speed';

	public static function dropin_path(): string {
		return trailingslashit( WP_CONTENT_DIR ) . 'advanced-cache.php';
	}

	/** ours | foreign | missing */
	public static function dropin_status(): string {
		$file = self::dropin_path();
		if ( ! is_file( $file ) ) {
			return 'missing';
		}
		return strpos( (string) file_get_contents( $file ), self::MARK_DROPIN ) !== false ? 'ours' : 'foreign'; // phpcs:ignore WordPress.WP.AlternativeFunctions
	}

	private static function config_file(): ?string {
		if ( is_file( ABSPATH . 'wp-config.php' ) ) {
			return ABSPATH . 'wp-config.php';
		}
		$parent = dirname( ABSPATH ) . '/wp-config.php'; // WordPress may live one level below wp-config.php
		return is_file( $parent ) && ! is_file( dirname( ABSPATH ) . '/wp-settings.php' ) ? $parent : null;
	}

	/** Constant state: on | added | off | missing | unwritable. */
	public static function wp_cache_state(): string {
		if ( defined( 'WP_CACHE' ) && WP_CACHE ) {
			return 'on';
		}
		$file = self::config_file();
		if ( ! $file ) {
			return 'unwritable';
		}
		$src = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( preg_match( '#^\s*define\(\s*[\'"]WP_CACHE[\'"]\s*,\s*true\s*\)#mi', $src ) ) {
			return 'added'; // added, but takes effect from the next request
		}
		if ( preg_match( '#^\s*define\(\s*[\'"]WP_CACHE[\'"]#mi', $src ) ) {
			return 'off';
		}
		return is_writable( $file ) ? 'missing' : 'unwritable'; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Checks whether wp-config.php can be updated without prompting for filesystem credentials.
	}

	public static function sync(): void {
		if ( Config::enabled() ) {
			Config::write();
			self::install_dropin();
			self::ensure_constant();
		} else {
			self::uninstall();
		}
	}

	public static function install_dropin(): bool {
		$status = self::dropin_status();
		if ( $status === 'foreign' ) {
			return false; // we never overwrite a foreign drop-in
		}
		$code = "<?php\n/**\n * All-in-One Optimizer: page cache drop-in. Generated automatically, do not edit.\n */\ndefined( 'ABSPATH' ) || exit;\nif ( ! defined( '" . self::MARK_DROPIN . "' ) ) {\n\tdefine( '" . self::MARK_DROPIN . "', true );\n\t\$lumen_cache_serve = " . var_export( LUMEN_DIR . 'src/Cache/Serve.php', true ) . ";\n\tif ( is_file( \$lumen_cache_serve ) ) {\n\t\trequire_once \$lumen_cache_serve;\n\t\t\\Lumen\\Cache\\Serve::run( " . var_export( Config::file(), true ) . " );\n\t}\n}\n"; // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Safely quotes the absolute include path into generated PHP source.
		return @file_put_contents( self::dropin_path(), $code ) !== false;
	}

	/** Adds define( 'WP_CACHE', true ) to wp-config.php if the constant does not exist yet. */
	public static function ensure_constant(): bool {
		if ( defined( 'WP_CACHE' ) && WP_CACHE ) {
			return true;
		}
		$file = self::config_file();
		if ( ! $file || ! is_writable( $file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Checks wp-config.php access without triggering a credentials prompt.
			return false;
		}
		$src = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( preg_match( '#^\s*define\(\s*[\'"]WP_CACHE[\'"]#mi', $src ) ) {
			return false; // already defined (maybe as false): change it manually
		}
		$line = "define( 'WP_CACHE', true ); // " . self::MARK_CONFIG;
		$new  = preg_replace( '#^<\?php\s*#', "<?php\n" . $line . "\n", $src, 1 );
		// Never write anything that is not still a PHP file, and write it atomically.
		return $new && $new !== $src && str_starts_with( ltrim( $new ), '<?php' ) && \Lumen\Support\Files::write_atomic( $file, $new );
	}

	public static function uninstall(): void {
		if ( self::dropin_status() === 'ours' ) {
			wp_delete_file( self::dropin_path() );
		}
		$file = self::config_file();
		if ( $file && is_writable( $file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Checks wp-config.php access without triggering a credentials prompt.
			$src = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			$markers = preg_quote( self::MARK_CONFIG, '#' ) . '|' . preg_quote( self::LEGACY_MARK_CONFIG, '#' );
			$new     = preg_replace( '#^define\(\s*\'WP_CACHE\',\s*true\s*\);\s*//\s*(?:' . $markers . ")\r?\n#m", '', $src );
			if ( $new !== null && $new !== $src && str_starts_with( ltrim( $new ), '<?php' ) ) {
				\Lumen\Support\Files::write_atomic( $file, $new );
			}
		}
		$config = Config::file();
		if ( is_file( $config ) ) {
			wp_delete_file( $config );
		}
	}
}
