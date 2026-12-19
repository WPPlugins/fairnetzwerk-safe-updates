<?php
/**
 * Emergency page.
 *
 * Runs inside WordPress, but very early: the early guard (an opt-in mu-plugin) calls it on
 * "muplugins_loaded", which fires after WordPress core is ready and before any regular plugin
 * or the theme is loaded. That is why the page still works when a plugin or theme takes down
 * the site and the dashboard. No PHP file is written outside the plugin folder.
 *
 * Security model (see readme.txt):
 * - It does nothing unless the site owner switched on emergency protection.
 * - Every request needs the 64-character secret key; only its SHA-256 hash is stored.
 * - 5 wrong keys per IP address in 15 minutes lock the page for that address.
 * - Only a fixed list of actions exists; every target is checked against the real
 *   folder listing or the stored backup list. No uploads, no code execution, no shell.
 *
 * Nonces are not available here: pluggable.php (and with it the user session) loads after
 * regular plugins, which this page must not wait for. The secret key, sent with every form
 * and compared with hash_equals(), protects every request instead.
 *
 * @package FairnetzwerkSafeUpdates
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.NonceVerification -- see the file comment: the secret key replaces the nonce.

/**
 * The emergency page.
 */
class FNSU_Rescue_Page {

	const QUERY        = 'fnsu-rescue';
	const OPT_LOG      = 'fnsu_rescue_log';
	const OPT_ATTEMPTS = 'fnsu_rescue_attempts';
	const OFF          = '.fnsu-off';

	/**
	 * Hook into the early start (called from the early guard).
	 */
	public static function init() {
		add_action( 'muplugins_loaded', array( __CLASS__, 'maybe_handle' ), 1 );
	}

	/**
	 * Is this request meant for the emergency page?
	 *
	 * @return bool
	 */
	private static function requested() {
		return isset( $_GET[ self::QUERY ] ) || isset( $_POST['fnsu_rescue_key'] );
	}

	/**
	 * Key sent with the request (not yet checked).
	 *
	 * @return string
	 */
	private static function sent_key() {
		if ( isset( $_POST['fnsu_rescue_key'] ) ) {
			return sanitize_text_field( wp_unslash( $_POST['fnsu_rescue_key'] ) );
		}
		if ( isset( $_GET[ self::QUERY ] ) ) {
			return sanitize_text_field( wp_unslash( $_GET[ self::QUERY ] ) );
		}
		return '';
	}

