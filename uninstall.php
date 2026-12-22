<?php
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

( static function (): void {
	$uninstall_site_data = static function (): void {
		delete_option( 'lumen_settings' );
		delete_option( 'lumen_db_job' );
		delete_option( 'lumen_cf_purge_error' );
		delete_option( 'lumen_db_last' );
		delete_option( 'lumen_dim_cache' );
		delete_option( 'lumen_cache_secret' );
		delete_option( 'lumen_db_version' );
		wp_clear_scheduled_hook( 'lumen_beacon_cleanup' );
		wp_clear_scheduled_hook( 'lumen_rucss_cleanup' );
		wp_clear_scheduled_hook( 'lumen_ccss_cleanup' );
		wp_clear_scheduled_hook( 'lumen_preload_tick' );
		wp_clear_scheduled_hook( 'lumen_preload_discover' );
		delete_option( 'lumen_preload_state' );
		delete_option( 'lumen_preload_db' );
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS `' . esc_sql( $wpdb->prefix . 'lumen_beacon' ) . '`' ); // phpcs:ignore WordPress.DB
		$wpdb->query( 'DROP TABLE IF EXISTS `' . esc_sql( $wpdb->prefix . 'lumen_preload' ) . '`' ); // phpcs:ignore WordPress.DB
		wp_clear_scheduled_hook( 'lumen_db_tick' );
		wp_clear_scheduled_hook( 'lumen_db_scheduled' );
		wp_clear_scheduled_hook( 'lumen_cache_expire' );
		wp_clear_scheduled_hook( 'lumen_cache_trash' );
		wp_clear_scheduled_hook( 'lumen_purge_queue_run' );
		delete_option( 'lumen_purge_queue' );
		wp_clear_scheduled_hook( 'lumen_asset_gc' );
		wp_unschedule_hook( 'lumen_gf_fetch' );
		wp_clear_scheduled_hook( 'lumen_img_tick' );
		delete_option( 'lumen_img_job' );
		delete_option( 'lumen_img_job_ids' );
		delete_option( 'lumen_backup_migrated' );
		delete_option( 'lumen_dropin_ver' );
		delete_option( 'lumen_cache_token' );
		delete_option( 'lumen_dyn_token' );
		delete_option( 'lumen_img_pending' );
		delete_option( 'lumen_asset_gc' );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'lumen_lock_' ) . '%' ) ); // phpcs:ignore WordPress.DB
		delete_option( 'lumen_img_totals' );
		delete_option( 'lumen_settings_backup' );

		// Transients of this plugin (Google Fonts, RUCSS failures, image-format probes, warm-up stats, ...).
		foreach ( [ '_transient_lumen_', '_transient_timeout_lumen_', '_site_transient_lumen_', '_site_transient_timeout_lumen_' ] as $aioo_prefix ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $aioo_prefix ) . '%' ) ); // phpcs:ignore WordPress.DB
		}

		// Per-attachment metadata left behind by image optimization; otherwise it never gets cleaned up.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		$wpdb->delete( $wpdb->postmeta, [ 'meta_key' => '_lumen_img_stats' ] );
		$wpdb->delete( $wpdb->postmeta, [ 'meta_key' => '_lumen_img_level' ] );
		// Per-page switches set in the editor ("don't cache" / "don't optimize").
		$wpdb->delete( $wpdb->postmeta, [ 'meta_key' => '_lumen_no_cache' ] );
		$wpdb->delete( $wpdb->postmeta, [ 'meta_key' => '_lumen_no_optimize' ] );
		// The backed-up ORIGINAL images (uploads/piv-all-in-one-optimizer-speed/backups-*) and the post meta that points to them are user data:
		// they are kept unless the site owner opts in with define( 'PIV_DELETE_BACKUPS_ON_UNINSTALL', true ).
		if ( defined( 'PIV_DELETE_BACKUPS_ON_UNINSTALL' ) && PIV_DELETE_BACKUPS_ON_UNINSTALL ) {
			$wpdb->delete( $wpdb->postmeta, [ 'meta_key' => '_lumen_img_backup' ] );
			// The folder token and its protection flag go with the backups; when backups are kept the token is kept too, so a reinstall finds them again.
			delete_option( 'lumen_backup_token' );
			delete_option( 'lumen_backup_protected' );
			$aioo_uploads = wp_upload_dir( null, false );
			foreach ( (array) glob( trailingslashit( (string) $aioo_uploads['basedir'] ) . 'piv-all-in-one-optimizer-speed/backups-*', GLOB_ONLYDIR ) as $aioo_backups ) {
				$aioo_it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $aioo_backups, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
				foreach ( $aioo_it as $aioo_f ) {
					$aioo_f->isDir() ? @rmdir( $aioo_f->getPathname() ) : wp_delete_file( $aioo_f->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
				}
				@rmdir( $aioo_backups ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
			}
		}
		// phpcs:enable

		$aioo_uploads = wp_upload_dir( null, false );
		$aioo_dir     = trailingslashit( (string) $aioo_uploads['basedir'] ) . 'piv-all-in-one-optimizer-speed';
		if ( is_dir( $aioo_dir ) ) {
			$aioo_iterator = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $aioo_dir, FilesystemIterator::SKIP_DOTS ),
				RecursiveIteratorIterator::CHILD_FIRST
			);
			$aioo_keep_backups = ! ( defined( 'PIV_DELETE_BACKUPS_ON_UNINSTALL' ) && PIV_DELETE_BACKUPS_ON_UNINSTALL );
			foreach ( $aioo_iterator as $aioo_file ) {
				// Original-image backups are user data: skipped unless the owner opted in (handled above).
				if ( $aioo_keep_backups && strpos( str_replace( '\\', '/', $aioo_file->getPathname() ), '/' . 'piv-all-in-one-optimizer-speed/backups-' ) !== false ) {
					continue;
				}
				if ( $aioo_file->isDir() ) {
					@rmdir( $aioo_file->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Uninstall removes plugin-owned cache directories without prompting for filesystem credentials.
				} else {
					wp_delete_file( $aioo_file->getPathname() );
				}
			}
			@rmdir( $aioo_dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Uninstall removes a plugin-owned cache directory without prompting for filesystem credentials.
		}
	};

	// Atomic replacement (temp file + rename) so an interrupted uninstall cannot corrupt wp-config.php / .htaccess.
	$aioo_write = static function ( string $file, string $content ): bool {
		$real = realpath( $file ) ?: $file;
		$dir  = dirname( $real );
		$same = ! function_exists( 'posix_geteuid' ) || @fileowner( $real ) === posix_geteuid(); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( $same && is_dir( $dir ) && is_writable( $dir ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable
			$tmp = @tempnam( $dir, '.piv-' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions.file_system_operations_tempnam
			if ( $tmp ) {
				if ( @file_put_contents( $tmp, $content, LOCK_EX ) === strlen( $content ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
					$perms = @fileperms( $real ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
					@chmod( $tmp, $perms ? ( $perms & 0777 ) : 0644 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions.chmod_chmod,WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restores the original file mode after an atomic replace.
					if ( @rename( $tmp, $real ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions.rename_rename
						return true;
					}
				}
				@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
		return @file_put_contents( $real, $content, LOCK_EX ) !== false; // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	};

	$uninstall_plugin = static function () use ( $uninstall_site_data, $aioo_write ): void {
		// The page cache drop-in and WP_CACHE constant are removed only if this plugin added them.
		$aioo_dropin = WP_CONTENT_DIR . '/advanced-cache.php';
		if ( is_file( $aioo_dropin ) && strpos( (string) file_get_contents( $aioo_dropin ), 'LUMEN_CACHE_DROPIN' ) !== false ) {
			wp_delete_file( $aioo_dropin );
		}
		foreach ( [ ABSPATH . 'wp-config.php', dirname( ABSPATH ) . '/wp-config.php' ] as $aioo_config ) {
			if ( is_file( $aioo_config ) && is_writable( $aioo_config ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- The config file must be writable before removing the plugin's own marker.
				$aioo_source = (string) file_get_contents( $aioo_config );
				$aioo_clean  = preg_replace( '#^define\(\s*\'WP_CACHE\',\s*true\s*\);\s*//\s*Added by (?:PIV All-in-One Optimizer|Lumen Speed)\r?\n#m', '', $aioo_source );
				if ( $aioo_clean !== null && $aioo_clean !== $aioo_source && str_starts_with( ltrim( $aioo_clean ), '<?php' ) ) {
					$aioo_write( $aioo_config, $aioo_clean );
				}
				break;
			}
		}

		// Browser caching rules written to .htaccess (normally already removed on deactivation).
		if ( ! function_exists( 'get_home_path' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$aioo_htaccess = trailingslashit( get_home_path() ) . '.htaccess';
		if ( is_file( $aioo_htaccess ) && is_writable( $aioo_htaccess ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- The file must be writable before removing the plugin's own block.
			$aioo_source = (string) file_get_contents( $aioo_htaccess );
			$aioo_clean  = preg_replace( '/\R?# BEGIN PIV All-in-One Optimizer Browser Cache\R.*?# END PIV All-in-One Optimizer Browser Cache\R?/s', "\n", $aioo_source );
			if ( $aioo_clean !== null && $aioo_clean !== $aioo_source ) {
				$aioo_write( $aioo_htaccess, $aioo_clean );
			}
		}

		foreach ( (array) glob( WP_CONTENT_DIR . '/cache/lumen-pages*', GLOB_ONLYDIR ) as $aioo_pages ) {
			$aioo_iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $aioo_pages, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
			foreach ( $aioo_iterator as $aioo_file ) {
				if ( $aioo_file->isDir() ) {
					@rmdir( $aioo_file->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Uninstall removes plugin-owned cache directories without prompting for filesystem credentials.
				} else {
					wp_delete_file( $aioo_file->getPathname() );
				}
			}
			@rmdir( $aioo_pages ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Uninstall removes a plugin-owned cache directory without prompting for filesystem credentials.
		}

		if ( is_multisite() ) {
			foreach ( get_sites( [ 'fields' => 'ids' ] ) as $aioo_site_id ) {
				switch_to_blog( $aioo_site_id );
				$uninstall_site_data();
				restore_current_blog();
			}
		} else {
			$uninstall_site_data();
		}
	};

	$uninstall_plugin();
})();
