<?php
/**
 * Backup before update, check after update, roll back if broken.
 *
 * @package FairnetzwerkSafeUpdates
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The update guard.
 */
class FNSU_Guard {

	const OPT_WATCH = 'fnsu_watch';

	/**
	 * Items backed up during the current request.
	 *
	 * @var array
	 */
	private static $pending = array();

	/**
	 * Hooks.
	 */
	public static function init() {
		static $initialized = false;
		if ( $initialized ) {
			return; // Already started by the early guard.
		}
		$initialized = true;

		// Late priority: other plugins may rename the source folder first.
		add_filter( 'upgrader_source_selection', array( __CLASS__, 'before_replace' ), 99, 4 );
		add_action( 'upgrader_process_complete', array( __CLASS__, 'after_update' ), 99, 2 );

		// Watch window: catch fatal errors that show up only after PHP's opcode cache has refreshed.
		$watch = get_option( self::OPT_WATCH );
		if ( is_array( $watch ) && ! empty( $watch['items'] ) ) {
			if ( (int) $watch['until'] > time() ) {
				// Runs inside WordPress' fatal error handler, right before the error page is shown.
				add_filter( 'wp_php_error_message', array( __CLASS__, 'on_fatal' ), 1, 2 );
				register_shutdown_function( array( __CLASS__, 'on_shutdown' ) );
			} else {
				delete_option( self::OPT_WATCH );
			}
		}
	}

	/**
	 * Seconds after an update during which fatal errors trigger a rollback.
	 *
	 * @return int
	 */
	private static function watch_seconds() {
		$seconds = 180;
		if ( filter_var( ini_get( 'opcache.enable' ), FILTER_VALIDATE_BOOLEAN ) && filter_var( ini_get( 'opcache.validate_timestamps' ), FILTER_VALIDATE_BOOLEAN ) ) {
			$seconds = max( $seconds, 3 * (int) ini_get( 'opcache.revalidate_freq' ) + 60 );
		}
		return (int) apply_filters( 'fnsu_watch_seconds', $seconds );
	}

	/**
	 * Remember updated items for the watch window.
	 *
	 * @param array $items Items.
	 */
	private static function watch( array $items ) {
		$watch = get_option( self::OPT_WATCH );
		$list  = ( is_array( $watch ) && ! empty( $watch['items'] ) ) ? $watch['items'] : array();
		foreach ( $items as $item ) {
			if ( ! empty( $item['backup_id'] ) ) {
				$list[ $item['type'] . ':' . $item['slug'] ] = $item;
			}
		}
		if ( empty( $list ) ) {
			return;
		}
		update_option(
			self::OPT_WATCH,
			array(
				'until' => time() + self::watch_seconds(),
				'items' => $list,
			),
			true
		);
	}

	/**
	 * Remove items from the watch window.
	 *
	 * @param array $items Items.
	 */
	private static function unwatch( array $items ) {
		$watch = get_option( self::OPT_WATCH );
		if ( ! is_array( $watch ) || empty( $watch['items'] ) ) {
			return;
		}
		foreach ( $items as $item ) {
			unset( $watch['items'][ $item['type'] . ':' . $item['slug'] ] );
		}
		if ( empty( $watch['items'] ) ) {
			delete_option( self::OPT_WATCH );
		} else {
			update_option( self::OPT_WATCH, $watch, true );
		}
	}

	/**
	 * WordPress fatal error handler hook (filter "wp_php_error_message").
	 *
	 * @param string $message Error page message (HTML).
	 * @param array  $error   Error from error_get_last().
	 * @return string
	 */
	public static function on_fatal( $message, $error ) {
		if ( is_array( $error ) && self::rollback_for_error( $error ) ) {
			$message .= '<p>' . esc_html__( 'Safe Updates has just rolled back the update that caused this error. Please reload the page in a minute.', 'fairnetzwerk-safe-updates' ) . '</p>';
		}
		return $message;
	}