	/**
	 * Handle the request and stop, or return and let WordPress continue.
	 */
	public static function maybe_handle() {
		if ( ! self::requested() ) {
			return;
		}
		$o = get_option( 'fnsu_rescue' );
		if ( ! is_array( $o ) || empty( $o['hash'] ) || 64 !== strlen( (string) $o['hash'] ) ) {
			return;
		}

		nocache_headers();
		header( 'X-FNSU-Rescue: 1' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Referrer-Policy: no-referrer' );
		header( 'X-Frame-Options: DENY' );
		header( "Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'" );

		$now      = time();
		$key      = self::sent_key();
		$attempts = self::recent_attempts( $now );
		$client   = hash( 'sha256', self::client_ip() . $o['hash'] );

		if ( isset( $attempts[ $client ] ) && count( $attempts[ $client ] ) >= 5 ) {
			status_header( 429 );
			echo esc_html( 'Too many attempts. Please try again in 15 minutes.' );
			exit;
		}
		if ( '' === $key ) {
			// Probe from the settings page: the page exists, but shows nothing without a key.
			status_header( 404 );
			exit;
		}
		if ( ! preg_match( '/^[a-f0-9]{64}$/', $key ) || ! hash_equals( (string) $o['hash'], hash( 'sha256', $key ) ) ) {
			$attempts[ $client ][] = $now;
			update_option( self::OPT_ATTEMPTS, $attempts, false );
			status_header( 404 );
			exit;
		}

		status_header( 200 );
		$cfg = self::config();
		$t   = self::texts( $cfg['locale'] );
		$msg = '';
		$ok  = null;
		if ( isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD'] && isset( $_POST['act'] ) ) {
			$act    = sanitize_key( wp_unslash( $_POST['act'] ) );
			$target = isset( $_POST['target'] ) ? sanitize_text_field( wp_unslash( $_POST['target'] ) ) : '';
			$ok     = self::run( $cfg, $act, $target );
			self::log( $cfg, $act, $target, $ok );
			$msg = $ok ? $t['done'] : $t['failed'];
		}
		self::render( $cfg, $t, $key, $msg, $ok );
		exit;
	}

	/**
	 * IP address of the visitor (only used as part of a hash for the lockout).
	 *
	 * @return string
	 */
	private static function client_ip() {
		return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
	}

	/**
	 * Failed attempts of the last 15 minutes.
	 *
	 * @param int $now Current time.
	 * @return array
	 */
	private static function recent_attempts( $now ) {
		$attempts = get_option( self::OPT_ATTEMPTS, array() );
		$attempts = is_array( $attempts ) ? $attempts : array();
		foreach ( $attempts as $k => $list ) {
			$attempts[ $k ] = array_values(
				array_filter(
					(array) $list,
					function ( $ts ) use ( $now ) {
						return (int) $ts > $now - 900;
					}
				)
			);
			if ( ! $attempts[ $k ] ) {
				unset( $attempts[ $k ] );
			}
		}
		return $attempts;
	}

	/**
	 * Everything the page needs, read from the database and the file system.
	 *
	 * @return array
	 */
	private static function config() {
		$backups = array();
		foreach ( FNSU_Store::backups() as $id => $b ) {
			$backups[ $id ] = array(
				'type'    => (string) $b['type'],
				'slug'    => (string) $b['slug'],
				'name'    => (string) $b['name'],
				'version' => (string) $b['version'],
				'file'    => basename( (string) $b['file'] ),
				'time'    => (int) $b['time'],
			);
		}
		$dir = FNSU_Store::backup_dir();
		return array(
			'locale'      => get_locale(),
			'site'        => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'home'        => home_url( '/' ),
			'admin'       => admin_url(),
			'abspath'     => untrailingslashit( wp_normalize_path( ABSPATH ) ),
			'plugins_dir' => untrailingslashit( FNSU_PLUGINS_DIR ),
			'themes_dir'  => untrailingslashit( wp_normalize_path( get_theme_root() ) ),
			'stylesheet'  => (string) get_option( 'stylesheet' ),
			'active'      => array_values( (array) get_option( 'active_plugins', array() ) ),
			'self'        => dirname( FNSU_BASENAME ),
			'backups'     => $backups,
			'dir'         => $dir ? wp_normalize_path( $dir ) : '',
		);
	}

	/**
	 * WordPress file system (direct access needed, the page cannot ask for FTP details).
	 *
	 * @return WP_Filesystem_Base|false
	 */
	private static function fs() {
		global $wp_filesystem;
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( ! WP_Filesystem() || ! $wp_filesystem ) {
			return false;
		}
		return $wp_filesystem;
	}

	/**
	 * Entries of a folder that are safe names (no paths).
	 *
	 * @param string $dir Folder.
	 * @return array
	 */
	private static function entries( $dir ) {
		$out  = array();
		$list = is_dir( $dir ) ? scandir( $dir ) : array();
		foreach ( (array) $list as $e ) {
			if ( is_string( $e ) && '' !== $e && '.' !== $e[0] && 'index.php' !== $e && preg_match( '/^[A-Za-z0-9._\-]+$/', $e ) ) {
				$out[] = $e;
			}
		}
		return $out;
	}

	/**
	 * Plugin name from its main file header.
	 *
	 * @param string $path Folder or file.
	 * @return string
	 */
	private static function plugin_name( $path ) {
		$files = is_dir( $path ) ? (array) glob( $path . '/*.php' ) : array( $path );
		foreach ( $files as $f ) {
			if ( ! is_file( $f ) ) {
				continue;
			}
			$data = get_file_data( $f, array( 'name' => 'Plugin Name' ) );
			if ( ! empty( $data['name'] ) ) {
				return (string) $data['name'];
			}
		}
		return '';
	}

	/**
	 * Fresh timestamps and opcode cache invalidation for restored files.
	 *
	 * @param string $dir Folder.
	 */
	private static function refresh( $dir ) {
		$fs = self::fs();
		if ( ! $fs || ! is_dir( $dir ) ) {
			return;
		}
		$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $path => $f ) {
			if ( $f->isFile() && 'php' === strtolower( $f->getExtension() ) ) {
				$fs->touch( $path );
				wp_opcache_invalidate( $path, true );
			}
		}
	}

	/**
	 * Delete a folder recursively, only inside the backup folder.
	 *
	 * @param string $dir  Folder.
	 * @param string $base Allowed base folder.
	 */
	private static function remove_dir( $dir, $base ) {
		$fs = self::fs();
		if ( $fs && '' !== $base && is_dir( $dir ) && 0 === strpos( wp_normalize_path( $dir ), $base . '/' ) ) {
			$fs->delete( $dir, true );
		}
	}

