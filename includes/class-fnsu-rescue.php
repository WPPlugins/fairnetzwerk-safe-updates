<?php
/**
 * Emergency protection: early guard (mu-plugin) and the emergency page.
 *
 * @package FairnetzwerkSafeUpdates
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manages the opt-in emergency protection.
 */
class FNSU_Rescue {

	const OPT        = 'fnsu_rescue';
	const MU_FILE    = 'fnsu-early-guard.php';
	const MU_MARKER  = 'Fairnetzwerk Safe Updates – Early Guard';
	const PAGE_DIR   = 'fnsu-rescue-';
	const KEY_LENGTH = 32;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'maintain' ) );
	}

	/**
	 * Is emergency protection switched on?
	 *
	 * @return bool
	 */
	public static function enabled() {
		$o = get_option( self::OPT );
		return is_array( $o ) && ! empty( $o['hash'] );
	}

	/**
	 * Switch emergency protection on and create a new secret key.
	 *
	 * @return string|WP_Error The secret key (shown once).
	 */
	public static function enable() {
		$key = bin2hex( random_bytes( self::KEY_LENGTH ) );
		self::remove_page();
		update_option(
			self::OPT,
			array(
				'hash'    => hash( 'sha256', $key ),
				'created' => time(),
			),
			false
		);
		// The emergency page opens through the early guard, so both belong together.
		$mu = self::install_early_guard();
		if ( is_wp_error( $mu ) ) {
			delete_option( self::OPT );
			return $mu;
		}
		$o              = get_option( self::OPT );
		$o['reachable'] = self::page_reachable();
		update_option( self::OPT, $o, false );
		return $key;
	}

	/**
	 * Switch emergency protection off.
	 */
	public static function disable() {
		self::remove_page();
		delete_option( self::OPT );
		delete_option( FNSU_Rescue_Page::OPT_ATTEMPTS );
		self::remove_early_guard();
		self::remove_old_config();
	}

	/**
	 * Plugin activation: restore the early guard if protection was on before.
	 */
	public static function on_activate() {
		if ( self::enabled() ) {
			self::install_early_guard();
		}
	}

	/**
	 * Daily housekeeping on admin requests.
	 */
	public static function maintain() {
		if ( ! current_user_can( 'update_plugins' ) ) {
			return;
		}
		// Left over from development versions before 0.5.0, which kept a copy of the page in uploads.
		if ( file_exists( FNSU_DIR . 'rescue-location.php' ) ) {
			wp_delete_file( FNSU_DIR . 'rescue-location.php' );
		}
		self::remove_page();
		self::remove_old_config();
		if ( ! self::enabled() ) {
			return;
		}
		if ( ! self::early_guard_installed() ) {
			self::install_early_guard();
		}
		$dir = FNSU_Store::backup_dir();
		if ( $dir ) {
			self::cleanup_old_folders( $dir );
		}
	}

	/**
	 * Remove the offline data file of versions before 0.5.0.
	 */
	private static function remove_old_config() {
		$dir = FNSU_Store::backup_dir();
		if ( $dir && file_exists( $dir . '/rescue-config.php' ) ) {
			wp_delete_file( $dir . '/rescue-config.php' );
		}
	}

	/**
	 * Path of the mu-plugin.
	 *
	 * @return string
	 */
	private static function mu_path() {
		return trailingslashit( WPMU_PLUGIN_DIR ) . self::MU_FILE;
	}

	/**
	 * Is our mu-plugin in place?
	 *
	 * @return bool
	 */
	public static function early_guard_installed() {
		$path = self::mu_path();
		if ( ! file_exists( $path ) ) {
			return false;
		}
		$head = (string) file_get_contents( $path, false, null, 0, 400 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
		return false !== strpos( $head, self::MU_MARKER );
	}

	/**
	 * Copy the early guard into wp-content/mu-plugins (never overwrites foreign files).
	 *
	 * @return true|WP_Error
	 */
	public static function install_early_guard() {
		global $wp_filesystem;
		$path = self::mu_path();
		if ( file_exists( $path ) && ! self::early_guard_installed() ) {
			return new WP_Error( 'fnsu_mu_foreign', __( 'A different file with the same name already exists in mu-plugins; it was left untouched.', 'fairnetzwerk-safe-updates' ) );
		}
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( ! WP_Filesystem() || ! $wp_filesystem ) {
			return new WP_Error( 'fnsu_fs', __( 'No write access to the file system.', 'fairnetzwerk-safe-updates' ) );
		}
		if ( ! is_dir( WPMU_PLUGIN_DIR ) && ! wp_mkdir_p( WPMU_PLUGIN_DIR ) ) {
			return new WP_Error( 'fnsu_mu_dir', __( 'The mu-plugins folder could not be created.', 'fairnetzwerk-safe-updates' ) );
		}
		$source = (string) file_get_contents( FNSU_DIR . 'mu/' . self::MU_FILE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
		// Write the real location of this plugin into the loader, so it works with any folder layout.
		$source = str_replace( "'%FNSU_EARLY_LOADER%'", var_export( wp_normalize_path( FNSU_DIR . 'includes/class-fnsu-early.php' ), true ), $source ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- builds a PHP string literal.
		if ( '' === $source || ! $wp_filesystem->put_contents( $path, $source, FS_CHMOD_FILE ) ) {
			return new WP_Error( 'fnsu_mu_write', __( 'The early guard could not be installed.', 'fairnetzwerk-safe-updates' ) );
		}
		return true;
	}

	/**
	 * Remove our mu-plugin (only if it is ours).
	 */
	public static function remove_early_guard() {
		if ( self::early_guard_installed() ) {
			wp_delete_file( self::mu_path() );
		}
	}

	/**
	 * URL of the emergency page for a key. Uses https whenever the dashboard runs on https,
	 * even if the site address in the settings still says http – the key must never travel unencrypted.
	 *
	 * @param string $key Secret key ('' for the reachability test).
	 * @return string
	 */
	public static function url( $key ) {
		$url = home_url( '/' );
		if ( is_ssl() || 'https' === wp_parse_url( admin_url(), PHP_URL_SCHEME ) ) {
			$url = set_url_scheme( $url, 'https' );
		}
		return add_query_arg( FNSU_Rescue_Page::QUERY, rawurlencode( $key ), $url );
	}

	/**
	 * Delete emergency page folders that versions before 0.5.0 created in uploads.
	 */
	public static function remove_page() {
		global $wp_filesystem;
		$up    = wp_upload_dir( null, false );
		$found = glob( trailingslashit( $up['basedir'] ) . self::PAGE_DIR . '*', GLOB_ONLYDIR );
		if ( empty( $found ) ) {
			return;
		}
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( ! WP_Filesystem() || ! $wp_filesystem ) {
			return;
		}
		foreach ( $found as $folder ) {
			if ( preg_match( '/' . self::PAGE_DIR . '[a-f0-9]{16}$/', $folder ) ) {
				$wp_filesystem->delete( $folder, true );
			}
		}
	}

	/**
	 * Does the emergency page answer? Asks it without a key: a working page answers
	 * 404 with its own marker header.
	 *
	 * @return bool
	 */
	public static function page_reachable() {
		$r = wp_remote_get(
			self::url( '' ),
			array(
				'timeout'   => 10,
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter.
			)
		);
		return ! is_wp_error( $r ) && '1' === (string) wp_remote_retrieve_header( $r, 'x-fnsu-rescue' );
	}

	/**
	 * Entries written by the emergency page (newest first).
	 *
	 * @return array
	 */
	public static function log_entries() {
		return array_reverse( FNSU_Rescue_Page::log_entries() );
	}

	/**
	 * Readable text for an emergency page log entry.
	 *
	 * @param array $e Log entry.
	 * @return string
	 */
	public static function log_label( array $e ) {
		$act    = isset( $e['act'] ) ? (string) $e['act'] : '';
		$target = isset( $e['target'] ) ? preg_replace( '/\.fnsu-off$/', '', (string) $e['target'] ) : '';
		switch ( $act ) {
			case 'disable':
				/* translators: %s: plugin folder name. */
				return sprintf( __( '%s switched off', 'fairnetzwerk-safe-updates' ), $target );
			case 'enable':
				/* translators: %s: plugin folder name. */
				return sprintf( __( '%s switched on again', 'fairnetzwerk-safe-updates' ), $target );
			case 'restore':
				$all = FNSU_Store::backups();
				$b   = isset( $all[ $target ] ) ? $all[ $target ] : array();
				/* translators: 1: plugin or theme name, 2: version. */
				return sprintf( __( '%1$s: version %2$s restored', 'fairnetzwerk-safe-updates' ), isset( $e['name'] ) ? $e['name'] : ( isset( $b['name'] ) ? $b['name'] : __( 'Backup', 'fairnetzwerk-safe-updates' ) ), isset( $e['version'] ) ? $e['version'] : ( isset( $b['version'] ) ? $b['version'] : '?' ) );
			case 'theme_off':
				return __( 'Theme switched off', 'fairnetzwerk-safe-updates' );
			case 'theme_on':
				return __( 'Theme switched on again', 'fairnetzwerk-safe-updates' );
			case 'maintenance_off':
				return __( 'Maintenance mode ended', 'fairnetzwerk-safe-updates' );
		}
		return __( 'Unknown action', 'fairnetzwerk-safe-updates' );
	}

	/**
	 * Delete folders the emergency page moved aside, after 7 days.
	 *
	 * @param string $dir Backup folder.
	 */
	private static function cleanup_old_folders( $dir ) {
		global $wp_filesystem;
		$old = glob( $dir . '/rescue-old-*', GLOB_ONLYDIR );
		if ( empty( $old ) ) {
			return;
		}
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( ! WP_Filesystem() || ! $wp_filesystem ) {
			return;
		}
		foreach ( $old as $folder ) {
			if ( ( time() - filemtime( $folder ) ) > 7 * DAY_IN_SECONDS ) {
				$wp_filesystem->delete( $folder, true );
			}
		}
	}
}
