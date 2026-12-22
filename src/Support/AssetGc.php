<?php
/**
 * Garbage collection of generated static assets (minified / background CSS).
 *
 * Their file names contain a hash of the source, so every change of a source file leaves the previous
 * generation behind. A file is safe to delete only when no cached page can still reference it:
 * every use "touches" the file (Files::touch_fresh), so anything untouched for longer than the page-cache
 * lifespan (plus a safety margin) is unreferenced.
 *
 * @package PIV_All_In_One_Optimizer
 */

namespace Lumen\Support;

use Lumen\Cache\Config;
use Lumen\Modules\Files\Minify;
use Lumen\Modules\Media\ImageOptimize\BackgroundNextGen;
use Lumen\Modules\Media\LazyloadCss;

defined( 'ABSPATH' ) || exit;

final class AssetGc {

	public static function boot(): void {
		add_action( 'lumen_asset_gc', [ self::class, 'run' ] );
		add_action( 'init', static function () {
			if ( ! wp_next_scheduled( 'lumen_asset_gc' ) ) {
				wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'lumen_asset_gc' );
			}
		} );
	}

	/** @return int Number of removed files. */
	public static function run(): int {
		$life = 0;
		if ( Config::enabled() ) {
			$life = Config::lifespan_seconds();
			if ( $life <= 0 ) {
				return 0; // cached pages never expire, so any old file might still be referenced
			}
		}
		$threshold = max( $life, 7 * DAY_IN_SECONDS ) + DAY_IN_SECONDS;
		$removed   = 0;
		foreach ( [ Minify::dir(), LazyloadCss::dir(), BackgroundNextGen::dir() ] as $dir ) {
			$removed += Files::gc( (string) $dir, $threshold );
		}
		return $removed;
	}
}
