<?php
/**
 * Per-page overrides: a meta box in the editor that switches page caching and/or HTML optimisation off for one page.
 *
 * @package PIV_All_In_One_Optimizer
 */

namespace Lumen\Modules\General;

use Lumen\Support\Buffer;

defined( 'ABSPATH' ) || exit;

final class PageControl {

	public const META_NO_CACHE    = '_lumen_no_cache';
	public const META_NO_OPTIMIZE = '_lumen_no_optimize';

	public function boot(): void {
		if ( is_admin() ) {
			add_action( 'add_meta_boxes', [ $this, 'add_box' ] );
			add_action( 'save_post', [ $this, 'save' ], 10, 2 );
		} else {
			add_action( 'template_redirect', [ $this, 'apply' ], 1 );
		}
	}

	public function add_box(): void {
		foreach ( get_post_types( [ 'public' => true ] ) as $type ) {
			if ( 'attachment' !== $type ) {
				add_meta_box( 'lumen-page-control', __( 'All-in-One Optimizer', 'piv-all-in-one-optimizer-speed' ), [ $this, 'render' ], $type, 'side', 'low' );
			}
		}
	}

	public function render( \WP_Post $post ): void {
		wp_nonce_field( 'lumen_page_control', 'lumen_page_control_nonce' );
		printf(
			'<p><label><input type="checkbox" name="lumen_no_cache" value="1" %s /> %s</label></p>',
			checked( (bool) get_post_meta( $post->ID, self::META_NO_CACHE, true ), true, false ),
			esc_html__( 'Do not cache this page', 'piv-all-in-one-optimizer-speed' )
		);
		printf(
			'<p><label><input type="checkbox" name="lumen_no_optimize" value="1" %s /> %s</label></p>',
			checked( (bool) get_post_meta( $post->ID, self::META_NO_OPTIMIZE, true ), true, false ),
			esc_html__( 'Disable HTML optimizations on this page (minify, defer, delay JS, lazyload)', 'piv-all-in-one-optimizer-speed' )
		);
	}

	public function save( int $post_id, \WP_Post $post ): void {
		if ( ! isset( $_POST['lumen_page_control_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['lumen_page_control_nonce'] ) ), 'lumen_page_control' ) ) {
			return;
		}
		if ( wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		foreach ( [ 'lumen_no_cache' => self::META_NO_CACHE, 'lumen_no_optimize' => self::META_NO_OPTIMIZE ] as $field => $meta ) {
			if ( ! empty( $_POST[ $field ] ) ) {
				update_post_meta( $post_id, $meta, 1 );
			} else {
				delete_post_meta( $post_id, $meta );
			}
		}
	}

	/** Front end: applies the flags of the current singular page. */
	public function apply(): void {
		if ( ! is_singular() ) {
			return;
		}
		$id = (int) get_queried_object_id();
		if ( $id <= 0 ) {
			return;
		}
		if ( get_post_meta( $id, self::META_NO_CACHE, true ) && ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Standard constant honoured by page-cache plugins.
		}
		if ( get_post_meta( $id, self::META_NO_OPTIMIZE, true ) ) {
			// Drop every HTML transformation except the cache writer (priority 100), so the page can still be cached as-is.
			global $wp_filter;
			if ( isset( $wp_filter[ Buffer::HOOK ] ) && $wp_filter[ Buffer::HOOK ] instanceof \WP_Hook ) {
				foreach ( array_keys( $wp_filter[ Buffer::HOOK ]->callbacks ) as $priority ) {
					if ( 100 !== (int) $priority ) {
						remove_all_filters( Buffer::HOOK, (int) $priority );
					}
				}
			}
		}
	}
}
