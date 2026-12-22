<?php
namespace Lumen\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Declarative description of tabs, cards and fields. Both the UI and sanitization are built from it.
 * Field type: toggle | select | number | text | lines | repeater | action | info | code | checklist | sizes.
 */
final class Tabs {

	public static function all(): array {
		return [
			'general'  => self::general(),
			'cache'    => self::cache(),
			'files'    => self::files(),
			'media'    => self::media(),
			'image_optimization' => self::image_optimization(),
			'preload'  => self::preload(),
			'database' => self::database(),
			'tools'    => self::tools(),
		];
	}

	private static function toggle( string $key, string $label, string $help = '', array $extra = [] ): array {
		return [ 'key' => $key, 'type' => 'toggle', 'label' => $label, 'help' => $help ] + $extra;
	}

	private static function opts( array $pairs ): array {
		return $pairs;
	}

	/* ---------- General ---------- */

	private static function general(): array {
		return [
			'id'       => 'general',
			'label'    => __( 'General', 'piv-all-in-one-optimizer-speed' ),
			'icon'     => 'sliders',
			'tone'     => 'peach',
			'title'    => __( 'General', 'piv-all-in-one-optimizer-speed' ),
			'lead'     => __( 'Removes the unnecessary parts of WordPress core and controls background processes.', 'piv-all-in-one-optimizer-speed' ),
			'sections' => [
				[
					'id' => 'core', 'w' => 7, 'tone' => 'peach',
					'title' => __( 'Core', 'piv-all-in-one-optimizer-speed' ),
					'desc'  => __( 'Extra scripts, styles and service tags in the page head.', 'piv-all-in-one-optimizer-speed' ),
					'fields' => [
						self::toggle( 'disable_emojis', __( 'Disable Emojis', 'piv-all-in-one-optimizer-speed' ), __( 'Removes the emoji script and styles; emojis are rendered by the system.', 'piv-all-in-one-optimizer-speed' ) ),
						self::toggle( 'disable_dashicons', __( 'Disable Dashicons', 'piv-all-in-one-optimizer-speed' ), __( 'Does not load the icon font for guests.', 'piv-all-in-one-optimizer-speed' ) ),
						self::toggle( 'disable_embeds', __( 'Disable Embeds', 'piv-all-in-one-optimizer-speed' ), __( 'Removes wp-embed and oEmbed discovery.', 'piv-all-in-one-optimizer-speed' ) ),
						self::toggle( 'disable_xmlrpc', __( 'Disable XML-RPC', 'piv-all-in-one-optimizer-speed' ), __( 'Blocks xmlrpc.php and removes X-Pingback and RSD.', 'piv-all-in-one-optimizer-speed' ) ),
						self::toggle( 'remove_jquery_migrate', __( 'Remove jQuery Migrate', 'piv-all-in-one-optimizer-speed' ), __( 'Does not load jQuery Migrate on the site.', 'piv-all-in-one-optimizer-speed' ) ),
						self::toggle( 'hide_wp_version', __( 'Hide WP Version', 'piv-all-in-one-optimizer-speed' ), __( 'Removes the generator meta tag.', 'piv-all-in-one-optimizer-speed' ) ),
						self::toggle( 'remove_shortlink', __( 'Remove Shortlink', 'piv-all-in-one-optimizer-speed' ), __( 'Removes the shortlink from the head and HTTP headers.', 'piv-all-in-one-optimizer-speed' ) ),
					],
				],
				[
					'id' => 'rest', 'w' => 5, 'tone' => 'blush',
					'title' => __( 'REST and Feeds', 'piv-all-in-one-optimizer-speed' ),
					'desc'  => __( 'Public entry points for bots and pings.', 'piv-all-in-one-optimizer-speed' ),
					'fields' => [
						self::toggle( 'disable_rss_feeds', __( 'Disable RSS Feeds', 'piv-all-in-one-optimizer-speed' ), __( 'Feed requests return 410 and feed links are removed.', 'piv-all-in-one-optimizer-speed' ) ),
						self::toggle( 'disable_self_pingbacks', __( 'Disable Self Pingbacks', 'piv-all-in-one-optimizer-speed' ), __( 'Does not send pings to your own posts.', 'piv-all-in-one-optimizer-speed' ) ),
						[
							'key' => 'disable_rest_api', 'type' => 'select', 'label' => __( 'Disable REST API', 'piv-all-in-one-optimizer-speed' ),
							'help' => __( 'Known plugins (forms, Elementor, WooCommerce Store API) are exempt. With "non-administrators", users who can edit content keep the routes the block editor needs.', 'piv-all-in-one-optimizer-speed' ),
							'options' => [
								''                   => __( 'Default (enabled)', 'piv-all-in-one-optimizer-speed' ),
								'disable_non_admins' => __( 'Disable for non-administrators', 'piv-all-in-one-optimizer-speed' ),
								'disable_logged_out' => __( 'Disable for guests', 'piv-all-in-one-optimizer-speed' ),
							],
						],
						[ 'key' => 'rest_api_exceptions', 'type' => 'lines', 'label' => __( 'REST API Exceptions', 'piv-all-in-one-optimizer-speed' ), 'help' => __( 'One REST namespace per line (for example my-plugin/v1). Routes under it stay available when the REST API is restricted.', 'piv-all-in-one-optimizer-speed' ), 'placeholder' => 'my-plugin/v1', 'show_if' => [ 'field' => 'disable_rest_api', 'value' => [ 'disable_non_admins', 'disable_logged_out' ] ] ],
						self::toggle( 'remove_rest_api_links', __( 'Remove REST API Links', 'piv-all-in-one-optimizer-speed' ), __( 'Removes rel="https://api.w.org/" and the Link header.', 'piv-all-in-one-optimizer-speed' ) ),
					],
				],
				[
					'id' => 'assets', 'w' => 5, 'tone' => 'sage',
					'title' => __( 'Scripts and Styles', 'piv-all-in-one-optimizer-speed' ),
					'desc'  => __( 'Third-party scripts and global block styles.', 'piv-all-in-one-optimizer-speed' ),
					'fields' => [
						self::toggle( 'disable_google_maps', __( 'Disable Google Maps', 'piv-all-in-one-optimizer-speed' ), __( 'Removes Google Maps scripts from pages.', 'piv-all-in-one-optimizer-speed' ) ),
						[
							'key' => 'disable_google_maps_exclusions', 'type' => 'text', 'label' => __( 'Exclude Locations', 'piv-all-in-one-optimizer-speed' ),
							'help' => __( 'Where maps are needed: front, blog or post IDs, comma separated.', 'piv-all-in-one-optimizer-speed' ),
							'placeholder' => 'front,blog,23,19', 'show_if' => [ 'field' => 'disable_google_maps', 'value' => true ],
						],
						self::toggle( 'disable_password_strength_meter', __( 'Disable Password Strength Meter', 'piv-all-in-one-optimizer-speed' ), __( 'It stays on login, password reset and WooCommerce pages.', 'piv-all-in-one-optimizer-speed' ) ),
						self::toggle( 'remove_global_styles', __( 'Remove Global Styles', 'piv-all-in-one-optimizer-speed' ), __( 'Removes the inline global block styles. Warning: block themes (theme.json) rely on them for colours, fonts and spacing, so the site can look broken. Classic themes are usually unaffected.', 'piv-all-in-one-optimizer-speed' ) ),
						self::toggle( 'disable_capital_p_dangit', __( 'Keep "Wordpress" spelling', 'piv-all-in-one-optimizer-speed' ), __( 'Stops WordPress from auto-correcting "Wordpress" to "WordPress" in titles, content and comments.', 'piv-all-in-one-optimizer-speed' ) ),
						self::toggle( 'disable_wc_cart_fragments', __( 'Limit WooCommerce cart fragments', 'piv-all-in-one-optimizer-speed' ), __( 'Loads the cart-fragments AJAX script only on cart, checkout and account pages. Mini-cart counters will then not refresh by AJAX elsewhere.', 'piv-all-in-one-optimizer-speed' ) ),
						self::toggle( 'disable_woo_styles', __( 'Disable WooCommerce Styles Outside the Shop', 'piv-all-in-one-optimizer-speed' ), __( 'Removes WooCommerce stylesheets from pages without WooCommerce content. Pages with a WooCommerce shortcode, block, product widget or mini-cart widget are left alone. Test your theme and page builder.', 'piv-all-in-one-optimizer-speed' ) ),
						self::toggle( 'disable_woo_scripts', __( 'Disable WooCommerce Scripts Outside the Shop', 'piv-all-in-one-optimizer-speed' ), __( 'Removes WooCommerce scripts (add-to-cart, gallery, blockUI, selectWoo...) from pages without WooCommerce content. Themes that add products with their own AJAX buttons may need an exclusion below. Test the whole site.', 'piv-all-in-one-optimizer-speed' ) ),
						[ 'key' => 'woo_assets_exclusions', 'type' => 'lines', 'label' => __( 'Keep WooCommerce Assets On', 'piv-all-in-one-optimizer-speed' ), 'help' => __( 'URLs where WooCommerce styles and scripts stay (one per line, (.*) is a wildcard), for example a landing page that sells products with a theme widget.', 'piv-all-in-one-optimizer-speed' ), 'placeholder' => '/landing/(.*)' ],
						[
							'key' => 'block_styles', 'type' => 'select', 'label' => __( 'Block Styles Behavior', 'piv-all-in-one-optimizer-speed' ),
							'help' => __( 'How core block styles are loaded.', 'piv-all-in-one-optimizer-speed' ),
							'options' => [
								''           => __( 'Separate inline styles (default)', 'piv-all-in-one-optimizer-speed' ),
								'stylesheet' => __( 'Global stylesheet', 'piv-all-in-one-optimizer-speed' ),
							],
						],
						self::toggle( 'blank_favicon', __( 'Add Blank Favicon', 'piv-all-in-one-optimizer-speed' ), __( 'Prevents a 404 for the favicon. If an icon already exists, leave this off.', 'piv-all-in-one-optimizer-speed' ) ),
					],
				],
				[
					'id' => 'comments', 'w' => 7, 'tone' => 'butter',
					'title' => __( 'Comments', 'piv-all-in-one-optimizer-speed' ),
					'desc'  => __( 'Disable comments completely or only the website field.', 'piv-all-in-one-optimizer-speed' ),
					'fields' => [
						self::toggle( 'disable_comments', __( 'Disable Comments', 'piv-all-in-one-optimizer-speed' ), __( 'Closes comments and removes the menu, widgets and comment feeds.', 'piv-all-in-one-optimizer-speed' ) ),
						self::toggle( 'remove_comment_urls', __( 'Remove Comment URLs', 'piv-all-in-one-optimizer-speed' ), __( 'Removes the Website field and the author link.', 'piv-all-in-one-optimizer-speed' ) ),
					],
				],
				[
					'under' => 'comments', 'id' => 'background', 'w' => 12, 'tone' => 'sky',
					'title' => __( 'Background Processes', 'piv-all-in-one-optimizer-speed' ),
					'desc'  => __( 'Heartbeat, revisions and autosave.', 'piv-all-in-one-optimizer-speed' ),
					'fields' => [
						[
							'key' => 'disable_heartbeat', 'type' => 'select', 'label' => __( 'Disable Heartbeat', 'piv-all-in-one-optimizer-speed' ),
							'help' => __( 'Where to disable the WordPress Heartbeat API.', 'piv-all-in-one-optimizer-speed' ),
							'options' => [
								''                   => __( 'Default', 'piv-all-in-one-optimizer-speed' ),
								'disable_everywhere' => __( 'Disable everywhere', 'piv-all-in-one-optimizer-speed' ),
								'allow_posts'        => __( 'Keep only in the post/page editor', 'piv-all-in-one-optimizer-speed' ),
							],
						],
						[
							'key' => 'heartbeat_frequency', 'type' => 'select', 'label' => __( 'Heartbeat Frequency', 'piv-all-in-one-optimizer-speed' ),
							'help' => __( 'How often Heartbeat runs.', 'piv-all-in-one-optimizer-speed' ),
							'options' => [
								/* translators: %s: number of seconds */
								''   => sprintf( __( '%s sec (default)', 'piv-all-in-one-optimizer-speed' ), 15 ),
								/* translators: %s: number of seconds */
								'30' => sprintf( __( '%s sec', 'piv-all-in-one-optimizer-speed' ), 30 ),
								/* translators: %s: number of seconds */
								'45' => sprintf( __( '%s sec', 'piv-all-in-one-optimizer-speed' ), 45 ),
								/* translators: %s: number of seconds */
								'60' => sprintf( __( '%s sec', 'piv-all-in-one-optimizer-speed' ), 60 ),
							],
						],
						[
							'key' => 'limit_post_revisions', 'type' => 'select', 'label' => __( 'Limit Post Revisions', 'piv-all-in-one-optimizer-speed' ),
							'help' => __( 'How many revisions to keep for each post.', 'piv-all-in-one-optimizer-speed' ),
							'options' => [
								'' => __( 'Default', 'piv-all-in-one-optimizer-speed' ), 'false' => __( 'Disable revisions', 'piv-all-in-one-optimizer-speed' ),
								'1' => '1', '2' => '2', '3' => '3', '4' => '4', '5' => '5', '10' => '10', '15' => '15', '20' => '20', '25' => '25', '30' => '30',
							],
						],
						[
							'key' => 'autosave_interval', 'type' => 'select', 'label' => __( 'Autosave Interval', 'piv-all-in-one-optimizer-speed' ),
							'help' => __( 'How often the editor saves a draft automatically.', 'piv-all-in-one-optimizer-speed' ),
							'options' => [
								'' => __( '1 minute (default)', 'piv-all-in-one-optimizer-speed' ), '86400' => __( 'Disable autosave', 'piv-all-in-one-optimizer-speed' ),
								'120' => __( '2 minutes', 'piv-all-in-one-optimizer-speed' ), '180' => __( '3 minutes', 'piv-all-in-one-optimizer-speed' ), '240' => __( '4 minutes', 'piv-all-in-one-optimizer-speed' ),
								'300' => __( '5 minutes', 'piv-all-in-one-optimizer-speed' ), '600' => __( '10 minutes', 'piv-all-in-one-optimizer-speed' ), '900' => __( '15 minutes', 'piv-all-in-one-optimizer-speed' ),
								'1200' => __( '20 minutes', 'piv-all-in-one-optimizer-speed' ), '1500' => __( '25 minutes', 'piv-all-in-one-optimizer-speed' ), '1800' => __( '30 minutes', 'piv-all-in-one-optimizer-speed' ),
							],
						],
					],
				],
				[
					'under' => 'comments', 'id' => 'login', 'w' => 12, 'tone' => 'blush',
					'title' => __( 'Login URL', 'piv-all-in-one-optimizer-speed' ),
					'desc'  => __( 'Changes the login address and blocks direct access to wp-login.php and wp-admin for guests.', 'piv-all-in-one-optimizer-speed' ),
					'fields' => [
						[
							'key' => 'login_url', 'type' => 'text', 'sanitize' => 'slug', 'label' => __( 'Custom Login URL', 'piv-all-in-one-optimizer-speed' ),
							'help' => __( 'Only a-z, 0-9 and hyphen. Empty means the default address. Lost access? Add define( \'LUMEN_LOGIN_URL_DISABLE\', true ); to wp-config.php or create the file wp-content/lumen-login-reset.txt.', 'piv-all-in-one-optimizer-speed' )
								. ( \Lumen\Modules\General\LoginUrl::slug() !== '' ? ' ' . sprintf(
									/* translators: %s: current login URL */
									__( 'Current address: %s', 'piv-all-in-one-optimizer-speed' ),
									\Lumen\Modules\General\LoginUrl::url()
								) : '' ),
							'placeholder' => 'hideme',
						],
						[
							'key' => 'login_url_behavior', 'type' => 'select', 'label' => __( 'Behavior When Disabled', 'piv-all-in-one-optimizer-speed' ),
							'help' => __( 'What people see when they open the old login address.', 'piv-all-in-one-optimizer-speed' ),
							'options' => [
								''         => __( 'Message (default)', 'piv-all-in-one-optimizer-speed' ),
								'404'      => __( '404 template', 'piv-all-in-one-optimizer-speed' ),
								'home'     => __( 'Home page address', 'piv-all-in-one-optimizer-speed' ),
								'redirect' => __( 'Local redirect', 'piv-all-in-one-optimizer-speed' ),
							],
							'show_if' => [ 'field' => 'login_url', 'value' => '*' ],
						],
						[
							'key' => 'login_url_message', 'type' => 'text', 'label' => __( 'Message', 'piv-all-in-one-optimizer-speed' ),
							'help' => __( 'The text shown instead of the login form.', 'piv-all-in-one-optimizer-speed' ), 'placeholder' => __( 'This is disabled.', 'piv-all-in-one-optimizer-speed' ),
							'show_if' => [ [ 'field' => 'login_url', 'value' => '*' ], [ 'field' => 'login_url_behavior', 'value' => '' ] ],
						],
						[
							'key' => 'login_url_redirect', 'type' => 'text', 'sanitize' => 'path', 'label' => __( 'Redirect Address', 'piv-all-in-one-optimizer-speed' ),
							'help' => __( 'The path on your site the visitor is sent to.', 'piv-all-in-one-optimizer-speed' ), 'placeholder' => '404',
							'show_if' => [ [ 'field' => 'login_url', 'value' => '*' ], [ 'field' => 'login_url_behavior', 'value' => 'redirect' ] ],
						],
					],
				],
				[
					'under' => 'comments', 'id' => 'login_guard', 'w' => 12, 'tone' => 'blush',
					'title' => __( 'Login Protection', 'piv-all-in-one-optimizer-speed' ),
					'desc'  => __( 'Hiding the login address is only obscurity; this also blocks repeated password guessing.', 'piv-all-in-one-optimizer-speed' ),
					'fields' => [
						self::toggle( 'login_limit_enabled', __( 'Limit Login Attempts', 'piv-all-in-one-optimizer-speed' ), __( 'Temporarily blocks an IP address after too many failed logins. Behind a CDN or proxy, add define( \'LUMEN_TRUST_PROXY_HEADERS\', true ); to wp-config.php so the visitor address is read from the forwarded headers.', 'piv-all-in-one-optimizer-speed' ) ),
						[ 'key' => 'login_limit_attempts', 'type' => 'number', 'label' => __( 'Allowed Failed Attempts', 'piv-all-in-one-optimizer-speed' ), 'min' => 1, 'max' => 50, 'default' => 5, 'show_if' => [ 'field' => 'login_limit_enabled', 'value' => true ] ],
						[ 'key' => 'login_limit_minutes', 'type' => 'number', 'label' => __( 'Lock Duration (minutes)', 'piv-all-in-one-optimizer-speed' ), 'min' => 1, 'max' => 1440, 'default' => 15, 'show_if' => [ 'field' => 'login_limit_enabled', 'value' => true ] ],
					],
				],
			],
		];
	}

