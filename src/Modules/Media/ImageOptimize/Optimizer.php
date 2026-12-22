<?php
namespace Lumen\Modules\Media\ImageOptimize;

use Lumen\Support\Options;

defined( 'ABSPATH' ) || exit;

// Attachment batches use direct prepared queries to select only the next bounded group of images.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * Image Optimization: upload hooks, a WP-Cron batch queue (no loopback HTTP requests), and AJAX endpoints.
 * Mirrors the tick-based pattern already used by Database\Optimizer and Preload\Warm, for the same reason:
 * a plain scheduled event needs no self-request, so it keeps working on hosts that block or firewall loopback.
 */
final class Optimizer {

	private const JOB  = 'lumen_img_job';
	/** The (potentially huge) list of attachment IDs lives in its own option and is written once. */
	private const IDS  = 'lumen_img_job_ids';
	/** Attachments uploaded while the queue was idle; processed in the background so uploads stay fast. */
	private const PENDING = 'lumen_img_pending';

	/**
	 * True while Store::restore_original() is regenerating metadata. wp_generate_attachment_metadata()
	 * applies the filter of the same name internally, so calling it a second time (as restore does, to
	 * rebuild the thumbnails from the restored original) would otherwise re-trigger these very hooks and
	 * immediately resize/recompress the file we just restored.
	 */
	private static bool $suspended = false;

	public static function suspend_upload_hooks( bool $state ): void {
		self::$suspended = $state;
	}

	public function boot(): void {
		if ( is_admin() ) {
			add_action( 'admin_init', [ Store::class, 'protect_backup_root' ] );
		}
		add_action( 'lumen_img_tick', [ self::class, 'tick' ] );
		add_action( 'delete_attachment', static function ( $id ) {
			Store::forget( (int) $id );
		} );

		if ( is_admin() && wp_doing_ajax() ) {
			add_action( 'wp_ajax_lumen_img_optimize', [ $this, 'ajax_optimize' ] );
			add_action( 'wp_ajax_lumen_img_reoptimize', [ $this, 'ajax_reoptimize' ] );
			add_action( 'wp_ajax_lumen_img_restore', [ $this, 'ajax_restore' ] );
			add_action( 'wp_ajax_lumen_img_cancel', [ $this, 'ajax_cancel' ] );
			add_action( 'wp_ajax_lumen_img_status', [ $this, 'ajax_status' ] );
		}

		if ( ! Compressor::is_available() ) {
			return;
		}
		if ( Store::on( 'img_auto_compress' ) ) {
			add_filter( 'wp_generate_attachment_metadata', [ self::class, 'optimize_on_upload' ], 20, 2 );
		}
		if ( Store::on( 'img_disable_scaled' ) ) {
			add_filter( 'big_image_size_threshold', '__return_false' );
		} elseif ( Store::on( 'img_large_resize_enabled' ) ) {
			add_filter( 'big_image_size_threshold', [ self::class, 'large_image_threshold' ] );
		}
		if ( Store::on( 'img_resize_enabled' ) ) {
			add_filter( 'wp_generate_attachment_metadata', [ self::class, 'auto_resize_on_upload' ], 5, 2 );
		}
	}

	/* ---------- Upload hooks ---------- */

	public static function large_image_threshold( $threshold ) {
		$width = absint( Store::get( 'img_large_width', 0 ) );
		return $width > 0 ? $width : $threshold;
	}

