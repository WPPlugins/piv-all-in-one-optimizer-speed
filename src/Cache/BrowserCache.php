<?php
namespace Lumen\Cache;

use Lumen\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Browser caching for static files: Expires / Cache-Control rules in the site's .htaccess
 * (Apache and LiteSpeed). Opt-in; the block is removed when the option is turned off, when the
 * plugin is deactivated and when it is deleted. Other .htaccess content is never touched.
 */
final class BrowserCache {

	public const MARKER = 'PIV All-in-One Optimizer Browser Cache';

	/** @return list<string> */
	public static function rules(): array {
		return [
			'<IfModule mod_expires.c>',
			'ExpiresActive On',
			'# Images, fonts, video and audio: 1 year.',
			'ExpiresByType image/avif "access plus 1 year"',
			'ExpiresByType image/webp "access plus 1 year"',
			'ExpiresByType image/jpeg "access plus 1 year"',
			'ExpiresByType image/png "access plus 1 year"',
			'ExpiresByType image/gif "access plus 1 year"',
			'ExpiresByType image/svg+xml "access plus 1 year"',
			'ExpiresByType image/x-icon "access plus 1 year"',
			'ExpiresByType image/vnd.microsoft.icon "access plus 1 year"',
			'ExpiresByType font/woff "access plus 1 year"',
			'ExpiresByType font/woff2 "access plus 1 year"',
			'ExpiresByType font/ttf "access plus 1 year"',
			'ExpiresByType font/otf "access plus 1 year"',
			'ExpiresByType application/font-woff "access plus 1 year"',
			'ExpiresByType application/font-woff2 "access plus 1 year"',
			'ExpiresByType application/vnd.ms-fontobject "access plus 1 year"',
			'ExpiresByType video/mp4 "access plus 1 year"',
			'ExpiresByType video/webm "access plus 1 year"',
			'ExpiresByType audio/mpeg "access plus 1 year"',
			'# Stylesheets and scripts: 1 month.',
			'ExpiresByType text/css "access plus 1 month"',
			'ExpiresByType text/javascript "access plus 1 month"',
			'ExpiresByType application/javascript "access plus 1 month"',
			'ExpiresByType application/x-javascript "access plus 1 month"',
			'# The same by file extension, for servers that do not know a MIME type (avif, webp, woff2).',
			'<FilesMatch "\.(?:avif|webp|jpe?g|png|gif|svg|ico|woff2?|ttf|otf|eot|mp4|webm|mp3)$">',
			'ExpiresDefault "access plus 1 year"',
			'</FilesMatch>',
			'<FilesMatch "\.(?:css|js|mjs)$">',
			'ExpiresDefault "access plus 1 month"',
			'</FilesMatch>',
			'</IfModule>',
		];
	}

	/** Apache and LiteSpeed read .htaccess; Nginx and IIS do not. */
	public static function supported(): bool {
		global $is_apache;
		return ! empty( $is_apache );
	}

	public static function enabled(): bool {
		return Options::is_on( 'cache', 'browser_cache' );
	}

	private static function file(): string {
		if ( ! function_exists( 'get_home_path' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		return trailingslashit( get_home_path() ) . '.htaccess';
	}

	private static function writable( string $file ): bool {
		// Checks access without triggering a filesystem credentials prompt.
		return file_exists( $file ) ? is_writable( $file ) : is_writable( dirname( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable
	}

	/** Whether our block is currently in the .htaccess file. */
	public static function present(): bool {
		$file = self::file();
		return is_file( $file ) && strpos( (string) file_get_contents( $file ), '# BEGIN ' . self::MARKER ) !== false; // phpcs:ignore WordPress.WP.AlternativeFunctions
	}

	/** Brings the file in line with the option. */
	public static function sync(): void {
		if ( self::enabled() && self::supported() ) {
			self::add();
		} else {
			self::remove();
		}
	}

	public static function add(): bool {
		$file = self::file();
		if ( ! self::writable( $file ) ) {
			return false;
		}
		if ( ! function_exists( 'insert_with_markers' ) ) {
			require_once ABSPATH . 'wp-admin/includes/misc.php';
		}
		return (bool) insert_with_markers( $file, self::MARKER, self::rules() );
	}

	public static function remove(): void {
		$file = self::file();
		if ( ! is_file( $file ) || ! is_writable( $file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Checks .htaccess access without prompting for filesystem credentials.
			return;
		}
		$src = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$new = preg_replace( '/\R?# BEGIN ' . preg_quote( self::MARKER, '/' ) . '\R.*?# END ' . preg_quote( self::MARKER, '/' ) . '\R?/s', "\n", $src );
		if ( $new !== null && $new !== $src ) {
			\Lumen\Support\Files::write_atomic( $file, $new );
		}
	}

	/** Status line for the settings screen. @return array{ok:?bool,text:string} */
	public static function status(): array {
		if ( ! self::supported() ) {
			return [ 'ok' => null, 'text' => __( 'This server does not use .htaccess (for example Nginx): add Expires or Cache-Control rules for static files in the server configuration.', 'piv-all-in-one-optimizer-speed' ) ];
		}
		if ( ! self::enabled() ) {
			return [ 'ok' => null, 'text' => __( 'Browser caching rules are off.', 'piv-all-in-one-optimizer-speed' ) ];
		}
		if ( self::present() ) {
			return [ 'ok' => true, 'text' => __( 'The rules are in .htaccess.', 'piv-all-in-one-optimizer-speed' ) ];
		}
		return [ 'ok' => false, 'text' => __( 'Could not write .htaccess: make it writable or add the rules to it manually.', 'piv-all-in-one-optimizer-speed' ) ];
	}
}
