<?php
namespace Lumen\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Switch for code paths that use the WordPress HTML API (WP_HTML_Tag_Processor) instead of regular expressions.
 * Return false from the `lumen_use_html_api` filter to fall back to the regular-expression paths.
 */
final class Tags {

	public static function available(): bool {
		return class_exists( '\WP_HTML_Tag_Processor' ) && (bool) apply_filters( 'lumen_use_html_api', true );
	}
}
