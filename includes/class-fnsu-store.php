<?php
/**
 * Storage: settings, backup folder, backup registry and log.
 *
 * @package FairnetzwerkSafeUpdates
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps all persistent data of the plugin in one place.
 */
class FNSU_Store {

	const OPT_SETTINGS = 'fnsu_settings';
	const OPT_BACKUPS  = 'fnsu_backups';
	const OPT_LOG      = 'fnsu_log';
	const OPT_DIRKEY   = 'fnsu_dir_key';
	const OPT_HEALTH   = 'fnsu_health';
	const OPT_NOTICES  = 'fnsu_notices';

	const KEEP_PER_ITEM = 2;
	const LOG_MAX       = 100;

	/**
	 * Activation: create the backup folder and run a first self-test.
	 */
	public static function activate() {
		self::backup_dir();
		if ( ! get_option( self::OPT_SETTINGS ) ) {
			add_option( self::OPT_SETTINGS, self::default_settings(), '', false );
		}
		FNSU_Health::schedule();
		FNSU_Health::self_test();
		if ( class_exists( 'FNSU_Rescue' ) ) {
			FNSU_Rescue::on_activate();
		}
	}

	/**
	 * Deactivation: stop the scheduled self-test. Backups stay until uninstall.
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( FNSU_Health::CRON_HOOK );
		if ( class_exists( 'FNSU_Rescue' ) ) {
			FNSU_Rescue::remove_early_guard();
		}
	}

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public static function default_settings() {
		return array(
			'auto_rollback' => 1,
			'email'         => 1,
		);
	}

	/**
	 * Read one setting.
	 *
	 * @param string $key Setting name.
	 * @return mixed
	 */
	public static function setting( $key ) {
		$settings = wp_parse_args( (array) get_option( self::OPT_SETTINGS, array() ), self::default_settings() );
		return isset( $settings[ $key ] ) ? $settings[ $key ] : null;
	}

	/**
	 * Absolute path of the protected backup folder (created on demand).
	 *
	 * @return string|false Path without trailing slash, false if not writable.
	 */
	public static function backup_dir() {
		$key = get_option( self::OPT_DIRKEY );
		if ( ! $key ) {
			$key = strtolower( wp_generate_password( 16, false, false ) );
			update_option( self::OPT_DIRKEY, $key, false );
		}
		$uploads = wp_upload_dir( null, false );
		if ( ! empty( $uploads['error'] ) ) {
			return false;
		}
		$dir = trailingslashit( $uploads['basedir'] ) . 'fnsu-backups-' . $key;
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return false;
		}
		if ( ! file_exists( $dir . '/index.php' ) ) {
			self::put( $dir . '/index.php', "<?php\n// Silence is golden.\n" );
		}
		if ( ! file_exists( $dir . '/.htaccess' ) ) {
			self::put( $dir . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" );
		}
		if ( ! file_exists( $dir . '/web.config' ) ) {
			self::put( $dir . '/web.config', "<?xml version=\"1.0\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n" );
		}
		return wp_is_writable( $dir ) ? $dir : false;
	}

	/**
	 * Write a small file through the WordPress filesystem API.
	 *
	 * @param string $file    Path.
	 * @param string $content Content.
	 */
	private static function put( $file, $content ) {
		global $wp_filesystem;
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( WP_Filesystem() && $wp_filesystem ) {
			$wp_filesystem->put_contents( $file, $content, FS_CHMOD_FILE );
		}
	}

	/**
	 * All registered backups, newest first.
	 *
	 * @return array
	 */
	public static function backups() {
		$list = get_option( self::OPT_BACKUPS, array() );
		if ( ! is_array( $list ) ) {
			return array();
		}
		uasort(
			$list,
			static function ( $a, $b ) {
				return (int) $b['time'] - (int) $a['time'];
			}
		);
		return $list;
	}

	/**
	 * One backup by id.
	 *
	 * @param string $id Backup id.
	 * @return array|null
	 */
	public static function backup( $id ) {
		$list = self::backups();
		return isset( $list[ $id ] ) ? $list[ $id ] : null;
	}

