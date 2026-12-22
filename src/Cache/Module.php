<?php
namespace Lumen\Cache;

use Lumen\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Page cache: writing, event-based purging, lifespan cron, admin bar buttons.
 */
final class Module {

	private const OPTIONS_PURGE_ALL = [
		'blogname', 'blogdescription', 'permalink_structure', 'category_base', 'tag_base', 'show_on_front', 'page_on_front', 'page_for_posts',
		'posts_per_page', 'WPLANG', 'timezone_string', 'date_format', 'time_format', 'home', 'siteurl', 'blog_public', 'sidebars_widgets',
		'default_comment_status', 'comment_registration', 'close_comments_for_old_posts', 'thread_comments', 'page_comments', 'comments_per_page',
	];

	public function boot(): void {
		add_action( 'lumen_settings_saved', [ $this, 'on_settings' ], 20, 3 );
		add_action( 'admin_post_lumen_purge_all', [ $this, 'admin_purge_all' ] );
		add_action( 'admin_post_lumen_purge_url', [ $this, 'admin_purge_url' ] );
		add_action( 'lumen_cache_expire', [ $this, 'expire' ] );
		add_action( Purge::QUEUE_HOOK, [ Purge::class, 'flush_queue' ] );
		add_action( 'lumen_cache_trash', static fn() => Purge::empty_trash( 20.0 ) );
		// Registered unconditionally: admin_post_lumen_purge_* work even while the page cache is
		// disabled in settings, so the confirmation notice must be able to fire regardless too.
		add_action( 'admin_notices', [ $this, 'notice' ] );

		if ( ! Config::enabled() ) {
			return;
		}
		( new Writer() )->boot();
		if ( Options::is_on( 'cache', 'cache_logged_user' ) ) {
			$this->logged_user_hooks();
		}
		add_action( 'init', [ $this, 'schedule' ] );
		add_action( 'admin_bar_menu', [ $this, 'admin_bar' ], 100 );
		$this->purge_hooks();
	}

	/* ---------- Purge events ---------- */

