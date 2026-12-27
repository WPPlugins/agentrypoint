<?php
/**
 * Agent tests: what the plugin keeps for them, and what it does with the service.
 *
 * Nothing here runs until a person with the manage_options capability has saved an API key and
 * pressed a button, or has switched on the check after updates.
 *
 * @package AgentryPoint
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The verification tag, the API key, the journeys, the checks, the check after updates and its monthly count.
 */
class AgentryPoint_Tests {

	const OPTION_TOKEN    = 'agentrypoint_verification_token';
	const OPTION_KEY      = 'agentrypoint_api_key';
	const OPTION_SETTINGS = 'agentrypoint_settings';
	const OPTION_JOURNEYS = 'agentrypoint_journeys';
	const OPTION_CHECKS   = 'agentrypoint_checks';
	const OPTION_AUTO_LOG = 'agentrypoint_auto_log';

	const TRANSIENT_AUTO_LOCK = 'agentrypoint_auto_lock';
	const CRON_HOOK           = 'agentrypoint_auto_check';

	/** How many checks are kept. */
	const KEPT_CHECKS = 5;

	/** Seconds a check is watched for after it was started. */
	const WATCH_SECONDS = 900;

	/**
	 * Hook into WordPress.
	 */
	public static function init() {
		add_action( 'wp_head', array( __CLASS__, 'print_verification_tag' ), 1 );
		add_action( 'upgrader_process_complete', array( __CLASS__, 'on_update' ), 20, 0 );
		add_action( self::CRON_HOOK, array( __CLASS__, 'run_auto_check' ) );
	}

