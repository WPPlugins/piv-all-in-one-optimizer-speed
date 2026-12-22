<?php
namespace Lumen\Modules\Media\ImageOptimize;

use Lumen\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Image Optimization data: settings access, per-attachment stats, backups, restore, totals.
 */
final class Store {

	public const STATS_META  = '_lumen_img_stats';
	public const LEVEL_META  = '_lumen_img_level';
	public const BACKUP_META = '_lumen_img_backup';
	public const TOTALS_OPT  = 'lumen_img_totals';

	/** Default WebP/AVIF quality per compression mode, keyed by source format. Used only when the
	 *  user has not overridden the individual quality field. */
	private const QUALITY_DEFAULTS = [
		'basic'  => [ 'jpeg' => [ 'webp' => 85, 'avif' => 75 ], 'png' => [ 'webp' => 90, 'avif' => 80 ] ],
		'medium' => [ 'jpeg' => [ 'webp' => 80, 'avif' => 65 ], 'png' => [ 'webp' => 85, 'avif' => 75 ] ],
		'super'  => [ 'jpeg' => [ 'webp' => 70, 'avif' => 55 ], 'png' => [ 'webp' => 80, 'avif' => 65 ] ],
	];

	public static function on( string $key ): bool {
		return Options::is_on( 'image_optimization', $key );
	}

	public static function get( string $key, $default = null ) {
		return Options::get( 'image_optimization', $key, $default );
	}

	/** Compression mode driving the original-file recompression quality and the WebP/AVIF defaults below. */
	public static function mode(): string {
		$mode = (string) self::get( 'img_compression_mode', 'basic' );
		return in_array( $mode, [ 'basic', 'medium', 'super' ], true ) ? $mode : 'basic';
	}

	/** @deprecated kept only for any external code still calling the old name. */
	public static function level(): string {
		return self::mode();
	}

	/**
	 * WebP/AVIF quality (0-100) for images that started as $source ('jpeg'|'png'). Falls back to the
	 * current mode's default table above when the field has never been saved.
	 */
	public static function quality( string $source, string $target ): int {
		$default = self::QUALITY_DEFAULTS[ self::mode() ][ $source ][ $target ] ?? 75;
		$value   = self::get( 'img_' . $source . '_' . $target . '_quality', null );
		$value   = is_numeric( $value ) ? (int) $value : (int) $default;
		return max( 0, min( 100, $value ) );
	}

	/** Whether PNG → $target ('webp'|'avif') should use true lossless encoding, as the user requested it. */
	public static function png_lossless( string $target ): bool {
		return self::on( 'img_png_' . $target . '_lossless' );
	}

	/** Fingerprint of every setting that changes the compressed output. A stored per-attachment value
	 *  that no longer matches this means the attachment needs reprocessing (see Optimizer::get_unoptimized_attachment_ids()). */
	public static function fingerprint(): string {
		return md5( (string) wp_json_encode( [
			self::mode(),
			self::quality( 'jpeg', 'webp' ), self::quality( 'jpeg', 'avif' ),
			self::quality( 'png', 'webp' ), self::quality( 'png', 'avif' ),
			self::png_lossless( 'webp' ), self::png_lossless( 'avif' ),
			self::on( 'img_remove_metadata' ),
		] ) );
	}

	/** @return array<string,string> size name => size name */
	public static function registered_sizes(): array {
		$sizes = [];
		foreach ( get_intermediate_image_sizes() as $size ) {
			$sizes[ $size ] = $size;
		}
		return $sizes;
	}

	/** Sizes the user left checked (default: all, when nothing saved yet). */
	public static function allowed_sizes(): ?array {
		$saved = self::get( 'img_sizes' );
		return is_array( $saved ) ? $saved : null; // null means "no filter": Options default already resolves to all at save time
	}

	/**
	 * Backups of original images live in the uploads directory, NOT in wp-content/cache: hosts routinely wipe
	 * cache directories, and originals are user data that must survive cache purges and plugin removal.
	 */
	public static function backup_root(): string {
		$token = get_option( 'lumen_backup_token' );
		if ( ! is_string( $token ) || ! preg_match( '#^[a-f0-9]{24}$#', $token ) ) {
			$token = bin2hex( random_bytes( 12 ) );
			update_option( 'lumen_backup_token', $token, false );
		}
		// Random folder name: attachment IDs and file names inside it are guessable, the folder is not.
		return \Lumen\Support\Paths::dir( 'backups-' . $token );
	}

	public static function backup_dir( int $attachment_id ): string {
		return self::backup_root() . absint( $attachment_id ) . '/';
	}