	public static function auto_resize_on_upload( $metadata, $attachment_id ) {
		if ( self::$suspended ) {
			return $metadata;
		}
		$width  = absint( Store::get( 'img_resize_width', 0 ) );
		$height = absint( Store::get( 'img_resize_height', 0 ) );
		if ( $width <= 0 || $height <= 0 ) {
			return $metadata;
		}
		// The resize replaces the original, so the backup (when requested) has to exist first.
		if ( Store::on( 'img_backup_original' ) && ! Store::backup_original( (int) $attachment_id ) ) {
			return $metadata;
		}
		$file = get_attached_file( $attachment_id );
		if ( $file && Compressor::resize_file( $file, $width, $height ) ) {
			clearstatcache( true, $file );
			// The metadata was generated BEFORE the resize: without this the library would report the old dimensions.
			$dims = wp_getimagesize( $file );
			if ( is_array( $dims ) ) {
				$metadata['width']  = (int) $dims[0];
				$metadata['height'] = (int) $dims[1];
			}
			if ( is_array( $metadata ) && isset( $metadata['filesize'] ) ) {
				$metadata['filesize'] = (int) filesize( $file );
			}
		}
		return $metadata;
	}

	/**
	 * Brings the stored "filesize" values (WordPress 6.0+) in line with the files after re-encoding.
	 *
	 * @param array|null $metadata Metadata from the upload filter; when null it is loaded and saved here.
	 */
	public static function sync_filesizes( int $attachment_id, ?array $metadata = null ): ?array {
		$persist  = null === $metadata;
		$metadata = $persist ? wp_get_attachment_metadata( $attachment_id ) : $metadata;
		$file     = get_attached_file( $attachment_id );
		if ( ! is_array( $metadata ) || ! $file || ! file_exists( $file ) ) {
			return is_array( $metadata ) ? $metadata : null;
		}
		clearstatcache();
		$changed = false;
		if ( isset( $metadata['filesize'] ) && (int) $metadata['filesize'] !== (int) filesize( $file ) ) {
			$metadata['filesize'] = (int) filesize( $file );
			$changed              = true;
		}
		$dir = trailingslashit( dirname( $file ) );
		foreach ( (array) ( $metadata['sizes'] ?? [] ) as $name => $data ) {
			if ( isset( $data['filesize'], $data['file'] ) && is_file( $dir . $data['file'] ) && (int) $data['filesize'] !== (int) filesize( $dir . $data['file'] ) ) {
				$metadata['sizes'][ $name ]['filesize'] = (int) filesize( $dir . $data['file'] );
				$changed                                = true;
			}
		}
		if ( $persist && $changed ) {
			wp_update_attachment_metadata( $attachment_id, $metadata );
		}
		return $metadata;
	}

	public static function optimize_on_upload( $metadata, $attachment_id ) {
		if ( self::$suspended ) {
			return $metadata;
		}
		$id = (int) $attachment_id;
		/**
		 * Compressing every size plus WebP/AVIF inside the upload request can exceed max_execution_time on large
		 * photos, so by default the work is queued and done by WP-Cron. Return false to compress synchronously.
		 */
		if ( ! ( defined( 'WP_CLI' ) && WP_CLI ) && apply_filters( 'lumen_img_async_upload', true, $id ) ) {
			self::queue_upload( $id );
			return $metadata;
		}
		self::optimize_attachment( $id );
		return is_array( $metadata ) ? (array) self::sync_filesizes( $id, $metadata ) : $metadata;
	}

	private static function queue_upload( int $attachment_id ): void {
		$pending   = (array) get_option( self::PENDING, [] );
		$pending[] = $attachment_id;
		update_option( self::PENDING, array_values( array_unique( array_map( 'intval', $pending ) ) ), false );
		if ( ! wp_next_scheduled( 'lumen_img_tick' ) ) {
			wp_schedule_single_event( time() + 5, 'lumen_img_tick' );
		}
	}

	/* ---------- Shared compression ---------- */