	/**
	 * On deactivation: nothing is left waiting to run.
	 */
	public static function on_deactivate() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
		delete_transient( self::TRANSIENT_AUTO_LOCK );
	}

	// ---------------------------------------------------------------------------------------
	// The verification tag.
	// ---------------------------------------------------------------------------------------

	/**
	 * Whether a value is a site's verification token: exactly 32 lower-case hex characters.
	 *
	 * @param mixed $value Any value.
	 * @return bool
	 */
	public static function is_token( $value ) {
		return is_string( $value ) && 1 === preg_match( '/^[0-9a-f]{32}\z/', $value );
	}

	/**
	 * The saved verification token, or an empty string.
	 *
	 * @return string
	 */
	public static function get_token() {
		$token = get_option( self::OPTION_TOKEN, '' );
		return self::is_token( $token ) ? $token : '';
	}

	/**
	 * The token in what was pasted: the token itself, or the whole meta tag the dashboard shows.
	 *
	 * @param string $pasted What was pasted.
	 * @return string The token, or an empty string when there is none.
	 */
	public static function token_from( $pasted ) {
		$pasted = trim( (string) $pasted );
		if ( 1 === preg_match( '/content\s*=\s*["\']([0-9a-f]{32})["\']/', $pasted, $found ) ) {
			return $found[1];
		}
		return self::is_token( $pasted ) ? $pasted : '';
	}

	/**
	 * Print the verification tag in the head of the front page.
	 */
	public static function print_verification_tag() {
		if ( ! is_front_page() ) {
			return;
		}
		$token = self::get_token();
		if ( '' === $token ) {
			return;
		}
		printf( '<meta name="agentrypoint-verification" content="%s">' . "\n", esc_attr( $token ) );
	}

	/**
	 * The host this site is served at, as the account is asked to hold it.
	 *
	 * @return string
	 */
	public static function site_host() {
		return strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	}

	// ---------------------------------------------------------------------------------------
	// The API key.
	// ---------------------------------------------------------------------------------------

	/**
	 * Whether a value has the shape of an API key.
	 *
	 * @param mixed $value Any value.
	 * @return bool
	 */
	public static function is_key( $value ) {
		return is_string( $value ) && 1 === preg_match( '/^ap_live_[A-Za-z0-9_-]{43}\z/', $value );
	}

	/**
	 * The saved API key, or an empty string. Never printed and never passed to a script.
	 *
	 * @return string
	 */
	public static function get_key() {
		$key = get_option( self::OPTION_KEY, '' );
		return self::is_key( $key ) ? $key : '';
	}

	/**
	 * The start of the saved key, to tell one key from another: its first 12 characters and an ellipsis.
	 *
	 * @return string An empty string when no key is saved.
	 */
	public static function key_hint() {
		$key = self::get_key();
		return '' === $key ? '' : substr( $key, 0, 12 ) . '…';
	}

	/**
	 * Remove the key and what was read with it.
	 */
	public static function remove_key() {
		delete_option( self::OPTION_KEY );
		delete_option( self::OPTION_JOURNEYS );
		$settings               = self::settings();
		$settings['journey_id'] = '';
		$settings['auto']       = false;
		$settings['auto_note']  = array();
		update_option( self::OPTION_SETTINGS, $settings, false );
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	// ---------------------------------------------------------------------------------------
	// Settings.
	// ---------------------------------------------------------------------------------------

	/**
	 * The plugin's settings for agent tests.
	 *
	 * @return array journey_id, auto, auto_note.
	 */
	public static function settings() {
		$saved = get_option( self::OPTION_SETTINGS );
		$saved = is_array( $saved ) ? $saved : array();
		return array(
			'journey_id' => ( isset( $saved['journey_id'] ) && AgentryPoint_Service::is_uuid( $saved['journey_id'] ) ) ? $saved['journey_id'] : '',
			'auto'       => ! empty( $saved['auto'] ),
			'auto_note'  => ( isset( $saved['auto_note'] ) && is_array( $saved['auto_note'] ) ) ? $saved['auto_note'] : array(),
		);
	}

	/**
	 * Save one setting.
	 *
	 * @param string $name  The setting's name.
	 * @param mixed  $value Its value.
	 */
	public static function set( $name, $value ) {
		$settings          = self::settings();
		$settings[ $name ] = $value;
		update_option( self::OPTION_SETTINGS, $settings, false );
	}

	// ---------------------------------------------------------------------------------------
	// Journeys.
	// ---------------------------------------------------------------------------------------

	/**
	 * The journeys as they were last read from the service.
	 *
	 * @return array mode (none: not read yet; list: the service listed them; manual: the service has
	 *               no list, so the journey is given by its id), time, items.
	 */
	public static function journeys() {
		$saved = get_option( self::OPTION_JOURNEYS );
		if ( ! is_array( $saved ) || ! isset( $saved['mode'] ) || ! in_array( $saved['mode'], array( 'list', 'manual' ), true ) ) {
			return array(
				'mode'  => 'none',
				'time'  => 0,
				'items' => array(),
			);
		}
		return array(
			'mode'  => $saved['mode'],
			'time'  => isset( $saved['time'] ) ? (int) $saved['time'] : 0,
			'items' => ( isset( $saved['items'] ) && is_array( $saved['items'] ) ) ? $saved['items'] : array(),
		);
	}

	/**
	 * One journey of the list, by its id.
	 *
	 * @param string $id The journey's id.
	 * @return array|null
	 */
	public static function journey( $id ) {
		$journeys = self::journeys();
		foreach ( $journeys['items'] as $item ) {
			if ( isset( $item['id'] ) && $item['id'] === $id ) {
				return $item;
			}
		}
		return null;
	}

	/**
	 * Read the journeys from the service and keep them.
	 *
	 * @param string $key The API key to read them with.
	 * @return array|WP_Error What journeys() returns, or the service's error.
	 */
	public static function load_journeys( $key ) {
		$answer = AgentryPoint_Service::journeys( $key );
		if ( is_wp_error( $answer ) ) {
			if ( 'agentrypoint_no_journey_list' !== $answer->get_error_code() ) {
				return $answer;
			}
			$kept = array(
				'mode'  => 'manual',
				'time'  => time(),
				'items' => array(),
			);
		} else {
			$kept = array(
				'mode'  => 'list',
				'time'  => time(),
				'items' => $answer,
			);
			// A workspace with one journey has nothing to choose between.
			$settings = self::settings();
			if ( 1 === count( $answer ) && '' === $settings['journey_id'] ) {
				self::set( 'journey_id', $answer[0]['id'] );
			} elseif ( '' !== $settings['journey_id'] ) {
				$still = false;
				foreach ( $answer as $item ) {
					if ( $item['id'] === $settings['journey_id'] ) {
						$still = true;
					}
				}
				if ( ! $still ) {
					self::set( 'journey_id', '' );
				}
			}
		}
		update_option( self::OPTION_JOURNEYS, $kept, false );
		return $kept;
	}

	// ---------------------------------------------------------------------------------------
	// Checks.
	// ---------------------------------------------------------------------------------------

	/**
	 * The checks that are kept, newest first.
	 *
	 * @return array[]
	 */
	public static function checks() {
		$saved = get_option( self::OPTION_CHECKS );
		if ( ! is_array( $saved ) ) {
			return array();
		}
		$checks = array();
		foreach ( $saved as $check ) {
			if ( is_array( $check ) && isset( $check['id'] ) && AgentryPoint_Service::is_uuid( $check['id'] ) ) {
				$checks[] = $check;
			}
		}
		return $checks;
	}

	/**
	 * One kept check, by its id.
	 *
	 * @param string $id The check's id.
	 * @return array|null
	 */
	public static function check( $id ) {
		foreach ( self::checks() as $check ) {
			if ( $check['id'] === $id ) {
				return $check;
			}
		}
		return null;
	}

	/**
	 * Whether a check is still going.
	 *
	 * @param array $check A kept check.
	 * @return bool
	 */
	public static function is_active( $check ) {
		return isset( $check['status'] ) && in_array( $check['status'], array( 'queued', 'running' ), true );
	}

	/**
	 * Start a check of the chosen journey and keep it.
	 *
	 * @param string $trigger What started it: manual or update.
	 * @return array|WP_Error The kept check, or the service's error.
	 */
	public static function start_check( $trigger ) {
		$key      = self::get_key();
		$settings = self::settings();
		if ( '' === $key ) {
			return new WP_Error( 'agentrypoint_no_key', __( 'Save an API key first.', 'agentrypoint' ) );
		}
		if ( '' === $settings['journey_id'] ) {
			return new WP_Error( 'agentrypoint_no_journey', __( 'Choose a journey first.', 'agentrypoint' ) );
		}
		$started = AgentryPoint_Service::start_check( $key, $settings['journey_id'] );
		if ( is_wp_error( $started ) ) {
			return $started;
		}
		$journey = self::journey( $settings['journey_id'] );
		$check   = array(
			'id'                 => $started['check_id'],
			'status'             => 'queued',
			'journey_name'       => null === $journey ? '' : $journey['name'],
			'site_host'          => null === $journey ? '' : $journey['site_host'],
			'created_at'         => '',
			'finished_at'        => '',
			'total_runs'         => 0,
			'passed_runs'        => 0,
			'completed_runs'     => 0,
			'not_completed_runs' => 0,
			'agents'             => array(),
			'failed_runs'        => array(),
			'url'                => $started['url'],
			'trigger'            => 'update' === $trigger ? 'update' : 'manual',
			'started'            => time(),
			'read'               => 0,
		);
		$checks  = self::checks();
		array_unshift( $checks, $check );
		update_option( self::OPTION_CHECKS, array_slice( $checks, 0, self::KEPT_CHECKS ), false );
		return $check;
	}

	/**
	 * Read a kept check again from the service and keep what it says now.
	 *
	 * @param string $id The check's id.
	 * @return array|WP_Error The kept check, or the service's error.
	 */
	public static function refresh_check( $id ) {
		$kept = self::check( $id );
		if ( null === $kept ) {
			return new WP_Error( 'agentrypoint_unknown_check', __( 'That check is not one of the last five started from this site.', 'agentrypoint' ) );
		}
		$key = self::get_key();
		if ( '' === $key ) {
			return new WP_Error( 'agentrypoint_no_key', __( 'Save an API key first.', 'agentrypoint' ) );
		}
		$read = AgentryPoint_Service::get_check( $key, $id );
		if ( is_wp_error( $read ) ) {
			return $read;
		}
		$read['trigger'] = isset( $kept['trigger'] ) ? $kept['trigger'] : 'manual';
		$read['started'] = isset( $kept['started'] ) ? (int) $kept['started'] : time();
		$read['read']    = time();
		if ( '' === $read['url'] && ! empty( $kept['url'] ) ) {
			$read['url'] = $kept['url'];
		}
		$checks = self::checks();
		foreach ( $checks as $index => $check ) {
			if ( $check['id'] === $id ) {
				$checks[ $index ] = $read;
			}
		}
		update_option( self::OPTION_CHECKS, $checks, false );
		if ( 'update' === $read['trigger'] ) {
			self::keep_auto_result( $read );
		}
		return $read;
	}

	/**
	 * How many more seconds a check is watched for.
	 *
	 * @param array $check A kept check.
	 * @return int
	 */
	public static function watch_seconds_left( $check ) {
		$started = isset( $check['started'] ) ? (int) $check['started'] : 0;
		return max( 0, $started + self::WATCH_SECONDS - time() );
	}

	// ---------------------------------------------------------------------------------------
	// A check after updates.
	// ---------------------------------------------------------------------------------------

	/**
	 * After a plugin, theme or WordPress update: when the switch is on, ask for one check two minutes
	 * from now. At most one check an hour is started this way.
	 */
	public static function on_update() {
		$settings = self::settings();
		if ( ! $settings['auto'] || '' === $settings['journey_id'] || '' === self::get_key() ) {
			return;
		}
		if ( get_transient( self::TRANSIENT_AUTO_LOCK ) || wp_next_scheduled( self::CRON_HOOK ) ) {
			return;
		}
		wp_schedule_single_event( time() + 2 * MINUTE_IN_SECONDS, self::CRON_HOOK );
	}

	/**
	 * The scheduled check after an update.
	 */
	public static function run_auto_check() {
		$settings = self::settings();
		if ( ! $settings['auto'] || get_transient( self::TRANSIENT_AUTO_LOCK ) ) {
			return;
		}
		set_transient( self::TRANSIENT_AUTO_LOCK, time(), HOUR_IN_SECONDS );
		$started = self::start_check( 'update' );
		if ( ! is_wp_error( $started ) ) {
			// Only a check that was really started is counted, and only here: never one started by hand.
			$log = AgentryPoint_Auto_Log::record( self::auto_log(), self::auto_month( $started['started'] ), $started['id'], $started['started'] );
			update_option( self::OPTION_AUTO_LOG, $log, false );
		}
		self::set(
			'auto_note',
			is_wp_error( $started )
				? array(
					'time'    => time(),
					'ok'      => false,
					'code'    => $started->get_error_code(),
					'message' => $started->get_error_message(),
				)
				: array(
					'time' => time(),
					'ok'   => true,
				)
		);
	}

	// ---------------------------------------------------------------------------------------
	// The monthly count of checks after updates.
	// ---------------------------------------------------------------------------------------

	/**
	 * The checks this plugin started after updates, month by month (see AgentryPoint_Auto_Log).
	 *
	 * @return array
	 */
	public static function auto_log() {
		return AgentryPoint_Auto_Log::clean( get_option( self::OPTION_AUTO_LOG ) );
	}

	/**
	 * The key of the month a moment falls in, in this site's time zone.
	 *
	 * @param int|null $time A Unix time, or null for now.
	 * @return string Such as 2026-11.
	 */
	public static function auto_month( $time = null ) {
		return AgentryPoint_Auto_Log::month_of( null === $time ? time() : (int) $time, wp_timezone() );
	}

	/**
	 * Fill in what a check after an update came to, once it has been read to its end. A check that
	 * is still going, or is not in the count, changes nothing.
	 *
	 * @param array $check A kept check, as just read from the service.
	 */
	private static function keep_auto_result( $check ) {
		$result = AgentryPoint_Auto_Log::result_of( $check );
		if ( AgentryPoint_Auto_Log::OPEN === $result ) {
			return;
		}
		$log    = self::auto_log();
		$filled = AgentryPoint_Auto_Log::fill( $log, $check['id'], $result );
		if ( $filled !== $log ) {
			update_option( self::OPTION_AUTO_LOG, $filled, false );
		}
	}
}
