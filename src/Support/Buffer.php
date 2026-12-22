<?php
namespace Lumen\Support;

defined( 'ABSPATH' ) || exit;

/**
 * A single output buffer for all modules that change the HTML.
 * Modules hook into the `lumen_buffer` filter (order is set by priority):
 *   5 cleanup, 10 fetchpriority, 15 preload, 20 minify, 30 defer.
 */
final class Buffer {

	public const HOOK = 'lumen_buffer';

	/**
	 * WordPress 6.9+ owns the output buffer ("template enhancement output buffer"): it opens and closes it itself and
	 * hands the finished HTML to this filter. The plugin never calls ob_start(), so buffers cannot get misaligned.
	 */
	public static function init(): void {
		add_filter( 'wp_template_enhancement_output_buffer', [ self::class, 'filter' ], 10 );
	}

	/**
	 * @param mixed $html Full HTML document of the page.
	 * @return mixed
	 */
	public static function filter( $html ) {
		if ( ! is_string( $html ) || ! has_filter( self::HOOK ) || ! self::eligible() ) {
			return $html;
		}
		return self::process( $html );
	}

	public static function eligible(): bool {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || is_feed() || is_robots() || is_trackback() || is_embed() || is_customize_preview() || is_preview() ) {
			return false;
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return false;
		}
		if ( Context::is_off() || Context::is_builder() ) {
			return false;
		}
		if ( isset( $_SERVER['REQUEST_METHOD'] ) && sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) !== 'GET' ) {
			return false;
		}
		foreach ( headers_list() as $header ) {
			if ( stripos( $header, 'content-type:' ) === 0 && stripos( $header, 'text/html' ) === false ) {
				return false;
			}
		}
		return true;
	}

	/** @var string[] Human-readable list of pipeline stages that failed or were skipped during this request. */
	public static $stage_errors = array();

	public static function process( string $html ): string {
		if ( strlen( $html ) < 255 || stripos( $html, '<html' ) === false || stripos( $html, '</html>' ) === false ) {
			return $html;
		}
		// Memory guard: regex-based processing of a huge document can exhaust memory.
		$max = (int) apply_filters( 'lumen_buffer_max_bytes', 6 * 1024 * 1024 );
		if ( $max > 0 && strlen( $html ) > $max ) {
			self::$stage_errors[] = 'document too large (' . strlen( $html ) . ' bytes)';
			return $html;
		}
		try {
			$out = self::run_stages( $html );
		} catch ( \Throwable $e ) {
			self::$stage_errors[] = 'pipeline: ' . $e->getMessage();
			return $html;
		}
		if ( self::$stage_errors && ! headers_sent() && function_exists( 'current_user_can' ) && current_user_can( 'manage_options' ) ) {
			// Visible to administrators only (browser dev tools): which optimisation stages were skipped and why.
			header( 'X-Lumen-Stages: ' . substr( (string) preg_replace( '/[^\x20-\x7E]/', '?', implode( ' | ', self::$stage_errors ) ), 0, 500 ) );
		}
		return is_string( $out ) && $out !== '' ? $out : $html;
	}

	/**
	 * Runs the callbacks of the `lumen_buffer` filter one by one. A failing stage
	 * (exception, PCRE error, empty/non-string result) is skipped on its own and the
	 * document from the previous stage is kept, so the other optimisations survive.
	 */
	private static function run_stages( string $html ): string {
		global $wp_filter;
		$hook = $wp_filter[ self::HOOK ] ?? null;
		if ( ! $hook instanceof \WP_Hook ) {
			return $html;
		}
		$callbacks = $hook->callbacks;
		ksort( $callbacks, SORT_NUMERIC );
		$current = $html;
		foreach ( $callbacks as $priority => $items ) {
			foreach ( $items as $item ) {
				$fn   = $item['function'];
				$name = self::describe( $fn ) . '@' . $priority;
				$failures_before = Rx::$failures;
				try {
					$result = call_user_func( $fn, $current );
				} catch ( \Throwable $e ) {
					self::stage_failed( $name, $e->getMessage() );
					continue;
				}
				if ( Rx::$failures > $failures_before ) {
					// A PCRE error inside a stage means it only ran PARTIALLY (e.g. scripts got "defer" but their inline
					// companions were not wrapped). A half-applied transformation can break the page, so the whole
					// stage is discarded and the document from the previous stage is kept.
					self::stage_failed( $name, 'PCRE error (' . Rx::$last . ')' );
					continue;
				}
				if ( is_string( $result ) && $result !== '' ) {
					$current = $result;
				} else {
					self::stage_failed( $name, 'empty or invalid result' );
				}
			}
		}
		return $current;
	}

	private static function stage_failed( string $name, string $why ): void {
		self::$stage_errors[] = $name . ': ' . $why;
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG && defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
			error_log( '[All-in-One Optimizer] stage skipped ' . $name . ': ' . $why ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}

	/** @param mixed $fn Callable. */
	private static function describe( $fn ): string {
		if ( is_array( $fn ) ) {
			return ( is_object( $fn[0] ) ? get_class( $fn[0] ) : (string) $fn[0] ) . '::' . (string) $fn[1];
		}
		if ( $fn instanceof \Closure ) {
			return 'closure';
		}
		return is_string( $fn ) ? $fn : 'callable';
	}
}
