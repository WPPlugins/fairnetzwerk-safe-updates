<?php
/**
 * Plugin Name: Fairnetzwerk Safe Updates – Early Guard
 * Description: Starts the update guard before all other plugins, so a fatal error in any freshly updated plugin can be rolled back. Installed and removed automatically by Fairnetzwerk Safe Updates.
 * Version:     1.0.0
 * Author:      heimundmobil
 * License:     GPLv2 or later
 *
 * @package FairnetzwerkSafeUpdates
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$fnsu_early_loader = '%FNSU_EARLY_LOADER%';
if ( is_readable( $fnsu_early_loader ) && in_array( 'fairnetzwerk-safe-updates/fairnetzwerk-safe-updates.php', (array) get_option( 'active_plugins', array() ), true ) ) {
	include_once $fnsu_early_loader;
}
unset( $fnsu_early_loader );
