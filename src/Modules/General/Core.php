<?php
namespace Lumen\Modules\General;

use Lumen\Support\Buffer;
use Lumen\Support\Context;
use Lumen\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * "General" tab → "Core".
 */
final class Core {

	private function on( string $key ): bool {
		return Options::is_on( 'general', $key );
	}

	private function val( string $key ): string {
		return (string) Options::get( 'general', $key, '' );
	}

	public function boot(): void {
		// Options that respect the ?lumen_off emergency switch.
		if ( ! Context::is_off() ) {
			$this->on( 'disable_emojis' ) && $this->disable_emojis();
			$this->on( 'disable_dashicons' ) && $this->disable_dashicons();
			$this->on( 'disable_embeds' ) && $this->disable_embeds();
			$this->on( 'remove_jquery_migrate' ) && ! Context::is_builder() && $this->remove_jquery_migrate();
			$this->on( 'disable_google_maps' ) && $this->disable_google_maps();
			$this->on( 'remove_global_styles' ) && $this->remove_global_styles();
			if ( $this->val( 'block_styles' ) === 'stylesheet' ) {
				add_filter( 'should_load_separate_core_block_assets', '__return_false' );
			}
		}

		$this->on( 'disable_xmlrpc' ) && $this->disable_xmlrpc();

		if ( $this->on( 'hide_wp_version' ) ) {
			remove_action( 'wp_head', 'wp_generator' );
			add_filter( 'the_generator', '__return_empty_string' );
		}
		if ( $this->on( 'remove_shortlink' ) ) {
			remove_action( 'wp_head', 'wp_shortlink_wp_head' );
			remove_action( 'template_redirect', 'wp_shortlink_header', 11 );
		}
		if ( $this->on( 'disable_rss_feeds' ) ) {
			$this->disable_rss_feeds();
		}
		$this->on( 'disable_self_pingbacks' ) && $this->disable_self_pingbacks();
		if ( $this->val( 'disable_rest_api' ) !== '' ) {
			$this->disable_rest_api();
		}
		if ( $this->on( 'remove_rest_api_links' ) ) {
			remove_action( 'xmlrpc_rsd_apis', 'rest_output_rsd' );
			remove_action( 'wp_head', 'rest_output_link_wp_head' );
			remove_action( 'template_redirect', 'rest_output_link_header', 11 );
		}
		$this->on( 'disable_password_strength_meter' ) && $this->disable_password_strength_meter();
		$this->on( 'disable_comments' ) && $this->disable_comments();
		$this->on( 'remove_comment_urls' ) && $this->remove_comment_urls();
		if ( $this->on( 'blank_favicon' ) ) {
			add_action( 'wp_head', static function () {
				echo '<link rel="icon" href="data:," />' . "\n";
			}, 1 );
		}
		if ( $this->val( 'disable_heartbeat' ) !== '' ) {
			$this->disable_heartbeat();
		}
		if ( $this->val( 'heartbeat_frequency' ) !== '' ) {
			add_filter( 'heartbeat_settings', function ( $settings ) {
				$interval = (int) $this->val( 'heartbeat_frequency' );
				if ( $interval > 0 && is_array( $settings ) ) {
					$settings['interval']        = $interval;
					$settings['minimalInterval'] = $interval;
				}
				return $settings;
			} );
		}
		if ( $this->val( 'limit_post_revisions' ) !== '' ) {
			add_filter( 'wp_revisions_to_keep', function ( $num ) {
				$v = $this->val( 'limit_post_revisions' );
				return $v === 'false' ? 0 : max( 0, (int) $v );
			}, 20 );
		}
		if ( $this->val( 'autosave_interval' ) !== '' ) {
			$this->autosave_interval();
		}
		if ( $this->on( 'disable_capital_p_dangit' ) ) {
			foreach ( [ 'the_content', 'the_title', 'wp_title', 'comment_text' ] as $hook ) {
				$priority = has_filter( $hook, 'capital_P_dangit' );
				if ( $priority !== false ) {
					remove_filter( $hook, 'capital_P_dangit', $priority );
				}
			}
		}
		$this->on( 'disable_wc_cart_fragments' ) && $this->disable_wc_cart_fragments();
		if ( $this->on( 'disable_woo_styles' ) || $this->on( 'disable_woo_scripts' ) ) {
			$this->disable_woo_assets( $this->on( 'disable_woo_styles' ), $this->on( 'disable_woo_scripts' ) );
		}
	}