	/* ---------- Tools ---------- */

	private static function tools(): array {
		$backup = \Lumen\Admin\Transfer::backup_info();
		return [
			'id'       => 'tools',
			'label'    => __( 'Tools', 'piv-all-in-one-optimizer-speed' ),
			'icon'     => 'tools',
			'tone'     => 'lavender',
			'title'    => __( 'Tools', 'piv-all-in-one-optimizer-speed' ),
			'lead'     => __( 'Move your settings between sites and keep a safety net.', 'piv-all-in-one-optimizer-speed' ),
			'sections' => [
				[
					'id' => 'export', 'w' => 6, 'tone' => 'lavender',
					'title' => __( 'Export settings', 'piv-all-in-one-optimizer-speed' ),
					'desc'  => __( 'Download every setting as a JSON file to back it up or move it to another site.', 'piv-all-in-one-optimizer-speed' ),
					'fields' => [
						[ 'key' => 'export_settings', 'type' => 'action', 'action' => 'export_settings', 'label' => __( 'Settings file', 'piv-all-in-one-optimizer-speed' ), 'help' => __( 'The file contains plugin settings only: no passwords and no personal data.', 'piv-all-in-one-optimizer-speed' ), 'button' => __( 'Export settings', 'piv-all-in-one-optimizer-speed' ) ],
					],
				],
				[
					'id' => 'import', 'w' => 6, 'tone' => 'sky',
					'title' => __( 'Import settings', 'piv-all-in-one-optimizer-speed' ),
					'desc'  => __( 'Load a settings file exported from All-in-One Optimizer. Sections found in the file replace the current ones.', 'piv-all-in-one-optimizer-speed' ),
					'fields' => [
						[ 'key' => 'import_settings', 'type' => 'action', 'action' => 'import_settings', 'file' => true, 'label' => __( 'Settings file', 'piv-all-in-one-optimizer-speed' ), 'help' => __( 'Your current settings are backed up automatically before the import.', 'piv-all-in-one-optimizer-speed' ), 'button' => __( 'Import settings', 'piv-all-in-one-optimizer-speed' ) ],
						[
							'key' => 'restore_settings', 'type' => 'action', 'action' => 'restore_settings', 'label' => __( 'Undo last import', 'piv-all-in-one-optimizer-speed' ),
							'help' => $backup && $backup['time']
								/* translators: %s: date and time of the backup */
								? sprintf( __( 'A backup from %s is available.', 'piv-all-in-one-optimizer-speed' ), wp_date( 'Y-m-d H:i', $backup['time'] ) )
								: __( 'No backup yet. One is created before every import.', 'piv-all-in-one-optimizer-speed' ),
							'button' => __( 'Restore previous settings', 'piv-all-in-one-optimizer-speed' ), 'disabled' => ! $backup,
						],
					],
				],
				[
					'id' => 'safety', 'w' => 12, 'tone' => 'butter',
					'title' => __( 'Safety switches', 'piv-all-in-one-optimizer-speed' ),
					'desc'  => __( 'If a setting breaks your site, turn the plugin off without touching the database.', 'piv-all-in-one-optimizer-speed' ),
					'fields' => [
						[ 'key' => 'safety_info', 'type' => 'info', 'label' => __( 'Emergency options', 'piv-all-in-one-optimizer-speed' ), 'items' => [
							[ 'ok' => null, 'text' => __( 'Add ?lumen_off to any URL to switch off all front-end changes for that request.', 'piv-all-in-one-optimizer-speed' ) ],
							[ 'ok' => null, 'text' => __( 'Add define( \'LUMEN_DISABLE\', true ); to wp-config.php to turn the whole plugin off.', 'piv-all-in-one-optimizer-speed' ) ],
							[ 'ok' => null, 'text' => __( 'Locked out by a custom login URL? Add define( \'LUMEN_LOGIN_URL_DISABLE\', true ); to wp-config.php or create the file wp-content/lumen-login-reset.txt.', 'piv-all-in-one-optimizer-speed' ) ],
							[ 'ok' => null, 'text' => __( 'Add define( \'LUMEN_CACHE_DISABLE\', true ); to wp-config.php to turn page caching off.', 'piv-all-in-one-optimizer-speed' ) ],
						] ],
					],
				],
			],
		];
	}

