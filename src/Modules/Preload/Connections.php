<?php
namespace Lumen\Modules\Preload;

use Lumen\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Preconnect and DNS prefetch in <head>.
 */
final class Connections {

	public function boot(): void {
		$preconnect = Options::get( 'preload', 'preconnect', [] );
		$dns        = Options::get( 'preload', 'dns_prefetch', [] );

		if ( is_array( $preconnect ) && $preconnect ) {
			add_action( 'wp_head', static function () use ( $preconnect ) {
				foreach ( $preconnect as $row ) {
					$url = is_array( $row ) ? (string) ( $row['url'] ?? '' ) : (string) $row;
					if ( $url === '' ) {
						continue;
					}
					$cors = ! is_array( $row ) || ! empty( $row['crossorigin'] );
					echo "<link rel='preconnect' href='" . esc_url( $url ) . "'" . ( $cors ? ' crossorigin' : '' ) . " />\n";
				}
			}, 1 );
		}
		if ( is_array( $dns ) && $dns ) {
			add_action( 'wp_head', static function () use ( $dns ) {
				foreach ( $dns as $url ) {
					if ( $url !== '' ) {
						echo "<link rel='dns-prefetch' href='" . esc_url( $url ) . "' />\n";
					}
				}
			}, 1 );
		}
	}
}
