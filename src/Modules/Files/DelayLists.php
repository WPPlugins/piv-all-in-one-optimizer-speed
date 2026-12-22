<?php
namespace Lumen\Modules\Files;

defined( 'ABSPATH' ) || exit;

/**
 * Data for Delay JS: default exclusions and one-click lists (third-party scripts, plugins, themes).
 * The large lists file is read in the admin only; the front end uses already computed exclusions.
 */
final class DelayLists {

	private static ?array $lists = null;

	public static function defaults(): array {
		$file = LUMEN_DIR . 'data/delay-js-defaults.json';
		$data = is_file( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : []; // phpcs:ignore WordPress.WP.AlternativeFunctions
		return is_array( $data ) ? $data : [];
	}

	private static function lists(): array {
		if ( self::$lists === null ) {
			$file        = LUMEN_DIR . 'data/delay-js-lists.json';
			$data        = is_file( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : []; // phpcs:ignore WordPress.WP.AlternativeFunctions
			self::$lists = is_array( $data ) ? $data : [];
		}
		return self::$lists;
	}

	private static function active_plugins(): array {
		$plugins = (array) get_option( 'active_plugins', [] );
		if ( is_multisite() ) {
			$plugins = array_merge( $plugins, array_keys( (array) get_site_option( 'active_sitewide_plugins', [] ) ) );
		}
		return $plugins;
	}

	private static function active_theme(): string {
		$theme  = wp_get_theme();
		$parent = $theme->get_template();
		return $parent !== '' ? $parent : (string) $theme->get( 'Name' );
	}

	/** Groups for the UI: active plugins and the active theme only. */
	public static function groups(): array {
		$lists  = self::lists();
		$labels = [
			'analytics'          => __( 'Analytics and trackers', 'piv-all-in-one-optimizer-speed' ),
			'ad_networks'        => __( 'Ad networks', 'piv-all-in-one-optimizer-speed' ),
			'payment_processors' => __( 'Payment processors', 'piv-all-in-one-optimizer-speed' ),
			'other_services'     => __( 'Other services', 'piv-all-in-one-optimizer-speed' ),
		];
		$groups = [];
		foreach ( $labels as $key => $label ) {
			if ( ! empty( $lists['scripts'][ $key ] ) ) {
				$groups[] = [ 'id' => $key, 'label' => $label, 'items' => self::items( $lists['scripts'][ $key ] ) ];
			}
		}

		$active  = self::active_plugins();
		$plugins = array_filter( $lists['plugins'] ?? [], static fn( $p ) => in_array( $p['condition'] ?? '', $active, true ) );
		if ( $plugins ) {
			$groups[] = [ 'id' => 'plugins', 'label' => __( 'Plugins', 'piv-all-in-one-optimizer-speed' ), 'items' => self::items( $plugins ) ];
		}
		$theme  = self::active_theme();
		$themes = array_filter( $lists['themes'] ?? [], static fn( $t ) => ( $t['condition'] ?? '' ) === $theme );
		if ( $themes ) {
			$groups[] = [ 'id' => 'themes', 'label' => __( 'Theme', 'piv-all-in-one-optimizer-speed' ), 'items' => self::items( $themes ) ];
		}
		return $groups;
	}

	private static function items( array $list ): array {
		$items = array_map( static fn( $i ) => [ 'id' => $i['id'], 'title' => $i['title'], 'summary' => $i['summary'] ?? '' ], array_values( $list ) );
		usort( $items, static fn( $a, $b ) => strcasecmp( $a['title'], $b['title'] ) );
		return $items;
	}

	/** All known IDs (allow list used when saving). */
	public static function known_ids(): array {
		$lists = self::lists();
		$ids   = [];
		foreach ( (array) ( $lists['scripts'] ?? [] ) as $items ) {
			$ids = array_merge( $ids, array_column( $items, 'id' ) );
		}
		return array_merge( $ids, array_column( $lists['plugins'] ?? [], 'id' ), array_column( $lists['themes'] ?? [], 'id' ) );
	}

	/** IDs currently shown in the UI. */
	public static function shown_ids( array $groups ): array {
		$ids = [];
		foreach ( $groups as $group ) {
			$ids = array_merge( $ids, array_column( $group['items'], 'id' ) );
		}
		return $ids;
	}

	public static function exclusions_for( array $ids ): array {
		$lists = self::lists();
		$flip  = array_flip( $ids );
		$out   = [];
		$pools = array_merge( ...array_values( (array) ( $lists['scripts'] ?? [ [] ] ) ) );
		foreach ( array_merge( $pools, $lists['plugins'] ?? [], $lists['themes'] ?? [] ) as $item ) {
			if ( isset( $flip[ $item['id'] ] ) ) {
				$out = array_merge( $out, $item['exclusions'] ?? [] );
			}
		}
		return array_values( array_unique( $out ) );
	}

	/** Adds the computed exclusions to the saved tab data (so the front end does not read the large file). */
	public static function attach( array $clean, string $tab ): array {
		if ( $tab === 'files' ) {
			$clean['delay_js_selected_exclusions'] = self::exclusions_for( (array) ( $clean['delay_js_exclusions_selected'] ?? [] ) );
		}
		return $clean;
	}
}