	/**
	 * Put a backup back in place.
	 *
	 * @param array $cfg Config.
	 * @param array $b   Backup entry.
	 * @return bool
	 */
	private static function restore( array $cfg, array $b ) {
		$fs = self::fs();
		if ( ! $fs || '' === $cfg['dir'] || ! class_exists( 'ZipArchive' ) ) {
			return false;
		}
		$slug = basename( (string) $b['slug'] );
		$zipf = $cfg['dir'] . '/' . basename( (string) $b['file'] );
		$base = 'theme' === $b['type'] ? $cfg['themes_dir'] : $cfg['plugins_dir'];
		if ( '' === $slug || ! is_file( $zipf ) || ! is_dir( $base ) ) {
			return false;
		}
		// Only archives that contain exactly this one folder are accepted.
		$zip = new ZipArchive();
		if ( true !== $zip->open( $zipf ) ) {
			return false;
		}
		for ( $i = 0; $i < $zip->numFiles; $i++ ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ZipArchive property.
			$n = (string) $zip->getNameIndex( $i );
			if ( false !== strpos( $n, '..' ) || 0 !== strpos( $n, $slug . '/' ) ) {
				$zip->close();
				return false;
			}
		}
		$zip->close();

		$tmp = $cfg['dir'] . '/rescue-tmp-' . bin2hex( random_bytes( 4 ) );
		if ( ! $fs->mkdir( $tmp, FS_CHMOD_DIR ) || true !== unzip_file( $zipf, $tmp ) ) {
			self::remove_dir( $tmp, $cfg['dir'] );
			return false;
		}
		$target = $base . '/' . $slug;
		$aside  = $cfg['dir'] . '/rescue-old-' . $slug . '-' . time();
		if ( file_exists( $target ) && ! $fs->move( $target, $aside ) ) {
			self::remove_dir( $tmp, $cfg['dir'] );
			return false;
		}
		if ( ! $fs->move( $tmp . '/' . $slug, $target ) ) {
			if ( file_exists( $aside ) ) {
				$fs->move( $aside, $target );
			}
			self::remove_dir( $tmp, $cfg['dir'] );
			return false;
		}
		self::remove_dir( $tmp, $cfg['dir'] );
		self::refresh( $target );
		return true;
	}

	/**
	 * Other usable themes (folder with style.css), not counting the active one or switched-off ones.
	 *
	 * @param string $tdir   Themes folder.
	 * @param string $active Active stylesheet.
	 * @return int
	 */
	private static function other_themes( $tdir, $active ) {
		$n = 0;
		foreach ( self::entries( $tdir ) as $e ) {
			if ( $e !== $active && self::OFF !== substr( $e, -9 ) && is_file( $tdir . '/' . $e . '/style.css' ) ) {
				++$n;
			}
		}
		return $n;
	}

	/**
	 * Run one action from the fixed list.
	 *
	 * @param array  $cfg    Config.
	 * @param string $act    Action.
	 * @param string $target Target.
	 * @return bool
	 */
	private static function run( array $cfg, $act, $target ) {
		$fs = self::fs();
		if ( ! $fs ) {
			return false;
		}
		$pdir    = $cfg['plugins_dir'];
		$tdir    = $cfg['themes_dir'];
		$style   = $cfg['stylesheet'];
		$plugins = self::entries( $pdir );
		$themes  = self::entries( $tdir );

		if ( 'disable' === $act && in_array( $target, $plugins, true ) && $target !== $cfg['self'] && self::OFF !== substr( $target, -9 ) ) {
			return $fs->move( $pdir . '/' . $target, $pdir . '/' . $target . self::OFF );
		}
		if ( 'enable' === $act && in_array( $target, $plugins, true ) && self::OFF === substr( $target, -9 ) ) {
			$orig = substr( $target, 0, -9 );
			if ( file_exists( $pdir . '/' . $orig ) || ! $fs->move( $pdir . '/' . $target, $pdir . '/' . $orig ) ) {
				return false;
			}
			self::refresh( $pdir . '/' . $orig );
			return true;
		}
		if ( 'restore' === $act && isset( $cfg['backups'][ $target ] ) ) {
			return self::restore( $cfg, $cfg['backups'][ $target ] );
		}
		if ( 'theme_off' === $act && in_array( $style, $themes, true ) && self::other_themes( $tdir, $style ) > 0 ) {
			return $fs->move( $tdir . '/' . $style, $tdir . '/' . $style . self::OFF );
		}
		if ( 'theme_on' === $act && in_array( $style . self::OFF, $themes, true ) && ! file_exists( $tdir . '/' . $style ) ) {
			return $fs->move( $tdir . '/' . $style . self::OFF, $tdir . '/' . $style );
		}
		if ( 'maintenance_off' === $act && is_file( $cfg['abspath'] . '/.maintenance' ) ) {
			wp_delete_file( $cfg['abspath'] . '/.maintenance' );
			return ! is_file( $cfg['abspath'] . '/.maintenance' );
		}
		return false;
	}

