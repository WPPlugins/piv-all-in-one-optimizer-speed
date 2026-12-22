<?php
/**
 * Brute-force protection: temporarily blocks an IP address after too many failed logins.
 *
 * @package PIV_All_In_One_Optimizer
 */

namespace Lumen\Modules\General;

use Lumen\Support\Options;
use Lumen\Support\Request;

defined( 'ABSPATH' ) || exit;

final class LoginGuard {

	public function boot(): void {
		if ( ! Options::is_on( 'general', 'login_limit_enabled' ) || ( defined( 'LUMEN_LOGIN_LIMIT_DISABLE' ) && LUMEN_LOGIN_LIMIT_DISABLE ) ) {
			return;
		}
		add_filter( 'authenticate', [ $this, 'check' ], 1, 2 );
		// Core's own callbacks (priority 20/30) ignore an earlier WP_Error and would still accept a correct password.
		// A late callback turns the result into the lock error whatever they returned.
		add_filter( 'authenticate', [ $this, 'check' ], 100, 2 );
		add_action( 'wp_login_failed', [ $this, 'failed' ] );
		add_action( 'wp_login', [ $this, 'success' ] );
	}

	private function key(): string {
		$ip = Request::ip();
		return $ip === '' ? '' : 'lumen_ll_' . substr( md5( $ip . wp_salt( 'auth' ) ), 0, 20 );
	}

	private function attempts(): int {
		return max( 1, (int) Options::get( 'general', 'login_limit_attempts', 5 ) );
	}

	private function minutes(): int {
		return max( 1, (int) Options::get( 'general', 'login_limit_minutes', 15 ) );
	}

	/**
	 * IPs that are never limited: the LUMEN_LOGIN_WHITELIST constant (array or comma-separated string)
	 * plus the lumen_login_whitelist filter. Exact addresses only.
	 */
	private function whitelisted(): bool {
		$ip = Request::ip();
		if ( $ip === '' ) {
			return false;
		}
		$list = defined( 'LUMEN_LOGIN_WHITELIST' ) ? LUMEN_LOGIN_WHITELIST : [];
		if ( is_string( $list ) ) {
			$list = explode( ',', $list );
		}
		$list = (array) apply_filters( 'lumen_login_whitelist', array_map( 'trim', (array) $list ) );
		return in_array( $ip, $list, true );
	}

	private function count(): int {
		$key = $this->key();
		if ( wp_using_ext_object_cache() ) {
			return (int) wp_cache_get( $key, 'lumen_login' );
		}
		return (int) get_transient( $key );
	}

	/** Adds one failure. With a persistent object cache the increment is atomic, so parallel attempts are all counted. */
	private function bump(): int {
		$key = $this->key();
		$ttl = $this->minutes() * MINUTE_IN_SECONDS;
		if ( wp_using_ext_object_cache() ) {
			wp_cache_add( $key, 0, 'lumen_login', $ttl );
			$n = wp_cache_incr( $key, 1, 'lumen_login' );
			return false === $n ? 1 : (int) $n;
		}
		$n = (int) get_transient( $key ) + 1;
		set_transient( $key, $n, $ttl );
		return $n;
	}

	/**
	 * @param mixed  $user     Result of earlier authentication filters.
	 * @param string $username Submitted user name.
	 * @return mixed
	 */
	public function check( $user, $username = '' ) {
		$key = $this->key();
		if ( $key === '' || (string) $username === '' || $this->whitelisted() ) {
			return $user; // an empty form submit is not an attempt
		}
		if ( $this->count() >= $this->attempts() ) {
			return new \WP_Error(
				'lumen_login_locked',
				sprintf(
					/* translators: %d: minutes */
					__( 'Too many failed login attempts. Try again in %d minutes.', 'piv-all-in-one-optimizer-speed' ),
					$this->minutes()
				)
			);
		}
		return $user;
	}

	/** @param string $username Submitted user name. */
	public function failed( $username = '' ): void {
		if ( $this->key() === '' || $this->whitelisted() ) {
			return;
		}
		$n = $this->bump();
		if ( $n === $this->attempts() ) {
			/**
			 * Fires once when an IP reaches the failed-login limit and becomes blocked.
			 *
			 * @param string $ip       Client IP.
			 * @param string $username User name from the last failed attempt.
			 * @param int    $minutes  Block length in minutes.
			 */
			do_action( 'lumen_login_blocked', Request::ip(), (string) $username, $this->minutes() );
		}
	}

	public function success(): void {
		$key = $this->key();
		if ( $key === '' ) {
			return;
		}
		// Lower the counter by one instead of resetting it: otherwise an attacker who owns any valid account could
		// interleave a successful login between guesses and never reach the limit.
		$n = $this->count() - 1;
		if ( wp_using_ext_object_cache() ) {
			if ( $n <= 0 ) {
				wp_cache_delete( $key, 'lumen_login' );
			} else {
				wp_cache_decr( $key, 1, 'lumen_login' );
			}
			return;
		}
		if ( $n <= 0 ) {
			delete_transient( $key );
		} else {
			set_transient( $key, $n, $this->minutes() * MINUTE_IN_SECONDS );
		}
	}
}
