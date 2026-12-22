<?php
namespace Lumen\Support;

defined( 'ABSPATH' ) || exit;

final class Files {

	/**
	 * URL prefix → directory pairs for every place WordPress serves static files from. Each location is asked from
	 * WordPress itself, so custom content, plugin and upload folders keep working. The most specific URL comes first.
	 *
	 * @return array<int, array{url: string, dir: string}>
	 */
	private static function roots(): array {
		static $roots = null;
		if ( null === $roots ) {
			$uploads = wp_get_upload_dir();
			$roots   = [
				[ 'url' => (string) ( $uploads['baseurl'] ?? '' ), 'dir' => (string) ( $uploads['basedir'] ?? '' ) ],
				[ 'url' => plugins_url(), 'dir' => WP_PLUGIN_DIR ],
				[ 'url' => content_url(), 'dir' => WP_CONTENT_DIR ],
				[ 'url' => includes_url(), 'dir' => ABSPATH . WPINC ],
				[ 'url' => site_url(), 'dir' => untrailingslashit( ABSPATH ) ],
			];
			$roots   = array_values( array_filter( $roots, static fn( $r ) => '' !== $r['url'] && '' !== $r['dir'] ) );
			usort( $roots, static fn( $a, $b ) => strlen( (string) wp_parse_url( $b['url'], PHP_URL_PATH ) ) <=> strlen( (string) wp_parse_url( $a['url'], PHP_URL_PATH ) ) );
		}
		return $roots;
	}

	/** URL → file system path (only files inside WP). */
	public static function from_url( string $url ): ?string {
		$parts = wp_parse_url( $url );
		if ( empty( $parts['path'] ) ) {
			return null;
		}
		if ( ! empty( $parts['host'] ) ) {
			$hosts = [ wp_parse_url( home_url(), PHP_URL_HOST ), wp_parse_url( site_url(), PHP_URL_HOST ) ];
			foreach ( self::roots() as $root ) {
				$hosts[] = wp_parse_url( $root['url'], PHP_URL_HOST ); // plugins, uploads and content may be served from their own host
			}
			$hosts = array_filter( $hosts );
			if ( ! in_array( strtolower( $parts['host'] ), array_map( 'strtolower', $hosts ), true ) ) {
				return null;
			}
		} elseif ( $parts['path'][0] !== '/' ) {
			return null;
		}

		$path = rawurldecode( $parts['path'] );
		$file = null;
		foreach ( self::roots() as $root ) {
			$base = (string) wp_parse_url( $root['url'], PHP_URL_PATH );
			if ( 0 === strpos( $path, trailingslashit( $base ) ) ) { // an empty base (site in the domain root) becomes "/" and matches last
				$file = trailingslashit( $root['dir'] ) . substr( $path, strlen( trailingslashit( $base ) ) );
				break;
			}
		}
		if ( null === $file ) {
			return null;
		}

		$real = realpath( $file );
		if ( ! $real || ! is_file( $real ) || ! is_readable( $real ) ) {
			return null;
		}
		$real = wp_normalize_path( $real );
		// Only static front-end asset types, judged on the REAL file (after symlinks): never PHP, configs, logs, dumps or dotfiles.
		$ext = strtolower( pathinfo( $real, PATHINFO_EXTENSION ) );
		if ( 0 === strpos( basename( $real ), '.' ) || ! in_array( $ext, [ 'css', 'js', 'mjs', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'svg', 'ico', 'woff', 'woff2', 'ttf', 'otf', 'eot' ], true ) ) {
			return null;
		}
		// Trailing slash: "/var/www/wp-content-old/x.js" must not pass as being inside "/var/www/wp-content".
		$ok = false;
		foreach ( self::roots() as $root ) {
			if ( 0 === strpos( $real, trailingslashit( wp_normalize_path( $root['dir'] ) ) ) ) {
				$ok = true;
				break;
			}
		}
		return $ok ? $real : null;
	}

	/**
	 * Replaces a file's content atomically: the new content is written to a temporary file in the same
	 * directory and then renamed over the target, so a crash or full disk can never leave a half-written
	 * wp-config.php / .htaccess. Falls back to a locked in-place write when a rename is not possible
	 * (read-only directory, or the file belongs to another user).
	 */
	public static function write_atomic( string $file, string $content ): bool {
		$real = realpath( $file ) ?: $file; // follow symlinks: renaming over a link would replace the link itself
		$dir  = dirname( $real );
		$same = ! function_exists( 'posix_geteuid' ) || ! is_file( $real ) || @fileowner( $real ) === posix_geteuid(); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( $same && is_dir( $dir ) && is_writable( $dir ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Decides between an atomic rename and an in-place write.
			$tmp = @tempnam( $dir, '.piv-' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions.file_system_operations_tempnam
			if ( $tmp ) {
				$ok = @file_put_contents( $tmp, $content, LOCK_EX ) === strlen( $content ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				if ( $ok ) {
					$perms = is_file( $real ) ? @fileperms( $real ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors
					@chmod( $tmp, $perms ? ( $perms & 0777 ) : 0644 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions.chmod_chmod,WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restores the original file mode after an atomic replace.
					if ( @rename( $tmp, $real ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions.rename_rename
						return true;
					}
				}
				@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
		return @file_put_contents( $real, $content, LOCK_EX ) !== false; // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	}

	/** Marks a generated file as "still in use" (at most once a day) so the garbage collector keeps it. */
	public static function touch_fresh( string $path ): void {
		$mtime = (int) @filemtime( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( $mtime > 0 && time() - $mtime > DAY_IN_SECONDS ) {
			@touch( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions.file_system_operations_touch
		}
	}

	/** Deletes files older than $older_than seconds (index.php stays). Returns the number of removed files. */
	public static function gc( string $dir, int $older_than ): int {
		if ( ! is_dir( $dir ) ) {
			return 0;
		}
		$n      = 0;
		$before = time() - $older_than;
		foreach ( new \DirectoryIterator( $dir ) as $file ) {
			if ( $file->isFile() && $file->getFilename() !== 'index.php' && $file->getMTime() < $before && @unlink( $file->getPathname() ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				++$n;
			}
		}
		return $n;
	}

	/** Recursively clears a directory (the directory itself stays). Returns the number of removed files. */
	public static function clear_dir( string $dir ): int {
		if ( ! is_dir( $dir ) ) {
			return 0;
		}
		$count = 0;
		$it    = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $it as $file ) {
			if ( $file->isDir() ) {
				@rmdir( $file->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Removes an empty directory from a plugin-owned cache tree without prompting for credentials.
			} elseif ( $file->getFilename() !== 'index.php' && @unlink( $file->getPathname() ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- The result is used to count successfully removed cache files.
				$count++;
			}
		}
		return $count;
	}
}
