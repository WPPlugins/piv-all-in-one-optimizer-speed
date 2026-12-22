<?php
namespace Lumen;

use Lumen\Support\Buffer;
use Lumen\Support\Context;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	public static function boot(): void {
		if ( defined( 'LUMEN_DISABLE' ) && LUMEN_DISABLE ) {
			return;
		}

		if ( is_admin() && get_option( 'lumen_dropin_ver' ) !== LUMEN_VERSION ) {
			// After an update the drop-in and its config are regenerated once.
			update_option( 'lumen_dropin_ver', LUMEN_VERSION, true );
			if ( Cache\Config::enabled() ) {
				Cache\Installer::sync();
			}
		}

		if ( is_admin() ) {
			( new Admin\Admin() )->register();
			( new Admin\SiteHealth() )->register();
		}

		// Login address: not affected by the emergency ?lumen_off flag (this protects access).
		( new Modules\General\LoginUrl() )->boot();
		( new Modules\General\LoginGuard() )->boot();

		// Modules that work both in the admin and on the front end.
		( new Modules\General\Core() )->boot();
		( new Modules\Database\Optimizer() )->boot();
		( new Cache\Module() )->boot();
		( new Cache\Rest() )->boot();
		( new Modules\Media\ImageOptimize\Optimizer() )->boot();
		( new Modules\Beacon\Endpoint() )->boot();
		( new Modules\Files\Critical\Endpoint() )->boot();
		Modules\Files\Rucss\Dynamic::boot_endpoint();
		( new Modules\Preload\Warm\Warmer() )->boot();
		( new Modules\General\PageControl() )->boot();
		Support\AssetGc::boot();

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'piv', Cli\Commands::class );
		}

		// Modules that change the front-end output.
		if ( ! is_admin() && ! Context::is_off() ) {
			Buffer::init();
			( new Modules\Media\GoogleFonts() )->boot();
			( new Modules\Media\ImageDimensions() )->boot();
			( new Modules\Media\Lazyload() )->boot();
			( new Modules\Media\LazyloadCss() )->boot();
			( new Modules\Files\Minify() )->boot();
			( new Modules\Files\RemoveUnusedCss() )->boot();
			( new Modules\Files\AsyncCss() )->boot();
			( new Modules\Files\Defer() )->boot();
			( new Modules\Files\DelayJs() )->boot();
			( new Modules\Beacon\Frontend() )->boot();
			( new Modules\Media\ImageOptimize\NextGen() )->boot();
			( new Modules\Media\ImageOptimize\BackgroundNextGen() )->boot();
			( new Modules\Preload\Resources() )->boot();
			( new Modules\Preload\Connections() )->boot();
			( new Modules\Preload\PreloadLinks() )->boot();
		}

		// Speculative loading configures WP core, so it works in both contexts.
		if ( ! Context::is_off() ) {
			( new Modules\Preload\Speculative() )->boot();
		}
	}

	public static function activate( bool $network_wide = false ): void {
		if ( $network_wide ) {
			// Page cache, drop-in and login URL are per-site files/options: network-wide activation would only set up the main site.
			deactivate_plugins( plugin_basename( LUMEN_FILE ), true, true );
			wp_die(
				esc_html__( 'All-in-One Optimizer cannot be network-activated. Activate it separately on each site.', 'piv-all-in-one-optimizer-speed' ),
				'',
				[ 'back_link' => true ]
			);
		}
		Modules\Database\Optimizer::sync_schedule();
		Modules\Beacon\Table::install();
		if ( Cache\Config::enabled() ) {
			Cache\Installer::sync();
		}
		if ( Cache\BrowserCache::enabled() ) {
			Cache\BrowserCache::sync();
		}
	}

	public static function deactivate(): void {
		wp_clear_scheduled_hook( 'lumen_db_tick' );
		wp_clear_scheduled_hook( 'lumen_db_scheduled' );
		wp_clear_scheduled_hook( 'lumen_beacon_cleanup' );
		wp_clear_scheduled_hook( 'lumen_rucss_cleanup' );
		wp_clear_scheduled_hook( 'lumen_ccss_cleanup' );
		wp_clear_scheduled_hook( 'lumen_preload_tick' );
		wp_clear_scheduled_hook( 'lumen_preload_discover' );
		wp_clear_scheduled_hook( 'lumen_cache_expire' );
		wp_clear_scheduled_hook( 'lumen_cache_trash' );
		wp_clear_scheduled_hook( 'lumen_purge_queue_run' );
		wp_clear_scheduled_hook( 'lumen_asset_gc' );
		wp_unschedule_hook( 'lumen_gf_fetch' );
		wp_clear_scheduled_hook( 'lumen_img_tick' );
		Cache\Installer::uninstall();
		Cache\BrowserCache::remove();
		Cache\Purge::all( false );
	}
}