	/**
	 * Logged-in page cache needs a proof that the "wordpress_logged_in_*" cookie really belongs to the
	 * browser (see Rules::verified_login()). The proof is issued at login and removed at logout;
	 * anything that revokes or changes a session also removes the user's cached pages.
	 */
	private function logged_user_hooks(): void {
		add_action( 'set_logged_in_cookie', static function ( $cookie, $expire ) {
			if ( ! headers_sent() ) {
				setcookie( Rules::PROOF_COOKIE, Rules::auth_proof( (string) $cookie, Config::secret() ), [
					'expires'  => (int) $expire,
					'path'     => COOKIEPATH,
					'domain'   => COOKIE_DOMAIN,
					'secure'   => is_ssl(),
					'httponly' => true,
					'samesite' => 'Lax',
				] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			}
		}, 10, 2 );
		add_action( 'clear_auth_cookie', static function () {
			if ( ! headers_sent() ) {
				setcookie( Rules::PROOF_COOKIE, '', [ 'expires' => time() - YEAR_IN_SECONDS, 'path' => COOKIEPATH, 'domain' => COOKIE_DOMAIN, 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax' ] );
			}
		} );

		$purge_user = static function ( $user_id ) {
			$user = get_userdata( (int) $user_id );
			if ( $user ) {
				Purge::user( (string) $user->user_login );
			}
		};
		add_action( 'wp_logout', $purge_user );
		add_action( 'delete_user', $purge_user );
		add_action( 'after_password_reset', static function ( $user ) {
			if ( $user instanceof \WP_User ) {
				Purge::user( (string) $user->user_login );
			}
		} );
		add_action( 'profile_update', $purge_user ); // password, role, display name … all change what the user sees
		add_action( 'set_user_role', $purge_user );
		// "Log out everywhere", "log out other sessions" and session expiry change the stored session tokens;
		// cached private pages of that user are dropped so a revoked session cannot keep reading them.
		$on_sessions = static function ( $meta_id, $user_id, $meta_key ) use ( $purge_user ) {
			if ( $meta_key === 'session_tokens' ) {
				$purge_user( $user_id );
			}
		};
		add_action( 'updated_user_meta', $on_sessions, 10, 3 );
		add_action( 'deleted_user_meta', $on_sessions, 10, 3 );
	}

	private function purge_hooks(): void {
		add_action( 'transition_post_status', function ( $new, $old, $post ) {
			if ( ( $new === 'publish' || $old === 'publish' ) && $post instanceof \WP_Post && ! wp_is_post_revision( $post ) ) {
				Purge::post( (int) $post->ID );
			}
		}, 10, 3 );
		foreach ( [ 'deleted_post', 'trashed_post' ] as $hook ) {
			add_action( $hook, static fn( $id ) => Purge::post( (int) $id ) );
		}
		// clean_post_cache and set_object_terms also fire on the front end (counters, meta): purge only from admin, cron, AJAX, REST and WP-CLI.
		$backend = static fn(): bool => is_admin() || wp_doing_cron() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || defined( 'WP_CLI' );
		add_action( 'clean_post_cache', static function ( $id ) use ( $backend ) {
			if ( $backend() ) {
				Purge::post( (int) $id );
			}
		} );
		add_action( 'set_object_terms', static function ( $object_id, $terms = [], $tt_ids = [], $taxonomy = '', $append = false, $old_tt_ids = [] ) use ( $backend ) {
			if ( $backend() ) {
				Purge::post( (int) $object_id );
				// A post moved out of a category/tag: that archive listed it before and must be refreshed too.
				Purge::removed_terms( (array) $old_tt_ids, (array) $tt_ids, (string) $taxonomy );
			}
		}, 10, 6 );

		// Address change (slug, parent page): purge the old address too.
		add_action( 'post_updated', static function ( $post_id, $after, $before ) {
			if ( $before instanceof \WP_Post && $before->post_status === 'publish' && $after instanceof \WP_Post ) {
				$old = (string) get_permalink( $before );
				if ( $old !== '' && $old !== (string) get_permalink( $after ) ) {
					Purge::url( $old, true );
				}
			}
		}, 10, 3 );

		$comment = static function ( $comment_id ) {
			$c = get_comment( (int) $comment_id );
			if ( $c ) {
				Purge::post( (int) $c->comment_post_ID );
			}
		};
		foreach ( [ 'edit_comment', 'deleted_comment', 'trashed_comment', 'untrashed_comment', 'spammed_comment', 'unspammed_comment' ] as $hook ) {
			add_action( $hook, $comment );
		}
		add_action( 'wp_insert_comment', static function ( $id, $c ) use ( $comment ) {
			if ( $c instanceof \WP_Comment && (string) $c->comment_approved === '1' ) {
				$comment( $id );
			}
		}, 10, 2 );
		add_action( 'comment_post', static function ( $id, $approved ) use ( $comment ) {
			if ( (int) $approved === 1 ) {
				$comment( $id );
			}
		}, 10, 2 );
		add_action( 'transition_comment_status', static function ( $new, $old, $c ) {
			if ( $c instanceof \WP_Comment ) {
				Purge::post( (int) $c->comment_post_ID );
			}
		}, 10, 3 );

		$all = static fn() => Purge::all();
		foreach ( [ 'switch_theme', 'customize_save_after', 'wp_update_nav_menu', 'wp_create_nav_menu', 'wp_delete_nav_menu', 'activated_plugin', 'deactivated_plugin', 'upgrader_process_complete', 'elementor/core/files/clear_cache', 'update_option_theme_mods_' . get_option( 'stylesheet' ) ] as $hook ) {
			add_action( $hook, $all );
		}
		foreach ( self::OPTIONS_PURGE_ALL as $option ) {
			add_action( 'update_option_' . $option, $all );
		}
		add_filter( 'widget_update_callback', static function ( $instance ) {
			Purge::all();
			return $instance;
		} );

		foreach ( [ 'created_term', 'edited_term', 'delete_term' ] as $hook ) {
			add_action( $hook, static function ( $term_id, $tt_id = 0, $taxonomy = '' ) {
				$term = get_term( (int) $term_id, is_string( $taxonomy ) ? $taxonomy : '' );
				if ( $term instanceof \WP_Term ) {
					$link = get_term_link( $term );
					if ( ! is_wp_error( $link ) ) {
						Purge::url( $link, true );
					}
				}
				Purge::url( home_url( '/' ), true );
			}, 10, 3 );
		}
		foreach ( [ 'profile_update', 'delete_user' ] as $hook ) {
			add_action( $hook, static function ( $user_id ) {
				Purge::url( get_author_posts_url( (int) $user_id ), true );
			} );
		}
		// WooCommerce: stock and prices change without save_post.
		foreach ( [ 'woocommerce_product_set_stock', 'woocommerce_variation_set_stock', 'woocommerce_update_product', 'woocommerce_update_product_variation' ] as $hook ) {
			add_action( $hook, static function ( $product ) {
				$id = is_object( $product ) && method_exists( $product, 'get_id' ) ? (int) $product->get_id() : (int) $product;
				if ( $id ) {
					Purge::post( $id );
				}
			} );
		}
	}

	public function on_settings( $tab, $new, $old ): void {
		if ( $tab === 'cache' ) {
			Installer::sync();
			BrowserCache::sync();
		} elseif ( Config::enabled() ) {
			Config::write(); // config dependencies (login URL etc.)
		}
		// Database cleanup settings never change what a page looks like, so they do not need a purge and a new warm-up.
		if ( $tab !== 'database' && ( Config::enabled() || $tab === 'cache' ) ) {
			Purge::all();
		}
	}

	/* ---------- Cron ---------- */

	public function schedule(): void {
		if ( ! wp_next_scheduled( 'lumen_cache_expire' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'lumen_cache_expire' );
		}
	}

	public function expire(): void {
		if ( Purge::expire() > 0 && Options::is_on( 'preload', 'manual_preload' ) ) {
			do_action( 'lumen_preload_restart' );
		}
	}

	/* ---------- Admin bar ---------- */

	public function admin_bar( \WP_Admin_Bar $bar ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$bar->add_node( [ 'id' => 'lumen-cache', 'title' => 'All-in-One Optimizer', 'href' => admin_url( 'options-general.php?page=piv-all-in-one-optimizer#cache' ) ] );
		$bar->add_node( [
			'id' => 'lumen-cache-all', 'parent' => 'lumen-cache', 'title' => __( 'Purge all cache', 'piv-all-in-one-optimizer-speed' ),
			'href' => wp_nonce_url( admin_url( 'admin-post.php?action=lumen_purge_all' ), 'lumen_purge' ),
		] );
		if ( ! is_admin() ) {
			// home_url() + REQUEST_URI would repeat the subdirectory of a WordPress installed in a folder.
			$path   = (string) wp_parse_url( isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/', PHP_URL_PATH );
			$origin = (string) preg_replace( '#^(https?://[^/]+).*$#i', '$1', home_url() );
			$url    = $origin . ( $path !== '' ? $path : '/' );
			$bar->add_node( [
				'id' => 'lumen-cache-url', 'parent' => 'lumen-cache', 'title' => __( 'Purge this page cache', 'piv-all-in-one-optimizer-speed' ),
				'href' => wp_nonce_url( admin_url( 'admin-post.php?action=lumen_purge_url&url=' . rawurlencode( $url ) ), 'lumen_purge' ),
			] );
		}
	}

	private function guard(): void {
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'lumen_purge' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'piv-all-in-one-optimizer-speed' ), '', [ 'response' => 403 ] );
		}
	}

	private function back( int $n ): void {
		$to = wp_get_referer() ?: admin_url();
		wp_safe_redirect( add_query_arg( 'lumen_purged', $n, $to ) );
		exit;
	}

	public function admin_purge_all(): void {
		$this->guard();
		$this->back( Purge::all() );
	}

	public function admin_purge_url(): void {
		$this->guard();
		$url = isset( $_GET['url'] ) ? esc_url_raw( rawurldecode( wp_unslash( $_GET['url'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce is verified in guard(); the value is unslashed, decoded, sanitized, and host-checked.
		if ( $url === '' || strcasecmp( (string) wp_parse_url( $url, PHP_URL_HOST ), (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) !== 0 ) {
			wp_die( esc_html__( 'Invalid address.', 'piv-all-in-one-optimizer-speed' ) );
		}
		$n = Purge::url( $url, true );
		wp_safe_redirect( add_query_arg( 'lumen_purged', $n, $url ) );
		exit;
	}

	public function notice(): void {
		if ( isset( $_GET['lumen_purged'] ) && current_user_can( 'manage_options' ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( sprintf( /* translators: %d: number of files */ __( 'All-in-One Optimizer cache cleared. Files removed: %d', 'piv-all-in-one-optimizer-speed' ), (int) $_GET['lumen_purged'] ) ) . '</p></div>'; // phpcs:ignore WordPress.Security.NonceVerification
		}
	}
}