	/** Compresses every retained size of a single attachment and records the result. Shared by upload and the queue. */
	public static function optimize_attachment( int $attachment_id ): void {
		if ( ! Compressor::is_available() ) {
			return;
		}
		$level = Store::mode();
		$strip = Store::on( 'img_remove_metadata' );

		// Backups are only a promise when they exist: if the user asked for one and it cannot be made, the file is left untouched.
		if ( Store::on( 'img_backup_original' ) && ! Store::backup_original( $attachment_id ) ) {
			return;
		}

		$allowed = Store::allowed_sizes();
		$before  = 0;
		$after   = 0;
		$nextgen = Store::on( 'img_nextgen_enabled' );

		$file = get_attached_file( $attachment_id );
		if ( $file && Store::on( 'img_optimize_originals' ) && file_exists( $file ) ) {
			$result = Compressor::compress_file( $file, $level, $strip );
			if ( ! is_wp_error( $result ) ) {
				$before += $result['before'];
				$after  += $result['after'];
			}
			if ( $nextgen ) {
				self::generate_nextgen_for( $file );
			}
		}

		$metadata = wp_get_attachment_metadata( $attachment_id );
		if ( $file && ! empty( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ) {
			$base_dir = trailingslashit( dirname( $file ) );
			foreach ( $metadata['sizes'] as $size_name => $size_data ) {
				if ( is_array( $allowed ) && ! in_array( $size_name, $allowed, true ) ) {
					continue;
				}
				if ( empty( $size_data['file'] ) ) {
					continue;
				}
				$size_path = $base_dir . $size_data['file'];
				$result    = Compressor::compress_file( $size_path, $level, $strip );
				if ( ! is_wp_error( $result ) ) {
					$before += $result['before'];
					$after  += $result['after'];
				}
				if ( $nextgen ) {
					self::generate_nextgen_for( $size_path );
				}
			}
		}

		update_post_meta( $attachment_id, Store::STATS_META, [ 'level' => $level, 'before' => $before, 'after' => $after, 'optimized_at' => time() ] );
		update_post_meta( $attachment_id, Store::LEVEL_META, Store::fingerprint() );

		if ( $before > $after ) {
			Store::add_savings( $before - $after );
		}
	}

	private static function generate_nextgen_for( string $path ): void {
		$format = Store::get( 'img_nextgen_format', 'webp' );
		if ( $format === 'webp' || $format === 'both' ) {
			Compressor::generate_webp( $path );
		}
		// has_avif() runs one cheap trial encode per day (cached); this avoids a doomed attempt per file
		// on servers whose Imagick build only reads AVIF, and per-file GD calls when GD lacks it too.
		if ( ( $format === 'avif' || $format === 'both' ) && Compressor::has_avif() ) {
			Compressor::generate_avif( $path );
		}
	}

	/* ---------- Attachment ID sets ---------- */

	/** @return int[] never processed, or processed with settings (mode, per-format quality, lossless, metadata) that no longer match the current ones */
	public static function get_unoptimized_attachment_ids(): array {
		global $wpdb;
		$fingerprint = Store::fingerprint();
		$ids         = $wpdb->get_col( $wpdb->prepare(
			"SELECT p.ID FROM {$wpdb->posts} p
			LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
			LEFT JOIN {$wpdb->postmeta} l ON l.post_id = p.ID AND l.meta_key = %s
			WHERE p.post_type = 'attachment' AND p.post_mime_type LIKE %s
			AND ( m.meta_id IS NULL OR l.meta_value IS NULL OR l.meta_value != %s )",
			Store::STATS_META, Store::LEVEL_META, 'image/%', $fingerprint
		) ); // phpcs:ignore WordPress.DB
		return array_map( 'intval', $ids );
	}

	/** Same set as get_unoptimized_attachment_ids(), but only counted: no ID list is loaded into memory. */
	public static function count_unoptimized_attachments(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(p.ID) FROM {$wpdb->posts} p
			LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
			LEFT JOIN {$wpdb->postmeta} l ON l.post_id = p.ID AND l.meta_key = %s
			WHERE p.post_type = 'attachment' AND p.post_mime_type LIKE %s
			AND ( m.meta_id IS NULL OR l.meta_value IS NULL OR l.meta_value != %s )",
			Store::STATS_META, Store::LEVEL_META, 'image/%', Store::fingerprint()
		) ); // phpcs:ignore WordPress.DB
	}

	/** @return int[] every image attachment, optimized or not */
	public static function get_all_image_attachment_ids(): array {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type LIKE %s", 'image/%' ) ); // phpcs:ignore WordPress.DB
		return array_map( 'intval', $ids );
	}

	/* ---------- AJAX ---------- */

	private function guard(): void {
		check_ajax_referer( 'lumen_admin', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( 'You do not have permission to do this.', 'piv-all-in-one-optimizer-speed' ) ], 403 );
		}
	}

	public function ajax_optimize(): void {
		$this->guard();
		if ( ! Compressor::is_available() ) {
			wp_send_json_error( [ 'message' => __( 'No local image library (GD or Imagick) is available on this server.', 'piv-all-in-one-optimizer-speed' ) ] );
		}
		if ( get_option( self::JOB ) ) {
			wp_send_json_error( [ 'message' => __( 'An image optimization process is already running.', 'piv-all-in-one-optimizer-speed' ) ] );
		}
		$ids = self::get_unoptimized_attachment_ids();
		if ( ! $ids ) {
			wp_send_json_error( [ 'message' => __( 'Every image is already optimized.', 'piv-all-in-one-optimizer-speed' ) ] );
		}
		self::start( 'optimize', $ids );
		wp_send_json_success( [ 'message' => __( 'Image optimization started.', 'piv-all-in-one-optimizer-speed' ), 'status' => self::status() ] );
	}

	public function ajax_reoptimize(): void {
		$this->guard();
		if ( ! Compressor::is_available() ) {
			wp_send_json_error( [ 'message' => __( 'No local image library (GD or Imagick) is available on this server.', 'piv-all-in-one-optimizer-speed' ) ] );
		}
		if ( get_option( self::JOB ) ) {
			wp_send_json_error( [ 'message' => __( 'An image optimization process is already running.', 'piv-all-in-one-optimizer-speed' ) ] );
		}
		$ids = self::get_all_image_attachment_ids();
		if ( ! $ids ) {
			wp_send_json_error( [ 'message' => __( 'No images were found in the Media Library.', 'piv-all-in-one-optimizer-speed' ) ] );
		}
		self::start( 'reoptimize', $ids );
		wp_send_json_success( [ 'message' => __( 'Re-optimizing every image with the current settings.', 'piv-all-in-one-optimizer-speed' ), 'status' => self::status() ] );
	}

	public function ajax_restore(): void {
		$this->guard();
		if ( get_option( self::JOB ) ) {
			wp_send_json_error( [ 'message' => __( 'An image optimization process is already running.', 'piv-all-in-one-optimizer-speed' ) ] );
		}
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s", Store::BACKUP_META ) ); // phpcs:ignore WordPress.DB
		if ( ! $ids ) {
			wp_send_json_error( [ 'message' => __( 'No backed-up originals were found to restore.', 'piv-all-in-one-optimizer-speed' ) ] );
		}
		self::start( 'restore', array_map( 'intval', $ids ) );
		wp_send_json_success( [ 'message' => __( 'Restoring original images in the background.', 'piv-all-in-one-optimizer-speed' ), 'status' => self::status() ] );
	}

	public function ajax_cancel(): void {
		$this->guard();
		delete_option( self::JOB );
		delete_option( self::IDS );
		wp_clear_scheduled_hook( 'lumen_img_tick' );
		wp_send_json_success( [ 'message' => __( 'Image optimization cancelled.', 'piv-all-in-one-optimizer-speed' ), 'status' => self::status() ] );
	}

	public function ajax_status(): void {
		$this->guard();
		if ( get_option( self::JOB ) ) {
			self::tick(); // while the page is open, nudge the queue without waiting for WP-Cron
		}
		wp_send_json_success( [ 'status' => self::status() ] );
	}

	/* ---------- Queue (WP-Cron, no loopback requests) ---------- */

	private static function start( string $mode, array $ids ): void {
		// The ID list is stored once; the job option only holds a small cursor (it is rewritten after every image).
		update_option( self::IDS, array_values( array_map( 'intval', $ids ) ), false );
		update_option( self::JOB, [ 'mode' => $mode, 'total' => count( $ids ), 'index' => 0, 'started' => time() ], false );
		if ( ! wp_next_scheduled( 'lumen_img_tick' ) ) {
			wp_schedule_single_event( time() + 2, 'lumen_img_tick' );
		}
	}

	public static function status(): array {
		$job = get_option( self::JOB );
		return [
			'running' => is_array( $job ),
			'done'    => is_array( $job ) ? (int) $job['index'] : 0,
			'total'   => is_array( $job ) ? (int) ( $job['total'] ?? 0 ) : 0,
		];
	}

	public static function tick(): void {
		$job = get_option( self::JOB );
		if ( ! is_array( $job ) && ! get_option( self::PENDING ) ) {
			return;
		}
		// The lock is taken BEFORE any state is read, and refreshed after every image, so a slow AVIF encode
		// cannot let a second tick start the same work in parallel.
		if ( ! \Lumen\Support\Lock::acquire( 'img', 300 ) ) {
			return;
		}
		$more = false;
		try {
			$deadline = microtime( true ) + 8;
			$more     = self::run_pending( $deadline );
			$job      = get_option( self::JOB );
			if ( is_array( $job ) ) {
				$more = self::run_job( $job, $deadline ) || $more;
			}
		} finally {
			\Lumen\Support\Lock::release( 'img' );
		}
		if ( $more && ! wp_next_scheduled( 'lumen_img_tick' ) ) {
			wp_schedule_single_event( time() + 2, 'lumen_img_tick' );
		}
		if ( ! $more ) {
			wp_clear_scheduled_hook( 'lumen_img_tick' );
		}
	}

	/** @return bool True when uploaded images are still waiting. */
	private static function run_pending( float $deadline ): bool {
		while ( microtime( true ) < $deadline ) {
			$pending = (array) get_option( self::PENDING, [] );
			if ( ! $pending ) {
				break;
			}
			$id = (int) array_shift( $pending );
			// Shrink the queue BEFORE processing: an image that kills PHP must not be retried forever.
			if ( $pending ) {
				update_option( self::PENDING, array_values( $pending ), false );
			} else {
				delete_option( self::PENDING );
			}
			if ( $id > 0 && wp_attachment_is_image( $id ) ) {
				self::optimize_attachment( $id );
				self::sync_filesizes( $id );
			}
			\Lumen\Support\Lock::touch( 'img' );
		}
		return (bool) get_option( self::PENDING );
	}

	/** @return bool True when the bulk job has more items. */
	private static function run_job( array $job, float $deadline ): bool {
		$ids = (array) get_option( self::IDS, [] );
		while ( microtime( true ) < $deadline && isset( $ids[ $job['index'] ] ) ) {
			$id = (int) $ids[ $job['index'] ];
			// Advance the cursor BEFORE processing: if this image kills PHP (memory/time limit), the next
			// tick continues with the following image instead of retrying the same one forever.
			++$job['index'];
			update_option( self::JOB, $job, false );
			if ( $id > 0 ) {
				if ( $job['mode'] === 'restore' ) {
					Store::restore_original( $id );
				} else {
					if ( $job['mode'] === 'reoptimize' ) {
						// Start again from the untouched original: re-encoding an already lossy file repeatedly loses quality.
						// Without a backup there is no original to return to, so an already optimized file is skipped.
						if ( ! get_post_meta( $id, Store::BACKUP_META, true ) && get_post_meta( $id, Store::STATS_META, true ) ) {
							\Lumen\Support\Lock::touch( 'img' );
							continue;
						}
						Store::restore_original( $id );
					}
					self::optimize_attachment( $id );
					self::sync_filesizes( $id );
				}
			}
			\Lumen\Support\Lock::touch( 'img' );
		}
		if ( ! isset( $ids[ $job['index'] ] ) ) {
			delete_option( self::JOB );
			delete_option( self::IDS );
			return false;
		}
		return true;
	}
}
