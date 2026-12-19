<?php
/**
 * Loaded by the early guard mu-plugin before regular plugins.
 * The update guard and the emergency page start here; everything else loads with the normal plugin.
 *
 * @package FairnetzwerkSafeUpdates
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'FNSU_DIR' ) ) {
	define( 'FNSU_DIR', plugin_dir_path( __DIR__ ) );
}
if ( ! defined( 'FNSU_PLUGINS_DIR' ) ) {
	define( 'FNSU_PLUGINS_DIR', untrailingslashit( wp_normalize_path( WP_PLUGIN_DIR ) ) );
}
if ( ! defined( 'FNSU_BASENAME' ) ) {
	define( 'FNSU_BASENAME', 'fairnetzwerk-safe-updates/fairnetzwerk-safe-updates.php' );
}
if ( ! defined( 'FNSU_EARLY' ) ) {
	define( 'FNSU_EARLY', true );
}

require_once FNSU_DIR . 'includes/class-fnsu-store.php';
require_once FNSU_DIR . 'includes/class-fnsu-health.php';
require_once FNSU_DIR . 'includes/class-fnsu-guard.php';
require_once FNSU_DIR . 'includes/class-fnsu-rescue-page.php';

FNSU_Guard::init();
FNSU_Rescue_Page::init();
