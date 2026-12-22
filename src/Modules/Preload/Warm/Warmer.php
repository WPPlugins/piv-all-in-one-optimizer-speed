<?php
namespace Lumen\Modules\Preload\Warm;

use Lumen\Support\Options;

defined( 'ABSPATH' ) || exit;

// The warm-up queue uses direct table updates so a worker sees current queue state.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * Cache warm-up: fills the host cache (for example, LiteSpeed) and the plugin own caches by visiting pages from the sitemap.
 */
final class Warmer {

	public function boot(): void {
		add_filter( 'cron_schedules', static function ( $schedules ) {
			$schedules['lumen_minute'] = [ 'interval' => 60, 'display' => __( 'Every minute', 'piv-all-in-one-optimizer-speed' ) ];
			return $schedules;
		} );
		add_action( Runner::TICK, [ Runner::class, 'tick' ] );
		add_action( Runner::DISCOVER, [ Runner::class, 'discover' ] );
		add_action( 'lumen_settings_saved', [ $this, 'on_settings' ], 10, 3 );

		if ( is_admin() && wp_doing_ajax() ) {
			add_action( 'wp_ajax_lumen_preload', [ $this, 'ajax' ] );
		}
		if ( ! Options::is_on( 'preload', 'manual_preload' ) ) {
			return;
		}
		add_action( 'init', [ Queue::class, 'maybe_install' ], 1 );
		add_action( 'init', [ $this, 'ensure_schedule' ] );
		add_action( 'save_post', [ $this, 'on_save' ], 10, 2 );
		add_action( 'lumen_cache_url_purged', [ $this, 'requeue' ] );
		foreach ( [ 'litespeed_purged_all', 'after_rocket_clean_domain', 'lumen_preload_restart' ] as $hook ) {
			add_action( $hook, [ $this, 'restart' ] );
		}
	}

	public function ensure_schedule(): void {
		$state = get_option( Queue::STATE, [] );
		if ( is_array( $state ) && ( $state['status'] ?? '' ) === 'running' && ! wp_next_scheduled( Runner::TICK ) ) {
			Runner::resume();
		}
	}

	/** At most once per minute: purging the host cache often fires several events in a row. */
	public function restart(): void {
		if ( get_transient( 'lumen_preload_restart' ) ) {
			return;
		}
		set_transient( 'lumen_preload_restart', 1, MINUTE_IN_SECONDS );
		Runner::start();
	}

	/** An updated post is warmed again. */
	public function on_save( $post_id, $post ): void {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) || ! $post || $post->post_status !== 'publish' || ! is_post_type_viewable( $post->post_type ) ) {
			return;
		}
		$url = Discovery::normalize( (string) get_permalink( $post_id ) );
		if ( $url === '' ) {
			return;
		}
		global $wpdb;
		Queue::add( [ $url ] );
		$wpdb->update( Queue::table(), [ 'status' => 'pending', 'attempts' => 0 ], [ 'url_hash' => md5( $url ) ] );
		Runner::resume();
	}

	/** A URL whose cache was purged is warmed again. */
	public function requeue( $url ): void {
		$url = Discovery::normalize( (string) $url );
		if ( $url === '' ) {
			return;
		}
		global $wpdb;
		Queue::add( [ $url ] );
		$wpdb->update( Queue::table(), [ 'status' => 'pending', 'attempts' => 0 ], [ 'url_hash' => md5( $url ) ] );
		Runner::resume();
	}

	public function on_settings( $tab, $new, $old ): void {
		if ( $tab !== 'preload' ) {
			return;
		}
		$was = ! empty( $old['manual_preload'] );
		$now = ! empty( $new['manual_preload'] );
		if ( $now && ( ! $was || ( $old['preload_excluded_uri'] ?? [] ) !== ( $new['preload_excluded_uri'] ?? [] ) ) ) {
			Runner::start();
		} elseif ( ! $now && $was ) {
			Runner::stop();
		}
	}

	public function ajax(): void {
		check_ajax_referer( 'lumen_admin', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( 'You do not have permission to do this.', 'piv-all-in-one-optimizer-speed' ) ], 403 );
		}
		$op = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : 'status';

		if ( $op === 'start' ) {
			if ( ! Options::is_on( 'preload', 'manual_preload' ) ) {
				wp_send_json_error( [ 'message' => __( 'Enable warm-up first and save the changes.', 'piv-all-in-one-optimizer-speed' ) ] );
			}
			Runner::start();
		} elseif ( $op === 'clear' ) {
			Runner::stop();
		}
		wp_send_json_success( [ 'status' => Queue::status() ] );
	}
}