	/**
	 * A fatal error can happen before 'init', so log texts would stay English.
	 * Load the translation directly in that case.
	 */
	private static function ensure_textdomain() {
		if ( is_textdomain_loaded( 'fairnetzwerk-safe-updates' ) || ! function_exists( 'determine_locale' ) ) {
			return;
		}
		$locale = determine_locale();
		foreach ( array( WP_LANG_DIR . '/plugins/', FNSU_DIR . 'languages/' ) as $base ) {
			$mo = $base . 'fairnetzwerk-safe-updates-' . $locale . '.mo';
			if ( is_readable( $mo ) && load_textdomain( 'fairnetzwerk-safe-updates', $mo ) ) {
				return;
			}
		}
	}

	/**
	 * Fallback when the WordPress fatal error handler is disabled.
	 */
	public static function on_shutdown() {
		$error = error_get_last();
		if ( is_array( $error ) && in_array( $error['type'], array( E_ERROR, E_PARSE, E_COMPILE_ERROR, E_CORE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR ), true ) ) {
			self::rollback_for_error( $error );
		}
	}

	/**
	 * Roll back the watched item that caused a fatal error.
	 *
	 * @param array $error Error array.
	 * @return bool True if something was rolled back.
	 */
	private static function rollback_for_error( array $error ) {
		static $done = false;
		if ( $done ) {
			return false;
		}
		$done  = true;
		$watch = get_option( self::OPT_WATCH );
		if ( ! is_array( $watch ) || empty( $watch['items'] ) || (int) $watch['until'] < time() ) {
			return false;
		}
		self::ensure_textdomain();
		if ( ! FNSU_Store::setting( 'auto_rollback' ) ) {
			return false;
		}

		$file    = wp_normalize_path( isset( $error['file'] ) ? (string) $error['file'] : '' );
		$targets = array();
		foreach ( $watch['items'] as $item ) {
			$dir = self::target_dir( $item['type'], $item['slug'] );
			if ( $dir && '' !== $file && 0 === strpos( $file, trailingslashit( wp_normalize_path( $dir ) ) ) ) {
				$targets[] = $item;
			}
		}
		$guessed = false;
		if ( empty( $targets ) ) {
			// The error is in other code. Only typical compatibility errors (e.g. another plugin calls a function
			// the update removed) inside wp-content justify rolling back what was updated just now.
			$message    = isset( $error['message'] ) ? (string) $error['message'] : '';
			$compatible = (bool) preg_match( '/Call to undefined (function|method)|Class "?[^"]*"? not found|Interface "?[^"]*"? not found|Trait "?[^"]*"? not found|Too few arguments|must be of type|Cannot redeclare/i', $message );
			$uploads    = wp_upload_dir( null, false );
			$in_uploads = ! empty( $uploads['basedir'] ) && 0 === strpos( $file, trailingslashit( wp_normalize_path( $uploads['basedir'] ) ) );
			$in_content = ! $in_uploads && ( 0 === strpos( $file, trailingslashit( FNSU_PLUGINS_DIR ) ) || 0 === strpos( $file, trailingslashit( wp_normalize_path( get_theme_root() ) ) ) );
			if ( ! $compatible || ! $in_content ) {
				return false;
			}
			$targets = array_values( $watch['items'] );
			$guessed = true;
		}
		if ( ! self::lock() ) {
			return false;
		}

		/* translators: 1: file name, 2: line number. */
		$detail = sprintf( __( 'PHP fatal error in %1$s, line %2$d', 'fairnetzwerk-safe-updates' ), basename( $file ), isset( $error['line'] ) ? (int) $error['line'] : 0 );
		$rolled = array();
		foreach ( $targets as $item ) {
			$backup = FNSU_Store::backup( $item['backup_id'] );
			if ( ! $backup ) {
				continue;
			}
			$restored = self::restore( $backup );
			if ( is_wp_error( $restored ) ) {
				/* translators: %s: error message. */
				FNSU_Store::log( 'error', sprintf( __( 'Rollback failed: %s', 'fairnetzwerk-safe-updates' ), $restored->get_error_message() ), $item );
				continue;
			}
			FNSU_Store::log( 'rolled_back', sprintf( /* translators: %s: error detail. */ __( 'Update rolled back automatically (%s).', 'fairnetzwerk-safe-updates' ), $detail ), $item );
			$rolled[] = $item;
		}
		self::unwatch( $targets );
		self::unlock();
		if ( $rolled ) {
			self::report( $rolled, false, $guessed );
		}
		return ! empty( $rolled );
	}

