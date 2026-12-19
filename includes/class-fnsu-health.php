<?php
/**
 * Health check through loopback requests to the own site.
 *
 * @package FairnetzwerkSafeUpdates
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Asks the own site whether front end and admin still work.
 */
class FNSU_Health {

	const CRON_HOOK = 'fnsu_daily_self_test';

	const OK      = 'ok';
	const BROKEN  = 'broken';
	const UNKNOWN = 'unknown';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( self::CRON_HOOK, array( __CLASS__, 'self_test' ) );
	}

	/**
	 * Schedule the daily self-test.
	 */
	public static function schedule() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	/**
	 * Run a check and remember the result as baseline.
	 *
	 * @return array Result of check().
	 */
	public static function self_test() {
		$result         = self::check();
		$result['time'] = time();
		update_option( FNSU_Store::OPT_HEALTH, $result, false );
		return $result;
	}

	/**
	 * Last stored self-test result.
	 *
	 * @return array|null
	 */
	public static function baseline() {
		$b = get_option( FNSU_Store::OPT_HEALTH );
		return is_array( $b ) ? $b : null;
	}

	/**
	 * True if the last self-test proved that loopback works and the site was healthy.
	 *
	 * @return bool
	 */
	public static function baseline_ok() {
		$b = self::baseline();
		return $b && self::OK === $b['state'] && ( time() - (int) $b['time'] ) < 2 * DAY_IN_SECONDS;
	}

	/**
	 * Check front page (logged out) and dashboard (logged in, if cookies are available).
	 *
	 * @return array { state: ok|broken|unknown, detail: string }
	 */
	public static function check() {
		$front = self::probe( home_url( '/' ), false );
		if ( self::OK !== $front['state'] ) {
			return $front;
		}
		if ( ! empty( $_COOKIE ) && is_user_logged_in() ) {
			$admin = self::probe( admin_url( 'index.php' ), true );
			if ( self::OK !== $admin['state'] ) {
				return $admin;
			}
		}
		return array(
			'state'  => self::OK,
			'detail' => '',
		);
	}

	/**
	 * Check after an update: one retry for broken/unknown to rule out a hiccup.
	 *
	 * @return array
	 */
	public static function check_after_update() {
		$r = self::check();
		if ( self::OK !== $r['state'] ) {
			sleep( 3 );
			$r = self::check();
		}
		return $r;
	}

	/**
	 * One loopback request.
	 *
	 * @param string $url          URL.
	 * @param bool   $with_cookies Send the cookies of the current request.
	 * @return array
	 */
	private static function probe( $url, $with_cookies ) {
		$url  = add_query_arg( 'fnsu_nc', wp_rand( 100000, 999999 ), $url );
		$args = array(
			'timeout'     => 20,
			'redirection' => 3,
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter, used like Site Health does.
			'sslverify'   => apply_filters( 'https_local_ssl_verify', false ),
			'headers'     => array(
				'Cache-Control' => 'no-cache',
				'Pragma'        => 'no-cache',
			),
		);
		if ( $with_cookies ) {
			$cookies = array();
			foreach ( $_COOKIE as $name => $value ) {
				if ( is_string( $value ) ) {
					$cookies[] = new WP_Http_Cookie(
						array(
							'name'  => sanitize_text_field( (string) $name ),
							'value' => sanitize_text_field( wp_unslash( $value ) ),
						)
					);
				}
			}
			$args['cookies'] = $cookies;
		}

		$response = wp_remote_get( $url, $args );

		if ( is_wp_error( $response ) ) {
			return array(
				'state'  => self::UNKNOWN,
				/* translators: %s: error message of the HTTP request. */
				'detail' => sprintf( __( 'Loopback request failed: %s', 'fairnetzwerk-safe-updates' ), $response->get_error_message() ),
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = (string) wp_remote_retrieve_body( $response );

		if ( 503 === $code || 401 === $code || 403 === $code || 429 === $code ) {
			return array(
				'state'  => self::UNKNOWN,
				/* translators: %d: HTTP status code. */
				'detail' => sprintf( __( 'The site answered with HTTP %d; the check is not conclusive.', 'fairnetzwerk-safe-updates' ), $code ),
			);
		}
		if ( $code >= 500 ) {
			return array(
				'state'  => self::BROKEN,
				/* translators: 1: HTTP status code, 2: URL. */
				'detail' => sprintf( __( 'HTTP %1$d at %2$s', 'fairnetzwerk-safe-updates' ), $code, esc_url_raw( remove_query_arg( 'fnsu_nc', $url ) ) ),
			);
		}
		if ( preg_match( '/(PHP )?(Fatal|Parse) error:|Uncaught (Error|Exception)/i', $body ) ) {
			return array(
				'state'  => self::BROKEN,
				/* translators: %s: URL. */
				'detail' => sprintf( __( 'PHP error message on %s', 'fairnetzwerk-safe-updates' ), esc_url_raw( remove_query_arg( 'fnsu_nc', $url ) ) ),
			);
		}
		if ( 200 === $code && '' === trim( $body ) ) {
			return array(
				'state'  => self::BROKEN,
				/* translators: %s: URL. */
				'detail' => sprintf( __( 'Empty page at %s', 'fairnetzwerk-safe-updates' ), esc_url_raw( remove_query_arg( 'fnsu_nc', $url ) ) ),
			);
		}
		return array(
			'state'  => self::OK,
			'detail' => '',
		);
	}
}
