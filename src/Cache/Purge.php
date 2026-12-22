<?php
namespace Lumen\Cache;

use Lumen\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Cache purging: everything, a single URL, a post with its related pages, expired files.
 */
final class Purge {

	private static array $done = [];

	/** Post IDs purged in this request: purged once more on shutdown, when terms/meta are final. */
	private static array $touched = [];

	private static bool $shutdown_hooked = false;

	/** Archive URLs / patterns already purged in the current pass (1 = immediate, 2 = shutdown) - bulk imports share them. */
	private static array $seen = [];

	private static int $pass = 1;

	/** Debounced archive purge for product changes made by customers or cron (orders, stock, scheduled sales). */
	public const QUEUE      = 'lumen_purge_queue';
	public const QUEUE_HOOK = 'lumen_purge_queue_run';

	/** Prefix of service directories that are deleted in the background. */
	private const TRASH = '.trash-';

	/* ---------- Low-level operations ---------- */

	private static function is_trash( string $name ): bool {
		return strpos( $name, self::TRASH ) === 0;
	}

	private static function protected_name( string $name ): bool {
		return in_array( $name, [ 'config.json', 'index.php', '.htaccess' ], true );
	}

	private static function rrmdir( string $dir, bool $keep_root = false, bool $root = true ): int {
		$count = 0;
		if ( ! is_dir( $dir ) ) {
			return 0;
		}
		foreach ( (array) scandir( $dir ) as $entry ) {
			if ( $entry === '.' || $entry === '..' || ( $root && self::protected_name( $entry ) && $keep_root ) ) {
				continue;
			}
			$path = $dir . '/' . $entry;
			if ( is_dir( $path ) && ! is_link( $path ) ) {
				$count += self::rrmdir( $path, false, false );
			} elseif ( @unlink( $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- The return value is required for accurate cache purge counts.
				$count++;
			}
		}
		if ( ! $keep_root || ! $root ) {
			@rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Removes an empty directory from the plugin-owned cache tree.
		}
		return $count;
	}

	/** Removes cache files in a URL directory (without subdirectories). */
	private static function purge_dir( ?string $dir ): int {
		if ( ! $dir || ! is_dir( $dir ) ) {
			return 0;
		}
		$count = 0;
		// scandir() instead of glob(): URL segments may contain "*", which glob() would treat as a wildcard.
		foreach ( (array) @scandir( $dir ) as $name ) {
			$file = $dir . '/' . $name;
			if ( strncmp( (string) $name, 'index', 5 ) === 0 && strpos( (string) $name, '.html' ) !== false && is_file( $file ) && @unlink( $file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- The return value is required for accurate cache purge counts.
				$count++;
			}
		}
		@rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Removes an empty directory from the plugin-owned cache tree.
		return $count;
	}

	private static function dir_for_url( string $url ): ?string {
		$parts = wp_parse_url( $url );
		if ( empty( $parts['host'] ) ) {
			return null;
		}
		$host = Rules::host( [ 'HTTP_HOST' => $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) ] );
		return Rules::dir_for( Config::dir(), $host, (string) ( $parts['path'] ?? '/' ) );
	}

	/* ---------- Public API ---------- */

	/**
	 * Purges the whole page cache. Every top-level entry is first renamed (atomic, instant) into a
	 * ".trash-*" directory, so visitors immediately get fresh pages and there is no half-deleted tree;
	 * the actual deletion is done right away within a small time budget and finished by cron.
	 */
	public static function all( bool $notify = true ): int {
		delete_option( self::QUEUE );
		$n = self::swap_out( rtrim( Config::dir(), '/' ) );
		if ( $notify ) {
			do_action( 'lumen_cache_purged_all' );
			do_action( 'lumen_preload_restart' );
		}
		return $n;
	}

	private static function swap_out( string $root ): int {
		if ( ! is_dir( $root ) ) {
			return 0;
		}
		$n = 0;
		foreach ( (array) scandir( $root ) as $entry ) {
			if ( $entry === '.' || $entry === '..' || self::protected_name( $entry ) || self::is_trash( $entry ) ) {
				continue;
			}
			$path = $root . '/' . $entry;
			if ( ! @rename( $path, $root . '/' . self::TRASH . str_replace( '.', '', uniqid( '', true ) ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomic move inside the plugin cache tree.
				$n += is_dir( $path ) && ! is_link( $path ) ? self::rrmdir( $path, false, false ) : ( @unlink( $path ) ? 1 : 0 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
		return $n + self::empty_trash( 2.0 );
	}

	/** Deletes ".trash-*" directories within a time budget and schedules a follow-up if anything is left. */
	public static function empty_trash( float $seconds = 15.0 ): int {
		$root     = rtrim( Config::dir(), '/' );
		$deadline = microtime( true ) + $seconds;
		$n        = 0;
		$left     = false;
		foreach ( (array) @scandir( $root ) as $entry ) {
			if ( ! self::is_trash( (string) $entry ) ) {
				continue;
			}
			if ( microtime( true ) > $deadline ) {
				$left = true;
				break;
			}
			$n += self::trash_walk( $root . '/' . $entry, $deadline );
			if ( file_exists( $root . '/' . $entry ) ) {
				$left = true;
			}
		}
		if ( $left && ! wp_next_scheduled( 'lumen_cache_trash' ) ) {
			wp_schedule_single_event( time() + 15, 'lumen_cache_trash' );
		}
		return $n;
	}

	private static function trash_walk( string $dir, float $deadline ): int {
		$n = 0;
		if ( ! is_dir( $dir ) || is_link( $dir ) ) {
			return @unlink( $dir ) ? 1 : 0; // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		}
		foreach ( (array) scandir( $dir ) as $entry ) {
			if ( $entry === '.' || $entry === '..' ) {
				continue;
			}
			if ( microtime( true ) > $deadline ) {
				return $n;
			}
			$path = $dir . '/' . $entry;
			if ( is_dir( $path ) && ! is_link( $path ) ) {
				$n += self::trash_walk( $path, $deadline );
			} elseif ( @unlink( $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				$n++;
			}
		}
		@rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		return $n;
	}

	/* ---------- Per-user cache (logged-in caching) ---------- */

	/** Remembers a cache file written for a user, so it can be removed when the session is revoked. */
	public static function index_user( string $hash, string $file ): void {
		if ( ! preg_match( '/^[a-f0-9]{24}$/', $hash ) ) {
			return;
		}
		$dir = Config::dir() . '.users';
		if ( ! wp_mkdir_p( $dir ) ) {
			return;
		}
		$idx = $dir . '/' . $hash . '.idx';
		// The index only needs each file once: skip when it is already listed, and compact it when it has grown
		// (every page rewrite used to add another line).
		if ( is_file( $idx ) ) {
			$size = (int) filesize( $idx );
			if ( $size > 0 && $size <= 262144 ) {
				$lines = (array) file( $idx, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
				if ( in_array( $file, $lines, true ) ) {
					return;
				}
			} elseif ( $size > 262144 ) {
				$keep = [];
				foreach ( array_unique( (array) file( $idx, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) ) as $line ) {
					if ( is_file( $line ) ) {
						$keep[] = $line;
					}
				}
				$keep[] = $file;
				@file_put_contents( $idx, implode( "\n", array_unique( $keep ) ) . "\n", LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				return;
			}
		}
		@file_put_contents( $idx, $file . "\n", FILE_APPEND | LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	}

	/** Removes every cached page created for a user (logout, password change, profile update, deletion). */
	public static function user( string $login ): int {
		$idx = Config::dir() . '.users/' . Rules::user_hash( $login, Config::secret() ) . '.idx';
		if ( ! is_file( $idx ) ) {
			return 0;
		}
		$root = Config::dir();
		$n    = 0;
		foreach ( array_unique( (array) file( $idx, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) ) as $file ) {
			if ( strpos( $file, $root ) !== 0 || strpos( $file, '..' ) !== false ) {
				continue; // never delete outside the cache tree
			}
			foreach ( [ $file, $file . '.gz', $file . '.br', $file . '.lock' ] as $candidate ) {
				if ( is_file( $candidate ) && @unlink( $candidate ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
					$n++;
				}
			}
		}
		@unlink( $idx ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		return $n;
	}

	/** Purges the cache of a URL. $deep also removes pagination pages (…/page/N/). */
	public static function url( string $url, bool $deep = false ): int {
		$dir = self::dir_for_url( $url );
		$n   = self::purge_dir( $dir );
		if ( $deep && $dir ) {
			$n += self::rrmdir( $dir . '/page' );
		}
		do_action( 'lumen_cache_url_purged', $url );
		return $n;
	}

	/** Purges the cache by a pattern from the always-purge list (supports (.*)). */
	private static function purge_pattern( string $entry ): int {
		$entry = trim( $entry );
		if ( $entry === '' ) {
			return 0;
		}
		if ( strpos( $entry, '(.*)' ) === false ) {
			return self::url( strpos( $entry, 'http' ) === 0 ? $entry : home_url( '/' . ltrim( $entry, '/' ) ) );
		}
		$prefix = \Lumen\Support\Rx::replace( '#^(?:https?:)?//[^/]+#i', '', substr( $entry, 0, (int) strpos( $entry, '(.*)' ) ) );
		$base   = self::dir_for_url( home_url( '/' . ltrim( $prefix, '/' ) ) );
		return $base ? self::rrmdir( rtrim( $base, '/' ) ) : 0;
	}

	/**
	 * Public address of a post. For drafts, private posts and posts in the trash get_permalink() returns
	 * a service address (?p=ID), while the cache was created under the pretty one, so we rebuild it from the permalink sample.
	 */
	public static function public_url( \WP_Post $post ): string {
		if ( $post->post_status === 'publish' ) {
			return (string) get_permalink( $post );
		}
		if ( ! function_exists( 'get_sample_permalink' ) ) {
			require_once ABSPATH . 'wp-admin/includes/post.php';
		}
		[ $structure, $name ] = get_sample_permalink( $post->ID );
		$name                 = preg_replace( '#__trashed$#', '', (string) $name );
		return (string) str_replace( [ '%postname%', '%pagename%' ], $name, (string) $structure );
	}

	/** A variation changes the page of its parent product (variations have no page of their own). */
	private static function resolve_id( int $post_id ): int {
		$p = get_post( $post_id );
		return $p instanceof \WP_Post && $p->post_type === 'product_variation' && $p->post_parent ? (int) $p->post_parent : $post_id;
	}

	/** Product changes caused by a customer or cron are debounced; an editor saving in the admin purges everything at once. */
	private static function debounced( \WP_Post $post ): bool {
		if ( $post->post_type !== 'product' || ! apply_filters( 'lumen_cache_debounce_products', true, $post ) ) {
			return false;
		}
		return ! ( is_user_logged_in() && current_user_can( 'edit_post', $post->ID ) );
	}

	private static function queue( int $post_id ): void {
		$queue = get_option( self::QUEUE, [] );
		$queue = is_array( $queue ) ? $queue : [];
		if ( count( $queue ) >= 500 ) {
			$queue = [ 0 => 1 ]; // too many products changed at once: purge everything at flush time
		} elseif ( ! isset( $queue[0] ) ) {
			$queue[ $post_id ] = 1;
		}
		update_option( self::QUEUE, $queue, false );
		if ( ! wp_next_scheduled( self::QUEUE_HOOK ) ) {
			wp_schedule_single_event( time() + max( 10, (int) apply_filters( 'lumen_cache_debounce_seconds', 60 ) ), self::QUEUE_HOOK );
		}
	}

	/** Cron callback: purges the shared pages of all products queued since the last run, each page once. */
	public static function flush_queue(): int {
		$queue = get_option( self::QUEUE, [] );
		delete_option( self::QUEUE );
		if ( ! is_array( $queue ) || ! $queue ) {
			return 0;
		}
		if ( isset( $queue[0] ) ) {
			return self::all();
		}
		$n = 0;
		foreach ( array_keys( $queue ) as $id ) {
			$post = get_post( (int) $id );
			if ( $post instanceof \WP_Post ) {
				$n += self::run_shared( $post );
			}
		}
		return $n;
	}

	/** Post + home page, archives (terms, author, dates), posts page, always-purge list. */
	public static function post( int $post_id ): int {
		$post_id = self::resolve_id( $post_id );
		if ( isset( self::$done[ $post_id ] ) ) {
			return 0;
		}
		$product = get_post( $post_id );
		if ( $product instanceof \WP_Post && self::debounced( $product ) ) {
			// Only the product page itself is refreshed at once; home, categories and other shared pages are purged
			// in one batch a little later, so a busy shop does not wipe them on every order.
			self::$done[ $post_id ] = true;
			$n = self::url( self::public_url( $product ) );
			self::queue( $post_id );
			return $n;
		}
		self::$done[ $post_id ] = true;
		self::$touched[ $post_id ] = true;
		if ( ! self::$shutdown_hooked ) {
			self::$shutdown_hooked = true;
			// The first purge can run in the middle of a save (terms/meta not final yet): repeat once when the request ends.
			add_action( 'shutdown', [ self::class, 'second_pass' ], 1 );
		}
		return self::run_post( $post_id );
	}

	/** @internal */
	public static function second_pass(): void {
		$ids            = array_keys( self::$touched );
		self::$touched  = [];
		self::$pass     = 2; // the second pass deliberately purges the shared pages once more
		foreach ( $ids as $id ) {
			self::run_post( (int) $id );
		}
	}

	/**
	 * Purges archives of terms that were REMOVED from a post (they used to list it, get_the_terms() no longer returns them).
	 *
	 * @param int[]  $old_tt_ids Term-taxonomy IDs before the change.
	 * @param int[]  $new_tt_ids Term-taxonomy IDs after the change.
	 */
	public static function removed_terms( array $old_tt_ids, array $new_tt_ids, string $taxonomy ): int {
		$gone = array_values( array_diff( array_map( 'intval', $old_tt_ids ), array_map( 'intval', $new_tt_ids ) ) );
		if ( ! $gone || ! is_taxonomy_viewable( $taxonomy ) ) {
			return 0;
		}
		$terms = get_terms( [ 'taxonomy' => $taxonomy, 'term_taxonomy_id' => $gone, 'hide_empty' => false ] );
		$n     = 0;
		foreach ( is_wp_error( $terms ) ? [] : (array) $terms as $term ) {
			foreach ( array_merge( [ $term->term_id ], get_ancestors( $term->term_id, $taxonomy, 'taxonomy' ) ) as $term_id ) {
				$link = get_term_link( (int) $term_id, $taxonomy );
				if ( ! is_wp_error( $link ) ) {
					$n += self::url( (string) $link, true );
				}
			}
		}
		return $n;
	}

	private static function run_post( int $post_id ): int {
		$post = get_post( $post_id );
		if ( ! $post || ! is_post_type_viewable( $post->post_type ) ) {
			return 0;
		}
		return self::url( self::public_url( $post ) ) + self::run_shared( $post );
	}

	/** Pages that list the post and are shared with other posts: home, posts page, archives, author, dates, always-purge list. */
	private static function run_shared( \WP_Post $post ): int {
		$n        = 0;
		$archives = [ home_url( '/' ) ];
		$posts_page = (int) get_option( 'page_for_posts' );
		if ( $posts_page ) {
			$archives[] = (string) get_permalink( $posts_page );
		}
		if ( $post->post_type !== 'post' && $post->post_type !== 'page' ) {
			$link = get_post_type_archive_link( $post->post_type );
			if ( $link ) {
				$archives[] = $link;
			}
		}
		foreach ( get_object_taxonomies( $post->post_type ) as $taxonomy ) {
			foreach ( (array) get_the_terms( $post, $taxonomy ) as $term ) {
				if ( ! $term instanceof \WP_Term ) {
					continue;
				}
				foreach ( array_merge( [ $term->term_id ], get_ancestors( $term->term_id, $taxonomy, 'taxonomy' ) ) as $term_id ) {
					$link = get_term_link( (int) $term_id, $taxonomy );
					if ( ! is_wp_error( $link ) ) {
						$archives[] = $link;
					}
				}
			}
		}
		$archives[] = get_author_posts_url( (int) $post->post_author );
		$ts         = strtotime( $post->post_date );
		if ( $ts ) {
			$y = (int) gmdate( 'Y', $ts );
			$m = (int) gmdate( 'n', $ts );
			$d = (int) gmdate( 'j', $ts );
			array_push( $archives, get_year_link( $y ), get_month_link( $y, $m ), get_day_link( $y, $m, $d ) );
		}
		foreach ( array_unique( array_filter( $archives ) ) as $link ) {
			// Home page, author and date archives are shared by many posts: purge each once per pass, not once per post.
			$id = self::$pass . '|u|' . $link;
			if ( isset( self::$seen[ $id ] ) ) {
				continue;
			}
			self::$seen[ $id ] = true;
			$n += self::url( (string) $link, true );
		}
		foreach ( (array) Options::get( 'cache', 'cache_purge_pages', [] ) as $entry ) {
			$id = self::$pass . '|p|' . $entry;
			if ( isset( self::$seen[ $id ] ) ) {
				continue;
			}
			self::$seen[ $id ] = true;
			$n += self::purge_pattern( (string) $entry );
		}
		return $n;
	}

	/** Removes expired files and empty directories. */
	public static function expire(): int {
		$life = Config::lifespan_seconds();
		if ( $life <= 0 ) {
			return 0;
		}
		self::empty_trash( 5.0 );
		return self::expire_dir( rtrim( Config::dir(), '/' ), time() - $life, microtime( true ) + 15, true );
	}

	private static function expire_dir( string $dir, int $before, float $deadline, bool $root = false ): int {
		$n = 0;
		foreach ( (array) @scandir( $dir ) as $entry ) {
			if ( $entry === '.' || $entry === '..' || self::is_trash( (string) $entry ) || ( $root && self::protected_name( $entry ) ) || microtime( true ) > $deadline ) {
				continue;
			}
			$path = $dir . '/' . $entry;
			if ( is_dir( $path ) && ! is_link( $path ) ) {
				$n += self::expire_dir( $path, $before, $deadline );
			} elseif ( is_file( $path ) && filemtime( $path ) < $before && @unlink( $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- The return value is required for accurate expiration counts.
				$n++;
			}
		}
		if ( ! $root ) {
			@rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Removes an empty directory from the plugin-owned cache tree.
		}
		return $n;
	}

	/** @return array{files:int,bytes:int,capped:bool} */
	public static function stats(): array {
		$files = 0;
		$bytes = 0;
		$capped = false;
		$root  = rtrim( Config::dir(), '/' );
		if ( is_dir( $root ) ) {
			$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ) );
			$deadline = microtime( true ) + 0.4;
			foreach ( $it as $file ) {
				if ( $file->isFile() && preg_match( '#/index[^/]*\.html$#', $file->getPathname() ) && strpos( $file->getPathname(), '/' . self::TRASH ) === false ) {
					$files++;
					$bytes += $file->getSize();
				}
				if ( $files >= 20000 || microtime( true ) > $deadline ) {
					$capped = true;
					break;
				}
			}
		}
		return [ 'files' => $files, 'bytes' => $bytes, 'capped' => $capped ];
	}
}
