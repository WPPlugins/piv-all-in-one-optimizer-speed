<?php
namespace Lumen\Modules\Files\Critical;

defined( 'ABSPATH' ) || exit;

/**
 * Identifies the "template" of the current request: pages that share a layout share one critical CSS.
 * Returns '' for requests that never get critical CSS (search, 404, feeds...).
 */
final class Template {

	public static function key(): string {
		$key = '';
		if ( is_front_page() ) {
			$key = 'front';
		} elseif ( is_home() ) {
			$key = 'blog';
		} elseif ( is_singular() ) {
			$id   = (int) get_queried_object_id();
			$type = (string) get_post_type( $id );
			// Pages (and anything built with a page builder) differ from one another: one entry each.
			$key = ( 'page' === $type || self::builder( $id ) ) ? 'post-' . $id : 'single-' . $type;
		} elseif ( is_category() || is_tag() || is_tax() ) {
			$object = get_queried_object();
			$key    = 'tax-' . ( $object instanceof \WP_Term ? $object->taxonomy : 'term' );
		} elseif ( is_post_type_archive() ) {
			$key = 'archive-' . (string) get_query_var( 'post_type' );
		} elseif ( is_author() ) {
			$key = 'author';
		} elseif ( is_date() ) {
			$key = 'date';
		}

		/**
		 * Lets a site choose its own grouping (for example one key per page-builder template).
		 * Return '' to disable critical CSS for the current request.
		 */
		$key = (string) apply_filters( 'lumen_critical_template_key', $key );
		$key = (string) preg_replace( '#[^a-z0-9_-]#', '', strtolower( $key ) );
		return substr( $key, 0, 80 );
	}

	/** True when the post layout is produced by a page builder (so it is unique to that post). */
	public static function builder( int $post_id ): bool {
		if ( $post_id <= 0 ) {
			return false;
		}
		return 'builder' === get_post_meta( $post_id, '_elementor_edit_mode', true )
			|| 'on' === get_post_meta( $post_id, '_et_pb_use_builder', true )
			|| '' !== (string) get_post_meta( $post_id, '_wpb_vc_js_status', true );
	}

	/** Phones and desktops see different above-the-fold content; with one shared cache file only desktop is used. */
	public static function device(): string {
		$shared = \Lumen\Cache\Config::enabled()
			&& \Lumen\Support\Options::is_on( 'cache', 'cache_mobile' )
			&& ! \Lumen\Support\Options::is_on( 'cache', 'cache_mobile_separate' );
		return $shared ? 'desktop' : \Lumen\Support\Context::device();
	}
}