	/**
	 * Runs right before WordPress replaces an existing plugin or theme folder.
	 * Covers normal updates, bulk updates, automatic updates and "replace with uploaded" installs.
	 *
	 * @param string|WP_Error $source        Unpacked new version.
	 * @param string          $remote_source Remote source folder.
	 * @param WP_Upgrader     $upgrader      Upgrader instance.
	 * @param array           $hook_extra    Extra data.
	 * @return string|WP_Error Unchanged source.
	 */
	public static function before_replace( $source, $remote_source = '', $upgrader = null, $hook_extra = array() ) {
		unset( $remote_source );
		if ( is_wp_error( $source ) || ! is_string( $source ) ) {
			return $source;
		}

		if ( $upgrader instanceof Plugin_Upgrader ) {
			$type = 'plugin';
		} elseif ( $upgrader instanceof Theme_Upgrader ) {
			$type = 'theme';
		} else {
			return $source;
		}

		// Prefer the folder WordPress is updating; the unpacked folder may be named differently (e.g. "my-plugin-main").
		$slug = basename( untrailingslashit( $source ) );
		if ( 'plugin' === $type && ! empty( $hook_extra['plugin'] ) && '.' !== dirname( $hook_extra['plugin'] ) ) {
			$slug = dirname( $hook_extra['plugin'] );
		} elseif ( 'theme' === $type && ! empty( $hook_extra['theme'] ) ) {
			$slug = $hook_extra['theme'];
		}
		if ( 'plugin' === $type && dirname( FNSU_BASENAME ) === $slug ) {
			return $source; // Never touch ourselves.
		}
		if ( isset( self::$pending[ $type . ':' . $slug ] ) ) {
			return $source;
		}

		$target = self::target_dir( $type, $slug );
		if ( ! $target || ! is_dir( $target ) ) {
			return $source; // Fresh install, nothing to protect.
		}

		// Refresh an old baseline once per request (skipped while WordPress is in maintenance mode).
		if ( empty( self::$pending ) && ! file_exists( ABSPATH . '.maintenance' ) ) {
			$baseline = FNSU_Health::baseline();
			if ( ! $baseline || ( time() - (int) $baseline['time'] ) > HOUR_IN_SECONDS ) {
				FNSU_Health::self_test();
			}
		}

		$info = self::read_info( $type, $slug );
		$item = array(
			'type'        => $type,
			'slug'        => $slug,
			'plugin_file' => $info['plugin_file'],
			'name'        => $info['name'] ? $info['name'] : $slug,
			'from'        => $info['version'],
			'backup_id'   => '',
		);

		$dir = FNSU_Store::backup_dir();
		if ( ! $dir ) {
			FNSU_Store::log( 'warning', __( 'No backup possible: the backup folder is not writable.', 'fairnetzwerk-safe-updates' ), $item );
			return $source;
		}

		$file = sanitize_file_name( $type . '-' . $slug . '-' . gmdate( 'Ymd-His' ) . '-' . strtolower( wp_generate_password( 20, false, false ) ) . '.zip' );
		$ok   = self::zip_folder( $target, $dir . '/' . $file );

		if ( ! $ok ) {
			FNSU_Store::log( 'warning', __( 'Backup failed, the update ran without protection.', 'fairnetzwerk-safe-updates' ), $item );
			return $source;
		}

		$item['backup_id'] = FNSU_Store::add_backup(
			array(
				'type'        => $type,
				'slug'        => $slug,
				'plugin_file' => $item['plugin_file'],
				'name'        => $item['name'],
				'version'     => $item['from'],
				'file'        => $file,
				'time'        => time(),
			)
		);

		self::$pending[ $type . ':' . $slug ] = $item;
		return $source;
	}

