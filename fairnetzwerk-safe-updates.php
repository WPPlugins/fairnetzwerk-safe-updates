<?php
/**
 * Plugin Name:       Fairnetzwerk Safe Updates
 * Plugin URI:        https://shop.fairnote.de/
 * Description:       Backs up every plugin and theme before it is updated and rolls the update back automatically if your site breaks afterwards.
 * Version:           0.5.2
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            heimundmobil
 * Author URI:        https://www.fairkosmos.de/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       fairnetzwerk-safe-updates
 * Domain Path:       /languages
 *
 * @package FairnetzwerkSafeUpdates
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// The early guard (mu-plugin) may already have loaded the core classes.
if ( ! defined( 'FNSU_VERSION' ) ) {
	define( 'FNSU_VERSION', '0.5.2' );
}
if ( ! defined( 'FNSU_FILE' ) ) {
	define( 'FNSU_FILE', __FILE__ );
}
if ( ! defined( 'FNSU_DIR' ) ) {
	define( 'FNSU_DIR', plugin_dir_path( __FILE__ ) );
}
if ( ! defined( 'FNSU_PLUGINS_DIR' ) ) {
	// Folder that holds all plugins.
	define( 'FNSU_PLUGINS_DIR', untrailingslashit( wp_normalize_path( WP_PLUGIN_DIR ) ) );
}
if ( ! defined( 'FNSU_BASENAME' ) ) {
	define( 'FNSU_BASENAME', plugin_basename( __FILE__ ) );
}

require_once FNSU_DIR . 'includes/class-fnsu-store.php';
require_once FNSU_DIR . 'includes/class-fnsu-health.php';
require_once FNSU_DIR . 'includes/class-fnsu-guard.php';
require_once FNSU_DIR . 'includes/class-fnsu-rescue-page.php';
require_once FNSU_DIR . 'includes/class-fnsu-rescue.php';
require_once FNSU_DIR . 'includes/class-fnsu-admin.php';

/**
 * Load bundled translations; language packs from translate.wordpress.org take precedence.
 */
function fnsu_load_textdomain() {
	load_plugin_textdomain( 'fairnetzwerk-safe-updates', false, dirname( FNSU_BASENAME ) . '/languages' );
}
add_action( 'init', 'fnsu_load_textdomain' );

FNSU_Guard::init();
FNSU_Health::init();
FNSU_Rescue::init();

if ( is_admin() ) {
	FNSU_Admin::init();
}

register_activation_hook( __FILE__, array( 'FNSU_Store', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'FNSU_Store', 'deactivate' ) );