	/**
	 * Remember an action (the dashboard shows it later).
	 *
	 * @param array  $cfg    Config.
	 * @param string $act    Action.
	 * @param string $target Target.
	 * @param bool   $ok     Result.
	 */
	private static function log( array $cfg, $act, $target, $ok ) {
		$log   = get_option( self::OPT_LOG, array() );
		$log   = is_array( $log ) ? $log : array();
		$entry = array(
			'time'   => time(),
			'act'    => $act,
			'target' => substr( preg_replace( '/[^A-Za-z0-9._\-]/', '', $target ), 0, 80 ),
			'ok'     => (bool) $ok,
		);
		if ( 'restore' === $act && isset( $cfg['backups'][ $target ] ) ) {
			$entry['name']    = substr( $cfg['backups'][ $target ]['name'], 0, 80 );
			$entry['version'] = substr( $cfg['backups'][ $target ]['version'], 0, 30 );
		}
		$log[] = $entry;
		update_option( self::OPT_LOG, array_slice( $log, -50 ), false );
	}

	/**
	 * All logged actions (oldest first).
	 *
	 * @return array
	 */
	public static function log_entries() {
		$log = get_option( self::OPT_LOG, array() );
		return is_array( $log ) ? $log : array();
	}

	/**
	 * Readable text for one log entry.
	 *
	 * @param array $cfg  Config.
	 * @param array $t    Texts.
	 * @param array $l    Log entry.
	 * @return string
	 */
	private static function log_text( array $cfg, array $t, array $l ) {
		$act    = isset( $l['act'] ) ? (string) $l['act'] : '';
		$target = isset( $l['target'] ) ? (string) $l['target'] : '';
		if ( 'disable' === $act || 'enable' === $act ) {
			$slug = preg_replace( '/\.fnsu-off$/', '', $target );
			$name = '';
			foreach ( array( $slug, $slug . self::OFF ) as $e ) {
				if ( '' === $name && '' !== $slug && file_exists( $cfg['plugins_dir'] . '/' . $e ) ) {
					$name = self::plugin_name( $cfg['plugins_dir'] . '/' . $e );
				}
			}
			return sprintf( $t[ 'log_' . $act ], '' !== $name ? $name : $slug );
		}
		if ( 'restore' === $act ) {
			$name    = isset( $l['name'] ) ? (string) $l['name'] : ( isset( $cfg['backups'][ $target ]['name'] ) ? $cfg['backups'][ $target ]['name'] : $target );
			$version = isset( $l['version'] ) ? (string) $l['version'] : ( isset( $cfg['backups'][ $target ]['version'] ) ? $cfg['backups'][ $target ]['version'] : '?' );
			return sprintf( $t['log_restore'], $name, $version );
		}
		return isset( $t[ 'log_' . $act ] ) ? $t[ 'log_' . $act ] : $t['log_unknown'];
	}

	/**
	 * Newest backup per version of one item.
	 *
	 * @param array  $cfg  Config.
	 * @param string $type plugin|theme.
	 * @param string $slug Slug.
	 * @return array
	 */
	private static function backups_for( array $cfg, $type, $slug ) {
		$out = array();
		foreach ( $cfg['backups'] as $id => $b ) {
			if ( $type === $b['type'] && $slug === $b['slug'] ) {
				$v = $b['version'];
				if ( ! isset( $out[ $v ] ) || $b['time'] > $out[ $v ]['time'] ) {
					$out[ $v ] = $b + array( 'id' => $id );
				}
			}
		}
		return $out;
	}

	/**
	 * Print a one-button form.
	 *
	 * @param string $key    Key.
	 * @param string $act    Action.
	 * @param string $target Target.
	 * @param string $label  Label.
	 */
	private static function button( $key, $act, $target, $label ) {
		printf(
			'<form method="post" action=""><input type="hidden" name="fnsu_rescue_key" value="%1$s"><input type="hidden" name="act" value="%2$s"><input type="hidden" name="target" value="%3$s"><button type="submit">%4$s</button></form>',
			esc_attr( $key ),
			esc_attr( $act ),
			esc_attr( $target ),
			esc_html( $label )
		);
	}

