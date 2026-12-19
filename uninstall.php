<?php
/**
 * Uninstall: remove options and the backup folder.
 *
 * @package FairnetzwerkSafeUpdates
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$fnsu_key = get_option( 'fnsu_dir_key' );
if ( $fnsu_key ) {
	$fnsu_uploads = wp_upload_dir( null, false );
	$fnsu_dir     = trailingslashit( $fnsu_uploads['basedir'] ) . 'fnsu-backups-' . preg_replace( '/[^a-z0-9]/', '', strtolower( $fnsu_key ) );
	if ( is_dir( $fnsu_dir ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		if ( WP_Filesystem() ) {
			global $wp_filesystem;
			$wp_filesystem->delete( $fnsu_dir, true );
		}
	}
}

// Remove emergency page folders left by versions before 0.5.0 (uploads/fnsu-rescue-<random>).
$fnsu_up    = wp_upload_dir( null, false );
$fnsu_pages = glob( trailingslashit( $fnsu_up['basedir'] ) . 'fnsu-rescue-*', GLOB_ONLYDIR );
if ( ! empty( $fnsu_pages ) ) {
	require_once ABSPATH . 'wp-admin/includes/file.php';
	if ( WP_Filesystem() ) {
		global $wp_filesystem;
		foreach ( $fnsu_pages as $fnsu_page ) {
			if ( preg_match( '/fnsu-rescue-[a-f0-9]{16}$/', $fnsu_page ) ) {
				$wp_filesystem->delete( $fnsu_page, true );
			}
		}
	}
}

foreach ( array( 'fnsu_settings', 'fnsu_backups', 'fnsu_log', 'fnsu_dir_key', 'fnsu_health', 'fnsu_notices', 'fnsu_watch', 'fnsu_rollback_lock', 'fnsu_rescue', 'fnsu_rescue_log', 'fnsu_rescue_attempts' ) as $fnsu_opt ) {
	delete_option( $fnsu_opt );
}
wp_clear_scheduled_hook( 'fnsu_daily_self_test' );

// Remove the early guard mu-plugin, but only if it is ours.
$fnsu_mu = trailingslashit( WPMU_PLUGIN_DIR ) . 'fnsu-early-guard.php';
if ( file_exists( $fnsu_mu ) && false !== strpos( (string) file_get_contents( $fnsu_mu, false, null, 0, 400 ), 'Fairnetzwerk Safe Updates – Early Guard' ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
	wp_delete_file( $fnsu_mu );
}
