<?php
/**
 * Atomic cross-request lock stored in wp_options.
 *
 * get_transient()+set_transient() is not atomic (two requests can both see "no lock"). A unique
 * option_name plus INSERT IGNORE gives a real mutex without any extra infrastructure.
 *
 * @package PIV_All_In_One_Optimizer
 */

namespace Lumen\Support;

defined( 'ABSPATH' ) || exit;

final class Lock {

	/** Option name prefix. */
	private const PREFIX = 'lumen_lock_';

	/**
	 * @param string $name Lock name.
	 * @param int    $ttl  Seconds after which an abandoned lock may be taken over.
	 */
	public static function acquire( string $name, int $ttl = 60 ): bool {
		global $wpdb;
		$key = self::PREFIX . sanitize_key( $name );
		$now = (string) time();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		if ( 1 === (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $key, $now ) ) ) {
			return true;
		}
		$held = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $key ) );
		if ( '' !== $held && time() - (int) $held > $ttl ) {
			// Abandoned lock: compare-and-swap so only one competitor takes it over.
			return 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $now, $key, $held ) );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
		return false;
	}

	/** Extends a held lock so long-running batches are not taken over mid-way. */
	public static function touch( string $name ): void {
		global $wpdb;
		$wpdb->update( $wpdb->options, [ 'option_value' => (string) time() ], [ 'option_name' => self::PREFIX . sanitize_key( $name ) ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public static function release( string $name ): void {
		global $wpdb;
		$wpdb->delete( $wpdb->options, [ 'option_name' => self::PREFIX . sanitize_key( $name ) ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}