	/* ---------- Cache ---------- */

	/** @return array<int,array{ok:?bool,text:string}> */
	private static function cache_health(): array {
		$items = [];
		if ( is_multisite() ) {
			$items[] = [ 'ok' => false, 'text' => __( 'Multisite is not supported: page caching is disabled.', 'piv-all-in-one-optimizer-speed' ) ];
		}
		$state = \Lumen\Cache\Installer::wp_cache_state();
		$items[] = [
			'ok'   => $state === 'on' ? true : false,
			'text' => [
				'on'         => __( 'The WP_CACHE constant is enabled.', 'piv-all-in-one-optimizer-speed' ),
				'added'      => __( 'WP_CACHE was added to wp-config.php and takes effect from the next request.', 'piv-all-in-one-optimizer-speed' ),
				'missing'    => __( 'WP_CACHE will be added to wp-config.php after you enable the cache and save.', 'piv-all-in-one-optimizer-speed' ),
				'off'        => __( 'WP_CACHE is disabled in wp-config.php. Change it to define( \'WP_CACHE\', true );', 'piv-all-in-one-optimizer-speed' ),
				'unwritable' => __( 'Could not modify wp-config.php: add define( \'WP_CACHE\', true ); manually.', 'piv-all-in-one-optimizer-speed' ),
			][ $state ] ?? '',
		];
		$dropin = \Lumen\Cache\Installer::dropin_status();
		$items[] = [
			'ok'   => $dropin === 'ours' ? true : false,
			'text' => [
				'ours'    => __( 'The advanced-cache.php drop-in is installed.', 'piv-all-in-one-optimizer-speed' ),
				'missing' => __( 'The advanced-cache.php drop-in will be installed after you enable the cache and save.', 'piv-all-in-one-optimizer-speed' ),
				'foreign' => __( 'A foreign advanced-cache.php was found (another cache plugin). Disable it, otherwise the All-in-One Optimizer cache will not work.', 'piv-all-in-one-optimizer-speed' ),
			][ $dropin ],
		];
		$dir = \Lumen\Cache\Config::dir();
		$items[] = [ 'ok' => wp_mkdir_p( $dir ) && is_writable( $dir ), 'text' => __( 'The cache directory is writable.', 'piv-all-in-one-optimizer-speed' ) ]; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Reports cache-directory permissions without prompting for filesystem credentials.

		$others = array_filter( [
			'LiteSpeed Cache'   => defined( 'LSCWP_V' ),
			'WP Rocket'         => defined( 'WP_ROCKET_VERSION' ),
			'W3 Total Cache'    => defined( 'W3TC' ),
			'WP Super Cache'    => defined( 'WPCACHEHOME' ),
			'WP Fastest Cache'  => defined( 'WPFC_MAIN_PATH' ),
			'FlyingPress'       => defined( 'FLYING_PRESS_VERSION' ),
			'WP-Optimize'       => defined( 'WPO_VERSION' ),
			'SG Optimizer'      => defined( 'SiteGround_Optimizer\\VERSION' ),
			'Autoptimize'       => defined( 'AUTOPTIMIZE_PLUGIN_VERSION' ),
			'Perfmatters'       => defined( 'PERFMATTERS_VERSION' ),
			'Jetpack Boost'     => defined( 'JETPACK_BOOST_VERSION' ),
			'Smush'             => defined( 'WP_SMUSH_VERSION' ),
			'Imagify'           => defined( 'IMAGIFY_VERSION' ),
			'ShortPixel'        => defined( 'SHORTPIXEL_IMAGE_OPTIMISER_VERSION' ),
		] );
		if ( $others ) {
			/* translators: %s: plugin names */
			$items[] = [ 'ok' => false, 'text' => sprintf( __( 'Another optimization plugin is active: %s. Turn off the overlapping features (page caching, minification, lazy loading, image compression) in one of them to avoid conflicts.', 'piv-all-in-one-optimizer-speed' ), implode( ', ', array_keys( $others ) ) ) ];
		}
		return $items;
	}

