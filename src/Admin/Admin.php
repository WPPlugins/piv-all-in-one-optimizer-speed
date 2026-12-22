<?php
namespace Lumen\Admin;

use Lumen\Modules\Database\Optimizer;
use Lumen\Modules\Files\Minify;
use Lumen\Modules\Files\RemoveUnusedCss;
use Lumen\Modules\Beacon\Table as BeaconTable;
use Lumen\Modules\Media\GoogleFonts;
use Lumen\Modules\Media\LazyloadCss;
use Lumen\Modules\Media\ImageOptimize\BackgroundNextGen;
use Lumen\Schema\Tabs;
use Lumen\Support\Options;

defined( 'ABSPATH' ) || exit;

final class Admin {

	private const SLUG = 'piv-all-in-one-optimizer';

	private string $hook = '';

	public function register(): void {
		add_action( 'admin_menu', [ $this, 'menu' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'assets' ] );
		add_filter( 'admin_body_class', [ $this, 'body_class' ] );
		add_filter( 'plugin_action_links_' . plugin_basename( LUMEN_FILE ), [ $this, 'action_links' ] );
		add_action( 'wp_ajax_lumen_save', [ $this, 'ajax_save' ] );
		add_filter( 'lumen_validate_tab', [ \Lumen\Modules\General\LoginUrl::class, 'validate' ], 10, 4 );
		add_filter( 'lumen_saved_message', [ \Lumen\Modules\General\LoginUrl::class, 'saved_message' ], 10, 4 );
		add_action( 'wp_ajax_lumen_action', [ $this, 'ajax_action' ] );
		add_action( 'admin_post_lumen_export', [ $this, 'export' ] );
		add_action( 'wp_ajax_lumen_import', [ $this, 'ajax_import' ] );
		add_action( 'wp_ajax_lumen_restore', [ $this, 'ajax_restore' ] );
	}

	public function menu(): void {
		$this->hook = (string) add_options_page(
			'All-in-One Optimizer',
			'All-in-One Optimizer',
			'manage_options',
			self::SLUG,
			[ $this, 'render' ]
		);
	}

