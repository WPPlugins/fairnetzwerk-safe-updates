<?php
/**
 * Admin page under Tools and admin notices.
 *
 * @package FairnetzwerkSafeUpdates
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin screens.
 */
class FNSU_Admin {

	const SLUG = 'fnsu-safe-updates';
	const CAP  = 'update_plugins';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		add_action( 'admin_post_fnsu_restore', array( __CLASS__, 'handle_restore' ) );
		add_action( 'admin_post_fnsu_test', array( __CLASS__, 'handle_test' ) );
		add_action( 'admin_post_fnsu_settings', array( __CLASS__, 'handle_settings' ) );
		add_action( 'admin_post_fnsu_dismiss', array( __CLASS__, 'handle_dismiss' ) );
		add_action( 'admin_post_fnsu_rescue', array( __CLASS__, 'handle_rescue' ) );
		add_filter( 'plugin_action_links_' . FNSU_BASENAME, array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Menu entry under Tools.
	 */
	public static function menu() {
		add_management_page(
			__( 'Safe Updates', 'fairnetzwerk-safe-updates' ),
			__( 'Safe Updates', 'fairnetzwerk-safe-updates' ),
			self::CAP,
			self::SLUG,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * Settings link on the plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Overview', 'fairnetzwerk-safe-updates' ) . '</a>' );
		return $links;
	}

	/**
	 * URL of the plugin page.
	 *
	 * @param array $args Extra query args.
	 * @return string
	 */
	private static function url( array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'tools.php' ) );
	}