	private static function cache(): array {
		$ajax  = wp_doing_ajax(); // heavy status checks are not needed while saving
		$stats = $ajax ? [ 'files' => 0, 'bytes' => 0, 'capped' => false ] : \Lumen\Cache\Purge::stats();
		/* translators: 1: files count, 2: size in MB */
		$stat_text = sprintf( __( 'In cache: %1$s pages, %2$s MB', 'piv-all-in-one-optimizer-speed' ), number_format_i18n( $stats['files'] ) . ( $stats['capped'] ? '+' : '' ), number_format_i18n( $stats['bytes'] / 1048576, 1 ) );
		$ph_uri  = '/example/(.*)';
		return [
			'id'       => 'cache',
			'label'    => __( 'Cache', 'piv-all-in-one-optimizer-speed' ),
			'icon'     => 'cache',
			'tone'     => 'mint',
			'title'    => __( 'Cache', 'piv-all-in-one-optimizer-speed' ),
			'lead'     => __( 'Ready HTML pages are served without starting WordPress. The cache clears itself when content changes.', 'piv-all-in-one-optimizer-speed' ),
			'sections' => [
				[
					'id' => 'page', 'w' => 7, 'tone' => 'mint',
					'title' => __( 'Page Caching', 'piv-all-in-one-optimizer-speed' ),
					'desc'  => __( 'Caches the already optimized HTML for visitors who are not logged in. The cart, checkout, account, admin and form pages are not cached.', 'piv-all-in-one-optimizer-speed' ),
					'fields' => [
						self::toggle( 'cache_enable', __( 'Enable Page Caching', 'piv-all-in-one-optimizer-speed' ), __( 'Creates a file cache and installs the advanced-cache.php drop-in. Turn off page caching in other plugins (LiteSpeed Cache, WP Rocket, etc.).', 'piv-all-in-one-optimizer-speed' ) ),
						self::toggle( 'cache_mobile', __( 'Cache for Mobile Devices', 'piv-all-in-one-optimizer-speed' ), __( 'If disabled, mobile visitors get pages without the cache.', 'piv-all-in-one-optimizer-speed' ) ),
						self::toggle( 'cache_mobile_separate', __( 'Separate Cache for Mobile', 'piv-all-in-one-optimizer-speed' ), __( 'Needed if the mobile version differs from the desktop one.', 'piv-all-in-one-optimizer-speed' ), [ 'show_if' => [ 'field' => 'cache_mobile', 'value' => true ] ] ),
						self::toggle( 'cache_logged_user', __( 'Cache for Logged-in Users', 'piv-all-in-one-optimizer-speed' ), __( 'A separate set of files for each user. Useful for sites with private content; usually not needed for regular sites.', 'piv-all-in-one-optimizer-speed' ) ),
						[ 'key' => 'cache_health', 'type' => 'info', 'label' => __( 'Status', 'piv-all-in-one-optimizer-speed' ), 'items' => $ajax ? [] : self::cache_health() ],
					],
				],
				[
					'id' => 'life', 'w' => 5, 'tone' => 'sky',
					'title' => __( 'Cache Lifespan', 'piv-all-in-one-optimizer-speed' ),
					'desc'  => __( 'After this time the cache is cleared automatically (0 means the maximum allowed, 12 hours).', 'piv-all-in-one-optimizer-speed' ),
					'fields' => [
						[ 'key' => 'cache_lifespan', 'type' => 'number', 'label' => __( 'Clear cache after', 'piv-all-in-one-optimizer-speed' ), 'help' => __( '10 hours or less is recommended: WordPress nonces in cached pages are valid for up to 24 hours.', 'piv-all-in-one-optimizer-speed' ), 'min' => 0, 'max' => 8760, 'default' => 10 ],
						[ 'key' => 'cache_lifespan_unit', 'type' => 'select', 'label' => __( 'Unit', 'piv-all-in-one-optimizer-speed' ), 'options' => [ 'hours' => __( 'hours', 'piv-all-in-one-optimizer-speed' ), 'days' => __( 'days', 'piv-all-in-one-optimizer-speed' ) ] ],
					],
				],
				[
					'under' => 'life', 'id' => 'browser', 'w' => 12, 'tone' => 'butter',
					'title' => __( 'Browser Caching', 'piv-all-in-one-optimizer-speed' ),
					'desc'  => __( 'Tells visitors\' browsers to keep images, fonts, stylesheets and scripts, so repeat visits load faster.', 'piv-all-in-one-optimizer-speed' ),
					'fields' => [
						self::toggle( 'browser_cache', __( 'Cache Static Files in the Browser', 'piv-all-in-one-optimizer-speed' ), __( 'Adds Expires rules to .htaccess (Apache and LiteSpeed): images, fonts and media for 1 year, stylesheets and scripts for 1 month. The rules are removed when you turn this off or deactivate the plugin.', 'piv-all-in-one-optimizer-speed' ) ),
						[ 'key' => 'browser_cache_status', 'type' => 'info', 'label' => __( 'Status', 'piv-all-in-one-optimizer-speed' ), 'items' => $ajax ? [] : [ \Lumen\Cache\BrowserCache::status() ] ],
					],
				],
				[
					'id' => 'rules', 'w' => 12, 'tone' => 'peach',
					'title' => __( 'Advanced Rules', 'piv-all-in-one-optimizer-speed' ),
					'desc'  => __( 'Exceptions and additional caching conditions.', 'piv-all-in-one-optimizer-speed' ),
					'fields' => [
						[ 'key' => 'cache_reject_uri', 'type' => 'lines', 'label' => __( 'Never Cache URLs', 'piv-all-in-one-optimizer-speed' ), 'help' => __( 'One URL per line. The domain is removed automatically. (.*) matches all addresses under the given path.', 'piv-all-in-one-optimizer-speed' ), 'placeholder' => $ph_uri ],
						[ 'key' => 'cache_reject_cookies', 'type' => 'lines', 'label' => __( 'Never Cache by Cookie', 'piv-all-in-one-optimizer-speed' ), 'help' => __( 'Full or leading cookie names: if a visitor has one, they do not get the cache. WooCommerce, commenters and password-protected posts are already handled.', 'piv-all-in-one-optimizer-speed' ), 'placeholder' => 'my_cookie_' ],
						[ 'key' => 'cache_vary_cookies', 'type' => 'lines', 'label' => __( 'Separate Cache by Cookie', 'piv-all-in-one-optimizer-speed' ), 'help' => __( 'Exact cookie names: each value gets its own cached copy (for example a currency or language cookie). Only for cookies with a few short values (letters, digits, - _ .); anything else is not cached.', 'piv-all-in-one-optimizer-speed' ), 'placeholder' => 'currency' ],
						[ 'key' => 'cache_reject_ua', 'type' => 'lines', 'label' => __( 'Never Serve Cache to User Agents', 'piv-all-in-one-optimizer-speed' ), 'help' => __( 'User-Agent strings for which the cache is not used. (.*) matches any fragment.', 'piv-all-in-one-optimizer-speed' ), 'placeholder' => '(.*)Mobile(.*)Safari(.*)' ],
						[ 'key' => 'cache_purge_pages', 'type' => 'lines', 'label' => __( 'Always Purge URLs', 'piv-all-in-one-optimizer-speed' ), 'help' => __( 'Addresses whose cache is removed every time any post or page changes. (.*) matches everything under the given path.', 'piv-all-in-one-optimizer-speed' ), 'placeholder' => '/sidebar-page/' ],
						[ 'key' => 'cache_query_strings', 'type' => 'lines', 'label' => __( 'Cache Query Strings', 'piv-all-in-one-optimizer-speed' ), 'help' => __( 'Names of parameters for which pages are cached separately (for example, lang). Marketing utm_*, fbclid and gclid are ignored automatically; pages with other parameters are not cached.', 'piv-all-in-one-optimizer-speed' ), 'placeholder' => 'lang' ],
					],
				],
				[
					'id' => 'manage', 'w' => 12, 'tone' => 'sage',
					'title' => __( 'Cache Management', 'piv-all-in-one-optimizer-speed' ),
					'desc'  => __( 'Use the "Purge all cache" button at the top of this page to clear every cache of the plugin at once.', 'piv-all-in-one-optimizer-speed' ),
					'fields' => [
						[ 'key' => 'cache_stats', 'type' => 'info', 'label' => __( 'Statistics', 'piv-all-in-one-optimizer-speed' ), 'items' => [ [ 'ok' => null, 'text' => $stat_text ] ] ],
					],
				],
			],
		];
	}

	/* ---------- File Optimization ---------- */

	private static function files(): array {
		$ph_css = '/wp-content/plugins/some-plugin/(.*).css';
		$ph_js  = '/wp-content/themes/some-theme/(.*).js';
		$groups = \Lumen\Modules\Files\DelayLists::groups();
		return [
			'id'       => 'files',
			'label'    => __( 'File Optimization', 'piv-all-in-one-optimizer-speed' ),
			'icon'     => 'layers',
			'tone'     => 'sky',
			'title'    => __( 'File Optimization', 'piv-all-in-one-optimizer-speed' ),
			'lead'     => __( 'Smaller CSS and JavaScript, delayed script execution.', 'piv-all-in-one-optimizer-speed' ),
			'sections' => [
				[
					'id' => 'css', 'w' => 6, 'tone' => 'sky',
					'title' => __( 'CSS Files', 'piv-all-in-one-optimizer-speed' ),
					'desc'  => __( 'Removes whitespace and comments to reduce the file size.', 'piv-all-in-one-optimizer-speed' ),
					'fields' => [
						self::toggle( 'minify_css', __( 'Minify CSS Files', 'piv-all-in-one-optimizer-speed' ), __( 'Minifies local CSS. Already minified (.min.css) and external files are skipped.', 'piv-all-in-one-optimizer-speed' ) ),
						[
							'key' => 'exclude_css', 'type' => 'lines', 'label' => __( 'Excluded CSS Files', 'piv-all-in-one-optimizer-speed' ),
							'help' => __( 'One URL per line. The domain is removed automatically. (.*) is a wildcard.', 'piv-all-in-one-optimizer-speed' ),
							'placeholder' => $ph_css, 'show_if' => [ 'field' => 'minify_css', 'value' => true ],
						],
						self::toggle( 'remove_unused_css', __( 'Remove Unused CSS', 'piv-all-in-one-optimizer-speed' ), __( 'For each page keeps only the rules whose classes, ids and tags are in the HTML or can be added by scripts. Recommended for the best speed. Test thoroughly!', 'piv-all-in-one-optimizer-speed' ) , [ 'show_if' => [ 'field' => 'async_css', 'value' => false ] ] ),
						[
							'key' => 'remove_unused_css_safelist', 'type' => 'lines', 'label' => __( 'CSS Safelist', 'piv-all-in-one-optimizer-speed' ),
							'help' => __( 'File names, IDs, classes or tags that must not be removed (one per line). A file is left untouched; a class, id or tag is treated as used.', 'piv-all-in-one-optimizer-speed' ),
							'placeholder' => "/wp-content/plugins/some-plugin/(.*).css\n.css-class\n#css_id\ntag", 'show_if' => [ 'field' => 'remove_unused_css', 'value' => true ],
						],
						self::toggle( 'remove_unused_css_learn', __( 'Learn Classes Added by Scripts', 'piv-all-in-one-optimizer-speed' ), __( 'On a sample of guest page views a small script reports class names that JavaScript adds after the page loads (menus, sliders, popups, elements built by scripts). Names reported by at least two visits are kept in the used CSS, so those rules are no longer removed by mistake. Only names are sent, never CSS.', 'piv-all-in-one-optimizer-speed' ), [ 'show_if' => [ 'field' => 'remove_unused_css', 'value' => true ] ] ),
						self::toggle( 'async_css', __( 'Load CSS Asynchronously', 'piv-all-in-one-optimizer-speed' ), __( 'Stylesheets stop blocking rendering and load in the background. Works only when critical CSS is available (automatic or provided below). Cannot be combined with removing unused CSS.', 'piv-all-in-one-optimizer-speed' ), [ 'show_if' => [ 'field' => 'remove_unused_css', 'value' => false ] ] ),
						self::toggle( 'critical_css_auto', __( 'Generate Critical CSS Automatically', 'piv-all-in-one-optimizer-speed' ), __( 'Guest visitors report which classes, ids and tags are visible on the first screen of each template (front page, single posts of a type, category pages, each page-builder page...), separately for phones and desktops. After a few visits the critical CSS is cut from your own stylesheets on the server; until then the stylesheets stay render-blocking. With one shared cache file for phones and desktops only desktop visits are measured. Check the result on your main templates.', 'piv-all-in-one-optimizer-speed' ), [ 'show_if' => [ 'field' => 'async_css', 'value' => true ] ] ),
						[
							'key' => 'critical_css', 'type' => 'code', 'label' => __( 'Critical CSS', 'piv-all-in-one-optimizer-speed' ),
							'help' => __( 'Styles for the first screen that are inserted into <head> on every page, before the automatic ones. Without any critical CSS the page would be unstyled until the CSS loads, so async loading is not enabled while there is none.', 'piv-all-in-one-optimizer-speed' ),
							'placeholder' => 'body{margin:0}.site-header{...}', 'show_if' => [ 'field' => 'async_css', 'value' => true ],
						],
						[
							'key' => 'async_css_exclusions', 'type' => 'lines', 'label' => __( 'Excluded CSS Files (async)', 'piv-all-in-one-optimizer-speed' ),
							'help' => __( 'URLs or keywords of stylesheets that must stay render-blocking (one per line).', 'piv-all-in-one-optimizer-speed' ),
							'placeholder' => '/wp-content/themes/some-theme/(.*).css', 'show_if' => [ 'field' => 'async_css', 'value' => true ],
						],
					],
				],
				[
					'id' => 'js', 'w' => 6, 'tone' => 'lavender',
					'title' => __( 'JavaScript Files', 'piv-all-in-one-optimizer-speed' ),
					'desc'  => __( 'Minification and deferred loading of scripts.', 'piv-all-in-one-optimizer-speed' ),
					'fields' => [
						self::toggle( 'minify_js', __( 'Minify JavaScript Files', 'piv-all-in-one-optimizer-speed' ), __( 'Minifies local JS. Already minified (.min.js) and external files are skipped.', 'piv-all-in-one-optimizer-speed' ) ),
						[
							'key' => 'exclude_js', 'type' => 'lines', 'label' => __( 'Excluded JavaScript Files', 'piv-all-in-one-optimizer-speed' ),
							'help' => __( 'One URL per line. (.*) is a wildcard.', 'piv-all-in-one-optimizer-speed' ),
							'placeholder' => $ph_js, 'show_if' => [ 'field' => 'minify_js', 'value' => true ],
						],
						self::toggle( 'defer_js', __( 'Load JavaScript Deferred', 'piv-all-in-one-optimizer-speed' ), __( 'Adds defer to scripts so they do not block page rendering.', 'piv-all-in-one-optimizer-speed' ) ),
						[
							'key' => 'exclude_defer_js', 'type' => 'lines', 'label' => __( 'Excluded JavaScript Files', 'piv-all-in-one-optimizer-speed' ),
							'help' => __( 'URLs or keywords of scripts that must not be deferred (one per line).', 'piv-all-in-one-optimizer-speed' ),
							'placeholder' => $ph_js, 'show_if' => [ 'field' => 'defer_js', 'value' => true ],
						],
					],
				],
				[
					'id' => 'delay', 'w' => 12, 'tone' => 'peach',
					'title' => __( 'Delay JavaScript Execution', 'piv-all-in-one-optimizer-speed' ),
					'desc'  => __( 'Scripts run after the visitor first interacts with the page: scrolling, clicking, touching or pressing a key. This noticeably reduces page blocking.', 'piv-all-in-one-optimizer-speed' ),
					'fields' => [
						self::toggle( 'delay_js', __( 'Delay JavaScript Execution', 'piv-all-in-one-optimizer-speed' ), __( 'Improves speed by delaying the loading and execution of all scripts until the first interaction. The first click is not lost: it runs after the scripts have loaded.', 'piv-all-in-one-optimizer-speed' ) ),
						[
							'key' => 'delay_js_exclusions_selected', 'type' => 'checklist', 'label' => __( 'One-click Exclusions', 'piv-all-in-one-optimizer-speed' ),
							'help' => __( 'If an element must appear immediately, choose the related plugin, theme or service. Only active plugins and the active theme are shown.', 'piv-all-in-one-optimizer-speed' ),
							'groups' => $groups, 'show_if' => [ 'field' => 'delay_js', 'value' => true ],
						],
						[
							'key' => 'delay_js_exclusions', 'type' => 'lines', 'label' => __( 'Excluded JavaScript Files', 'piv-all-in-one-optimizer-speed' ),
							'help' => __( 'URLs or keywords that identify inline scripts or files (one per line). Regular expressions are supported; the match is searched in the whole script tag.', 'piv-all-in-one-optimizer-speed' ),
							'placeholder' => "/wp-content/themes/some-theme/(.*).js\nmy-inline-keyword", 'show_if' => [ 'field' => 'delay_js', 'value' => true ],
						],
						self::toggle( 'delay_js_execution_safe_mode', __( 'Safe Mode for Delay JS', 'piv-all-in-one-optimizer-speed' ), __( 'Does not delay internal scripts (wp-content, wp-includes) and jQuery: only third-party scripts are delayed.', 'piv-all-in-one-optimizer-speed' ), [ 'show_if' => [ 'field' => 'delay_js', 'value' => true ] ] ),
						[ 'key' => 'delay_js_timeout', 'type' => 'number', 'label' => __( 'Delay JS Fallback Timeout (seconds)', 'piv-all-in-one-optimizer-speed' ), 'help' => __( 'Delayed scripts are also started after this many seconds without any interaction, so analytics still sees visits that do not scroll or click. 0 waits for interaction only (visitors who never scroll or click, including most bots, then never run these scripts).', 'piv-all-in-one-optimizer-speed' ), 'min' => 0, 'max' => 60, 'default' => 10, 'show_if' => [ 'field' => 'delay_js', 'value' => true ] ],
					],
				],
			],
		];
	}