	/**
	 * Restore buttons for one plugin or theme.
	 *
	 * @param array  $cfg  Config.
	 * @param array  $t    Texts.
	 * @param string $key  Key.
	 * @param string $type plugin|theme.
	 * @param string $slug Slug.
	 */
	private static function restore_buttons( array $cfg, array $t, $key, $type, $slug ) {
		foreach ( self::backups_for( $cfg, $type, $slug ) as $b ) {
			self::button( $key, 'restore', $b['id'], sprintf( $t['restore'], $b['version'] ) . ' (' . wp_date( 'd.m. H:i', $b['time'] ) . ')' );
		}
	}

	/**
	 * Texts in five languages.
	 *
	 * @param string $locale WordPress locale.
	 * @return array
	 */
	private static function texts( $locale ) {
		$t    = array(
			'en' => array(
				'title'               => 'Emergency page',
				'intro'               => 'Your site does not work and you cannot log in? Here you can switch off a plugin, put back the previous version of an update or switch off the theme. This page opens before plugins and themes load, so it works even when they break your site.',
				'plugins'             => 'Plugins',
				'active'              => 'active',
				'inactive'            => 'inactive',
				'off'                 => 'switched off here',
				'recent'              => 'updated in the last 24 hours',
				'disable'             => 'Switch off',
				'enable'              => 'Switch on again',
				'restore'             => 'Restore version %s',
				'theme'               => 'Theme',
				'theme_off'           => 'Switch off theme (WordPress then uses a default theme)',
				'theme_on'            => 'Switch theme on again',
				'maint'               => 'Maintenance mode is stuck',
				'maint_off'           => 'End maintenance mode',
				'done'                => 'Done. Open your site and check it. It may take up to a minute until the server uses the change.',
				'failed'              => 'That did not work. Nothing was changed.',
				'log'                 => 'Actions on this page',
				'theme_only'          => 'No other theme is installed, so this theme cannot be switched off here. Restore a backup instead, if there is one.',
				'log_disable'         => '%s switched off',
				'log_enable'          => '%s switched on again',
				'log_restore'         => '%1$s: version %2$s restored',
				'log_theme_off'       => 'Theme switched off',
				'log_theme_on'        => 'Theme switched on again',
				'log_maintenance_off' => 'Maintenance mode ended',
				'log_unknown'         => 'Unknown action',
				'site'                => 'Open site',
				'admin'               => 'Open dashboard',
				'note'                => 'After a plugin was switched off here, WordPress deactivates it the next time you open the dashboard. Activate it there again once the cause is fixed.',
				'confirm'             => 'Are you sure?',
			),
			'de' => array(
				'title'               => 'Rettungsseite',
				'intro'               => 'Deine Seite funktioniert nicht und du kommst nicht mehr ins Backend? Hier kannst du ein Plugin abschalten, die vorherige Version eines Updates zurückspielen oder das Theme abschalten. Diese Seite startet, bevor Plugins und Theme geladen werden – sie funktioniert also auch, wenn diese deine Seite lahmlegen.',
				'plugins'             => 'Plugins',
				'active'              => 'aktiv',
				'inactive'            => 'inaktiv',
				'off'                 => 'hier abgeschaltet',
				'recent'              => 'in den letzten 24 Stunden aktualisiert',
				'disable'             => 'Abschalten',
				'enable'              => 'Wieder einschalten',
				'restore'             => 'Version %s zurückspielen',
				'theme'               => 'Theme',
				'theme_off'           => 'Theme abschalten (WordPress nimmt dann ein Standard-Theme)',
				'theme_on'            => 'Theme wieder einschalten',
				'maint'               => 'Wartungsmodus hängt',
				'maint_off'           => 'Wartungsmodus beenden',
				'done'                => 'Erledigt. Öffne deine Seite und prüfe sie. Es kann bis zu einer Minute dauern, bis der Server die Änderung nutzt.',
				'failed'              => 'Das hat nicht geklappt. Es wurde nichts verändert.',
				'log'                 => 'Aktionen auf dieser Seite',
				'theme_only'          => 'Es ist kein anderes Theme installiert, deshalb kann dieses Theme hier nicht abgeschaltet werden. Spiel stattdessen eine Sicherung zurück, falls eine vorhanden ist.',
				'log_disable'         => '%s abgeschaltet',
				'log_enable'          => '%s wieder eingeschaltet',
				'log_restore'         => '%1$s: Version %2$s zurückgespielt',
				'log_theme_off'       => 'Theme abgeschaltet',
				'log_theme_on'        => 'Theme wieder eingeschaltet',
				'log_maintenance_off' => 'Wartungsmodus beendet',
				'log_unknown'         => 'Unbekannte Aktion',
				'site'                => 'Seite öffnen',
				'admin'               => 'Backend öffnen',
				'note'                => 'Ein hier abgeschaltetes Plugin deaktiviert WordPress beim nächsten Öffnen des Backends. Aktiviere es dort wieder, wenn die Ursache behoben ist.',
				'confirm'             => 'Wirklich ausführen?',
			),
			'es' => array(
				'title'               => 'Página de emergencia',
				'intro'               => '¿Tu sitio no funciona y no puedes acceder? Aquí puedes desactivar un plugin, restaurar la versión anterior de una actualización o desactivar el tema. Esta página se abre antes de que se carguen los plugins y el tema, así que funciona aunque estos bloqueen tu sitio.',
				'plugins'             => 'Plugins',
				'active'              => 'activo',
				'inactive'            => 'inactivo',
				'off'                 => 'desactivado aquí',
				'recent'              => 'actualizado en las últimas 24 horas',
				'disable'             => 'Desactivar',
				'enable'              => 'Volver a activar',
				'restore'             => 'Restaurar versión %s',
				'theme'               => 'Tema',
				'theme_off'           => 'Desactivar el tema (WordPress usará un tema predeterminado)',
				'theme_on'            => 'Volver a activar el tema',
				'maint'               => 'El modo de mantenimiento está bloqueado',
				'maint_off'           => 'Terminar el modo de mantenimiento',
				'done'                => 'Hecho. Abre tu sitio y compruébalo. El servidor puede tardar hasta un minuto en aplicar el cambio.',
				'failed'              => 'No ha funcionado. No se ha cambiado nada.',
				'log'                 => 'Acciones en esta página',
				'theme_only'          => 'No hay otro tema instalado, por eso este tema no se puede desactivar aquí. Restaura una copia de seguridad, si la hay.',
				'log_disable'         => '%s desactivado',
				'log_enable'          => '%s activado de nuevo',
				'log_restore'         => '%1$s: versión %2$s restaurada',
				'log_theme_off'       => 'Tema desactivado',
				'log_theme_on'        => 'Tema activado de nuevo',
				'log_maintenance_off' => 'Modo de mantenimiento finalizado',
				'log_unknown'         => 'Acción desconocida',
				'site'                => 'Abrir sitio',
				'admin'               => 'Abrir escritorio',
				'note'                => 'WordPress desactivará el plugin desactivado aquí la próxima vez que abras el escritorio. Vuelve a activarlo allí cuando la causa esté resuelta.',
				'confirm'             => '¿Seguro?',
			),
			'fr' => array(
				'title'               => 'Page de secours',
				'intro'               => 'Votre site ne fonctionne plus et vous ne pouvez plus vous connecter ? Ici, vous pouvez désactiver une extension, restaurer la version précédente d’une mise à jour ou désactiver le thème. Cette page s’ouvre avant le chargement des extensions et du thème : elle fonctionne donc même s’ils bloquent votre site.',
				'plugins'             => 'Extensions',
				'active'              => 'active',
				'inactive'            => 'inactive',
				'off'                 => 'désactivée ici',
				'recent'              => 'mise à jour dans les dernières 24 heures',
				'disable'             => 'Désactiver',
				'enable'              => 'Réactiver',
				'restore'             => 'Restaurer la version %s',
				'theme'               => 'Thème',
				'theme_off'           => 'Désactiver le thème (WordPress utilisera un thème par défaut)',
				'theme_on'            => 'Réactiver le thème',
				'maint'               => 'Le mode maintenance est bloqué',
				'maint_off'           => 'Quitter le mode maintenance',
				'done'                => 'Terminé. Ouvrez votre site et vérifiez-le. Le serveur peut mettre jusqu’à une minute pour prendre en compte le changement.',
				'failed'              => 'Cela n’a pas fonctionné. Rien n’a été modifié.',
				'log'                 => 'Actions sur cette page',
				'theme_only'          => 'Aucun autre thème n’est installé, ce thème ne peut donc pas être désactivé ici. Restaurez plutôt une sauvegarde, s’il y en a une.',
				'log_disable'         => '%s désactivée',
				'log_enable'          => '%s réactivée',
				'log_restore'         => '%1$s : version %2$s restaurée',
				'log_theme_off'       => 'Thème désactivé',
				'log_theme_on'        => 'Thème réactivé',
				'log_maintenance_off' => 'Mode maintenance terminé',
				'log_unknown'         => 'Action inconnue',
				'site'                => 'Ouvrir le site',
				'admin'               => 'Ouvrir le tableau de bord',
				'note'                => 'WordPress désactivera l’extension désactivée ici à la prochaine ouverture du tableau de bord. Réactivez-la ensuite lorsque la cause est corrigée.',
				'confirm'             => 'Êtes-vous sûr ?',
			),
			'nl' => array(
				'title'               => 'Noodpagina',
				'intro'               => 'Werkt je site niet meer en kun je niet inloggen? Hier kun je een plugin uitschakelen, de vorige versie van een update terugzetten of het thema uitschakelen. Deze pagina opent voordat plugins en thema worden geladen, dus ze werkt ook als die je site platleggen.',
				'plugins'             => 'Plugins',
				'active'              => 'actief',
				'inactive'            => 'inactief',
				'off'                 => 'hier uitgeschakeld',
				'recent'              => 'in de laatste 24 uur bijgewerkt',
				'disable'             => 'Uitschakelen',
				'enable'              => 'Weer inschakelen',
				'restore'             => 'Versie %s terugzetten',
				'theme'               => 'Thema',
				'theme_off'           => 'Thema uitschakelen (WordPress gebruikt dan een standaardthema)',
				'theme_on'            => 'Thema weer inschakelen',
				'maint'               => 'Onderhoudsmodus blijft hangen',
				'maint_off'           => 'Onderhoudsmodus beëindigen',
				'done'                => 'Klaar. Open je site en controleer hem. Het kan tot een minuut duren voordat de server de wijziging gebruikt.',
				'failed'              => 'Dat is niet gelukt. Er is niets gewijzigd.',
				'log'                 => 'Acties op deze pagina',
				'theme_only'          => 'Er is geen ander thema geïnstalleerd, daarom kan dit thema hier niet worden uitgeschakeld. Zet in plaats daarvan een back-up terug, als die er is.',
				'log_disable'         => '%s uitgeschakeld',
				'log_enable'          => '%s weer ingeschakeld',
				'log_restore'         => '%1$s: versie %2$s teruggezet',
				'log_theme_off'       => 'Thema uitgeschakeld',
				'log_theme_on'        => 'Thema weer ingeschakeld',
				'log_maintenance_off' => 'Onderhoudsmodus beëindigd',
				'log_unknown'         => 'Onbekende actie',
				'site'                => 'Site openen',
				'admin'               => 'Dashboard openen',
				'note'                => 'WordPress deactiveert een hier uitgeschakelde plugin de volgende keer dat je het dashboard opent. Activeer hem daar opnieuw zodra de oorzaak is opgelost.',
				'confirm'             => 'Weet je het zeker?',
			),
		);
		$lang = strtolower( substr( (string) $locale, 0, 2 ) );
		return isset( $t[ $lang ] ) ? $t[ $lang ] : $t['en'];
	}