	/**
	 * Register a new backup and prune old ones of the same item.
	 *
	 * @param array $entry Backup data (type, slug, name, version, file, time).
	 * @return string Backup id.
	 */
	public static function add_backup( array $entry ) {
		$list        = self::backups();
		$id          = substr( md5( $entry['type'] . $entry['slug'] . $entry['time'] . wp_rand() ), 0, 12 );
		$list[ $id ] = $entry;
		// Newest first, so pruning always keeps the most recent backups.
		uasort(
			$list,
			static function ( $a, $b ) {
				return (int) $b['time'] - (int) $a['time'];
			}
		);

		$seen     = array();
		$versions = array();
		foreach ( $list as $bid => $b ) {
			// The same version of an item is kept only once (the newest backup of it).
			$v = $b['type'] . ':' . $b['slug'] . ':' . $b['version'];
			if ( isset( $versions[ $v ] ) ) {
				self::delete_backup_file( $b );
				unset( $list[ $bid ] );
				continue;
			}
			$versions[ $v ] = true;
			$k              = $b['type'] . ':' . $b['slug'];
			if ( ! isset( $seen[ $k ] ) ) {
				$seen[ $k ] = 0;
			}
			++$seen[ $k ];
			if ( $seen[ $k ] > self::KEEP_PER_ITEM ) {
				self::delete_backup_file( $b );
				unset( $list[ $bid ] );
			}
		}
		update_option( self::OPT_BACKUPS, $list, false );
		return $id;
	}

	/**
	 * Remove a backup (entry and archive).
	 *
	 * @param string $id Backup id.
	 */
	public static function remove_backup( $id ) {
		$list = get_option( self::OPT_BACKUPS, array() );
		if ( ! is_array( $list ) || ! isset( $list[ $id ] ) ) {
			return;
		}
		self::delete_backup_file( $list[ $id ] );
		unset( $list[ $id ] );
		update_option( self::OPT_BACKUPS, $list, false );
	}

	/**
	 * Delete the archive of a backup.
	 *
	 * @param array $b Backup entry.
	 */
	public static function delete_backup_file( array $b ) {
		$path = self::backup_path( $b );
		if ( $path && file_exists( $path ) ) {
			wp_delete_file( $path );
		}
	}

	/**
	 * Absolute path of a backup archive, guarded against path traversal.
	 *
	 * @param array $b Backup entry.
	 * @return string|false
	 */
	public static function backup_path( array $b ) {
		$dir = self::backup_dir();
		if ( ! $dir || empty( $b['file'] ) ) {
			return false;
		}
		$file = sanitize_file_name( basename( $b['file'] ) );
		return $dir . '/' . $file;
	}

	/**
	 * Add a log entry.
	 *
	 * @param string $result  ok|rolled_back|warning|error|restored.
	 * @param string $message Human readable message (already translated).
	 * @param array  $item    Optional item data (type, slug, name, from, to).
	 */
	public static function log( $result, $message, array $item = array() ) {
		$log = get_option( self::OPT_LOG, array() );
		if ( ! is_array( $log ) ) {
			$log = array();
		}
		array_unshift(
			$log,
			array(
				'time'    => time(),
				'result'  => $result,
				'message' => $message,
				'type'    => isset( $item['type'] ) ? $item['type'] : '',
				'name'    => isset( $item['name'] ) ? $item['name'] : '',
				'from'    => isset( $item['from'] ) ? $item['from'] : '',
				'to'      => isset( $item['to'] ) ? $item['to'] : '',
			)
		);
		update_option( self::OPT_LOG, array_slice( $log, 0, self::LOG_MAX ), false );
	}

	/**
	 * Queue an admin notice shown until dismissed.
	 *
	 * @param string $type    error|warning|success.
	 * @param string $message Message (already translated).
	 */
	public static function notice( $type, $message ) {
		$notices   = (array) get_option( self::OPT_NOTICES, array() );
		$notices[] = array(
			'type'    => $type,
			'message' => $message,
		);
		update_option( self::OPT_NOTICES, array_slice( $notices, -5 ), false );
	}
}