	/* ---------- Media ---------- */

	private static function media(): array {
		return [
			'id'       => 'media',
			'label'    => __( 'Media', 'piv-all-in-one-optimizer-speed' ),
			'icon'     => 'image',
			'tone'     => 'lavender',
			'title'    => __( 'Media', 'piv-all-in-one-optimizer-speed' ),
			'lead'     => __( 'Images, videos and fonts are loaded only when they are needed.', 'piv-all-in-one-optimizer-speed' ),
			'sections' => [
				[
					'id' => 'lazyload', 'w' => 7, 'tone' => 'lavender',
					'title' => __( 'LazyLoad', 'piv-all-in-one-optimizer-speed' ),
					'desc'  => __( 'Images and videos load only when they approach the viewport. This shortens loading time and reduces the number of requests.', 'piv-all-in-one-optimizer-speed' ),
					'fields' => [
						self::toggle( 'lazyload_images', __( 'Enable for images', 'piv-all-in-one-optimizer-speed' ), __( 'Replaces src with a light placeholder and loads the original while scrolling. Images with preload/fetchpriority=high are skipped.', 'piv-all-in-one-optimizer-speed' ) ),
						self::toggle( 'lazyload_css_bg', __( 'Enable for CSS background images', 'piv-all-in-one-optimizer-speed' ), __( 'Background images from stylesheets, <style> blocks and style attributes load when the element approaches the viewport. CSS copies are stored in the cache.', 'piv-all-in-one-optimizer-speed' ) ),
						self::toggle( 'lazyload_iframes', __( 'Enable for iframes and videos', 'piv-all-in-one-optimizer-speed' ), __( 'Defers iframes (maps, video players, widgets).', 'piv-all-in-one-optimizer-speed' ) ),
						self::toggle( 'lazyload_youtube', __( 'Replace YouTube iframe with a preview image', 'piv-all-in-one-optimizer-speed' ), __( 'Off by default. The player loads only after clicking the preview; the preview image itself is loaded from i.ytimg.com (Google) by the visitor\'s browser.', 'piv-all-in-one-optimizer-speed' ), [ 'show_if' => [ 'field' => 'lazyload_iframes', 'value' => true ] ] ),
						[
							'key' => 'exclude_lazyload', 'type' => 'lines', 'label' => __( 'Excluded images or iframes', 'piv-all-in-one-optimizer-speed' ),
							'help' => __( 'Keywords from the tag code or CSS rule (file name, CSS class, domain), one per line.', 'piv-all-in-one-optimizer-speed' ),
							'placeholder' => "example-image.jpg\nslider-image\nbackground-image-style.css",
						],
					],
				],
				[
					'id' => 'dimensions', 'w' => 5, 'tone' => 'sky',
					'title' => __( 'Image Dimensions', 'piv-all-in-one-optimizer-speed' ),
					'desc'  => __( 'Adds missing width and height attributes. This prevents layout shifts while loading.', 'piv-all-in-one-optimizer-speed' ),
					'fields' => [
						self::toggle( 'image_dimensions', __( 'Add missing image dimensions', 'piv-all-in-one-optimizer-speed' ), __( 'Local files only. External images and <picture> are skipped.', 'piv-all-in-one-optimizer-speed' ) ),
					],
				],
				[
					'under' => 'dimensions', 'id' => 'atf', 'w' => 5, 'tone' => 'mint',
					'title' => __( 'Above the Fold', 'piv-all-in-one-optimizer-speed' ),
					'desc'  => __( 'The plugin detects what the visitor sees immediately and loads it first.', 'piv-all-in-one-optimizer-speed' ),
					'fields' => [
						self::toggle( 'optimize_lcp', __( 'Optimize LCP and above-the-fold images', 'piv-all-in-one-optimizer-speed' ), __( 'During a guest visit the LCP element and above-the-fold images are detected for each page and device type. LCP gets preload and high priority, and these images are not lazy loaded. With one shared cache file for phones and desktops, only desktop visits are measured.', 'piv-all-in-one-optimizer-speed' ) ),
					],
				],
				[
					'under' => 'dimensions', 'id' => 'fonts', 'w' => 7, 'tone' => 'sage',
					'title' => __( 'Fonts', 'piv-all-in-one-optimizer-speed' ),
					'desc'  => __( 'Fewer connections to external servers and more stable text rendering.', 'piv-all-in-one-optimizer-speed' ),
					'fields' => [
						self::toggle( 'preload_fonts', __( 'Preload fonts', 'piv-all-in-one-optimizer-speed' ), __( 'Preloads above-the-fold fonts. This stabilizes the layout and speeds up text LCP elements. The list is detected automatically.', 'piv-all-in-one-optimizer-speed' ) ),
						self::toggle( 'self_host_google_fonts', __( 'Self-host Google Fonts', 'piv-all-in-one-optimizer-speed' ), __( 'Off by default. When enabled, your server connects to fonts.googleapis.com and fonts.gstatic.com to download the fonts used by your pages and then serves local copies. Links are rewritten and Preconnect/dns-prefetch to Google are removed.', 'piv-all-in-one-optimizer-speed' ) ),
					],
				],
			],
		];
	}

	/* ---------- Image Optimization ---------- */

