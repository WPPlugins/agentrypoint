<?php
/**
 * The AgentryPoint service, as this plugin calls it.
 *
 * Three calls, each only after a person with the manage_options capability has saved an API key and
 * pressed a button (or switched on the check after updates): the list of journeys, starting a check,
 * and reading a check. The key is sent as an Authorization header to the service's address and
 * nowhere else. Nothing about visitors or customers is sent.
 *
 * @package AgentryPoint
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sends requests to the service and reads its answers.
 */
class AgentryPoint_Service {

	/** Seconds one request to the service may take. */
	const TIMEOUT = 20;

	/**
	 * The service's address: scheme, host and port, with no path.
	 *
	 * An address that is not https is refused, unless its host is localhost or 127.0.0.1, which a
	 * developer uses to test.
	 *
	 * @return string|WP_Error
	 */
	public static function base() {
		$raw   = defined( 'AGENTRYPOINT_APP_URL' ) ? trim( (string) AGENTRYPOINT_APP_URL ) : '';
		$parts = wp_parse_url( $raw );
		$bad   = new WP_Error(
			'agentrypoint_bad_address',
			__( 'The service address set in AGENTRYPOINT_APP_URL is not one this plugin will send a key to: it must start with https and hold only a host name. Nothing was sent.', 'agentrypoint' )
		);
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return $bad;
		}
		$scheme = strtolower( $parts['scheme'] );
		$host   = strtolower( $parts['host'] );
		$local  = in_array( $host, array( 'localhost', '127.0.0.1' ), true );
		if ( 'https' !== $scheme && ! ( 'http' === $scheme && $local ) ) {
			return $bad;
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) ) {
			return $bad;
		}
		if ( isset( $parts['path'] ) && '' !== trim( $parts['path'], '/' ) ) {
			return $bad;
		}
		return $scheme . '://' . $host . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' );
	}

	/**
	 * Whether an address is a page of the service: only such an address is linked to.
	 *
	 * @param string $url An address the service gave.
	 * @return bool
	 */
	public static function is_service_url( $url ) {
		$base = self::base();
		if ( is_wp_error( $base ) || ! is_string( $url ) ) {
			return false;
		}
		return 0 === strpos( $url, $base . '/' );
	}

	/**
	 * Whether a value is written as a UUID.
	 *
	 * @param mixed $value Any value.
	 * @return bool
	 */
	public static function is_uuid( $value ) {
		return is_string( $value ) && 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $value );
	}

	/**
	 * Send one request to the service.
	 *
	 * @param string     $method GET or POST.
	 * @param string     $path   The path, starting with a slash.
	 * @param string     $key    The API key.
	 * @param array|null $body   What to send as JSON, or null.
	 * @return array|WP_Error status and data on a 2xx answer that is JSON. Otherwise an error whose code
	 *                        is the service's own code, whose message is the service's own sentence and
	 *                        whose data holds the HTTP status.
	 */
	private static function request( $method, $path, $key, $body = null ) {
		$base = self::base();
		if ( is_wp_error( $base ) ) {
			return $base;
		}
		$args = array(
			'method'              => $method,
			'timeout'             => self::TIMEOUT,
			// A redirect is never followed, so the key cannot be carried to another address.
			'redirection'         => 0,
			'limit_response_size' => 2097152,
			'user-agent'          => 'AgentryPoint-WordPress/' . AGENTRYPOINT_VERSION,
			'headers'             => array(
				'Authorization' => 'Bearer ' . $key,
				'Accept'        => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}
		$response = wp_remote_request( $base . $path, $args );
		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'agentrypoint_unreachable',
				__( 'AgentryPoint could not be reached from this server. Nothing was changed; try again in a moment.', 'agentrypoint' ),
				array( 'status' => 0 )
			);
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$data   = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( $status >= 200 && $status < 300 && is_array( $data ) ) {
			return array(
				'status' => $status,
				'data'   => $data,
			);
		}
		$code    = '';
		$message = '';
		if ( is_array( $data ) && isset( $data['error'] ) && is_array( $data['error'] ) ) {
			$code    = isset( $data['error']['code'] ) && is_string( $data['error']['code'] ) ? sanitize_key( $data['error']['code'] ) : '';
			$message = isset( $data['error']['message'] ) && is_string( $data['error']['message'] ) ? self::text( $data['error']['message'], 400 ) : '';
		}
		if ( '' === $code ) {
			$code = 'agentrypoint_http_' . $status;
		}
		if ( '' === $message ) {
			$message = sprintf(
				/* translators: %d: an HTTP status code, such as 500. */
				__( 'AgentryPoint answered in a way this plugin does not understand (HTTP %d).', 'agentrypoint' ),
				$status
			);
		}
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}

	/**
	 * A text from the service, made safe to store: one line, no markup, no longer than a limit.
	 *
	 * @param mixed $value What the service sent.
	 * @param int   $limit The most characters to keep.
	 * @return string
	 */
	public static function text( $value, $limit = 200 ) {
		if ( ! is_string( $value ) && ! is_numeric( $value ) ) {
			return '';
		}
		$text = sanitize_text_field( (string) $value );
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $limit ) : substr( $text, 0, $limit );
	}

	/**
	 * The workspace's journeys.
	 *
	 * @param string $key The API key.
	 * @return array|WP_Error A list of journeys (id, name, site_host, site_verified). An error with the
	 *                        code agentrypoint_no_journey_list when the service has no such list.
	 */
	public static function journeys( $key ) {
		$answer = self::request( 'GET', '/api/v1/journeys', $key );
		if ( is_wp_error( $answer ) ) {
			$data = $answer->get_error_data();
			if ( is_array( $data ) && isset( $data['status'] ) && 404 === (int) $data['status'] ) {
				// An older service has no list of journeys. The journey is then given by its id.
				return new WP_Error( 'agentrypoint_no_journey_list', '', array( 'status' => 404 ) );
			}
			return $answer;
		}
		$journeys = array();
		$rows     = isset( $answer['data']['journeys'] ) && is_array( $answer['data']['journeys'] ) ? $answer['data']['journeys'] : array();
		foreach ( array_slice( $rows, 0, 200 ) as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['id'] ) || ! self::is_uuid( $row['id'] ) ) {
				continue;
			}
			$journeys[] = array(
				'id'            => strtolower( $row['id'] ),
				'name'          => isset( $row['name'] ) ? self::text( $row['name'], 120 ) : '',
				'site_host'     => isset( $row['site_host'] ) ? self::text( $row['site_host'], 253 ) : '',
				'site_verified' => ! empty( $row['site_verified'] ),
			);
		}
		return $journeys;
	}

	/**
	 * Start a check of one journey.
	 *
	 * @param string $key        The API key.
	 * @param string $journey_id The journey's id.
	 * @return array|WP_Error check_id and url.
	 */
	public static function start_check( $key, $journey_id ) {
		$answer = self::request( 'POST', '/api/v1/checks', $key, array( 'journey_id' => $journey_id ) );
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		$data = $answer['data'];
		if ( ! isset( $data['check_id'] ) || ! self::is_uuid( $data['check_id'] ) ) {
			return new WP_Error(
				'agentrypoint_http_' . (int) $answer['status'],
				__( 'AgentryPoint answered in a way this plugin does not understand: it gave no id for the check.', 'agentrypoint' ),
				array( 'status' => (int) $answer['status'] )
			);
		}
		return array(
			'check_id' => strtolower( $data['check_id'] ),
			'url'      => ( isset( $data['url'] ) && self::is_service_url( $data['url'] ) ) ? esc_url_raw( $data['url'] ) : '',
		);
	}

	/**
	 * Read one check.
	 *
	 * @param string $key      The API key.
	 * @param string $check_id The check's id.
	 * @return array|WP_Error The check, with every value made safe to store.
	 */
	public static function get_check( $key, $check_id ) {
		$answer = self::request( 'GET', '/api/v1/checks/' . rawurlencode( $check_id ), $key );
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		$data   = $answer['data'];
		$status = isset( $data['status'] ) && in_array( $data['status'], array( 'queued', 'running', 'completed', 'cancelled' ), true ) ? $data['status'] : 'queued';
		$number = function ( $key_name ) use ( $data ) {
			return isset( $data[ $key_name ] ) && is_numeric( $data[ $key_name ] ) ? max( 0, (int) $data[ $key_name ] ) : 0;
		};

		$agents = array();
		foreach ( array_slice( isset( $data['agents'] ) && is_array( $data['agents'] ) ? $data['agents'] : array(), 0, 50 ) as $agent ) {
			if ( ! is_array( $agent ) ) {
				continue;
			}
			$agents[] = array(
				'label'         => isset( $agent['label'] ) ? self::text( $agent['label'], 120 ) : '',
				'model'         => isset( $agent['model'] ) ? self::text( $agent['model'], 120 ) : '',
				'passed'        => isset( $agent['passed'] ) && is_numeric( $agent['passed'] ) ? max( 0, (int) $agent['passed'] ) : 0,
				'total'         => isset( $agent['total'] ) && is_numeric( $agent['total'] ) ? max( 0, (int) $agent['total'] ) : 0,
				'not_completed' => isset( $agent['not_completed'] ) && is_numeric( $agent['not_completed'] ) ? max( 0, (int) $agent['not_completed'] ) : 0,
			);
		}

		// Only the runs that failed are kept: they are the ones with a cause to show.
		$failed = array();
		foreach ( isset( $data['runs'] ) && is_array( $data['runs'] ) ? $data['runs'] : array() as $run ) {
			if ( ! is_array( $run ) || ! isset( $run['status'] ) || 'failed' !== $run['status'] ) {
				continue;
			}
			if ( count( $failed ) >= 50 ) {
				break;
			}
			$failed[] = array(
				'agent'        => isset( $run['agent'] ) ? self::text( $run['agent'], 120 ) : '',
				'cause'        => isset( $run['cause'] ) && is_string( $run['cause'] ) ? sanitize_key( $run['cause'] ) : '',
				'cause_reason' => isset( $run['cause_reason'] ) ? self::text( $run['cause_reason'], 600 ) : '',
			);
		}

		return array(
			'id'                 => strtolower( $check_id ),
			'status'             => $status,
			'journey_name'       => isset( $data['journey_name'] ) ? self::text( $data['journey_name'], 120 ) : '',
			'site_host'          => isset( $data['site_host'] ) ? self::text( $data['site_host'], 253 ) : '',
			'created_at'         => isset( $data['created_at'] ) ? self::text( $data['created_at'], 40 ) : '',
			'finished_at'        => isset( $data['finished_at'] ) ? self::text( $data['finished_at'], 40 ) : '',
			'total_runs'         => $number( 'total_runs' ),
			'passed_runs'        => $number( 'passed_runs' ),
			'completed_runs'     => $number( 'completed_runs' ),
			'not_completed_runs' => $number( 'not_completed_runs' ),
			'agents'             => $agents,
			'failed_runs'        => $failed,
			'url'                => ( isset( $data['url'] ) && self::is_service_url( $data['url'] ) ) ? esc_url_raw( $data['url'] ) : '',
		);
	}
}