	/**
	 * Queued notices about rollbacks.
	 */
	public static function notices() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$notices = (array) get_option( FNSU_Store::OPT_NOTICES, array() );
		if ( empty( $notices ) ) {
			return;
		}
		$dismiss = wp_nonce_url( admin_url( 'admin-post.php?action=fnsu_dismiss' ), 'fnsu_dismiss' );
		foreach ( $notices as $n ) {
			$class = in_array( $n['type'], array( 'error', 'warning', 'success' ), true ) ? $n['type'] : 'warning';
			printf(
				'<div class="notice notice-%1$s"><p><strong>%2$s</strong> %3$s</p><p><a href="%4$s">%5$s</a> | <a href="%6$s">%7$s</a></p></div>',
				esc_attr( $class ),
				esc_html__( 'Safe Updates:', 'fairnetzwerk-safe-updates' ),
				esc_html( $n['message'] ),
				esc_url( self::url() ),
				esc_html__( 'Show details', 'fairnetzwerk-safe-updates' ),
				esc_url( $dismiss ),
				esc_html__( 'Dismiss', 'fairnetzwerk-safe-updates' )
			);
		}
	}

	/**
	 * Check capability of an admin-post request (the nonce is checked by each handler).
	 */
	private static function guard() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'fairnetzwerk-safe-updates' ), 403 );
		}
	}

	/**
	 * Switch emergency protection on (new link) or off.
	 */
	public static function handle_rescue() {
		self::guard();
		check_admin_referer( 'fnsu_rescue' );
		$do = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		if ( 'off' === $do ) {
			FNSU_Rescue::disable();
			wp_safe_redirect( self::url( array( 'fnsu_msg' => 'rescue_off' ) ) );
			exit;
		}
		$key = FNSU_Rescue::enable();
		if ( is_wp_error( $key ) ) {
			set_transient( 'fnsu_rescue_error_' . get_current_user_id(), $key->get_error_message(), 300 );
			wp_safe_redirect( self::url( array( 'fnsu_msg' => 'rescue_failed' ) ) );
			exit;
		}
		// Show the link once to this user; it is never stored in readable form.
		set_transient( 'fnsu_rescue_key_' . get_current_user_id(), $key, 15 * MINUTE_IN_SECONDS );
		if ( FNSU_Store::setting( 'email' ) ) {
			wp_mail(
				get_option( 'admin_email' ),
				/* translators: %s: site name. */
				sprintf( __( '[%s] Your emergency link', 'fairnetzwerk-safe-updates' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ),
				__( 'Keep this link safe (for example as a bookmark). It opens the emergency page even when your site and the dashboard no longer work. Anyone with this link can switch off plugins on your site.', 'fairnetzwerk-safe-updates' ) . "\n\n" . FNSU_Rescue::url( $key )
			);
		}
		wp_safe_redirect( self::url( array( 'fnsu_msg' => 'rescue_on' ) ) );
		exit;
	}

	/**
	 * Dismiss all notices.
	 */
	public static function handle_dismiss() {
		self::guard();
		check_admin_referer( 'fnsu_dismiss' );
		delete_option( FNSU_Store::OPT_NOTICES );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : self::url() );
		exit;
	}

	/**
	 * Run the self-test now.
	 */
	public static function handle_test() {
		self::guard();
		check_admin_referer( 'fnsu_test' );
		FNSU_Health::self_test();
		wp_safe_redirect( self::url( array( 'fnsu_msg' => 'tested' ) ) );
		exit;
	}

	/**
	 * Save settings.
	 */
	public static function handle_settings() {
		self::guard();
		check_admin_referer( 'fnsu_settings' );
		update_option(
			FNSU_Store::OPT_SETTINGS,
			array(
				'auto_rollback' => empty( $_POST['auto_rollback'] ) ? 0 : 1,
				'email'         => empty( $_POST['email'] ) ? 0 : 1,
			),
			false
		);
		wp_safe_redirect( self::url( array( 'fnsu_msg' => 'saved' ) ) );
		exit;
	}

	/**
	 * Restore one backup.
	 */
	public static function handle_restore() {
		self::guard();
		check_admin_referer( 'fnsu_restore' );
		$id     = isset( $_POST['backup'] ) ? sanitize_key( wp_unslash( $_POST['backup'] ) ) : '';
		$backup = FNSU_Store::backup( $id );
		if ( ! $backup ) {
			wp_safe_redirect( self::url( array( 'fnsu_msg' => 'missing' ) ) );
			exit;
		}

		$before = self::current_version( $backup );
		$result = FNSU_Guard::restore( $backup );
		$item   = array(
			'type' => $backup['type'],
			'name' => $backup['name'],
			'from' => $before,
			'to'   => $backup['version'],
		);
		if ( is_wp_error( $result ) ) {
			/* translators: %s: error message. */
			FNSU_Store::log( 'error', sprintf( __( 'Manual restore failed: %s', 'fairnetzwerk-safe-updates' ), $result->get_error_message() ), $item );
			wp_safe_redirect( self::url( array( 'fnsu_msg' => 'failed' ) ) );
			exit;
		}
		FNSU_Store::log( 'restored', __( 'Previous version restored manually.', 'fairnetzwerk-safe-updates' ), $item );
		wp_safe_redirect( self::url( array( 'fnsu_msg' => 'restored' ) ) );
		exit;
	}

	/**
	 * Installed version of the item a backup belongs to.
	 *
	 * @param array $backup Backup entry.
	 * @return string
	 */
	private static function current_version( array $backup ) {
		$dir = FNSU_Guard::target_dir( $backup['type'], $backup['slug'] );
		if ( 'theme' === $backup['type'] && $dir && file_exists( $dir . '/style.css' ) ) {
			$d = get_file_data( $dir . '/style.css', array( 'v' => 'Version' ) );
			return $d['v'];
		}
		if ( 'plugin' === $backup['type'] && ! empty( $backup['plugin_file'] ) && file_exists( FNSU_PLUGINS_DIR . '/' . $backup['plugin_file'] ) ) {
			$d = get_file_data( FNSU_PLUGINS_DIR . '/' . $backup['plugin_file'], array( 'v' => 'Version' ) );
			return $d['v'];
		}
		return '';
	}

	/**
	 * Result labels for the log.
	 *
	 * @param string $r Result key.
	 * @return string
	 */
	private static function result_label( $r ) {
		$labels = array(
			'ok'          => __( 'OK', 'fairnetzwerk-safe-updates' ),
			'rolled_back' => __( 'Rolled back', 'fairnetzwerk-safe-updates' ),
			'restored'    => __( 'Restored', 'fairnetzwerk-safe-updates' ),
			'warning'     => __( 'Warning', 'fairnetzwerk-safe-updates' ),
			'error'       => __( 'Error', 'fairnetzwerk-safe-updates' ),
		);
		return isset( $labels[ $r ] ) ? $labels[ $r ] : $r;
	}

	/**
	 * Emergency protection box.
	 */
	private static function render_rescue() {
		$fmt     = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		$enabled = FNSU_Rescue::enabled();
		$key     = get_transient( 'fnsu_rescue_key_' . get_current_user_id() );
		?>
		<div style="max-width:900px;background:#fff;border:1px solid #c3c4c7;padding:4px 16px 12px">
			<p><?php esc_html_e( 'Two extra safety nets for the worst case:', 'fairnetzwerk-safe-updates' ); ?></p>
			<ul style="list-style:disc;margin-left:20px">
				<li><?php esc_html_e( 'Early guard: a small file in wp-content/mu-plugins starts the update guard before all other plugins. Then a fatal error in any freshly updated plugin is rolled back, no matter in which order plugins load.', 'fairnetzwerk-safe-updates' ); ?></li>
				<li><?php esc_html_e( 'Emergency page: a secret link that opens before plugins and the theme load. If your site and the dashboard are down, you can switch off plugins, restore backups or switch off the theme there.', 'fairnetzwerk-safe-updates' ); ?></li>
			</ul>
			<?php if ( $enabled ) : ?>
				<p>
					<span style="color:#1f7a4d">&#10004;</span>
					<?php
					$o = get_option( FNSU_Rescue::OPT );
					/* translators: %s: date and time. */
					echo esc_html( sprintf( __( 'On since %s.', 'fairnetzwerk-safe-updates' ), wp_date( $fmt, (int) $o['created'] ) ) );
					echo ' ';
					echo FNSU_Rescue::early_guard_installed() ? esc_html__( 'Early guard installed.', 'fairnetzwerk-safe-updates' ) : esc_html__( 'Early guard missing – it is installed again on the next admin page load.', 'fairnetzwerk-safe-updates' );
					?>
				</p>
				<?php if ( isset( $o['reachable'] ) && ! $o['reachable'] ) : ?>
					<div style="background:#fcf0f1;border-left:4px solid #d63638;padding:8px 12px;margin:8px 0">
						<p><?php esc_html_e( 'The emergency page could not be opened as a test. Your server may block requests from the site to itself. Try your emergency link in the browser; if it does not open, create a new one.', 'fairnetzwerk-safe-updates' ); ?></p>
					</div>
				<?php endif; ?>
				<?php if ( $key ) : ?>
					<div style="background:#fcf9e8;border-left:4px solid #dba617;padding:8px 12px;margin:8px 0">
						<p><strong><?php esc_html_e( 'Your emergency link (shown only now – save it as a bookmark):', 'fairnetzwerk-safe-updates' ); ?></strong></p>
						<p><input type="text" readonly value="<?php echo esc_attr( FNSU_Rescue::url( $key ) ); ?>" style="width:100%" onclick="this.select()"></p>
						<p><?php esc_html_e( 'Anyone with this link can switch off plugins on your site. If it gets lost or into the wrong hands, simply create a new one – the old link stops working at once.', 'fairnetzwerk-safe-updates' ); ?></p>
					</div>
				<?php endif; ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block">
					<input type="hidden" name="action" value="fnsu_rescue"><input type="hidden" name="do" value="new">
					<?php wp_nonce_field( 'fnsu_rescue' ); ?>
					<?php submit_button( __( 'Create new emergency link', 'fairnetzwerk-safe-updates' ), 'secondary', 'submit', false ); ?>
				</form>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block">
					<input type="hidden" name="action" value="fnsu_rescue"><input type="hidden" name="do" value="off">
					<?php wp_nonce_field( 'fnsu_rescue' ); ?>
					<?php submit_button( __( 'Switch off', 'fairnetzwerk-safe-updates' ), 'link', 'submit', false ); ?>
				</form>
				<?php $entries = FNSU_Rescue::log_entries(); ?>
				<?php if ( $entries ) : ?>
					<p><strong><?php esc_html_e( 'Used emergency page:', 'fairnetzwerk-safe-updates' ); ?></strong></p>
					<ul>
						<?php foreach ( array_slice( $entries, 0, 5 ) as $e ) : ?>
							<li><?php echo esc_html( wp_date( $fmt, (int) $e['time'] ) . ' – ' . FNSU_Rescue::log_label( $e ) . ' – ' . ( $e['ok'] ? __( 'OK', 'fairnetzwerk-safe-updates' ) : __( 'Error', 'fairnetzwerk-safe-updates' ) ) ); ?></li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
			<?php else : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="fnsu_rescue"><input type="hidden" name="do" value="on">
					<?php wp_nonce_field( 'fnsu_rescue' ); ?>
					<?php submit_button( __( 'Switch on emergency protection', 'fairnetzwerk-safe-updates' ), 'primary', 'submit', false ); ?>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render the page.
	 */
	public static function render() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$fmt      = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		$baseline = FNSU_Health::baseline();
		$backups  = FNSU_Store::backups();
		$log      = (array) get_option( FNSU_Store::OPT_LOG, array() );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		$msg = isset( $_GET['fnsu_msg'] ) ? sanitize_key( wp_unslash( $_GET['fnsu_msg'] ) ) : '';

		$messages = array(
			'tested'        => array( 'info', __( 'Self-test finished.', 'fairnetzwerk-safe-updates' ) ),
			'saved'         => array( 'success', __( 'Settings saved.', 'fairnetzwerk-safe-updates' ) ),
			'restored'      => array( 'success', __( 'Previous version restored.', 'fairnetzwerk-safe-updates' ) ),
			'failed'        => array( 'error', __( 'Restore failed, see log.', 'fairnetzwerk-safe-updates' ) ),
			'missing'       => array( 'error', __( 'Backup not found.', 'fairnetzwerk-safe-updates' ) ),
			'rescue_on'     => array( 'success', __( 'Emergency protection is on.', 'fairnetzwerk-safe-updates' ) ),
			'rescue_off'    => array( 'success', __( 'Emergency protection is off.', 'fairnetzwerk-safe-updates' ) ),
			'rescue_failed' => array( 'error', (string) get_transient( 'fnsu_rescue_error_' . get_current_user_id() ) ),
		);
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Safe Updates', 'fairnetzwerk-safe-updates' ); ?></h1>
			<p><?php esc_html_e( 'Every plugin and theme is backed up before an update. If your site breaks afterwards, the update is rolled back automatically.', 'fairnetzwerk-safe-updates' ); ?></p>

			<?php if ( isset( $messages[ $msg ] ) ) : ?>
				<div class="notice notice-<?php echo esc_attr( $messages[ $msg ][0] ); ?> is-dismissible"><p><?php echo esc_html( $messages[ $msg ][1] ); ?></p></div>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Status', 'fairnetzwerk-safe-updates' ); ?></h2>
			<table class="widefat striped" style="max-width:900px">
				<tbody>
					<tr>
						<th scope="row"><?php esc_html_e( 'Self-test', 'fairnetzwerk-safe-updates' ); ?></th>
						<td>
							<?php
							if ( ! $baseline ) {
								esc_html_e( 'Not run yet.', 'fairnetzwerk-safe-updates' );
							} elseif ( FNSU_Health::OK === $baseline['state'] ) {
								/* translators: %s: date and time. */
								echo '<span style="color:#1f7a4d">&#10004;</span> ' . esc_html( sprintf( __( 'Protection active. Site checked successfully on %s.', 'fairnetzwerk-safe-updates' ), wp_date( $fmt, (int) $baseline['time'] ) ) );
							} elseif ( FNSU_Health::BROKEN === $baseline['state'] ) {
								echo '<span style="color:#b32d2e">&#10008;</span> ' . esc_html__( 'Your site already shows errors. Automatic rollback stays off until the site works again.', 'fairnetzwerk-safe-updates' ) . ' (' . esc_html( $baseline['detail'] ) . ')';
							} else {
								echo '<span style="color:#996800">&#9888;</span> ' . esc_html__( 'Your server blocks requests to its own site, so updates cannot be checked. Backups are still made.', 'fairnetzwerk-safe-updates' ) . ' (' . esc_html( $baseline['detail'] ) . ')';
							}
							?>
						</td>
						<td style="width:1%;white-space:nowrap">
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
								<input type="hidden" name="action" value="fnsu_test">
								<?php wp_nonce_field( 'fnsu_test' ); ?>
								<?php submit_button( __( 'Test now', 'fairnetzwerk-safe-updates' ), 'secondary', 'submit', false ); ?>
							</form>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Backup folder', 'fairnetzwerk-safe-updates' ); ?></th>
						<td colspan="2"><?php echo FNSU_Store::backup_dir() ? esc_html__( 'writable, protected against web access', 'fairnetzwerk-safe-updates' ) : esc_html__( 'not writable, no backups possible', 'fairnetzwerk-safe-updates' ); ?></td>
					</tr>
					<?php
					if ( function_exists( 'get_filesystem_method' ) && 'direct' !== get_filesystem_method() ) :
						?>
					<tr>
						<th scope="row"><?php esc_html_e( 'File access', 'fairnetzwerk-safe-updates' ); ?></th>
						<td colspan="2"><span style="color:#996800">&#9888;</span> <?php esc_html_e( 'WordPress needs FTP credentials on this server, so automatic rollback cannot write files. Backups are still made; restore them manually.', 'fairnetzwerk-safe-updates' ); ?></td>
					</tr>
					<?php endif; ?>
				</tbody>
			</table>

			<h2><?php esc_html_e( 'Emergency protection', 'fairnetzwerk-safe-updates' ); ?></h2>
			<?php self::render_rescue(); ?>

			<h2><?php esc_html_e( 'Settings', 'fairnetzwerk-safe-updates' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="fnsu_settings">
				<?php wp_nonce_field( 'fnsu_settings' ); ?>
				<p><label><input type="checkbox" name="auto_rollback" value="1" <?php checked( FNSU_Store::setting( 'auto_rollback' ) ); ?>> <?php esc_html_e( 'Roll back automatically when the site breaks after an update', 'fairnetzwerk-safe-updates' ); ?></label></p>
				<p><label><input type="checkbox" name="email" value="1" <?php checked( FNSU_Store::setting( 'email' ) ); ?>> <?php esc_html_e( 'Send an email to the site administrator after a rollback', 'fairnetzwerk-safe-updates' ); ?></label></p>
				<?php submit_button( __( 'Save settings', 'fairnetzwerk-safe-updates' ) ); ?>
			</form>

			<h2><?php esc_html_e( 'Backups', 'fairnetzwerk-safe-updates' ); ?></h2>
			<p class="description">
				<?php
				/* translators: %d: number of backups kept per plugin or theme. */
				echo esc_html( sprintf( __( 'The last %d versions of each plugin and theme are kept.', 'fairnetzwerk-safe-updates' ), FNSU_Store::KEEP_PER_ITEM ) );
				?>
			</p>
			<table class="widefat striped" style="max-width:900px">
				<thead><tr>
					<th><?php esc_html_e( 'Name', 'fairnetzwerk-safe-updates' ); ?></th>
					<th><?php esc_html_e( 'Type', 'fairnetzwerk-safe-updates' ); ?></th>
					<th><?php esc_html_e( 'Version', 'fairnetzwerk-safe-updates' ); ?></th>
					<th><?php esc_html_e( 'Backed up', 'fairnetzwerk-safe-updates' ); ?></th>
					<th></th>
				</tr></thead>
				<tbody>
				<?php if ( empty( $backups ) ) : ?>
					<tr><td colspan="5"><?php esc_html_e( 'No backups yet. They are created automatically with the next update.', 'fairnetzwerk-safe-updates' ); ?></td></tr>
				<?php endif; ?>
				<?php foreach ( $backups as $id => $b ) : ?>
					<tr>
						<td><?php echo esc_html( $b['name'] ); ?></td>
						<td><?php echo 'theme' === $b['type'] ? esc_html__( 'Theme', 'fairnetzwerk-safe-updates' ) : esc_html__( 'Plugin', 'fairnetzwerk-safe-updates' ); ?></td>
						<td><?php echo esc_html( $b['version'] ); ?></td>
						<td><?php echo esc_html( wp_date( $fmt, (int) $b['time'] ) ); ?></td>
						<td style="text-align:right">
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('<?php echo esc_js( __( 'Restore this version now? The currently installed version will be replaced.', 'fairnetzwerk-safe-updates' ) ); ?>');">
								<input type="hidden" name="action" value="fnsu_restore">
								<input type="hidden" name="backup" value="<?php echo esc_attr( $id ); ?>">
								<?php wp_nonce_field( 'fnsu_restore' ); ?>
								<?php submit_button( __( 'Restore', 'fairnetzwerk-safe-updates' ), 'small', 'submit', false ); ?>
							</form>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>

			<h2><?php esc_html_e( 'Log', 'fairnetzwerk-safe-updates' ); ?></h2>
			<table class="widefat striped" style="max-width:900px">
				<thead><tr>
					<th><?php esc_html_e( 'Time', 'fairnetzwerk-safe-updates' ); ?></th>
					<th><?php esc_html_e( 'Name', 'fairnetzwerk-safe-updates' ); ?></th>
					<th><?php esc_html_e( 'Version', 'fairnetzwerk-safe-updates' ); ?></th>
					<th><?php esc_html_e( 'Result', 'fairnetzwerk-safe-updates' ); ?></th>
					<th><?php esc_html_e( 'Details', 'fairnetzwerk-safe-updates' ); ?></th>
				</tr></thead>
				<tbody>
				<?php if ( empty( $log ) ) : ?>
					<tr><td colspan="5"><?php esc_html_e( 'No entries yet.', 'fairnetzwerk-safe-updates' ); ?></td></tr>
				<?php endif; ?>
				<?php foreach ( array_slice( $log, 0, 50 ) as $e ) : ?>
					<tr>
						<td><?php echo esc_html( wp_date( $fmt, (int) $e['time'] ) ); ?></td>
						<td><?php echo esc_html( $e['name'] ); ?></td>
						<td><?php echo esc_html( trim( $e['from'] . ( $e['to'] ? ' → ' . $e['to'] : '' ) ) ); ?></td>
						<td><?php echo esc_html( self::result_label( $e['result'] ) ); ?></td>
						<td><?php echo esc_html( $e['message'] ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}
}