	/** @return array<int,array{ok:?bool,text:string}> */
	private static function image_health(): array {
		$items = [];
		$gd      = extension_loaded( 'gd' );
		$imagick = extension_loaded( 'imagick' );
		$items[] = [
			'ok'   => $gd || $imagick,
			'text' => $gd || $imagick
				/* translators: %s: PHP extension name(s) */
				? sprintf( __( 'Local image library available: %s.', 'piv-all-in-one-optimizer-speed' ), trim( ( $imagick ? 'Imagick ' : '' ) . ( $gd ? 'GD' : '' ) ) )
				: __( 'No local image library (GD or Imagick) is available. Ask your host to enable one; compression will not run without it.', 'piv-all-in-one-optimizer-speed' ),
		];
		if ( $gd || $imagick ) {
			$items[] = [
				'ok'   => \Lumen\Modules\Media\ImageOptimize\Compressor::has_avif(),
				'text' => \Lumen\Modules\Media\ImageOptimize\Compressor::has_avif()
					? __( 'AVIF generation is supported on this server.', 'piv-all-in-one-optimizer-speed' )
					: __( 'AVIF generation is not supported here; WebP still works. AVIF selections are skipped.', 'piv-all-in-one-optimizer-speed' ),
			];
			$lossless_webp = \Lumen\Modules\Media\ImageOptimize\Compressor::has_lossless_webp();
			$lossless_avif = \Lumen\Modules\Media\ImageOptimize\Compressor::has_lossless_avif();
			$items[]       = [
				'ok'   => $lossless_webp || $lossless_avif,
				'text' => $lossless_webp || $lossless_avif
					/* translators: %s: comma separated list of formats */
					? sprintf( __( 'True lossless PNG conversion is available for: %s.', 'piv-all-in-one-optimizer-speed' ), trim( implode( ', ', array_filter( [ $lossless_webp ? 'WebP' : '', $lossless_avif ? 'AVIF' : '' ] ) ) ) )
					: __( 'True lossless PNG conversion needs Imagick; it is not available here, so Lossless options are hidden.', 'piv-all-in-one-optimizer-speed' ),
			];
		}
		$stats = \Lumen\Modules\Media\ImageOptimize\Store::get_stats();
		$items[] = [
			'ok'   => null,
			/* translators: 1: bytes saved so far, 2: number of images still to optimize */
			'text' => sprintf( __( 'Saved so far: %1$s. Images left to optimize: %2$s.', 'piv-all-in-one-optimizer-speed' ), size_format( $stats['savings'] ), number_format_i18n( $stats['to_optimize'] ) ),
		];
		return $items;
	}

	private static function image_optimization(): array {
		$sizes          = \Lumen\Modules\Media\ImageOptimize\Store::registered_sizes();
		$lossless_webp  = \Lumen\Modules\Media\ImageOptimize\Compressor::has_lossless_webp();
		$lossless_avif  = \Lumen\Modules\Media\ImageOptimize\Compressor::has_lossless_avif();
		return [
			'id'       => 'image_optimization',
			'label'    => __( 'Image Optimization', 'piv-all-in-one-optimizer-speed' ),
			'icon'     => 'images',
			'tone'     => 'sage',
			'title'    => __( 'Image Optimization', 'piv-all-in-one-optimizer-speed' ),
			'lead'     => __( 'Local compression, resizing and WebP/AVIF — no external service is contacted.', 'piv-all-in-one-optimizer-speed' ),
			'sections' => [
				[
					'id' => 'compression', 'w' => 6, 'tone' => 'sage',
					'title' => __( 'Compression', 'piv-all-in-one-optimizer-speed' ),
					'desc'  => __( 'Runs on this server using GD or Imagick, whichever is available.', 'piv-all-in-one-optimizer-speed' ),
					'fields' => [
						self::toggle( 'img_auto_compress', __( 'Automatic Compression', 'piv-all-in-one-optimizer-speed' ), __( 'Compress new images automatically as they are uploaded.', 'piv-all-in-one-optimizer-speed' ) ),
						[
							'key' => 'img_compression_mode', 'type' => 'select', 'label' => __( 'Compression Mode', 'piv-all-in-one-optimizer-speed' ),
							'help' => __( 'Sets the default WebP/AVIF quality below (Basic favors quality, Super favors file size); recompresses the original image itself at a matching quality.', 'piv-all-in-one-optimizer-speed' ),
							'options' => [ 'basic' => __( 'Basic', 'piv-all-in-one-optimizer-speed' ), 'medium' => __( 'Medium', 'piv-all-in-one-optimizer-speed' ), 'super' => __( 'Super', 'piv-all-in-one-optimizer-speed' ) ],
						],
						self::toggle( 'img_remove_metadata', __( 'Remove Metadata', 'piv-all-in-one-optimizer-speed' ), __( 'Strips EXIF, IPTC and other embedded metadata.', 'piv-all-in-one-optimizer-speed' ) ),
						self::toggle( 'img_optimize_originals', __( 'Optimize Original Images', 'piv-all-in-one-optimizer-speed' ), __( 'Also compresses the originally uploaded full-size file, not only its generated sizes.', 'piv-all-in-one-optimizer-speed' ) ),
					],
				],
				[
					'id' => 'backup', 'w' => 6, 'tone' => 'blush',
					'title' => __( 'Backup and Restore', 'piv-all-in-one-optimizer-speed' ),
					'desc'  => __( 'Keep a copy of each original so compression is never a one-way trip.', 'piv-all-in-one-optimizer-speed' ),
					'fields' => [
						self::toggle( 'img_backup_original', __( 'Backup Original Images', 'piv-all-in-one-optimizer-speed' ), __( 'Keeps a copy of each original file before it is first compressed, so it can be restored later.', 'piv-all-in-one-optimizer-speed' ) ),
						[ 'key' => 'img_restore', 'type' => 'action', 'action' => 'img_restore', 'label' => __( 'Restore All Images', 'piv-all-in-one-optimizer-speed' ), 'help' => __( 'Restores every backed-up original and discards its compressed copies and WebP/AVIF siblings.', 'piv-all-in-one-optimizer-speed' ), 'button' => __( 'Restore All Images', 'piv-all-in-one-optimizer-speed' ) ],
					],
				],
				[
					'id' => 'resize', 'w' => 6, 'tone' => 'peach',
					'title' => __( 'Resize on Upload', 'piv-all-in-one-optimizer-speed' ),
					'desc'  => __( 'Caps the dimensions of newly uploaded images.', 'piv-all-in-one-optimizer-speed' ),
					'fields' => [
						self::toggle( 'img_resize_enabled', __( 'Automatic Resizing', 'piv-all-in-one-optimizer-speed' ), __( 'Resizes images down to the dimensions below as they are uploaded.', 'piv-all-in-one-optimizer-speed' ) ),
						[ 'key' => 'img_resize_width', 'type' => 'number', 'label' => __( 'Max Width', 'piv-all-in-one-optimizer-speed' ), 'help' => __( 'Maximum width in pixels.', 'piv-all-in-one-optimizer-speed' ), 'min' => 0, 'max' => 10000, 'default' => 2560, 'show_if' => [ 'field' => 'img_resize_enabled', 'value' => true ] ],
						[ 'key' => 'img_resize_height', 'type' => 'number', 'label' => __( 'Max Height', 'piv-all-in-one-optimizer-speed' ), 'help' => __( 'Maximum height in pixels.', 'piv-all-in-one-optimizer-speed' ), 'min' => 0, 'max' => 10000, 'default' => 2560, 'show_if' => [ 'field' => 'img_resize_enabled', 'value' => true ] ],
						self::toggle( 'img_large_resize_enabled', __( 'Resize Large Originals', 'piv-all-in-one-optimizer-speed' ), __( 'Scales down originals above the width below before WordPress stores them, ahead of generating the smaller sizes.', 'piv-all-in-one-optimizer-speed' ), [ 'show_if' => [ 'field' => 'img_disable_scaled', 'value' => false ] ] ),
						[ 'key' => 'img_large_width', 'type' => 'number', 'label' => __( 'Threshold Width', 'piv-all-in-one-optimizer-speed' ), 'help' => __( 'Maximum width in pixels for stored originals.', 'piv-all-in-one-optimizer-speed' ), 'min' => 0, 'max' => 10000, 'default' => 2560, 'show_if' => [ [ 'field' => 'img_large_resize_enabled', 'value' => true ], [ 'field' => 'img_disable_scaled', 'value' => false ] ] ],
						self::toggle( 'img_disable_scaled', __( 'Disable Scaled Images', 'piv-all-in-one-optimizer-speed' ), __( 'Keeps uploaded originals at full resolution; overrides resizing above. This is a WordPress core setting (big_image_size_threshold).', 'piv-all-in-one-optimizer-speed' ) ),
					],
				],
				[
					'id' => 'sizes', 'w' => 6, 'tone' => 'lavender',
					'title' => __( 'Image Sizes', 'piv-all-in-one-optimizer-speed' ),
					'desc'  => __( 'Sizes left unchecked are skipped during compression.', 'piv-all-in-one-optimizer-speed' ),
					'fields' => [
						[ 'key' => 'img_sizes', 'type' => 'sizes', 'label' => __( 'Sizes to Compress', 'piv-all-in-one-optimizer-speed' ), 'options' => $sizes ],
					],
				],
				[
					'id' => 'nextgen', 'w' => 6, 'tone' => 'mint',
					'title' => __( 'Next-Gen Formats', 'piv-all-in-one-optimizer-speed' ),
					'desc'  => __( 'Generates WebP/AVIF copies and serves them automatically to browsers that support them. JPEG and PNG sources have separate quality settings.', 'piv-all-in-one-optimizer-speed' ),
					'fields' => array_merge(
						[
							self::toggle( 'img_nextgen_enabled', __( 'Enable Next-Gen Formats', 'piv-all-in-one-optimizer-speed' ), __( 'JPEG and PNG images get a WebP/AVIF sibling file, served through a <picture> element with matching responsive sizes, plus a script for images added after the page loads.', 'piv-all-in-one-optimizer-speed' ) ),
							self::toggle( 'img_nextgen_backgrounds', __( 'Also Convert CSS Background Images', 'piv-all-in-one-optimizer-speed' ), __( 'Applies the same WebP/AVIF conversion to background-image declarations — inline styles, <style> blocks and local linked stylesheets (e.g. page-builder CSS files).', 'piv-all-in-one-optimizer-speed' ), [ 'show_if' => [ 'field' => 'img_nextgen_enabled', 'value' => true ] ] ),
							[
								'key' => 'img_nextgen_format', 'type' => 'select', 'label' => __( 'Format', 'piv-all-in-one-optimizer-speed' ),
								'help' => __( 'AVIF compresses further but takes longer to generate and needs a newer image library.', 'piv-all-in-one-optimizer-speed' ),
								'options' => [ 'webp' => __( 'WebP', 'piv-all-in-one-optimizer-speed' ), 'avif' => __( 'AVIF', 'piv-all-in-one-optimizer-speed' ), 'both' => __( 'Both', 'piv-all-in-one-optimizer-speed' ) ],
								'show_if' => [ 'field' => 'img_nextgen_enabled', 'value' => true ],
							],
							[
								'key' => 'img_jpeg_webp_quality', 'type' => 'number', 'label' => __( 'JPEG → WebP Quality', 'piv-all-in-one-optimizer-speed' ),
								'help' => __( 'Auto-filled from Compression Mode above; override it here if you like.', 'piv-all-in-one-optimizer-speed' ),
								'min' => 0, 'max' => 100, 'default' => 85, 'show_if' => [ 'field' => 'img_nextgen_enabled', 'value' => true ],
							],
							[
								'key' => 'img_jpeg_avif_quality', 'type' => 'number', 'label' => __( 'JPEG → AVIF Quality', 'piv-all-in-one-optimizer-speed' ),
								'help' => __( 'Auto-filled from Compression Mode above; override it here if you like.', 'piv-all-in-one-optimizer-speed' ),
								'min' => 0, 'max' => 100, 'default' => 75, 'show_if' => [ 'field' => 'img_nextgen_enabled', 'value' => true ],
							],
						],
						$lossless_webp ? [
							self::toggle( 'img_png_webp_lossless', __( 'PNG → WebP: Lossless', 'piv-all-in-one-optimizer-speed' ), __( 'True lossless encoding instead of the quality value below. Best for logos, icons, screenshots and images with text or transparency.', 'piv-all-in-one-optimizer-speed' ), [ 'show_if' => [ 'field' => 'img_nextgen_enabled', 'value' => true ] ] ),
						] : [],
						[
							[
								'key' => 'img_png_webp_quality', 'type' => 'number', 'label' => __( 'PNG → WebP Quality', 'piv-all-in-one-optimizer-speed' ),
								'help' => __( 'Auto-filled from Compression Mode above; override it here if you like.', 'piv-all-in-one-optimizer-speed' ),
								'min' => 0, 'max' => 100, 'default' => 90,
								'show_if' => $lossless_webp
									? [ [ 'field' => 'img_nextgen_enabled', 'value' => true ], [ 'field' => 'img_png_webp_lossless', 'value' => false ] ]
									: [ 'field' => 'img_nextgen_enabled', 'value' => true ],
							],
						],
						$lossless_avif ? [
							self::toggle( 'img_png_avif_lossless', __( 'PNG → AVIF: Lossless', 'piv-all-in-one-optimizer-speed' ), __( 'True lossless encoding instead of the quality value below. Best for logos, icons, screenshots and images with text or transparency.', 'piv-all-in-one-optimizer-speed' ), [ 'show_if' => [ 'field' => 'img_nextgen_enabled', 'value' => true ] ] ),
						] : [],
						[
							[
								'key' => 'img_png_avif_quality', 'type' => 'number', 'label' => __( 'PNG → AVIF Quality', 'piv-all-in-one-optimizer-speed' ),
								'help' => __( 'Auto-filled from Compression Mode above; override it here if you like.', 'piv-all-in-one-optimizer-speed' ),
								'min' => 0, 'max' => 100, 'default' => 80,
								'show_if' => $lossless_avif
									? [ [ 'field' => 'img_nextgen_enabled', 'value' => true ], [ 'field' => 'img_png_avif_lossless', 'value' => false ] ]
									: [ 'field' => 'img_nextgen_enabled', 'value' => true ],
							],
						]
					),
				],
				[
					'id' => 'run', 'w' => 6, 'tone' => 'butter',
					'title' => __( 'Optimize Now', 'piv-all-in-one-optimizer-speed' ),
					'desc'  => __( 'Processes the Media Library in the background, in small batches, so it never times out a request.', 'piv-all-in-one-optimizer-speed' ),
					'fields' => [
						[ 'key' => 'img_health', 'type' => 'info', 'label' => __( 'Status', 'piv-all-in-one-optimizer-speed' ), 'items' => self::image_health() ],
						[ 'key' => 'img_optimize', 'type' => 'action', 'action' => 'img_optimize', 'label' => __( 'Bulk Optimize', 'piv-all-in-one-optimizer-speed' ), 'help' => __( 'Compresses new images and any already optimized at a different compression level than selected above.', 'piv-all-in-one-optimizer-speed' ), 'button' => __( 'Optimize Images', 'piv-all-in-one-optimizer-speed' ), 'img' => true ],
						[ 'key' => 'img_reoptimize', 'type' => 'action', 'action' => 'img_reoptimize', 'label' => __( 'Re-optimize', 'piv-all-in-one-optimizer-speed' ), 'help' => __( 'Forces every image to be reprocessed, even ones already optimized at the current level. Use this after changing metadata, resize or next-gen format settings.', 'piv-all-in-one-optimizer-speed' ), 'button' => __( 'Re-optimize All Images', 'piv-all-in-one-optimizer-speed' ) ],
					],
				],
			],
		];
	}

