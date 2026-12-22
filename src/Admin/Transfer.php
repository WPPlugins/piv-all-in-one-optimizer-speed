<?php
namespace Lumen\Admin;

use Lumen\Modules\Files\DelayLists;
use Lumen\Modules\Files\Minify;
use Lumen\Modules\Files\RemoveUnusedCss;
use Lumen\Schema\Tabs;
use Lumen\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Settings export, import and restore of the pre-import backup.
 */
final class Transfer {

	private const BACKUP   = 'lumen_settings_backup';
	private const MAX_SIZE = 2097152; // 2 MB

	/**
	 * Settings turned on by the "One-click optimization" button. Only options that are switched on (or carry a value) are listed:
	 * everything else, including exclusion lists, the login URL and anything not named here, keeps its current value.
	 */
	private const ONE_CLICK = [
		'general' => [
			'disable_emojis' => true,
			'disable_dashicons' => true,
			'disable_embeds' => true,
			'disable_xmlrpc' => true,
			'remove_jquery_migrate' => true,
			'hide_wp_version' => true,
			'remove_shortlink' => true,
			'disable_rss_feeds' => true,
			'disable_self_pingbacks' => true,
			'remove_rest_api_links' => true,
			'disable_google_maps' => true,
			'disable_password_strength_meter' => true,
			'remove_global_styles' => true,
			'disable_capital_p_dangit' => true,
			'disable_comments' => true,
			'remove_comment_urls' => true,
		],
		'cache' => [
			'cache_enable' => true,
			'cache_mobile' => true,
			'cache_lifespan' => 10,
			'cache_lifespan_unit' => 'hours',
			'browser_cache' => true,
		],
		'files' => [
			'minify_css' => true,
			'remove_unused_css' => true,
			'remove_unused_css_learn' => true,
			'minify_js' => true,
			'defer_js' => true,
			'delay_js' => true,
			'delay_js_timeout' => 10,
		],
		'media' => [
			'lazyload_images' => true,
			'lazyload_css_bg' => true,
			'lazyload_iframes' => true,
			'image_dimensions' => true,
			'optimize_lcp' => true,
			'preload_fonts' => true,
		],
		'image_optimization' => [
			'img_auto_compress' => true,
			'img_compression_mode' => 'basic',
			'img_remove_metadata' => true,
			'img_optimize_originals' => true,
			'img_backup_original' => true,
			'img_resize_enabled' => true,
			'img_resize_width' => 2560,
			'img_resize_height' => 2560,
			'img_large_resize_enabled' => true,
			'img_large_width' => 2560,
			'img_disable_scaled' => true,
			'img_sizes' => [ 'thumbnail', 'medium', 'medium_large', 'large', '1536x1536', '2048x2048' ],
			'img_nextgen_enabled' => true,
			'img_nextgen_backgrounds' => true,
			'img_nextgen_format' => 'both',
			'img_jpeg_webp_quality' => 85,
			'img_jpeg_avif_quality' => 75,
			'img_png_webp_quality' => 90,
			'img_png_avif_quality' => 80,
		],
		'preload' => [
			'critical_images' => '2',
			'manual_preload' => true,
			'preload_links' => true,
		],
	];


	/** Keys that hold user input: schema fields except actions and info blocks. */
	private static function keys( array $def ): array {
		$keys = [];
		foreach ( $def['sections'] as $section ) {
			foreach ( $section['fields'] as $field ) {
				if ( ! in_array( $field['type'], [ 'action', 'info' ], true ) ) {
					$keys[] = $field['key'];
				}
			}
		}
		return $keys;
	}

	/** @return array<string,array<string,mixed>> only known tabs and known keys */
	private static function snapshot( array $all ): array {
		$out = [];
		foreach ( Tabs::all() as $id => $def ) {
			$keys = self::keys( $def );
			if ( ! $keys || empty( $all[ $id ] ) || ! is_array( $all[ $id ] ) ) {
				continue;
			}
			$out[ $id ] = array_intersect_key( $all[ $id ], array_flip( $keys ) );
		}
		return $out;
	}

	public static function export(): array {
		return [
			'plugin'   => 'piv-all-in-one-optimizer',
			'version'  => LUMEN_VERSION,
			'exported' => gmdate( 'c' ),
			'settings' => self::snapshot( Options::all() ),
		];
	}

	public static function filename(): string {
		return 'piv-all-in-one-optimizer-settings-' . gmdate( 'Y-m-d' ) . '.json';
	}

	/** @return array{time:int}|null */
	public static function backup_info(): ?array {
		$backup = get_option( self::BACKUP );
		return is_array( $backup ) && ! empty( $backup['settings'] ) ? [ 'time' => (int) ( $backup['time'] ?? 0 ) ] : null;
	}