	/** Loads the WooCommerce cart-fragments AJAX script only where it is really needed. */
	private function disable_wc_cart_fragments(): void {
		add_action( 'wp_enqueue_scripts', static function () {
			if ( ! function_exists( 'is_woocommerce' ) || ( function_exists( 'is_cart' ) && ( is_cart() || is_checkout() || is_account_page() ) ) ) {
				return;
			}
			wp_dequeue_script( 'wc-cart-fragments' );
		}, 100 );
	}

	/**
	 * Removes WooCommerce styles/scripts from pages that do not show any WooCommerce content. Pages are kept
	 * untouched when they use a WooCommerce shortcode or block, an Elementor/WoodMart product widget, a mini-cart
	 * widget, or match the exclusion list. Anything else can be handled with the `lumen_woo_assets_disable` filter.
	 */
	private function disable_woo_assets( bool $styles, bool $scripts ): void {
		$apply = function (): bool {
			if ( is_admin() || ! function_exists( 'is_woocommerce' ) || Context::is_woocommerce() || Context::is_builder() ) {
				return false;
			}
			if ( is_singular() ) {
				$id      = (int) get_queried_object_id();
				$content = (string) get_post_field( 'post_content', $id );
				if ( preg_match( '#\[(?:products?\b|product_|woocommerce_|shop_messages|add_to_cart|wc_)|wp:woocommerce/#i', $content ) ) {
					return false;
				}
				$elementor = get_post_meta( $id, '_elementor_data', true );
				if ( is_string( $elementor ) && preg_match( '#"(?:widgetType|shortcode)":"[^"]*(?:woocommerce|wd_product|wd_products|wd_cart|wd_shop)|\[(?:products?|woocommerce_)#i', $elementor ) ) {
					return false;
				}
			}
			if ( function_exists( 'is_active_widget' ) && is_active_widget( false, false, 'woocommerce_widget_cart', true ) ) {
				return false; // the mini-cart widget needs the scripts everywhere
			}
			$keep = array_values( array_filter( array_map( 'trim', (array) Options::get( 'general', 'woo_assets_exclusions', [] ) ), 'strlen' ) );
			$path = (string) wp_parse_url( isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/', PHP_URL_PATH );
			if ( $keep && \Lumen\Support\Matcher::any( $path, $keep ) ) {
				return false;
			}
			return (bool) apply_filters( 'lumen_woo_assets_disable', true );
		};

		$remove = static function ( bool $do_styles, bool $do_scripts ): void {
			if ( $do_styles ) {
				foreach ( [ 'woocommerce-layout', 'woocommerce-smallscreen', 'woocommerce-general', 'woocommerce-inline', 'wc-blocks-style', 'wc-blocks-vendors-style', 'wc-blocks-style-active-filters', 'wc-blocks-style-product-button', 'wc-blocks-style-product-image', 'wc-blocks-style-product-price', 'wc-blocks-style-product-rating', 'wc-blocks-style-product-sale-badge', 'wc-blocks-style-product-title', 'wc-blocks-style-mini-cart', 'select2' ] as $handle ) {
					wp_dequeue_style( $handle );
				}
			}
			if ( $do_scripts ) {
				foreach ( [ 'woocommerce', 'wc-add-to-cart', 'wc-add-to-cart-variation', 'wc-single-product', 'jquery-blockui', 'flexslider', 'photoswipe', 'photoswipe-ui-default', 'zoom', 'prettyPhoto', 'prettyPhoto-init', 'selectWoo', 'select2', 'wc-country-select', 'wc-address-i18n' ] as $handle ) {
					wp_dequeue_script( $handle );
				}
			}
		};

		add_action(
			'wp_enqueue_scripts',
			static function () use ( $apply, $remove, $styles, $scripts ) {
				if ( $apply() ) {
					$remove( $styles, $scripts );
				}
			},
			100
		);
		// Scripts that WooCommerce adds later (footer) are caught right before printing.
		add_action(
			'wp_print_footer_scripts',
			static function () use ( $apply, $remove, $styles, $scripts ) {
				if ( $scripts && $apply() ) {
					$remove( false, true );
				}
			},
			1
		);
	}

	/* ---------- Core ---------- */

	private function disable_emojis(): void {
		add_action( 'init', static function () {
			remove_action( 'wp_head', 'print_emoji_detection_script', 7 );
			remove_action( 'wp_print_styles', 'print_emoji_styles' );
			remove_action( 'wp_enqueue_scripts', 'wp_enqueue_emoji_styles' );
			remove_action( 'admin_print_scripts', 'print_emoji_detection_script' );
			remove_action( 'admin_print_styles', 'print_emoji_styles' );
			remove_action( 'admin_enqueue_scripts', 'wp_enqueue_emoji_styles' );
			remove_action( 'embed_head', 'print_emoji_detection_script' );
			remove_action( 'embed_head', 'wp_enqueue_emoji_styles' );
			remove_filter( 'the_content_feed', 'wp_staticize_emoji' );
			remove_filter( 'comment_text_rss', 'wp_staticize_emoji' );
			remove_filter( 'wp_mail', 'wp_staticize_emoji_for_email' );
			add_filter( 'tiny_mce_plugins', static fn( $p ) => is_array( $p ) ? array_diff( $p, [ 'wpemoji' ] ) : [] );
			add_filter( 'emoji_svg_url', static fn( $url ) => is_admin() ? $url : false );
		} );
	}

	private function disable_dashicons(): void {
		add_action( 'wp_enqueue_scripts', static function () {
			if ( ! is_admin() && ! is_user_logged_in() ) {
				wp_dequeue_style( 'dashicons' );
				wp_deregister_style( 'dashicons' );
			}
		} );
	}

	private function disable_embeds(): void {
		add_action( 'init', static function () {
			global $wp;
			$wp->public_query_vars = array_diff( $wp->public_query_vars, [ 'embed' ] );
			add_filter( 'embed_oembed_discover', '__return_false' );
			// wp_filter_oembed_result() is NOT removed: it sanitises HTML returned by third-party oEmbed providers.
			remove_filter( 'pre_oembed_result', 'wp_filter_pre_oembed_result', 10 );
			remove_action( 'wp_head', 'wp_oembed_add_discovery_links', 4 );
			remove_action( 'wp_head', 'wp_oembed_add_discovery_links', 10 );
			remove_action( 'wp_head', 'wp_oembed_add_host_js' );
			remove_action( 'embed_head', 'enqueue_embed_scripts' );
			add_filter( 'tiny_mce_plugins', static fn( $p ) => is_array( $p ) ? array_diff( $p, [ 'wpembed' ] ) : [] );
			add_filter( 'rewrite_rules_array', static function ( $rules ) {
				foreach ( (array) $rules as $rule => $rewrite ) {
					if ( is_string( $rewrite ) && strpos( $rewrite, 'embed=true' ) !== false ) {
						unset( $rules[ $rule ] );
					}
				}
				return $rules;
			} );
		}, 9999 );
		add_action( 'wp_enqueue_scripts', static function () {
			wp_dequeue_script( 'wp-embed' );
		}, 100 );
	}

	private function disable_xmlrpc(): void {
		add_filter( 'xmlrpc_enabled', '__return_false' );
		add_filter( 'pre_update_option_enable_xmlrpc', '__return_false' );
		add_filter( 'pre_option_enable_xmlrpc', '__return_zero' );
		add_filter( 'wp_headers', [ self::class, 'strip_x_pingback' ] );
		add_filter( 'pings_open', '__return_false', 9999 );
		remove_action( 'wp_head', 'rsd_link' );
		add_action( 'init', static function () {
			$script_filename = isset( $_SERVER['SCRIPT_FILENAME'] ) && is_string( $_SERVER['SCRIPT_FILENAME'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SCRIPT_FILENAME'] ) ) : '';
			if ( $script_filename !== '' && wp_basename( $script_filename ) === 'xmlrpc.php' ) {
				status_header( 403 );
				exit;
			}
		} );
		add_filter( 'lumen_buffer', static fn( $html ) => \Lumen\Support\Rx::replace( '#<link[^>]+rel=["\']pingback["\'][^>]*/?>#i', '', $html ), 5 );
		Buffer::init();
	}

	public static function strip_x_pingback( $headers ): array {
		$headers = (array) $headers;
		unset( $headers['X-Pingback'], $headers['x-pingback'] );
		return $headers;
	}

	private function remove_jquery_migrate(): void {
		add_action( 'wp_default_scripts', static function ( $scripts ) {
			if ( is_admin() || ! isset( $scripts->registered['jquery'] ) ) {
				return;
			}
			$scripts->registered['jquery']->deps = array_values( array_diff( $scripts->registered['jquery']->deps, [ 'jquery-migrate' ] ) );
		} );
	}

	private function disable_google_maps(): void {
		Buffer::init();
		add_filter( 'lumen_buffer', function ( $html ) {
			$exclusions = $this->val( 'disable_google_maps_exclusions' );
			if ( $exclusions !== '' && Context::location_matches( $exclusions ) ) {
				return $html;
			}
			return \Lumen\Support\Rx::replace( '#<script[^>]*//maps\.(?:googleapis|google|gstatic)\.com/[^>]*></script>#i', '', $html );
		}, 5 );
	}

	private function remove_global_styles(): void {
		add_action( 'after_setup_theme', static function () {
			remove_action( 'wp_enqueue_scripts', 'wp_enqueue_global_styles' );
			remove_action( 'wp_footer', 'wp_enqueue_global_styles', 1 );
		} );
		// Other core styles depend on global-styles; an empty registration removes the "dependency not registered" notice.
		add_action( 'wp_enqueue_scripts', static function () {
			if ( ! wp_style_is( 'global-styles', 'registered' ) ) {
				wp_register_style( 'global-styles', false, [], LUMEN_VERSION );
			}
		}, 1 );
	}

	private function disable_rss_feeds(): void {
		remove_action( 'wp_head', 'feed_links', 2 );
		remove_action( 'wp_head', 'feed_links_extra', 3 );
		add_action( 'template_redirect', static function () {
			if ( is_feed() && ! is_404() ) {
				wp_die( esc_html__( 'RSS feeds are disabled.', 'piv-all-in-one-optimizer-speed' ), '', [ 'response' => 410 ] );
			}
		}, 1 );
	}

	private function disable_self_pingbacks(): void {
		add_action( 'pre_ping', static function ( &$links ) {
			$home = home_url( '/' );
			foreach ( $links as $key => $link ) {
				if ( strpos( $link, $home ) === 0 ) {
					unset( $links[ $key ] );
				}
			}
		} );
	}

	private function disable_rest_api(): void {
		add_filter( 'rest_authentication_errors', function ( $result ) {
			if ( ! empty( $result ) ) {
				return $result;
			}
			$route      = ltrim( (string) ( $GLOBALS['wp']->query_vars['rest_route'] ?? '' ), '/' );
			$exceptions = apply_filters( 'lumen_rest_api_exceptions', [
				'contact-form-7', 'wordfence', 'elementor', 'ws-form', 'litespeed', 'wp-recipe-maker',
				'iawp', 'sureforms', 'surecart', 'sliderrevolution', 'mollie', 'wc/store',
			] );
			$exceptions = array_merge( (array) $exceptions, array_values( array_filter( array_map( 'trim', (array) Options::get( 'general', 'rest_api_exceptions', [] ) ), 'strlen' ) ) );
			// Exceptions match the START of the route (the namespace), not any substring: "…/elementor" appended
			// to an unrelated route must not open it up.
			foreach ( (array) $exceptions as $exception ) {
				$namespace = trim( (string) $exception, '/' );
				if ( $route !== '' && $namespace !== '' && ( $route === $namespace || strpos( $route, $namespace . '/' ) === 0 ) ) {
					return $result;
				}
			}
			$mode = $this->val( 'disable_rest_api' );
			// The block editor talks to the REST API: people who can edit content keep the editor routes.
			if ( $mode === 'disable_non_admins' && current_user_can( 'edit_posts' ) && preg_match( '#^(?:wp/v2|wp-block-editor|wp-site-health|oembed)/#', $route ) ) {
				return $result;
			}
			$disabled = ( $mode === 'disable_non_admins' && ! current_user_can( 'manage_options' ) )
				|| ( $mode === 'disable_logged_out' && ! is_user_logged_in() );
			return $disabled
				? new \WP_Error( 'rest_authentication_error', __( 'Sorry, you are not allowed to make REST API requests.', 'piv-all-in-one-optimizer-speed' ), [ 'status' => 401 ] )
				: $result;
		}, 20 );
	}

	private function disable_password_strength_meter(): void {
		add_action( 'wp_print_scripts', static function () {
			if ( is_admin() ) {
				return;
			}
			$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
			if ( ( $GLOBALS['pagenow'] ?? '' ) === 'wp-login.php' || in_array( $action, [ 'rp', 'lostpassword', 'register' ], true ) || Context::is_woocommerce() ) {
				return;
			}
			foreach ( [ 'zxcvbn-async', 'password-strength-meter', 'wc-password-strength-meter' ] as $handle ) {
				wp_dequeue_script( $handle );
				wp_deregister_script( $handle );
			}
		}, 100 );
	}

	private function disable_comments(): void {
		add_action( 'widgets_init', static function () {
			unregister_widget( 'WP_Widget_Recent_Comments' );
			add_filter( 'show_recent_comments_widget_style', '__return_false' );
		} );
		add_filter( 'wp_headers', [ self::class, 'strip_x_pingback' ] );
		remove_action( 'wp_head', 'feed_links_extra', 3 );
		add_action( 'template_redirect', static function () {
			if ( is_comment_feed() ) {
				wp_die( esc_html__( 'Comments are disabled.', 'piv-all-in-one-optimizer-speed' ), '', [ 'response' => 403 ] );
			}
		}, 9 );
		$bar = static function () {
			if ( is_admin_bar_showing() ) {
				remove_action( 'admin_bar_menu', 'wp_admin_bar_comments_menu', 60 );
			}
		};
		add_action( 'template_redirect', $bar );
		add_action( 'admin_init', $bar );

		add_action( 'wp_loaded', static function () {
			foreach ( get_post_types( [ 'public' => true ], 'names' ) as $type ) {
				if ( post_type_supports( $type, 'comments' ) ) {
					remove_post_type_support( $type, 'comments' );
					remove_post_type_support( $type, 'trackbacks' );
				}
			}
			add_filter( 'comments_array', '__return_empty_array', 20 );
			add_filter( 'comments_open', '__return_false', 20 );
			add_filter( 'pings_open', '__return_false', 20 );

			if ( is_admin() ) {
				add_action( 'admin_menu', static function () {
					global $pagenow;
					remove_menu_page( 'edit-comments.php' );
					remove_submenu_page( 'options-general.php', 'options-discussion.php' );
					if ( in_array( $pagenow, [ 'comment.php', 'edit-comments.php', 'options-discussion.php' ], true ) ) {
						wp_die( esc_html__( 'Comments are disabled.', 'piv-all-in-one-optimizer-speed' ), '', [ 'response' => 403 ] );
					}
				}, 9999 );
				add_action( 'admin_print_styles-index.php', static function () {
					wp_register_style( 'lumen-admin-quirks', false, [], LUMEN_VERSION ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- version is passed; no src to register, only used as a handle for wp_add_inline_style()
					wp_enqueue_style( 'lumen-admin-quirks' );
					wp_add_inline_style( 'lumen-admin-quirks', '#dashboard_right_now .comment-count,#dashboard_right_now .comment-mod-count,#latest-comments{display:none!important}' );
				} );
				add_action( 'admin_print_styles-profile.php', static function () {
					wp_register_style( 'lumen-admin-quirks', false, [], LUMEN_VERSION ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion
					wp_enqueue_style( 'lumen-admin-quirks' );
					wp_add_inline_style( 'lumen-admin-quirks', '.user-comment-shortcuts-wrap{display:none!important}' );
				} );
				add_action( 'wp_dashboard_setup', static function () {
					remove_meta_box( 'dashboard_recent_comments', 'dashboard', 'normal' );
				} );
				add_filter( 'pre_option_default_pingback_flag', '__return_zero' );
			} else {
				add_filter( 'comments_template', static fn() => __DIR__ . '/comments-template.php', 20 );
				wp_deregister_script( 'comment-reply' );
				add_filter( 'feed_links_show_comments_feed', '__return_false' );
			}
		} );
	}

	private function remove_comment_urls(): void {
		add_action( 'template_redirect', static function () {
			if ( defined( 'KADENCE_VERSION' ) ) {
				return;
			}
			add_filter( 'get_comment_author_link', static fn( $link, $author ) => (string) $author, 10, 2 );
			add_filter( 'get_comment_author_url', '__return_false' );
			add_filter( 'comment_form_default_fields', static function ( $fields ) {
				unset( $fields['url'] );
				return $fields;
			}, 9999 );
		} );
	}

	private function disable_heartbeat(): void {
		add_action( 'init', function () {
			if ( wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
				return;
			}
			global $pagenow;
			$mode = $this->val( 'disable_heartbeat' );
			if ( is_admin() ) {
				$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
				if ( $pagenow === 'site-health.php' || ( $pagenow === 'admin.php' && in_array( $page, [ 'gf_edit_forms', 'gf_entries', 'gf_settings' ], true ) ) ) {
					return;
				}
			}
			if ( $mode === 'allow_posts' && in_array( $pagenow, [ 'post.php', 'post-new.php' ], true ) ) {
				return;
			}
			wp_deregister_script( 'heartbeat' );
			wp_register_script( 'heartbeat', \Lumen\Support\Assets::url( 'heartbeat-stub.js' ), [ 'jquery' ], LUMEN_VERSION, true );
		}, 1 );
	}

	private function autosave_interval(): void {
		// AUTOSAVE_INTERVAL is defined by core before plugins load, so the value is replaced in the script data.
		add_action( 'wp_print_scripts', function () {
			$seconds = (int) $this->val( 'autosave_interval' );
			if ( $seconds > 0 && wp_script_is( 'autosave', 'registered' ) ) {
				wp_localize_script( 'autosave', 'autosaveL10n', [
					'autosaveInterval' => $seconds,
					'blog_id'          => get_current_blog_id(),
				] );
			}
		}, 20 );
		add_filter( 'block_editor_settings_all', function ( $settings ) {
			$seconds = (int) $this->val( 'autosave_interval' );
			if ( $seconds > 0 && is_array( $settings ) ) {
				$settings['autosaveInterval'] = $seconds;
			}
			return $settings;
		} );
		add_action( 'admin_print_footer_scripts', function () {
			$seconds = (int) $this->val( 'autosave_interval' );
			if ( $seconds > 0 && wp_script_is( 'autosave', 'done' ) ) {
				wp_print_inline_script_tag( 'window.autosaveL10n=window.autosaveL10n||{};window.autosaveL10n.autosaveInterval=' . wp_json_encode( $seconds ) . ';' );
			}
		}, 20 );
	}
}