	/* ---------- Preload ---------- */

	private static function preload(): array {
		$device = [ '' => __( 'All devices', 'piv-all-in-one-optimizer-speed' ), 'desktop' => __( 'Desktop', 'piv-all-in-one-optimizer-speed' ), 'mobile' => __( 'Mobile', 'piv-all-in-one-optimizer-speed' ) ];
		return [
			'id'       => 'preload',
			'label'    => __( 'Preload', 'piv-all-in-one-optimizer-speed' ),
			'icon'     => 'zap',
			'tone'     => 'mint',
			'title'    => __( 'Preload', 'piv-all-in-one-optimizer-speed' ),
			'lead'     => __( 'Resource priorities, connections and preparing the next pages.', 'piv-all-in-one-optimizer-speed' ),
			'sections' => [
				[
					'id' => 'critical', 'w' => 12, 'tone' => 'mint',
					'title' => __( 'Critical Resources', 'piv-all-in-one-optimizer-speed' ),
					'desc'  => __( 'What the browser must get first.', 'piv-all-in-one-optimizer-speed' ),
					'fields' => [
						[
							'key' => 'critical_images', 'type' => 'select', 'label' => __( 'Preload critical images', 'piv-all-in-one-optimizer-speed' ),
							'help' => __( 'How many of the first images on a page to load with high priority.', 'piv-all-in-one-optimizer-speed' ),
							'options' => [ '0' => '0', '1' => '1', '2' => '2', '3' => '3', '4' => '4', '5' => '5' ],
						],
						[
							'key' => 'preload', 'type' => 'repeater', 'label' => __( 'Preload', 'piv-all-in-one-optimizer-speed' ),
							'help' => __( 'Fonts, images, scripts, styles. For a script or style you can enter a handle name instead of a URL.', 'piv-all-in-one-optimizer-speed' ),
							'add' => __( 'Add new', 'piv-all-in-one-optimizer-speed' ), 'required' => 'url',
							'columns' => [
								[ 'name' => 'url', 'type' => 'text', 'label' => 'URL', 'placeholder' => 'https://example.com/font.woff2', 'wide' => true ],
								[ 'name' => 'as', 'type' => 'select', 'label' => __( 'Type', 'piv-all-in-one-optimizer-speed' ), 'options' => [
									'' => __( 'Type…', 'piv-all-in-one-optimizer-speed' ), 'font' => 'font', 'image' => 'image', 'script' => 'script', 'style' => 'style', 'fetch' => 'fetch',
									'audio' => 'audio', 'video' => 'video', 'track' => 'track', 'document' => 'document', 'embed' => 'embed', 'object' => 'object', 'worker' => 'worker',
								] ],
								[ 'name' => 'device', 'type' => 'select', 'label' => __( 'Device', 'piv-all-in-one-optimizer-speed' ), 'options' => $device ],
								[ 'name' => 'locations', 'type' => 'text', 'label' => __( 'Locations', 'piv-all-in-one-optimizer-speed' ), 'placeholder' => 'front,blog,23' ],
								[ 'name' => 'crossorigin', 'type' => 'toggle', 'label' => 'crossorigin', 'advanced' => true ],
							],
						],
						[
							'key' => 'fetch_priority', 'type' => 'repeater', 'label' => __( 'Fetch Priority', 'piv-all-in-one-optimizer-speed' ),
							'help' => __( 'Sets the fetchpriority attribute for link, img, script by a match in the tag or by a parent element.', 'piv-all-in-one-optimizer-speed' ),
							'add' => __( 'Add new', 'piv-all-in-one-optimizer-speed' ), 'required' => 'selector',
							'columns' => [
								[ 'name' => 'selector', 'type' => 'text', 'label' => __( 'Selector', 'piv-all-in-one-optimizer-speed' ), 'placeholder' => 'hero-image.jpg', 'wide' => true ],
								[ 'name' => 'priority', 'type' => 'select', 'label' => __( 'Priority', 'piv-all-in-one-optimizer-speed' ), 'options' => [ 'high' => 'high', 'low' => 'low', 'auto' => 'auto' ] ],
								[ 'name' => 'device', 'type' => 'select', 'label' => __( 'Device', 'piv-all-in-one-optimizer-speed' ), 'options' => $device ],
								[ 'name' => 'locations', 'type' => 'text', 'label' => __( 'Locations', 'piv-all-in-one-optimizer-speed' ), 'placeholder' => 'front,blog,23' ],
								[ 'name' => 'parent', 'type' => 'toggle', 'label' => __( 'Parent element (#id, .class or tag)', 'piv-all-in-one-optimizer-speed' ), 'advanced' => true ],
							],
						],
					],
				],
				[
					'id' => 'speculative', 'w' => 5, 'tone' => 'lavender',
					'title' => __( 'Speculative Loading', 'piv-all-in-one-optimizer-speed' ),
					'desc'  => __( 'Configures the native WordPress Speculation Rules.', 'piv-all-in-one-optimizer-speed' ),
					'fields' => [
						[
							'key' => 'speculative_mode', 'type' => 'select', 'label' => __( 'Mode', 'piv-all-in-one-optimizer-speed' ),
							'options' => [ '' => __( 'Auto (default)', 'piv-all-in-one-optimizer-speed' ), 'prefetch' => __( 'Prefetch', 'piv-all-in-one-optimizer-speed' ), 'prerender' => __( 'Prerender', 'piv-all-in-one-optimizer-speed' ), 'disabled' => __( 'Disabled', 'piv-all-in-one-optimizer-speed' ) ],
						],
						[
							'key' => 'speculative_eagerness', 'type' => 'select', 'label' => __( 'Eagerness', 'piv-all-in-one-optimizer-speed' ),
							'options' => [ '' => __( 'Auto (default)', 'piv-all-in-one-optimizer-speed' ), 'conservative' => __( 'Conservative', 'piv-all-in-one-optimizer-speed' ), 'moderate' => __( 'Moderate', 'piv-all-in-one-optimizer-speed' ), 'eager' => __( 'Eager', 'piv-all-in-one-optimizer-speed' ) ],
						],
					],
				],
				[
					'id' => 'cache', 'w' => 7, 'tone' => 'mint',
					'title' => __( 'Cache Warm-up', 'piv-all-in-one-optimizer-speed' ),
					'desc'  => __( 'Visits public pages discovered from sitemaps to warm this plugin’s page cache and any host cache (for example, LiteSpeed) before visitors arrive.', 'piv-all-in-one-optimizer-speed' ),
					'fields' => [
						self::toggle( 'manual_preload', __( 'Enable Warm-up', 'piv-all-in-one-optimizer-speed' ), __( 'Finds sitemaps (robots.txt, WordPress core, SEO plugins), builds a queue and processes it in the background through WP-Cron with adaptive rate limiting. Updated posts are warmed again, and a LiteSpeed cache purge restarts the warm-up.', 'piv-all-in-one-optimizer-speed' ) ),
						[
							'key' => 'preload_excluded_uri', 'type' => 'lines', 'label' => __( 'Excluded URLs', 'piv-all-in-one-optimizer-speed' ),
							'help' => __( 'One URL per line. Use (.*) for all addresses under the given path.', 'piv-all-in-one-optimizer-speed' ),
							'placeholder' => '/author/(.*)', 'show_if' => [ 'field' => 'manual_preload', 'value' => true ],
						],
						[ 'key' => 'preload_run', 'type' => 'action', 'action' => 'preload_start', 'label' => __( 'Warm-up Queue', 'piv-all-in-one-optimizer-speed' ), 'help' => __( 'Starts page discovery and warm-up now.', 'piv-all-in-one-optimizer-speed' ), 'button' => __( 'Run now', 'piv-all-in-one-optimizer-speed' ), 'preload' => true, 'show_if' => [ 'field' => 'manual_preload', 'value' => true ] ],
					],
				],
				[
					'under' => 'speculative', 'id' => 'links', 'w' => 5, 'tone' => 'blush',
					'title' => __( 'Preload Links', 'piv-all-in-one-optimizer-speed' ),
					'desc'  => __( 'Loads a page when the cursor hovers over a link.', 'piv-all-in-one-optimizer-speed' ),
					'fields' => [
						self::toggle( 'preload_links', __( 'Enable link preloading', 'piv-all-in-one-optimizer-speed' ), __( 'Works independently of Speculation Rules. Enabling both at the same time is usually redundant.', 'piv-all-in-one-optimizer-speed' ) ),
					],
				],
				[
					'id' => 'connections', 'w' => 12, 'tone' => 'butter',
					'title' => __( 'Connections', 'piv-all-in-one-optimizer-speed' ),
					'desc'  => __( 'Early connections to third-party servers.', 'piv-all-in-one-optimizer-speed' ),
					'fields' => [
						[
							'key' => 'preconnect', 'type' => 'repeater', 'label' => __( 'Preconnect', 'piv-all-in-one-optimizer-speed' ),
							'help' => __( 'Domains the browser should connect to in advance.', 'piv-all-in-one-optimizer-speed' ),
							'add' => __( 'Add new', 'piv-all-in-one-optimizer-speed' ), 'required' => 'url',
							'columns' => [
								[ 'name' => 'url', 'type' => 'text', 'label' => 'URL', 'placeholder' => 'https://fonts.googleapis.com', 'wide' => true ],
								[ 'name' => 'crossorigin', 'type' => 'toggle', 'label' => 'crossorigin', 'advanced' => true, 'default' => true ],
							],
						],
						[
							'key' => 'dns_prefetch', 'type' => 'lines', 'label' => __( 'DNS Prefetch', 'piv-all-in-one-optimizer-speed' ),
							'help' => __( 'One domain per line.', 'piv-all-in-one-optimizer-speed' ), 'placeholder' => '//example.com', 'sanitize' => 'url',
						],
					],
				],
			],
		];
	}