	/**
	 * After the upgrader finished: check the site and roll back if it broke.
	 *
	 * @param WP_Upgrader $upgrader   Upgrader.
	 * @param array       $hook_extra Extra data.
	 */
	public static function after_update( $upgrader, $hook_extra = array() ) {
		if ( empty( self::$pending ) ) {
			return;
		}
		$items         = array_values( self::$pending );
		self::$pending = array();

		// A single install/update that was aborted (e.g. "folder already exists") changed nothing.
		$skin_result = ( is_object( $upgrader ) && isset( $upgrader->skin ) && isset( $upgrader->skin->result ) ) ? $upgrader->skin->result : null;
		if ( empty( $hook_extra['bulk'] ) && ( is_wp_error( $skin_result ) || false === $skin_result ) ) {
			foreach ( $items as $item ) {
				FNSU_Store::remove_backup( $item['backup_id'] );
			}
			return;
		}

		foreach ( $items as $i => $item ) {
			$info              = self::read_info( $item['type'], $item['slug'] );
			$items[ $i ]['to'] = $info['version'];
		}

		// Watch first: if a loopback request below hits a fatal error, the handler in that request
		// rolls back exactly the item whose files caused it.
		self::watch( $items );
		$result  = FNSU_Health::check_after_update();
		$handled = self::rolled_back_by_handler( $items );
		$items   = array_values( array_diff_key( $items, $handled ) );

		if ( FNSU_Health::OK === $result['state'] || $handled ) {
			// With a handled rollback, a remaining error is most likely the server cache; the rest stays watched.
			foreach ( $items as $item ) {
				FNSU_Store::log( 'ok', __( 'Update checked, site works. Watching for errors for a few minutes.', 'fairnetzwerk-safe-updates' ), $item );
			}
			if ( $handled ) {
				self::feedback( $upgrader, self::message( array_values( $handled ), false, false ) );
			}
			return;
		}

		if ( FNSU_Health::UNKNOWN === $result['state'] ) {
			foreach ( $items as $item ) {
				/* translators: %s: reason. */
				FNSU_Store::log( 'warning', sprintf( __( 'Site could not be checked after the update: %s', 'fairnetzwerk-safe-updates' ), $result['detail'] ), $item );
			}
			return;
		}

		// Broken, and the error page did not tell us which item caused it.
		$can_roll_back = FNSU_Store::setting( 'auto_rollback' ) && FNSU_Health::baseline_ok();
		if ( ! $can_roll_back ) {
			$names = implode( ', ', wp_list_pluck( $items, 'name' ) );
			/* translators: 1: plugin/theme names, 2: error detail. */
			$msg = sprintf( __( 'Your site shows errors after updating %1$s (%2$s). Automatic rollback is off or the site was not healthy before. You can restore the previous version under Tools > Safe Updates.', 'fairnetzwerk-safe-updates' ), $names, $result['detail'] );
			FNSU_Store::log( 'error', $msg );
			FNSU_Store::notice( 'error', $msg );
			self::feedback( $upgrader, $msg );
			return;
		}

		if ( ! self::lock() ) {
			return; // Another request is rolling back right now.
		}
		$rolled = array();
		$after  = null;
		foreach ( array_reverse( $items ) as $item ) {
			$backup = $item['backup_id'] ? FNSU_Store::backup( $item['backup_id'] ) : null;
			if ( ! $backup ) {
				continue;
			}
			$restored = self::restore( $backup );
			if ( is_wp_error( $restored ) ) {
				/* translators: %s: error message. */
				FNSU_Store::log( 'error', sprintf( __( 'Rollback failed: %s', 'fairnetzwerk-safe-updates' ), $restored->get_error_message() ), $item );
				continue;
			}
			/* translators: %s: error detail. */
			FNSU_Store::log( 'rolled_back', sprintf( __( 'Update rolled back automatically (%s).', 'fairnetzwerk-safe-updates' ), $result['detail'] ), $item );
			$rolled[] = $item;
			self::unwatch( array( $item ) );

			$after = FNSU_Health::check_after_update();
			// Stop as soon as the site works, or when the check is no longer conclusive:
			// remaining items stay in the watch window instead of being rolled back blindly.
			if ( FNSU_Health::BROKEN !== $after['state'] ) {
				break;
			}
		}
		self::unlock();

		if ( empty( $rolled ) ) {
			return;
		}
		$still_broken = $after && FNSU_Health::BROKEN === $after['state'];
		self::report( array_merge( array_values( $handled ), $rolled ), $still_broken, false, $upgrader );
	}