	/**
	 * Originals can carry EXIF/GPS, so the backup tree must never be web-readable. Apache is denied through
	 * .htaccess; on Nginx the directory has to be blocked in the server config (see readme FAQ).
	 *
	 * @param bool $force Rewrite even if this version of the rules was already written.
	 */
	public static function protect_backup_root( bool $force = false ): void {
		$root = self::backup_root();
		if ( ! $force && (int) get_option( 'lumen_backup_protected', 0 ) >= 3 ) {
			return;
		}
		if ( ! wp_mkdir_p( $root ) ) {
			return;
		}
		if ( ! is_file( $root . 'index.php' ) ) {
			@file_put_contents( $root . 'index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions,WordPress.PHP.NoSilencedErrors -- Directory index inside uploads.
		}
		$rules = "# piv-backup-protect v2\nOptions -Indexes\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder allow,deny\n\tDeny from all\n</IfModule>\n";
		$file  = $root . '.htaccess';
		$cur   = is_file( $file ) ? (string) file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.
		if ( $cur !== $rules && @file_put_contents( $file, $rules ) === false ) { // phpcs:ignore WordPress.WP.AlternativeFunctions,WordPress.PHP.NoSilencedErrors -- Blocks direct access to backups.
			return;
		}
		update_option( 'lumen_backup_protected', 3, false );
	}

	/** @return bool True when a backup of the original exists after the call (already there, or just created). */
	public static function backup_original( int $attachment_id ): bool {
		$existing = get_post_meta( $attachment_id, self::BACKUP_META, true );
		if ( $existing && is_string( $existing ) && is_file( $existing ) ) {
			return true; // already backed up
		}
		$file = get_attached_file( $attachment_id );
		if ( ! $file || ! file_exists( $file ) ) {
			return false;
		}
		$dir = self::backup_dir( $attachment_id );
		if ( ! wp_mkdir_p( $dir ) ) {
			return false;
		}
		self::protect_backup_root( true );
		$backup_path = $dir . wp_basename( $file );
		if ( @copy( $file, $backup_path ) && filesize( $backup_path ) === filesize( $file ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			update_post_meta( $attachment_id, self::BACKUP_META, $backup_path );
			return true;
		}
		return false;
	}

	public static function restore_original( int $attachment_id ): bool {
		$backup_path = get_post_meta( $attachment_id, self::BACKUP_META, true );
		if ( ! $backup_path || ! is_string( $backup_path ) || ! file_exists( $backup_path ) ) {
			return false;
		}
		// The stored path must stay inside one of the plugin backup folders.
		$real_backup = realpath( $backup_path );
		$inside      = false;
		foreach ( [ self::backup_root() ] as $root ) {
			$real_root = realpath( $root );
			if ( $real_backup && $real_root && 0 === strpos( wp_normalize_path( $real_backup ), trailingslashit( wp_normalize_path( $real_root ) ) ) ) {
				$inside = true;
				break;
			}
		}
		if ( ! $inside || ! is_file( $real_backup ) ) {
			return false;
		}
		$file = get_attached_file( $attachment_id );
		if ( ! $file ) {
			return false;
		}
		self::delete_all_siblings( $attachment_id ); // main file + every generated size (thumbnails are rebuilt below)
		if ( ! @copy( $backup_path, $file ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			return false;
		}

		if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}
		// wp_generate_attachment_metadata() re-applies its own-named filter internally; suspend our upload
		// hooks first so rebuilding the thumbnails from the restored original does not recompress it again.
		Optimizer::suspend_upload_hooks( true );
		wp_update_attachment_metadata( $attachment_id, wp_generate_attachment_metadata( $attachment_id, $file ) );
		Optimizer::suspend_upload_hooks( false );

		$stats = get_post_meta( $attachment_id, self::STATS_META, true );
		if ( is_array( $stats ) && (int) ( $stats['before'] ?? 0 ) > (int) ( $stats['after'] ?? 0 ) ) {
			self::add_savings( (int) $stats['after'] - (int) $stats['before'] ); // negative delta, reverses the earlier saving
		}
		delete_post_meta( $attachment_id, self::STATS_META );
		delete_post_meta( $attachment_id, self::LEVEL_META );
		delete_post_meta( $attachment_id, self::BACKUP_META );
		self::purge_backup_dir( $attachment_id );
		return true;
	}

	public static function purge_backup_dir( int $attachment_id ): void {
		$dir = self::backup_dir( $attachment_id );
		if ( is_dir( $dir ) ) {
			array_map( 'wp_delete_file', glob( $dir . '*' ) ?: [] );
			@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Removes this attachment's plugin-owned backup directory.
		}
	}

	/** Removes the .webp/.avif siblings of the main file and of every registered size of an attachment. */
	public static function delete_all_siblings( int $attachment_id ): void {
		$file = get_attached_file( $attachment_id );
		if ( ! $file ) {
			return;
		}
		Compressor::delete_nextgen_siblings( $file );
		$metadata = wp_get_attachment_metadata( $attachment_id );
		if ( ! empty( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ) {
			$base = trailingslashit( dirname( $file ) );
			foreach ( $metadata['sizes'] as $size_data ) {
				if ( ! empty( $size_data['file'] ) ) {
					Compressor::delete_nextgen_siblings( $base . $size_data['file'] );
				}
			}
		}
	}

	/** Called when an attachment is deleted for good: nothing should linger for an ID that no longer exists. */
	public static function forget( int $attachment_id ): void {
		self::delete_all_siblings( $attachment_id );
		self::purge_backup_dir( $attachment_id );
	}

	/** @return array{savings:int,to_optimize:int,optimized:int} */
	public static function get_stats(): array {
		global $wpdb;
		$to_optimize  = Optimizer::count_unoptimized_attachments();
		$total_images = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(ID) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type LIKE %s", 'image/%' ) ); // phpcs:ignore WordPress.DB
		$totals       = get_option( self::TOTALS_OPT, [ 'savings' => 0 ] );
		return [
			'savings'     => absint( $totals['savings'] ?? 0 ),
			'to_optimize' => $to_optimize,
			'optimized'   => max( 0, $total_images - $to_optimize ),
		];
	}

	public static function add_savings( int $bytes ): void {
		$totals             = get_option( self::TOTALS_OPT, [ 'savings' => 0 ] );
		$totals['savings']  = max( 0, absint( $totals['savings'] ?? 0 ) + $bytes );
		update_option( self::TOTALS_OPT, $totals, false );
	}
}