	/**
	 * @param array<string,mixed> $payload decoded JSON file
	 * @return array{changed:string[],warnings:string[]}|\WP_Error
	 */
	public static function import( array $payload, bool $make_backup = true ) {
		if ( ! in_array( ( $payload['plugin'] ?? '' ), [ 'piv-all-in-one-optimizer', 'all-in-one-optimize', 'lumen-speed' ], true ) || ! isset( $payload['settings'] ) || ! is_array( $payload['settings'] ) ) {
			return new \WP_Error( 'lumen_import', __( 'This file is not a All-in-One Optimizer settings export.', 'piv-all-in-one-optimizer-speed' ) );
		}
		if ( $make_backup ) {
			update_option( self::BACKUP, [ 'time' => time(), 'settings' => Options::all() ], false );
		}

		$changed  = [];
		$warnings = [];
		$applied  = [];

		foreach ( Tabs::all() as $id => $def ) {
			if ( ! self::keys( $def ) || empty( $payload['settings'][ $id ] ) || ! is_array( $payload['settings'][ $id ] ) ) {
				continue;
			}
			$old   = Options::tab( $id );
			$clean = Sanitizer::tab( $def, $payload['settings'][ $id ], $old );
			// Sanitizer::tab() turns a key that is absent from the file into false/default/first option.
			// An older or partial export must not silently reset options it knows nothing about, so every
			// key missing from the file keeps its current value.
			foreach ( self::keys( $def ) as $key ) {
				if ( ! array_key_exists( $key, $payload['settings'][ $id ] ) && array_key_exists( $key, $old ) ) {
					$clean[ $key ] = $old[ $key ];
				}
			}
			$clean = DelayLists::attach( $clean, $id );

			$valid = apply_filters( 'lumen_validate_tab', true, $id, $clean, $old );
			if ( is_wp_error( $valid ) ) {
				if ( $valid->get_error_code() === 'lumen_login' ) {
					// A bad login URL must never block the rest of the import (or lock you out).
					foreach ( [ 'login_url', 'login_url_behavior', 'login_url_message', 'login_url_redirect' ] as $key ) {
						$clean[ $key ] = '';
					}
					/* translators: %s: reason */
					$warnings[] = sprintf( __( 'The custom login URL was not imported: %s', 'piv-all-in-one-optimizer-speed' ), $valid->get_error_message() );
				} else {
					/* translators: 1: section name, 2: reason */
					$warnings[] = sprintf( __( 'Section "%1$s" was skipped: %2$s', 'piv-all-in-one-optimizer-speed' ), $def['label'], $valid->get_error_message() );
					continue;
				}
			}
			Options::save_tab( $id, $clean );
			$applied[ $id ] = [ $clean, $old ];
			$changed[]      = $id;
		}

		foreach ( $applied as $id => [ $clean, $old ] ) {
			self::after_save( $id, $clean, $old );
		}
		return [ 'changed' => $changed, 'warnings' => $warnings ];
	}

	/**
	 * Applies the one-click preset on top of the current settings. The previous settings are saved first, so the
	 * existing "restore" action (and the automatic rollback in Admin) can bring them back.
	 *
	 * @return array{changed:string[],warnings:string[]}|\WP_Error
	 */
	public static function one_click() {
		return self::import( [ 'plugin' => 'piv-all-in-one-optimizer', 'settings' => self::ONE_CLICK ] );
	}

	/**
	 * Turns every optimization off: all switches in the General, Cache, Files, Media, Image and Preload sections,
	 * the select fields that change behaviour (REST API, Heartbeat, revisions, autosave, block styles, speculative
	 * loading, critical images) and the resource-hint lists. Exclusion lists, the login URL, login limiting and the
	 * Database section are left alone. The previous settings are saved first, like in one_click().
	 *
	 * @return array{changed:string[],warnings:string[]}|\WP_Error
	 */
	public static function disable_all() {
		$off_selects = [ 'disable_rest_api', 'block_styles', 'disable_heartbeat', 'heartbeat_frequency', 'limit_post_revisions', 'autosave_interval', 'speculative_mode', 'speculative_eagerness' ];
		$keep        = [ 'login_limit_enabled' ];
		$settings    = [];
		foreach ( Tabs::all() as $id => $def ) {
			if ( ! in_array( $id, [ 'general', 'cache', 'files', 'media', 'image_optimization', 'preload' ], true ) ) {
				continue;
			}
			foreach ( $def['sections'] as $section ) {
				foreach ( $section['fields'] as $field ) {
					$key = $field['key'] ?? '';
					if ( $key === '' ) {
						continue;
					}
					if ( ( $field['type'] ?? '' ) === 'toggle' && ! in_array( $key, $keep, true ) ) {
						$settings[ $id ][ $key ] = false;
					} elseif ( in_array( $key, $off_selects, true ) ) {
						$settings[ $id ][ $key ] = '';
					}
				}
			}
		}
		$settings['preload']['critical_images'] = '0';
		foreach ( [ 'preload', 'fetch_priority', 'preconnect', 'dns_prefetch' ] as $list ) {
			$settings['preload'][ $list ] = [];
		}
		return self::import( [ 'plugin' => 'piv-all-in-one-optimizer', 'settings' => $settings ] );
	}

	/** @return array{changed:string[],warnings:string[]}|\WP_Error */
	public static function restore() {
		$backup = get_option( self::BACKUP );
		if ( ! is_array( $backup ) || empty( $backup['settings'] ) || ! is_array( $backup['settings'] ) ) {
			return new \WP_Error( 'lumen_import', __( 'There is no backup to restore.', 'piv-all-in-one-optimizer-speed' ) );
		}
		$result = self::import( [ 'plugin' => 'piv-all-in-one-optimizer', 'settings' => $backup['settings'] ], false );
		if ( ! is_wp_error( $result ) ) {
			delete_option( self::BACKUP );
		}
		return $result;
	}

	/** Side effects of saving a tab (shared by manual save and import). */
	public static function after_save( string $tab, array $clean, array $old ): void {
		if ( $tab === 'files' ) {
			Minify::clear();
			RemoveUnusedCss::clear();
			\Lumen\Modules\Files\Critical\Store::clear();
		}
		if ( $tab === 'media' ) {
			\Lumen\Modules\Media\LazyloadCss::clear();
		}
		if ( $tab === 'image_optimization' ) {
			\Lumen\Modules\Media\ImageOptimize\BackgroundNextGen::clear();
		}
		do_action( 'lumen_settings_saved', $tab, $clean, $old );
	}

	public static function max_size(): int {
		return self::MAX_SIZE;
	}
}
