<?php
/**
 * Plugin Name:       All-in-One Optimizer – Cache, Image Optimization, CSS & JS Minify
 * Description:       WordPress performance toolkit for page caching, file and image optimization, preloading and database cleanup.
 * Version:           1.7.2
 * Requires at least: 6.9
 * Requires PHP:      8.0
 * Author:            vanyaa
 * Author URI:        https://profiles.wordpress.org/vanyaa/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       piv-all-in-one-optimizer-speed
 * Domain Path:       /languages
 */

namespace Lumen;

defined( 'ABSPATH' ) || exit;

// Another copy of this code base (an older build or a renamed folder) is already loaded: loading a second
// one would redeclare classes and fatal. Stay inactive and say so instead.
if ( defined( 'LUMEN_VERSION' ) || class_exists( __NAMESPACE__ . '\\Plugin', false ) ) {
	add_action(
		'admin_notices',
		static function () {
			if ( current_user_can( 'activate_plugins' ) ) {
				echo '<div class="notice notice-error"><p>' . esc_html__( 'All-in-One Optimizer is inactive because another copy of it is already loaded. Deactivate the duplicate plugin.', 'piv-all-in-one-optimizer-speed' ) . '</p></div>';
			}
		}
	);
	return;
}

define( 'LUMEN_VERSION', '1.7.2' );
define( 'LUMEN_FILE', __FILE__ );
define( 'LUMEN_DIR', plugin_dir_path( __FILE__ ) );
define( 'LUMEN_URL', plugin_dir_url( __FILE__ ) );

require_once LUMEN_DIR . 'src/Autoloader.php';
Autoloader::register();

register_activation_hook( __FILE__, [ Plugin::class, 'activate' ] );
register_deactivation_hook( __FILE__, [ Plugin::class, 'deactivate' ] );

// Emergency switch: define( 'LUMEN_DISABLE', true ); in wp-config.php
add_action( 'plugins_loaded', [ Plugin::class, 'boot' ], 5 );