	/**
	 * Items that a fatal-error handler in another request already rolled back.
	 *
	 * @param array $items Items of this update.
	 * @return array Rolled back items, keyed like $items.
	 */
	private static function rolled_back_by_handler( array $items ) {
		wp_cache_delete( self::OPT_WATCH, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		$watch   = get_option( self::OPT_WATCH );
		$watched = ( is_array( $watch ) && ! empty( $watch['items'] ) ) ? $watch['items'] : array();
		$done    = array();
		foreach ( $items as $i => $item ) {
			if ( ! isset( $watched[ $item['type'] . ':' . $item['slug'] ] ) ) {
				$done[ $i ] = $item;
			}
		}
		return $done;
	}

	/**
	 * Simple cross-request lock so two requests never restore at the same time.
	 *
	 * @return bool True if the lock was acquired.
	 */
	private static function lock() {
		if ( add_option( 'fnsu_rollback_lock', time(), '', false ) ) {
			return true;
		}
		wp_cache_delete( 'fnsu_rollback_lock', 'options' );
		$since = (int) get_option( 'fnsu_rollback_lock' );
		if ( $since && ( time() - $since ) > 120 ) {
			update_option( 'fnsu_rollback_lock', time(), false );
			return true;
		}
		return false;
	}

	/**
	 * Release the rollback lock.
	 */
	private static function unlock() {
		delete_option( 'fnsu_rollback_lock' );
	}

	/**
	 * Notice, update-screen line and email after a rollback.
	 *
	 * @param array       $rolled       Rolled back items.
	 * @param bool        $still_broken Site still shows errors.
	 * @param bool        $guessed      Error was not inside the rolled back code.
	 * @param WP_Upgrader $upgrader     Optional upgrader for screen feedback.
	 */
	private static function report( array $rolled, $still_broken, $guessed, $upgrader = null ) {
		$msg = self::message( $rolled, $still_broken, $guessed );
		FNSU_Store::notice( 'warning', $msg );
		if ( $upgrader ) {
			self::feedback( $upgrader, $msg );
		}
		if ( FNSU_Store::setting( 'email' ) && function_exists( 'wp_mail' ) ) {
			wp_mail(
				get_option( 'admin_email' ),
				/* translators: %s: site name. */
				sprintf( __( '[%s] Update rolled back', 'fairnetzwerk-safe-updates' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ),
				$msg . "\n\n" . home_url( '/' ) . "\n" . __( 'Details: Tools > Safe Updates', 'fairnetzwerk-safe-updates' )
			);
		}
	}

	/**
	 * Human readable rollback message.
	 *
	 * @param array $rolled       Rolled back items.
	 * @param bool  $still_broken Site still shows errors.
	 * @param bool  $guessed      Error was not inside the rolled back code.
	 * @return string
	 */
	private static function message( array $rolled, $still_broken, $guessed ) {
		$labels = array();
		foreach ( $rolled as $item ) {
			/* translators: 1: name, 2: version that is active again, 3: version that broke the site. */
			$labels[] = sprintf( __( '%1$s (back to %2$s, %3$s was not installed)', 'fairnetzwerk-safe-updates' ), $item['name'], $item['from'], isset( $item['to'] ) ? $item['to'] : '?' );
		}
		/* translators: %s: list of plugins/themes with versions. */
		$msg = sprintf( __( 'Safe Updates rolled back an update because your site stopped working: %s.', 'fairnetzwerk-safe-updates' ), implode( '; ', $labels ) );
		if ( $guessed ) {
			$msg .= ' ' . __( 'The error occurred in other code right after the update.', 'fairnetzwerk-safe-updates' );
		}
		if ( $still_broken ) {
			$msg .= ' ' . __( 'The site may still show errors for up to a minute while the server refreshes its cache. If it does not recover, the cause seems to be elsewhere.', 'fairnetzwerk-safe-updates' );
		}
		return $msg;
	}

	/**
	 * Restore a backup over the current folder.
	 *
	 * @param array $backup Backup entry.
	 * @return true|WP_Error
	 */
	public static function restore( array $backup ) {
		global $wp_filesystem;

		$zip    = FNSU_Store::backup_path( $backup );
		$target = self::target_dir( $backup['type'], $backup['slug'] );
		if ( ! $zip || ! file_exists( $zip ) || ! $target ) {
			return new WP_Error( 'fnsu_missing', __( 'Backup file not found.', 'fairnetzwerk-safe-updates' ) );
		}

		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( ! $wp_filesystem && ! WP_Filesystem() ) {
			return new WP_Error( 'fnsu_fs', __( 'No write access to the file system.', 'fairnetzwerk-safe-updates' ) );
		}

		$tmp = FNSU_Store::backup_dir() . '/restore-' . wp_rand( 100000, 999999 );
		$unz = unzip_file( $zip, $tmp );
		if ( is_wp_error( $unz ) ) {
			$wp_filesystem->delete( $tmp, true );
			return $unz;
		}
		$unpacked = $tmp . '/' . $backup['slug'];
		if ( ! is_dir( $unpacked ) ) {
			$wp_filesystem->delete( $tmp, true );
			return new WP_Error( 'fnsu_archive', __( 'The backup archive is incomplete.', 'fairnetzwerk-safe-updates' ) );
		}

		// Move the current version aside first, so nothing is lost if putting the backup in place fails.
		$aside = $tmp . '/current-' . $backup['slug'];
		if ( is_dir( $target ) && ! $wp_filesystem->move( $target, $aside ) ) {
			$wp_filesystem->delete( $tmp, true );
			return new WP_Error( 'fnsu_delete', __( 'The current version could not be removed.', 'fairnetzwerk-safe-updates' ) );
		}
		if ( ! $wp_filesystem->move( $unpacked, $target ) ) {
			$copied = copy_dir( $unpacked, $target );
			if ( is_wp_error( $copied ) ) {
				$wp_filesystem->delete( $target, true );
				if ( is_dir( $aside ) ) {
					$wp_filesystem->move( $aside, $target );
				}
				$wp_filesystem->delete( $tmp, true );
				return $copied;
			}
		}
		$wp_filesystem->delete( $tmp, true );

		self::flush_code_cache( $target );
		if ( 'plugin' === $backup['type'] ) {
			if ( ! function_exists( 'wp_clean_plugins_cache' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			wp_clean_plugins_cache( false );
		} else {
			wp_clean_themes_cache( false );
		}
		return true;
	}

	/**
	 * Clear PHP's opcode cache for the restored files.
	 *
	 * @param string $dir Restored folder.
	 */
	private static function flush_code_cache( $dir ) {
		if ( ! function_exists( 'opcache_invalidate' ) || ! filter_var( ini_get( 'opcache.enable' ), FILTER_VALIDATE_BOOLEAN ) ) {
			return;
		}
		global $wp_filesystem;
		// Fresh timestamps make every PHP process recompile the restored files at its next check.
		$now = time();
		$it  = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $path => $f ) {
			if ( $f->isFile() && 'php' === strtolower( $f->getExtension() ) ) {
				if ( $wp_filesystem ) {
					$wp_filesystem->touch( $path, $now );
				}
				opcache_invalidate( $path, true );
			}
		}
	}

	/**
	 * Folder of a plugin or theme.
	 *
	 * @param string $type plugin|theme.
	 * @param string $slug Folder name.
	 * @return string|false
	 */
	public static function target_dir( $type, $slug ) {
		$slug = sanitize_file_name( $slug );
		if ( '' === $slug || '.' === $slug ) {
			return false;
		}
		if ( 'plugin' === $type ) {
			return FNSU_PLUGINS_DIR . '/' . $slug;
		}
		if ( 'theme' === $type ) {
			return get_theme_root( $slug ) . '/' . $slug;
		}
		return false;
	}

	/**
	 * Read name and version straight from the files (no stale caches).
	 *
	 * @param string $type plugin|theme.
	 * @param string $slug Folder name.
	 * @return array { name, version, plugin_file }
	 */
	private static function read_info( $type, $slug ) {
		$out = array(
			'name'        => '',
			'version'     => '',
			'plugin_file' => '',
		);
		$dir = self::target_dir( $type, $slug );
		if ( ! $dir || ! is_dir( $dir ) ) {
			return $out;
		}
		if ( 'theme' === $type ) {
			if ( file_exists( $dir . '/style.css' ) ) {
				$d              = get_file_data(
					$dir . '/style.css',
					array(
						'name'    => 'Theme Name',
						'version' => 'Version',
					)
				);
				$out['name']    = $d['name'];
				$out['version'] = $d['version'];
			}
			return $out;
		}
		$files = glob( $dir . '/*.php' );
		foreach ( (array) $files as $f ) {
			$d = get_file_data(
				$f,
				array(
					'name'    => 'Plugin Name',
					'version' => 'Version',
				)
			);
			if ( ! empty( $d['name'] ) ) {
				$out['name']        = $d['name'];
				$out['version']     = $d['version'];
				$out['plugin_file'] = $slug . '/' . basename( $f );
				break;
			}
		}
		return $out;
	}

	/**
	 * Pack a folder into a zip archive; the folder name is kept as top level entry.
	 *
	 * @param string $dir     Folder.
	 * @param string $zipfile Target archive.
	 * @return bool
	 */
	private static function zip_folder( $dir, $zipfile ) {
		$dir  = untrailingslashit( $dir );
		$base = dirname( $dir );

		if ( class_exists( 'ZipArchive' ) ) {
			$zip = new ZipArchive();
			if ( true !== $zip->open( $zipfile, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
				return false;
			}
			$zip->addEmptyDir( basename( $dir ) );
			$it = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
				RecursiveIteratorIterator::SELF_FIRST
			);
			foreach ( $it as $path => $f ) {
				$local = ltrim( str_replace( '\\', '/', substr( $path, strlen( $base ) ) ), '/' );
				if ( $f->isDir() ) {
					$zip->addEmptyDir( $local );
				} elseif ( $f->isFile() && $f->isReadable() ) {
					$zip->addFile( $path, $local );
				}
			}
			return $zip->close() && file_exists( $zipfile );
		}

		// Without ZipArchive, WordPress loads PclZip itself when it unpacks the update.
		if ( ! class_exists( 'PclZip' ) ) {
			return false;
		}
		$pz = new PclZip( $zipfile );
		return 0 !== $pz->create( $dir, PCLZIP_OPT_REMOVE_PATH, $base );
	}

	/**
	 * Show a line in the update screen if the skin supports it.
	 *
	 * @param WP_Upgrader $upgrader Upgrader.
	 * @param string      $msg      Message.
	 */
	private static function feedback( $upgrader, $msg ) {
		if ( is_object( $upgrader ) && isset( $upgrader->skin ) && is_object( $upgrader->skin ) && method_exists( $upgrader->skin, 'feedback' ) ) {
			$upgrader->skin->feedback( esc_html( $msg ) );
		}
	}
}
