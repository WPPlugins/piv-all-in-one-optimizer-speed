<?php
/**
 * Small per-visitor rate limiter for the public endpoints.
 *
 * @package PIV_All_In_One_Optimizer
 */

namespace Lumen\Support;

defined( 'ABSPATH' ) || exit;

final class RateLimit {

	/**
	 * Counts one hit and tells whether the visitor is still within the limit.
	 *
	 * With a persistent object cache the counter lives there (no database write at all). Without one it falls
	 * back to a transient, which costs a write to wp_options per hit - so the limit is checked BEFORE any other
	 * work and a visitor over the limit costs one read only.
	 *
	 * @param string $bucket Short name of the endpoint.
	 * @param int    $limit  Hits allowed per window.
	 * @param int    $window Window in seconds.
	 */
	public static function allow( string $bucket, int $limit, int $window = 600 ): bool {
		$key = 'lumen_rl_' . sanitize_key( $bucket ) . '_' . substr( md5( Request::ip() . wp_salt( 'auth' ) ), 0, 20 );

		if ( wp_using_ext_object_cache() ) {
			wp_cache_add( $key, 0, 'lumen_rl', $window );
			$count = wp_cache_incr( $key, 1, 'lumen_rl' );
			return false === $count || (int) $count <= $limit;
		}

		$count = (int) get_transient( $key );
		if ( $count >= $limit ) {
			return false;
		}
		set_transient( $key, $count + 1, $window );
		return true;
	}

	/** Short, non-reversible id of the current visitor (used to count distinct reporters). */
	public static function visitor(): string {
		return substr( md5( Request::ip() . wp_salt( 'nonce' ) ), 0, 8 );
	}
}