	/* ---------- Database ---------- */

	private static function database(): array {
		$stat = [ 'stat' => true ];
		return [
			'id'       => 'database',
			'label'    => __( 'Database', 'piv-all-in-one-optimizer-speed' ),
			'icon'     => 'database',
			'tone'     => 'butter',
			'title'    => __( 'Database', 'piv-all-in-one-optimizer-speed' ),
			'lead'     => __( 'Find and remove unnecessary data. The work runs in batches in the background.', 'piv-all-in-one-optimizer-speed' ),
			'sections' => [
				[
					'id' => 'scan', 'w' => 5, 'tone' => 'butter',
					'title' => __( 'Scan', 'piv-all-in-one-optimizer-speed' ),
					'desc'  => __( 'Counts what can be cleaned. Nothing is deleted.', 'piv-all-in-one-optimizer-speed' ),
					'fields' => [
						[ 'key' => 'db_scan', 'type' => 'action', 'action' => 'db_scan', 'label' => __( 'Database Scan', 'piv-all-in-one-optimizer-speed' ), 'button' => __( 'Scan now', 'piv-all-in-one-optimizer-speed' ) ],
					],
				],
				[
					'id' => 'items', 'w' => 7, 'tone' => 'peach',
					'title' => __( 'What to Clean', 'piv-all-in-one-optimizer-speed' ),
					'desc'  => __( 'The selected items are used for both manual runs and the schedule.', 'piv-all-in-one-optimizer-speed' ),
					'fields' => [
						self::toggle( 'post_revisions', __( 'Post revisions', 'piv-all-in-one-optimizer-speed' ), '', $stat ),
						self::toggle( 'post_auto_drafts', __( 'Auto-drafts', 'piv-all-in-one-optimizer-speed' ), '', $stat ),
						self::toggle( 'trashed_posts', __( 'Trashed posts', 'piv-all-in-one-optimizer-speed' ), '', $stat ),
						self::toggle( 'spam_comments', __( 'Spam comments', 'piv-all-in-one-optimizer-speed' ), '', $stat ),
						self::toggle( 'trashed_comments', __( 'Trashed comments', 'piv-all-in-one-optimizer-speed' ), '', $stat ),
						self::toggle( 'expired_transients', __( 'Expired transients', 'piv-all-in-one-optimizer-speed' ), '', $stat ),
						self::toggle( 'all_transients', __( 'All transients', 'piv-all-in-one-optimizer-speed' ), __( 'Also removes active transients that other plugins may rely on. The cron lock and this plugin\'s own transients are kept. Not included in scheduled runs.', 'piv-all-in-one-optimizer-speed' ), $stat ),
						self::toggle( 'orphan_postmeta', __( 'Orphaned post meta', 'piv-all-in-one-optimizer-speed' ), __( 'Meta rows whose post no longer exists.', 'piv-all-in-one-optimizer-speed' ), $stat ),
						self::toggle( 'orphan_commentmeta', __( 'Orphaned comment meta', 'piv-all-in-one-optimizer-speed' ), __( 'Meta rows whose comment no longer exists.', 'piv-all-in-one-optimizer-speed' ), $stat ),
						self::toggle( 'orphan_termmeta', __( 'Orphaned term meta', 'piv-all-in-one-optimizer-speed' ), __( 'Meta rows whose term no longer exists.', 'piv-all-in-one-optimizer-speed' ), $stat ),
						self::toggle( 'as_finished', __( 'Finished background actions', 'piv-all-in-one-optimizer-speed' ), __( 'Completed, cancelled and failed Action Scheduler actions (used by WooCommerce and many plugins) older than 30 days, with their logs.', 'piv-all-in-one-optimizer-speed' ), $stat ),
						self::toggle( 'wc_sessions', __( 'Expired WooCommerce sessions', 'piv-all-in-one-optimizer-speed' ), __( 'Customer session rows that have already expired.', 'piv-all-in-one-optimizer-speed' ), $stat ),
						self::toggle( 'oembed_postmeta', __( 'oEmbed caches', 'piv-all-in-one-optimizer-speed' ), __( 'Cached oEmbed HTML in post meta; WordPress fetches it again when needed.', 'piv-all-in-one-optimizer-speed' ), $stat ),
						self::toggle( 'tables', __( 'Tables', 'piv-all-in-one-optimizer-speed' ), __( 'Runs OPTIMIZE TABLE, but only on tables with at least 1 MB of reclaimable space.', 'piv-all-in-one-optimizer-speed' ), $stat ),
						[ 'key' => 'revisions_keep', 'type' => 'number', 'label' => __( 'Keep newest revisions per post', 'piv-all-in-one-optimizer-speed' ), 'help' => __( 'Post revisions cleanup keeps this many of the newest revisions of every post. 0 removes all of them.', 'piv-all-in-one-optimizer-speed' ), 'min' => 0, 'max' => 100, 'default' => 0 ],
						[ 'key' => 'revisions_days', 'type' => 'number', 'label' => __( 'Only revisions older than (days)', 'piv-all-in-one-optimizer-speed' ), 'help' => __( '0 removes revisions of any age. Auto-drafts are only removed after 7 days, like WordPress core does.', 'piv-all-in-one-optimizer-speed' ), 'min' => 0, 'max' => 3650, 'default' => 0 ],
					],
				],
				[
					'under' => 'scan', 'id' => 'run', 'w' => 12, 'tone' => 'sage',
					'title' => __( 'Run and Schedule', 'piv-all-in-one-optimizer-speed' ),
					'desc'  => __( 'Optimization runs in the background and can be cancelled.', 'piv-all-in-one-optimizer-speed' ),
					'fields' => [
						[ 'key' => 'db_optimize', 'type' => 'action', 'action' => 'db_optimize', 'label' => __( 'Database Optimization', 'piv-all-in-one-optimizer-speed' ), 'button' => __( 'Optimize now', 'piv-all-in-one-optimizer-speed' ), 'job' => true ],
						[
							'key' => 'optimize_schedule', 'type' => 'select', 'label' => __( 'Scheduled Optimization', 'piv-all-in-one-optimizer-speed' ),
							'options' => [ '' => __( 'Disabled', 'piv-all-in-one-optimizer-speed' ), 'daily' => __( 'Daily', 'piv-all-in-one-optimizer-speed' ), 'weekly' => __( 'Weekly', 'piv-all-in-one-optimizer-speed' ), 'monthly' => __( 'Monthly', 'piv-all-in-one-optimizer-speed' ) ],
						],
					],
				],
			],
		];
	}
}