	public function action_links( array $links ): array {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'options-general.php?page=' . self::SLUG ) ) . '">' . esc_html__( 'Settings', 'piv-all-in-one-optimizer-speed' ) . '</a>' );
		return $links;
	}

	public function body_class( string $classes ): string {
		return ( isset( $_GET['page'] ) && $_GET['page'] === self::SLUG ) ? $classes . ' lumen-page' : $classes; // phpcs:ignore WordPress.Security.NonceVerification
	}

	public function assets( string $hook ): void {
		if ( $hook !== $this->hook ) {
			return;
		}
		wp_enqueue_style( 'lumen-admin', \Lumen\Support\Assets::url( 'admin.css' ), [], LUMEN_VERSION );
		wp_enqueue_script( 'lumen-admin', \Lumen\Support\Assets::url( 'admin.js' ), [], LUMEN_VERSION, true );
		wp_localize_script( 'lumen-admin', 'lumenAdmin', [
			'ajax'     => admin_url( 'admin-ajax.php' ),
			'nonce'    => wp_create_nonce( 'lumen_admin' ),
			'dbStatus' => Optimizer::status(),
			'exportUrl' => wp_nonce_url( admin_url( 'admin-post.php?action=lumen_export' ), 'lumen_export' ),
			'backup'   => Transfer::backup_info(),
			'preloadStatus' => \Lumen\Modules\Preload\Warm\Queue::status(),
			'imgStatus' => \Lumen\Modules\Media\ImageOptimize\Optimizer::status(),
			'i18n'     => [
				'saved'      => __( 'Changes saved', 'piv-all-in-one-optimizer-speed' ),
				'error'      => __( 'The action could not be completed', 'piv-all-in-one-optimizer-speed' ),
				'working'    => __( 'Working…', 'piv-all-in-one-optimizer-speed' ),
				'found'      => __( 'found', 'piv-all-in-one-optimizer-speed' ),
				'total'      => __( 'Total to clean', 'piv-all-in-one-optimizer-speed' ),
				'removed'    => __( 'Removed', 'piv-all-in-one-optimizer-speed' ),
				'last'       => __( 'Last optimization', 'piv-all-in-one-optimizer-speed' ),
				'nothing'    => __( 'Nothing found', 'piv-all-in-one-optimizer-speed' ),
				'step'       => __( 'Step', 'piv-all-in-one-optimizer-speed' ),
				'chooseFile' => __( 'Choose a settings file first.', 'piv-all-in-one-optimizer-speed' ),
				'readError'  => __( 'The file could not be read.', 'piv-all-in-one-optimizer-speed' ),
				'confirmOneClick' => __( 'This turns on the recommended set of options: page cache, CSS/JS optimization, lazy loading, image optimization with WebP/AVIF, preloading, and WordPress clean-up (including disabling comments and RSS feeds). Options that contact Google (Self-host Google Fonts, YouTube preview images) are not included; enable it yourself in Media if you want it. Your exclusion lists and other settings stay as they are, and the previous settings are saved so you can undo this. Continue?', 'piv-all-in-one-optimizer-speed' ),
				'confirmDisableAll' => __( 'This turns off every optimization: page cache, CSS/JS optimization, lazy loading, image optimization, preloading and the WordPress clean-up switches, and clears the resource-hint lists. Exclusion lists, the login URL and login limiting stay as they are, and the previous settings are saved so you can restore them in Tools. Continue?', 'piv-all-in-one-optimizer-speed' ),
				'confirmImg' => __( 'This processes every image in the Media Library and can take a long time. Continue?', 'piv-all-in-one-optimizer-speed' ),
				'confirmDb'  => __( 'The selected data will be permanently deleted from the database. Make a backup first if you are not sure. Continue?', 'piv-all-in-one-optimizer-speed' ),
				'pl'         => [
					'discovering' => __( 'Looking for pages…', 'piv-all-in-one-optimizer-speed' ),
					'running'     => __( 'Warm-up in progress', 'piv-all-in-one-optimizer-speed' ),
					'done'        => __( 'Warm-up finished', 'piv-all-in-one-optimizer-speed' ),
					'idle'        => __( 'Queue is empty', 'piv-all-in-one-optimizer-speed' ),
					'pages'       => __( 'pages', 'piv-all-in-one-optimizer-speed' ),
					'failed'      => __( 'errors', 'piv-all-in-one-optimizer-speed' ),
				],
				'items'      => [
					'post_revisions'     => __( 'Post revisions', 'piv-all-in-one-optimizer-speed' ),
					'post_auto_drafts'   => __( 'Auto-drafts', 'piv-all-in-one-optimizer-speed' ),
					'trashed_posts'      => __( 'Trashed posts', 'piv-all-in-one-optimizer-speed' ),
					'spam_comments'      => __( 'Spam comments', 'piv-all-in-one-optimizer-speed' ),
					'trashed_comments'   => __( 'Trashed comments', 'piv-all-in-one-optimizer-speed' ),
					'expired_transients' => __( 'Expired transients', 'piv-all-in-one-optimizer-speed' ),
					'all_transients'     => __( 'All transients', 'piv-all-in-one-optimizer-speed' ),
					'orphan_postmeta'    => __( 'Orphaned post meta', 'piv-all-in-one-optimizer-speed' ),
					'orphan_commentmeta' => __( 'Orphaned comment meta', 'piv-all-in-one-optimizer-speed' ),
					'orphan_termmeta'    => __( 'Orphaned term meta', 'piv-all-in-one-optimizer-speed' ),
					'as_finished'        => __( 'Finished background actions', 'piv-all-in-one-optimizer-speed' ),
					'wc_sessions'        => __( 'Expired WooCommerce sessions', 'piv-all-in-one-optimizer-speed' ),
					'oembed_postmeta'    => __( 'oEmbed caches', 'piv-all-in-one-optimizer-speed' ),
					'tables'             => __( 'Tables', 'piv-all-in-one-optimizer-speed' ),
				],
			],
		] );
	}

	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'piv-all-in-one-optimizer-speed' ) );
		}
		$tabs   = Tabs::all();
		$active = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! isset( $tabs[ $active ] ) ) {
			$active = (string) array_key_first( $tabs );
		}
		echo '<div class="wrap lmn-wrap"><h2 class="screen-reader-text">All-in-One Optimizer</h2>';
		Renderer::page( $tabs, $active );
		echo '</div>';
	}

	private function guard(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( 'You do not have permission to do this.', 'piv-all-in-one-optimizer-speed' ) ], 403 );
		}
	}

	public function ajax_save(): void {
		check_ajax_referer( 'lumen_admin', 'nonce' );
		$this->guard();
		$tabs = Tabs::all();
		$tab  = isset( $_POST['tab'] ) ? sanitize_key( wp_unslash( $_POST['tab'] ) ) : '';
		if ( ! isset( $tabs[ $tab ] ) ) {
			wp_send_json_error( [ 'message' => __( 'Unknown section.', 'piv-all-in-one-optimizer-speed' ) ], 400 );
		}
		// json_decode() only parses the JSON; every value is then validated/cast per its declared field
		// type in Sanitizer::tab() below (whitelisted keys, sanitize_text_field/absint/esc_url_raw/etc.).
		$posted = isset( $_POST['data'] ) ? wp_check_invalid_utf8( wp_unslash( (string) $_POST['data'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON text; every value is sanitized by field type below.
		$raw    = '' !== $posted ? json_decode( $posted, true ) : null;
		if ( ! is_array( $raw ) ) {
			wp_send_json_error( [ 'message' => __( 'Invalid data.', 'piv-all-in-one-optimizer-speed' ) ], 400 );
		}
		$raw = map_deep( $raw, static fn( $value ) => is_string( $value ) ? wp_kses_no_null( $value ) : $value );

		$old   = Options::tab( $tab );
		$clean = Sanitizer::tab( $tabs[ $tab ], $raw, $old );
		$clean = \Lumen\Modules\Files\DelayLists::attach( $clean, $tab );

		$valid = apply_filters( 'lumen_validate_tab', true, $tab, $clean, $old );
		if ( is_wp_error( $valid ) ) {
			wp_send_json_error( [ 'message' => $valid->get_error_message() ], 422 );
		}
		// Risky output-rewriting options: if the site answered before this save and fails after it, roll the save back.
		$risky     = SafeCheck::newly_enabled( $tab, $old, $clean );
		$was_fine  = $risky ? SafeCheck::probe() : false;
		Options::save_tab( $tab, $clean );
		Transfer::after_save( $tab, $clean, $old );
		if ( $was_fine && ! SafeCheck::probe() ) {
			Options::save_tab( $tab, $old );
			Transfer::after_save( $tab, $old, $clean );
			wp_send_json_error(
				[
					'message' => sprintf(
						/* translators: %s: option keys */
						__( 'The home page stopped loading correctly after enabling this (%s), so the change was rolled back. Turn the options on one at a time to find the one that conflicts with your theme or plugins.', 'piv-all-in-one-optimizer-speed' ),
						implode( ', ', $risky )
					),
				],
				422
			);
		}

		wp_send_json_success( [ 'message' => (string) apply_filters( 'lumen_saved_message', __( 'Changes saved', 'piv-all-in-one-optimizer-speed' ), $tab, $clean, $old ), 'values' => $clean ] );
	}

	/** Downloads all settings as a JSON file. */
	public function export(): void {
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'lumen_export' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'piv-all-in-one-optimizer-speed' ), '', [ 'response' => 403 ] );
		}
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . Transfer::filename() . '"' );
		echo wp_json_encode( Transfer::export(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ); // phpcs:ignore WordPress.Security.EscapeOutput
		exit;
	}

	private function import_response( $result, string $done ): void {
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( [ 'message' => $result->get_error_message() ], 422 );
		}
		$tabs  = Tabs::all();
		$names = array_map( static fn( $id ) => $tabs[ $id ]['label'], $result['changed'] );
		wp_send_json_success( [
			/* translators: 1: action done, 2: section names */
			'message'  => $names ? sprintf( __( '%1$s: %2$s', 'piv-all-in-one-optimizer-speed' ), $done, implode( ', ', $names ) ) : __( 'The file contained no settings to import.', 'piv-all-in-one-optimizer-speed' ),
			'warnings' => $result['warnings'],
			'reload'   => (bool) $names,
		] );
	}

	public function ajax_import(): void {
		check_ajax_referer( 'lumen_admin', 'nonce' );
		$this->guard();
		$json = isset( $_POST['data'] ) ? wp_check_invalid_utf8( wp_unslash( (string) $_POST['data'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON text; validated and sanitized by Transfer::import().
		if ( $json === '' || strlen( $json ) > Transfer::max_size() ) {
			wp_send_json_error( [ 'message' => __( 'The file is empty or too large.', 'piv-all-in-one-optimizer-speed' ) ], 400 );
		}
		// json_decode() only parses the JSON; Transfer::import() below re-validates the plugin/settings
		// shape and runs every value through Sanitizer::tab() per its declared field type before saving.
		$payload = json_decode( $json, true );
		if ( ! is_array( $payload ) ) {
			wp_send_json_error( [ 'message' => __( 'The file is not valid JSON.', 'piv-all-in-one-optimizer-speed' ) ], 400 );
		}
		$payload = map_deep( $payload, static fn( $value ) => is_string( $value ) ? wp_kses_no_null( $value ) : $value );
		$this->import_response( Transfer::import( $payload ), __( 'Settings imported', 'piv-all-in-one-optimizer-speed' ) );
	}

	public function ajax_restore(): void {
		check_ajax_referer( 'lumen_admin', 'nonce' );
		$this->guard();
		$this->import_response( Transfer::restore(), __( 'Settings restored', 'piv-all-in-one-optimizer-speed' ) );
	}

	public function ajax_action(): void {
		check_ajax_referer( 'lumen_admin', 'nonce' );
		$this->guard();
		$action = isset( $_POST['id'] ) ? sanitize_key( wp_unslash( $_POST['id'] ) ) : '';
		if ( $action === 'purge_all' ) {
			$n = $this->purge_everything();
			/* translators: %d: number of removed files and records */
			wp_send_json_success( [ 'message' => sprintf( __( 'All caches purged. Items removed: %d', 'piv-all-in-one-optimizer-speed' ), $n ) ] );
		}
		if ( $action === 'one_click' ) {
			$was_fine = SafeCheck::probe();
			$result   = Transfer::one_click();
			if ( is_wp_error( $result ) ) {
				wp_send_json_error( [ 'message' => $result->get_error_message() ], 422 );
			}
			// Same safety net as a manual save: if the site answered before and fails now, go back to the previous settings.
			if ( $was_fine && ! SafeCheck::probe() ) {
				Transfer::restore();
				wp_send_json_error( [ 'message' => __( 'The home page stopped loading correctly after the optimization, so the previous settings were restored. Turn the options on one at a time to find the one that conflicts with your theme or plugins.', 'piv-all-in-one-optimizer-speed' ) ], 422 );
			}
			wp_send_json_success( [
				'message'  => __( 'One-click optimization applied. Use "Undo last import" in Tools to go back.', 'piv-all-in-one-optimizer-speed' ),
				'warnings' => $result['warnings'],
				'reload'   => true,
			] );
		}
		if ( $action === 'disable_all' ) {
			$result = Transfer::disable_all();
			if ( is_wp_error( $result ) ) {
				wp_send_json_error( [ 'message' => $result->get_error_message() ], 422 );
			}
			$this->purge_everything();
			wp_send_json_success( [
				'message'  => __( 'All optimizations are turned off. Use "Restore settings" in Tools to bring the previous settings back.', 'piv-all-in-one-optimizer-speed' ),
				'warnings' => $result['warnings'],
				'reload'   => true,
			] );
		}
		wp_send_json_error( [ 'message' => __( 'Unknown action.', 'piv-all-in-one-optimizer-speed' ) ], 400 );
	}

	/**
	 * Clears every cache and generated data set of the plugin in one go: minified CSS and JS, next-gen
	 * background copies, used CSS, learned script classes, critical CSS, beacon (LCP) data, lazy CSS backgrounds,
	 * local fonts, the warm-up queue and finally the page cache.
	 */
	private function purge_everything(): int {
		$n  = 0;
		$n += Minify::clear();
		$n += BackgroundNextGen::clear();
		$n += RemoveUnusedCss::clear();
		$n += \Lumen\Modules\Files\Rucss\Dynamic::clear();
		$n += \Lumen\Modules\Files\Critical\Store::clear();
		$n += BeaconTable::clear();
		$n += LazyloadCss::clear();
		$n += GoogleFonts::clear();

		// Empty the warm-up queue first: the page cache purge below restarts the warm-up when it is enabled.
		if ( Options::is_on( 'preload', 'manual_preload' ) ) {
			\Lumen\Modules\Preload\Warm\Runner::stop();
			delete_transient( 'lumen_preload_restart' ); // otherwise the once-per-minute throttle could skip the restart
		}

		// Last: cached pages reference the files removed above, so they have to go too.
		$n += \Lumen\Cache\Purge::all();
		return $n;
	}
}
