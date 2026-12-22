<?php
/**
 * Fail-safe wrappers around preg_replace / preg_replace_callback.
 *
 * Native preg_* functions return NULL on PCRE errors (JIT stack limit,
 * backtrack limit, bad UTF-8). Casting that NULL to string silently turns a
 * whole HTML document into '' – the wrapper below returns the ORIGINAL subject
 * instead, so a single failing stage only skips its own transformation.
 *
 * @package PIV_All_In_One_Optimizer
 */

namespace Lumen\Support;

defined( 'ABSPATH' ) || exit;

final class Rx {

	/** @var int Number of PCRE failures seen during the current request. */
	public static $failures = 0;

	/** @var string Last failure description (for debug headers / logs). */
	public static $last = '';

	/**
	 * preg_replace() that never returns NULL.
	 *
	 * @param string|array $pattern     Pattern(s).
	 * @param string|array $replacement Replacement(s).
	 * @param string       $subject     Subject.
	 * @param int          $limit       Max replacements per pattern.
	 */
	public static function replace( $pattern, $replacement, $subject, int $limit = -1 ): string {
		$subject = (string) $subject;
		$out     = preg_replace( $pattern, $replacement, $subject, $limit );
		if ( null === $out ) {
			self::fail( $pattern );
			return $subject;
		}
		return (string) $out;
	}

	/**
	 * preg_replace_callback() that never returns NULL.
	 *
	 * @param string|array $pattern  Pattern(s).
	 * @param callable     $callback Callback.
	 * @param string       $subject  Subject.
	 * @param int          $limit    Max replacements per pattern.
	 */
	public static function callback( $pattern, $callback, $subject, int $limit = -1 ): string {
		$subject = (string) $subject;
		$out     = preg_replace_callback( $pattern, $callback, $subject, $limit );
		if ( null === $out ) {
			self::fail( $pattern );
			return $subject;
		}
		return (string) $out;
	}

	/**
	 * Record a PCRE failure.
	 *
	 * @param string|array $pattern Pattern that failed.
	 */
	private static function fail( $pattern ): void {
		++self::$failures;
		$p          = is_array( $pattern ) ? (string) reset( $pattern ) : (string) $pattern;
		self::$last = preg_last_error_msg() . ' in ' . substr( $p, 0, 70 );
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG && defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
			error_log( '[All-in-One Optimizer] PCRE failure (stage skipped): ' . self::$last ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}
}