	/**
	 * Print the page.
	 *
	 * @param array     $cfg Config.
	 * @param array     $t   Texts.
	 * @param string    $key Key.
	 * @param string    $msg Message after an action.
	 * @param bool|null $ok  Result of the action.
	 */
	private static function render( array $cfg, array $t, $key, $msg, $ok ) {
		$now    = time();
		$recent = array();
		foreach ( $cfg['backups'] as $b ) {
			if ( $b['time'] > $now - DAY_IN_SECONDS ) {
				$recent[ $b['type'] . ':' . $b['slug'] ] = true;
			}
		}
		$pdir  = $cfg['plugins_dir'];
		$tdir  = $cfg['themes_dir'];
		$style = $cfg['stylesheet'];
		?><!DOCTYPE html>
<html lang="<?php echo esc_attr( substr( $cfg['locale'], 0, 2 ) ); ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?php echo esc_html( $t['title'] . ' – ' . $cfg['site'] ); ?></title>
<style>
body{font:16px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;background:#f5f7f4;color:#1d2327;margin:0;padding:16px}
main{max-width:860px;margin:0 auto}
h1{color:#1f7a4d;font-size:1.6em;margin:.4em 0}
h2{font-size:1.15em;margin:1.6em 0 .5em}
.box{background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:12px 16px}
.msg{background:#e7f5ec;border-left:4px solid #1f7a4d;padding:10px 14px;margin:12px 0}
.msg.err{background:#fcf0f1;border-color:#b32d2e}
table{width:100%;border-collapse:collapse}
td{padding:8px 6px;border-top:1px solid #eee;vertical-align:top}
small{color:#646970}
form{display:inline-block;margin:2px 4px 2px 0}
button{font:inherit;padding:6px 12px;border-radius:6px;border:1px solid #1f7a4d;background:#fff;color:#1f7a4d;cursor:pointer}
button:hover{background:#1f7a4d;color:#fff}
.tag{display:inline-block;font-size:.8em;padding:0 6px;border-radius:4px;background:#f0f0f1;margin-left:4px}
.tag.hot{background:#fcf9e8;color:#8a6116}
a{color:#1f7a4d}
</style>
</head>
<body><main>
<h1><?php echo esc_html( $t['title'] ); ?></h1>
<p><strong><?php echo esc_html( $cfg['site'] ); ?></strong> · <a href="<?php echo esc_url( $cfg['home'] ); ?>"><?php echo esc_html( $t['site'] ); ?></a> · <a href="<?php echo esc_url( $cfg['admin'] ); ?>"><?php echo esc_html( $t['admin'] ); ?></a></p>
<p><?php echo esc_html( $t['intro'] ); ?></p>
		<?php if ( '' !== $msg ) : ?>
<div class="msg<?php echo $ok ? '' : ' err'; ?>"><?php echo esc_html( $msg ); ?></div>
		<?php endif; ?>

		<?php if ( is_file( $cfg['abspath'] . '/.maintenance' ) ) : ?>
<h2><?php echo esc_html( $t['maint'] ); ?></h2>
<div class="box"><?php self::button( $key, 'maintenance_off', '', $t['maint_off'] ); ?></div>
		<?php endif; ?>

<h2><?php echo esc_html( $t['plugins'] ); ?></h2>
<div class="box"><table>
		<?php
		foreach ( self::entries( $pdir ) as $entry ) :
			$is_off = self::OFF === substr( $entry, -9 );
			$slug   = $is_off ? substr( $entry, 0, -9 ) : $entry;
			$name   = self::plugin_name( $pdir . '/' . $entry );
			if ( '' === $name ) {
				continue;
			}
			$is_active = false;
			foreach ( $cfg['active'] as $a ) {
				if ( 0 === strpos( (string) $a, $slug . '/' ) || $a === $slug ) {
					$is_active = true;
				}
			}
			?>
<tr><td><strong><?php echo esc_html( $name ); ?></strong>
			<?php if ( $is_off ) : ?>
<span class="tag hot"><?php echo esc_html( $t['off'] ); ?></span>
			<?php else : ?>
<span class="tag"><?php echo esc_html( $is_active ? $t['active'] : $t['inactive'] ); ?></span>
			<?php endif; ?>
			<?php if ( isset( $recent[ 'plugin:' . $slug ] ) ) : ?>
<span class="tag hot"><?php echo esc_html( $t['recent'] ); ?></span>
			<?php endif; ?>
<br><small><?php echo esc_html( $slug ); ?></small></td>
<td style="text-align:right">
			<?php
			if ( $slug !== $cfg['self'] ) {
				if ( $is_off ) {
					self::button( $key, 'enable', $entry, $t['enable'] );
				} elseif ( $is_active ) {
					self::button( $key, 'disable', $entry, $t['disable'] );
				}
			}
			if ( ! $is_off ) {
				self::restore_buttons( $cfg, $t, $key, 'plugin', $slug );
			}
			?>
</td></tr>
		<?php endforeach; ?>
</table>
<p><small><?php echo esc_html( $t['note'] ); ?></small></p>
</div>

<h2><?php echo esc_html( $t['theme'] ); ?></h2>
<div class="box"><p><strong><?php echo esc_html( $style ); ?></strong></p>
		<?php
		if ( is_dir( $tdir . '/' . $style . self::OFF ) ) {
			self::button( $key, 'theme_on', '', $t['theme_on'] );
		} elseif ( self::other_themes( $tdir, $style ) > 0 ) {
			self::button( $key, 'theme_off', '', $t['theme_off'] );
		} else {
			echo '<p><small>' . esc_html( $t['theme_only'] ) . '</small></p>';
		}
		self::restore_buttons( $cfg, $t, $key, 'theme', $style );
		?>
</div>

		<?php $log = array_reverse( self::log_entries() ); ?>
		<?php if ( $log ) : ?>
<h2><?php echo esc_html( $t['log'] ); ?></h2>
<div class="box"><table>
			<?php foreach ( array_slice( $log, 0, 10 ) as $l ) : ?>
<tr><td><?php echo esc_html( wp_date( 'd.m.Y H:i', (int) $l['time'] ) ); ?></td><td><?php echo esc_html( self::log_text( $cfg, $t, $l ) ); ?></td><td><?php echo ! empty( $l['ok'] ) ? '&#10004;' : '&#10008;'; ?></td></tr>
			<?php endforeach; ?>
</table></div>
		<?php endif; ?>
<p><small>Fairnetzwerk Safe Updates</small></p>
</main></body></html>
		<?php
	}
}
