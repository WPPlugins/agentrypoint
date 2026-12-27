<?php
/**
 * The free checks from outside: the two free tools of agentrypoint.com, run from this screen.
 *
 * The access check asks one page of the store as several AI agents and as an ordinary browser,
 * from AgentryPoint's network. The free test has one AI agent try to shop the store, from its home
 * page to the basket (it stops before the checkout). Neither needs an account.
 *
 * On the website a person proves they are one before either runs. Here the store proves the
 * request is its own instead: before each request the plugin keeps a one-off token for five
 * minutes and serves it at its REST route agentrypoint/v1/proof; the service reads it there and
 * compares. So these checks can only be aimed at the store that runs the plugin.
 *
 * Each runs only when a person with the manage_options capability presses its button.
 *
 * @package AgentryPoint
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The proof route, the two requests, what is kept of their answers, and the "From outside" tab.
 */
class AgentryPoint_Outside {

	/** The transient holding the one-off token while a request is on its way. */
	const PROOF = 'agentrypoint_proof';

	/** The option holding the last access check. */
	const ACCESS = 'agentrypoint_outside_access';

	/** The option holding the last free test. */
	const FREE_TEST = 'agentrypoint_free_test';

	/** Seconds one request to the website may take: the access check asks five times and reads robots.txt. */
	const TIMEOUT = 45;

	/** How long a free test's progress is read for, in seconds. */
	const WATCH_FOR = 900;

	/** The REST namespace and route of the proof. */
	const REST_NAMESPACE = 'agentrypoint/v1';
	const REST_ROUTE     = '/proof';

	/**
	 * Hook into WordPress.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_route' ) );
		add_action( 'admin_post_agentrypoint_run_access_check', array( __CLASS__, 'handle_run_access_check' ) );
		add_action( 'admin_post_agentrypoint_start_free_test', array( __CLASS__, 'handle_start_free_test' ) );
		add_action( 'admin_post_agentrypoint_refresh_free_test', array( __CLASS__, 'handle_refresh_free_test' ) );
		add_action( 'wp_ajax_agentrypoint_poll_free_test', array( __CLASS__, 'poll_free_test' ) );
	}

	// ---------------------------------------------------------------------------------------
	// The proof.
	// ---------------------------------------------------------------------------------------

	/**
	 * Register the proof route. It is public on purpose: the service reads it without signing in.
	 * It answers with a token only in the few minutes after an administrator pressed a button here.
	 */
	public static function register_route() {
		register_rest_route(
			self::REST_NAMESPACE,
			self::REST_ROUTE,
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'serve_proof' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Answer the proof route.
	 *
	 * @return WP_REST_Response
	 */
	public static function serve_proof() {
		$token    = get_transient( self::PROOF );
		$response = is_string( $token ) && '' !== $token
			? new WP_REST_Response( array( 'agentrypoint_proof' => $token ), 200 )
			: new WP_REST_Response( array( 'agentrypoint_proof' => null ), 404 );
		$response->header( 'Cache-Control', 'no-store, max-age=0' );
		$response->header( 'X-Robots-Tag', 'noindex' );
		return $response;
	}

	/**
	 * Keep a one-off token while one request is made, then forget it.
	 *
	 * @param callable $send Called with the token and the proof address; its result is returned.
	 * @return mixed
	 */
	private static function with_proof( $send ) {
		$token = wp_generate_password( 40, false, false );
		set_transient( self::PROOF, $token, 5 * MINUTE_IN_SECONDS );
		try {
			return call_user_func( $send, $token, rest_url( self::REST_NAMESPACE . self::REST_ROUTE ) );
		} finally {
			delete_transient( self::PROOF );
		}
	}

	// ---------------------------------------------------------------------------------------
	// The website and the store.
	// ---------------------------------------------------------------------------------------

	/**
	 * The website's address: scheme, host and port, with no path. It is not a setting: a developer may
	 * define AGENTRYPOINT_SITE_URL in wp-config.php to test against another address, which must be
	 * https unless its host is localhost or 127.0.0.1.
	 *
	 * @return string|WP_Error
	 */
	public static function site_base() {
		$raw   = defined( 'AGENTRYPOINT_SITE_URL' ) ? trim( (string) AGENTRYPOINT_SITE_URL ) : 'https://agentrypoint.com';
		$parts = wp_parse_url( $raw );
		$bad   = new WP_Error(
			'agentrypoint_bad_address',
			__( 'The address set in AGENTRYPOINT_SITE_URL is not one this plugin will send a request to: it must start with https and hold only a host name. Nothing was sent.', 'agentrypoint' )
		);
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return $bad;
		}
		$scheme = strtolower( $parts['scheme'] );
		$host   = strtolower( $parts['host'] );
		if ( 'https' !== $scheme && ! ( 'http' === $scheme && self::is_local( $host ) ) ) {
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
	 * Whether a host is this computer.
	 *
	 * @param string $host A host name.
	 * @return bool
	 */
	private static function is_local( $host ) {
		return in_array( $host, array( 'localhost', '127.0.0.1' ), true );
	}

	/**
	 * Why these checks cannot run on this store, or an empty text when they can. They visit the store
	 * from the internet, so it must be on a public https address. (Against a stand-in website on this
	 * computer, a developer's store on this computer is let through.)
	 *
	 * @return string
	 */
	public static function why_not() {
		$parts = wp_parse_url( home_url( '/' ) );
		$host  = is_array( $parts ) && isset( $parts['host'] ) ? strtolower( $parts['host'] ) : '';
		$https = is_array( $parts ) && isset( $parts['scheme'] ) && 'https' === strtolower( $parts['scheme'] );
		$base  = self::site_base();
		if ( ! is_wp_error( $base ) && self::is_local( (string) wp_parse_url( $base, PHP_URL_HOST ) ) ) {
			return '';
		}
		$private = '' === $host || self::is_local( $host ) || ! preg_match( '/\.[a-z]{2,}\z/', $host ) || preg_match( '/\.(local|test|localhost|internal|lan|example|invalid)\z/', $host );
		if ( ! $https || $private ) {
			return sprintf(
				/* translators: %s: this site's address. */
				__( 'These checks visit the store from the internet, so they need it on a public address that starts with https. This site is at %s.', 'agentrypoint' ),
				home_url( '/' )
			);
		}
		return '';
	}

	/**
	 * Send one request to the website.
	 *
	 * @param string     $method GET or POST.
	 * @param string     $path   The path, starting with a slash.
	 * @param array|null $body   What to send as JSON, or null.
	 * @return array|WP_Error The answer's JSON on a 2xx answer. Otherwise an error whose code and
	 *                        message are the website's own.
	 */
	private static function request( $method, $path, $body = null ) {
		$base = self::site_base();
		if ( is_wp_error( $base ) ) {
			return $base;
		}
		$args = array(
			'method'              => $method,
			'timeout'             => self::TIMEOUT,
			'redirection'         => 0,
			'limit_response_size' => 1048576,
			'user-agent'          => 'AgentryPoint-WordPress/' . AGENTRYPOINT_VERSION,
			'headers'             => array( 'Accept' => 'application/json' ),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}
		$response = wp_remote_request( $base . $path, $args );
		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'agentrypoint_unreachable',
				__( 'AgentryPoint could not be reached from this server. Try again in a moment.', 'agentrypoint' ),
				array( 'status' => 0 )
			);
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$data   = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( $status >= 200 && $status < 300 && is_array( $data ) ) {
			return $data;
		}
		$code    = '';
		$message = '';
		if ( is_array( $data ) && isset( $data['error'] ) && is_array( $data['error'] ) ) {
			$code    = isset( $data['error']['code'] ) && is_string( $data['error']['code'] ) ? sanitize_key( $data['error']['code'] ) : '';
			$message = isset( $data['error']['message'] ) ? AgentryPoint_Service::text( $data['error']['message'], 400 ) : '';
		}
		if ( '' === $message ) {
			$message = sprintf(
				/* translators: %d: an HTTP status code, such as 500. */
				__( 'AgentryPoint answered in a way this plugin does not understand (HTTP %d).', 'agentrypoint' ),
				$status
			);
		}
		return new WP_Error( '' === $code ? 'agentrypoint_http_' . $status : $code, $message, array( 'status' => $status ) );
	}

	/**
	 * The pages the access check can ask for, by what each is: their full addresses on this site.
	 *
	 * @return string[]
	 */
	public static function pages() {
		$found = AgentryPoint_Readiness::pages( class_exists( 'WooCommerce' ) );
		$parts = wp_parse_url( home_url( '/' ) );
		$base  = ( isset( $parts['scheme'] ) ? $parts['scheme'] : 'https' ) . '://' . ( isset( $parts['host'] ) ? $parts['host'] : '' ) . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' );
		$pages = array();
		foreach ( $found['paths'] as $page => $path ) {
			if ( is_string( $path ) && '' !== $path ) {
				$pages[ $page ] = $base . $path;
			}
		}
		return $pages;
	}

	// ---------------------------------------------------------------------------------------
	// The access check.
	// ---------------------------------------------------------------------------------------

	/**
	 * Run the access check on one page of this store, keep the answer and return it.
	 *
	 * @param string $page home, product, basket or checkout.
	 * @return array|WP_Error
	 */
	public static function run_access_check( $page ) {
		$pages = self::pages();
		if ( ! isset( $pages[ $page ] ) ) {
			$page = 'home';
		}
		$url    = $pages[ $page ];
		$answer = self::with_proof(
			function ( $token, $proof_url ) use ( $url ) {
				return self::request(
					'POST',
					'/api/plugin/access-check',
					array(
						'url'       => $url,
						'proof_url' => $proof_url,
						'proof'     => $token,
					)
				);
			}
		);
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		$kept = self::access_answer( $answer );
		if ( null === $kept ) {
			return new WP_Error( 'agentrypoint_bad_answer', __( 'AgentryPoint answered in a way this plugin does not understand. Try again in a moment.', 'agentrypoint' ) );
		}
		$kept['time'] = time();
		$kept['page'] = $page;
		update_option( self::ACCESS, $kept, false );
		return $kept;
	}

	/**
	 * The access check's answer, every value made safe to store. Null when it is not one.
	 *
	 * @param mixed $data What the website answered.
	 * @return array|null
	 */
	public static function access_answer( $data ) {
		if ( ! is_array( $data ) || ! isset( $data['agents'] ) || ! is_array( $data['agents'] ) ) {
			return null;
		}
		$outcomes = array( 'allowed', 'challenged', 'blocked', 'unreachable', 'not available' );
		$verdicts = array( 'allowed', 'disallowed', 'no_rule', 'unknown' );
		$agents   = array();
		foreach ( array_slice( $data['agents'], 0, 20 ) as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['outcome'] ) || ! in_array( $row['outcome'], $outcomes, true ) ) {
				continue;
			}
			$agents[] = array(
				'label'       => isset( $row['label'] ) ? AgentryPoint_Service::text( $row['label'], 120 ) : '',
				'control'     => ! empty( $row['control'] ),
				'outcome'     => $row['outcome'],
				'http_status' => isset( $row['http_status'] ) && is_numeric( $row['http_status'] ) ? (int) $row['http_status'] : null,
				'detail'      => isset( $row['detail'] ) ? AgentryPoint_Service::text( $row['detail'], 400 ) : '',
				'by'          => isset( $row['by'] ) ? AgentryPoint_Service::text( $row['by'], 60 ) : '',
				'robots'      => isset( $row['robots'] ) && in_array( $row['robots'], $verdicts, true ) ? $row['robots'] : 'unknown',
			);
		}
		if ( empty( $agents ) ) {
			return null;
		}
		return array(
			'host'        => isset( $data['host'] ) ? AgentryPoint_Service::text( $data['host'], 253 ) : '',
			'path'        => isset( $data['path'] ) ? AgentryPoint_Service::text( $data['path'], 200 ) : '/',
			'robots_file' => isset( $data['robots_file'] ) && in_array( $data['robots_file'], array( 'rules', 'none', 'unknown' ), true ) ? $data['robots_file'] : 'unknown',
			'agents'      => $agents,
		);
	}

	/**
	 * The headline of an access check and what it means, as the website writes them.
	 *
	 * @param array $kept A kept access check.
	 * @return array tone, headline, about, served (whether the ordinary browser got the page).
	 */
	public static function access_reading( $kept ) {
		$served = false;
		$asked  = 0;
		$let_in = 0;
		foreach ( $kept['agents'] as $row ) {
			if ( $row['control'] ) {
				$served = 'allowed' === $row['outcome'];
				continue;
			}
			++$asked;
			if ( 'allowed' === $row['outcome'] ) {
				++$let_in;
			}
		}
		if ( ! $served ) {
			return array(
				'tone'     => 'info',
				'headline' => __( 'This check could not open the page as an ordinary browser either.', 'agentrypoint' ),
				'about'    => __( 'So it cannot tell how the store answers AI agents. The store may be down, or it may turn away every request from our network, whoever it says it is.', 'agentrypoint' ),
				'served'   => false,
			);
		}
		if ( $let_in === $asked ) {
			return array(
				'tone'     => 'pass',
				/* translators: %d: how many agent names were asked as. */
				'headline' => sprintf( _n( 'The %d agent name was let in.', 'All %d agent names were let in.', $asked, 'agentrypoint' ), $asked ),
				'about'    => __( 'The page answered each of them as it answered an ordinary browser. That is the door. Whether an agent can then find a product and add it to the basket is a different question, and the free test below answers it.', 'agentrypoint' ),
				'served'   => true,
			);
		}
		return array(
			'tone'     => 0 === $let_in ? 'problem' : 'attention',
			'headline' => 0 === $let_in
				/* translators: %d: how many agent names were asked as. */
				? sprintf( _n( 'The %d agent name was not let in.', 'None of the %d agent names was let in.', $asked, 'agentrypoint' ), $asked )
				/* translators: 1: how many were let in, 2: how many agent names were asked as. */
				: sprintf( _n( '%1$d of %2$d agent name was let in.', '%1$d of %2$d agent names were let in.', $asked, 'agentrypoint' ), $let_in, $asked ),
			'about'    => __( 'An ordinary browser from the same network got the page, so the store answered these names differently. It can mean the store turns the agent away. It can also mean the store checks that a request really comes from the agent’s maker, which ours does not.', 'agentrypoint' ),
			'served'   => true,
		);
	}

	/**
	 * The line under one agent: where robots.txt and the answer disagree, that; otherwise whose page
	 * answered a challenge. An empty text when there is nothing to add.
	 *
	 * @param array $row    One agent of a kept access check.
	 * @param bool  $served Whether the ordinary browser got the page.
	 * @return string
	 */
	public static function row_note( $row, $served ) {
		if ( $row['control'] || ! $served ) {
			return '';
		}
		$stopped = in_array( $row['outcome'], array( 'challenged', 'blocked' ), true );
		if ( $stopped && '' !== $row['by'] ) {
			/* translators: %s: the name of a bot-protection service, such as Cloudflare. */
			$whose = sprintf( __( 'The page that answered carried the marks of %s.', 'agentrypoint' ), $row['by'] );
			if ( 'Cloudflare' === $row['by'] ) {
				$whose .= ' ' . __( 'In Cloudflare, the AI crawler and agent access policies decide how AI agents that identify themselves are treated: open Security, then Settings, and filter by bot traffic.', 'agentrypoint' );
			}
			return $whose;
		}
		if ( $stopped && in_array( $row['robots'], array( 'allowed', 'no_rule' ), true ) ) {
			return __( 'robots.txt does not ask this agent to stay out, so the answer came from something else: a firewall, bot protection, or the store’s host.', 'agentrypoint' );
		}
		if ( 'allowed' === $row['outcome'] && 'disallowed' === $row['robots'] ) {
			return __( 'The page was served, but robots.txt asks this agent not to fetch it. An agent that keeps to robots.txt will not come.', 'agentrypoint' );
		}
		return '';
	}

	// ---------------------------------------------------------------------------------------
	// The free test.
	// ---------------------------------------------------------------------------------------

	/**
	 * Start a free test of this store from its home page, and keep its id.
	 *
	 * @return array|WP_Error The kept test.
	 */
	public static function start_free_test() {
		$home   = home_url( '/' );
		$answer = self::with_proof(
			function ( $token, $proof_url ) use ( $home ) {
				return self::request(
					'POST',
					'/api/plugin/instant-test',
					array(
						'url'       => $home,
						'proof_url' => $proof_url,
						'proof'     => $token,
					)
				);
			}
		);
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		if ( ! isset( $answer['id'] ) || ! AgentryPoint_Service::is_uuid( $answer['id'] ) ) {
			return new WP_Error( 'agentrypoint_bad_answer', __( 'AgentryPoint answered in a way this plugin does not understand: it gave no id for the test.', 'agentrypoint' ) );
		}
		$kept = array(
			'id'      => strtolower( $answer['id'] ),
			'started' => time(),
			'status'  => 'queued',
			'steps'   => 0,
			'run'     => null,
		);
		update_option( self::FREE_TEST, $kept, false );
		return $kept;
	}

	/**
	 * The last free test started from this site, or null.
	 *
	 * @return array|null
	 */
	public static function free_test() {
		$kept = get_option( self::FREE_TEST );
		return is_array( $kept ) && isset( $kept['id'] ) && AgentryPoint_Service::is_uuid( $kept['id'] ) ? $kept : null;
	}

	/**
	 * Whether a free test is still going.
	 *
	 * @param array $kept A kept test.
	 * @return bool
	 */
	public static function is_active( $kept ) {
		return in_array( $kept['status'], array( 'queued', 'running' ), true );
	}

	/**
	 * Read the last free test's progress from the website and keep it.
	 *
	 * @return array|WP_Error The kept test.
	 */
	public static function refresh_free_test() {
		$kept = self::free_test();
		if ( null === $kept ) {
			return new WP_Error( 'agentrypoint_no_test', __( 'No free test was started from this site.', 'agentrypoint' ) );
		}
		$answer = self::request( 'GET', '/api/instant-test/' . rawurlencode( $kept['id'] ) );
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		$kept = array_merge( $kept, self::free_test_answer( $answer ) );
		update_option( self::FREE_TEST, $kept, false );
		return $kept;
	}

	/**
	 * What is kept of a free test's answer, every value made safe to store.
	 *
	 * @param array $data What the website answered.
	 * @return array status, steps, run.
	 */
	public static function free_test_answer( $data ) {
		$status = isset( $data['status'] ) && in_array( $data['status'], array( 'queued', 'running', 'completed' ), true ) ? $data['status'] : 'queued';
		$steps  = isset( $data['steps'] ) && is_array( $data['steps'] ) ? count( $data['steps'] ) : 0;
		$run    = null;
		if ( 'completed' === $status ) {
			$raw    = isset( $data['run'] ) && is_array( $data['run'] ) ? $data['run'] : array();
			$fix    = isset( $raw['fix'] ) && is_array( $raw['fix'] ) ? $raw['fix'] : array();
			$agent  = isset( $raw['agent'] ) && is_array( $raw['agent'] ) ? $raw['agent'] : array();
			$effort = isset( $raw['effort'] ) && is_array( $raw['effort'] ) ? $raw['effort'] : array();
			$run    = array(
				'status'       => isset( $raw['status'] ) && in_array( $raw['status'], array( 'passed', 'failed' ), true ) ? $raw['status'] : 'error',
				'agent'        => isset( $agent['label'] ) ? AgentryPoint_Service::text( $agent['label'], 120 ) : '',
				'model'        => isset( $agent['model'] ) ? AgentryPoint_Service::text( $agent['model'], 120 ) : '',
				'cause'        => isset( $raw['cause'] ) && is_string( $raw['cause'] ) ? sanitize_key( $raw['cause'] ) : '',
				'cause_reason' => isset( $raw['cause_reason'] ) ? AgentryPoint_Service::text( $raw['cause_reason'], 600 ) : '',
				'fix_title'    => isset( $fix['title'] ) ? AgentryPoint_Service::text( $fix['title'], 200 ) : '',
				'fix_summary'  => isset( $fix['summary'] ) ? AgentryPoint_Service::text( $fix['summary'], 800 ) : '',
				'error'        => isset( $raw['error'] ) ? AgentryPoint_Service::text( $raw['error'], 300 ) : '',
				'steps'        => isset( $effort['steps'] ) && is_numeric( $effort['steps'] ) ? max( 0, (int) $effort['steps'] ) : $steps,
			);
		}
		return array(
			'status' => $status,
			'steps'  => $steps,
			'run'    => $run,
		);
	}

	/**
	 * The address of a free test's whole result on agentrypoint.com: every step, with its pictures.
	 *
	 * @param array $kept A kept test.
	 * @return string
	 */
	public static function result_url( $kept ) {
		$base = self::site_base();
		return is_wp_error( $base ) ? '' : $base . '/instant-test/?t=' . rawurlencode( $kept['id'] );
	}

	// ---------------------------------------------------------------------------------------
	// Form handlers.
	// ---------------------------------------------------------------------------------------

	/**
	 * Run the access check.
	 */
	public static function handle_run_access_check() {
		AgentryPoint_Admin::guard( 'run_access_check' );
		$why = self::why_not();
		if ( '' !== $why ) {
			AgentryPoint_Admin::flash( 'error', $why );
			AgentryPoint_Admin::back( 'outside' );
		}
		$kept = self::run_access_check( sanitize_key( AgentryPoint_Admin::posted( 'page' ) ) );
		if ( is_wp_error( $kept ) ) {
			AgentryPoint_Admin::flash( 'error', $kept->get_error_message(), $kept->get_error_code() );
		} else {
			$reading = self::access_reading( $kept );
			AgentryPoint_Admin::flash( 'success', __( 'The check from outside has finished:', 'agentrypoint' ) . ' ' . $reading['headline'] );
		}
		AgentryPoint_Admin::back( 'outside', '#agentrypoint-access' );
	}

	/**
	 * Start a free test.
	 */
	public static function handle_start_free_test() {
		AgentryPoint_Admin::guard( 'start_free_test' );
		$why = self::why_not();
		if ( '' !== $why ) {
			AgentryPoint_Admin::flash( 'error', $why );
			AgentryPoint_Admin::back( 'outside' );
		}
		$last = self::free_test();
		if ( null !== $last && self::is_active( $last ) && time() - (int) $last['started'] < self::WATCH_FOR ) {
			AgentryPoint_Admin::flash( 'warning', __( 'A free test of this store is still running. Its progress is below.', 'agentrypoint' ) );
			AgentryPoint_Admin::back( 'outside', '#agentrypoint-free-test' );
		}
		$kept = self::start_free_test();
		if ( is_wp_error( $kept ) ) {
			AgentryPoint_Admin::flash( 'error', $kept->get_error_message(), $kept->get_error_code() );
		} else {
			AgentryPoint_Admin::flash( 'success', __( 'The free test has started. An AI agent is on its way to the store.', 'agentrypoint' ) );
		}
		AgentryPoint_Admin::back( 'outside', '#agentrypoint-free-test' );
	}

	/**
	 * Read the free test's progress now (the button that works without JavaScript).
	 */
	public static function handle_refresh_free_test() {
		AgentryPoint_Admin::guard( 'refresh_free_test' );
		$kept = self::refresh_free_test();
		if ( is_wp_error( $kept ) ) {
			AgentryPoint_Admin::flash( 'error', $kept->get_error_message(), $kept->get_error_code() );
		}
		AgentryPoint_Admin::back( 'outside', '#agentrypoint-free-test' );
	}

	/**
	 * The free test's progress, for the screen's script.
	 */
	public static function poll_free_test() {
		check_ajax_referer( AgentryPoint_Admin::POLL_NONCE );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'agentrypoint' ) ), 403 );
		}
		$kept = self::free_test();
		if ( null === $kept || strtolower( AgentryPoint_Admin::posted( 'check_id' ) ) !== $kept['id'] ) {
			wp_send_json_error( array( 'message' => __( 'That test is not the last one started from this site.', 'agentrypoint' ) ), 404 );
		}
		if ( self::is_active( $kept ) ) {
			$read = self::refresh_free_test();
			if ( is_wp_error( $read ) ) {
				wp_send_json_error( array( 'message' => $read->get_error_message() ), 502 );
			}
			$kept = $read;
		}
		ob_start();
		self::render_free_test( $kept );
		wp_send_json_success(
			array(
				'html'   => ob_get_clean(),
				'active' => self::is_active( $kept ),
			)
		);
	}

	// ---------------------------------------------------------------------------------------
	// The tab.
	// ---------------------------------------------------------------------------------------

	/**
	 * The "From outside" tab.
	 */
	public static function render_tab() {
		$why    = self::why_not();
		$access = get_option( self::ACCESS );
		$access = is_array( $access ) && isset( $access['agents'] ) ? $access : null;
		$test   = self::free_test();
		$pages  = self::pages();
		$names  = array(
			'home'     => __( 'The home page', 'agentrypoint' ),
			'product'  => __( 'The newest product page', 'agentrypoint' ),
			'basket'   => __( 'The basket', 'agentrypoint' ),
			'checkout' => __( 'The checkout', 'agentrypoint' ),
		);
		?>
		<section class="agentrypoint-card agentrypoint-card--lead" aria-labelledby="agentrypoint-outside-heading">
			<div class="agentrypoint-card__head">
				<h2 id="agentrypoint-outside-heading"><?php esc_html_e( 'Free checks from outside', 'agentrypoint' ); ?></h2>
				<p class="agentrypoint-card__about"><?php esc_html_e( 'The Readiness check looks from this server, so it cannot see a firewall or bot protection in front of the store. These two look from the internet, as an AI agent does. They are the free checks of agentrypoint.com, run from here: no account, no payment.', 'agentrypoint' ); ?></p>
			</div>
			<?php if ( '' !== $why ) : ?>
				<p class="agentrypoint-aside"><?php echo esc_html( $why ); ?></p>
			<?php endif; ?>
			<p class="agentrypoint-muted"><?php esc_html_e( 'Each sends this store’s address to AgentryPoint, which then visits the store. Free checks are limited per store and per network each day. See “External services” in the plugin’s readme for exactly what is sent.', 'agentrypoint' ); ?></p>
		</section>

		<section class="agentrypoint-card" id="agentrypoint-access" aria-labelledby="agentrypoint-access-heading">
			<div class="agentrypoint-card__head">
				<h2 id="agentrypoint-access-heading"><?php esc_html_e( 'How the store answers AI agents', 'agentrypoint' ); ?></h2>
				<p class="agentrypoint-card__about"><?php esc_html_e( 'One page of the store is asked for as ChatGPT, OpenAI’s search crawler, Perplexity and AgentryPoint, and as an ordinary browser to compare. Takes about ten seconds.', 'agentrypoint' ); ?></p>
			</div>
			<?php AgentryPoint_Admin::form_open( 'run_access_check', 'agentrypoint-inline-form' ); ?>
				<label for="agentrypoint-access-page"><?php esc_html_e( 'Page to ask for', 'agentrypoint' ); ?></label>
				<select id="agentrypoint-access-page" name="page">
					<?php foreach ( $pages as $page => $url ) : ?>
						<option value="<?php echo esc_attr( $page ); ?>" <?php selected( null !== $access && $access['page'] === $page ); ?>><?php echo esc_html( $names[ $page ] ); ?></option>
					<?php endforeach; ?>
				</select>
				<button type="submit" class="button button-primary" <?php disabled( '' !== $why ); ?>><?php esc_html_e( 'Check from outside', 'agentrypoint' ); ?></button>
			</form>
			<?php
			if ( null !== $access ) {
				self::render_access( $access );
			}
			?>
		</section>

		<section class="agentrypoint-card" id="agentrypoint-free-test" aria-labelledby="agentrypoint-free-test-heading">
			<div class="agentrypoint-card__head">
				<h2 id="agentrypoint-free-test-heading"><?php esc_html_e( 'Free test: an AI agent tries to shop the store', 'agentrypoint' ); ?></h2>
				<p class="agentrypoint-card__about"><?php esc_html_e( 'One AI agent starts on the home page, finds a product that is in stock, adds one to the basket and opens the basket. It stops before the checkout and never pays. You see whether it got there and, if not, where it stopped, why, and what to change. Takes a few minutes.', 'agentrypoint' ); ?></p>
			</div>
			<?php
			$running = null !== $test && self::is_active( $test ) && time() - (int) $test['started'] < self::WATCH_FOR;
			AgentryPoint_Admin::form_open( 'start_free_test' );
			?>
				<button type="submit" class="button button-primary" <?php disabled( '' !== $why || $running ); ?>><?php echo null === $test ? esc_html__( 'Start the free test', 'agentrypoint' ) : esc_html__( 'Start another free test', 'agentrypoint' ); ?></button>
			</form>
			<?php if ( null !== $test ) : ?>
				<?php
				$left = max( 0, self::WATCH_FOR - ( time() - (int) $test['started'] ) );
				?>
				<div id="agentrypoint-latest-check" class="agentrypoint-check" data-action="agentrypoint_poll_free_test" data-check-id="<?php echo esc_attr( $test['id'] ); ?>" data-active="<?php echo self::is_active( $test ) ? '1' : '0'; ?>" data-seconds-left="<?php echo esc_attr( (string) $left ); ?>" aria-live="polite">
					<?php self::render_free_test( $test ); ?>
				</div>
				<?php if ( self::is_active( $test ) ) : ?>
					<?php AgentryPoint_Admin::form_open( 'refresh_free_test', 'agentrypoint-refresh' ); ?>
						<button type="submit" class="button"><?php esc_html_e( 'Read progress now', 'agentrypoint' ); ?></button>
						<span id="agentrypoint-poll-note" class="agentrypoint-muted" role="status"></span>
					</form>
				<?php endif; ?>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * One access check's answer.
	 *
	 * @param array $kept A kept access check.
	 */
	private static function render_access( $kept ) {
		$reading = self::access_reading( $kept );
		$words   = array(
			'allowed'    => array( 'pass', __( 'Let in', 'agentrypoint' ) ),
			'challenged' => array( 'attention', __( 'Challenged', 'agentrypoint' ) ),
			'blocked'    => array( 'problem', __( 'Refused', 'agentrypoint' ) ),
		);
		$robots  = array(
			'allowed'    => __( 'robots.txt lets it in', 'agentrypoint' ),
			'disallowed' => __( 'robots.txt asks it to stay out', 'agentrypoint' ),
			'no_rule'    => __( 'robots.txt has no rule for it', 'agentrypoint' ),
			'unknown'    => __( 'robots.txt could not be read', 'agentrypoint' ),
		);
		$file    = array(
			'rules'   => __( 'The store has a robots.txt, read for this page.', 'agentrypoint' ),
			'none'    => __( 'The store has no robots.txt, so it asks nothing of any agent.', 'agentrypoint' ),
			'unknown' => __( 'The store’s robots.txt could not be read, so what it asks is not known.', 'agentrypoint' ),
		);
		?>
		<div class="agentrypoint-result">
			<p class="agentrypoint-count"><?php AgentryPoint_Admin::badge( $reading['tone'], '' ); ?> <?php echo esc_html( $reading['headline'] ); ?></p>
			<p><?php echo esc_html( $reading['about'] ); ?></p>
			<p class="agentrypoint-muted">
				<?php
				printf(
					/* translators: 1: a host and path, such as shop.example.com/cart/, 2: a date and a time. */
					esc_html__( 'Asked for %1$s on %2$s.', 'agentrypoint' ),
					esc_html( $kept['host'] . $kept['path'] ),
					esc_html( AgentryPoint_Admin::when( $kept['time'] ) )
				);
				echo ' ' . esc_html( $file[ $kept['robots_file'] ] );
				?>
			</p>
			<table class="agentrypoint-table">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Asked as', 'agentrypoint' ); ?></th>
						<th scope="col"><?php esc_html_e( 'The store’s answer', 'agentrypoint' ); ?></th>
						<th scope="col"><?php esc_html_e( 'robots.txt', 'agentrypoint' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $kept['agents'] as $row ) : ?>
						<?php
						$word = isset( $words[ $row['outcome'] ] ) ? $words[ $row['outcome'] ] : array( 'info', __( 'No answer', 'agentrypoint' ) );
						$note = self::row_note( $row, $reading['served'] );
						?>
						<tr>
							<th scope="row"><?php echo esc_html( $row['label'] ); ?></th>
							<td data-label="<?php esc_attr_e( 'The store’s answer', 'agentrypoint' ); ?>">
								<?php AgentryPoint_Admin::badge( $word[0], $word[1] ); ?>
								<?php if ( null !== $row['http_status'] ) : ?>
									<span class="agentrypoint-muted">
										<?php
										/* translators: %d: an HTTP status code, such as 403. */
										printf( esc_html__( 'HTTP %d', 'agentrypoint' ), (int) $row['http_status'] );
										?>
									</span>
								<?php endif; ?>
								<?php if ( '' !== $row['detail'] ) : ?>
									<p class="agentrypoint-muted"><?php echo esc_html( $row['detail'] ); ?></p>
								<?php endif; ?>
								<?php if ( '' !== $note ) : ?>
									<p><?php echo esc_html( $note ); ?></p>
								<?php endif; ?>
							</td>
							<td data-label="<?php esc_attr_e( 'robots.txt', 'agentrypoint' ); ?>"><?php echo $row['control'] ? '' : esc_html( $robots[ $row['robots'] ] ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * One free test, as far as it has gone. The screen's script replaces this while the test runs.
	 *
	 * @param array $kept A kept test.
	 */
	public static function render_free_test( $kept ) {
		$link = self::result_url( $kept );
		echo '<div class="agentrypoint-result">';
		if ( self::is_active( $kept ) ) {
			echo '<p class="agentrypoint-count">';
			AgentryPoint_Admin::badge( 'wait', 'queued' === $kept['status'] ? __( 'Waiting to start', 'agentrypoint' ) : __( 'Running', 'agentrypoint' ) );
			echo ' ';
			if ( (int) $kept['steps'] > 0 ) {
				/* translators: %d: how many steps the agent has taken so far. */
				echo esc_html( sprintf( _n( 'The agent has taken %d step.', 'The agent has taken %d steps.', (int) $kept['steps'], 'agentrypoint' ), (int) $kept['steps'] ) );
			} else {
				esc_html_e( 'The agent is on its way to the store.', 'agentrypoint' );
			}
			echo '</p>';
		} else {
			$run = is_array( $kept['run'] ) ? $kept['run'] : array(
				'status'       => 'error',
				'agent'        => '',
				'model'        => '',
				'cause'        => '',
				'cause_reason' => '',
				'fix_title'    => '',
				'fix_summary'  => '',
				'error'        => '',
				'steps'        => 0,
			);
			echo '<p class="agentrypoint-count">';
			if ( 'passed' === $run['status'] ) {
				AgentryPoint_Admin::badge( 'pass', __( 'Passed', 'agentrypoint' ) );
				echo ' ';
				/* translators: %d: how many steps the agent took. */
				echo esc_html( sprintf( _n( 'The agent put a product in the basket and opened the basket, in %d step.', 'The agent put a product in the basket and opened the basket, in %d steps.', (int) $run['steps'], 'agentrypoint' ), (int) $run['steps'] ) );
			} elseif ( 'failed' === $run['status'] ) {
				AgentryPoint_Admin::badge( 'problem', __( 'Did not get there', 'agentrypoint' ) );
				echo ' ' . esc_html( AgentryPoint_Admin::cause_label( $run['cause'] ) );
			} else {
				AgentryPoint_Admin::badge( 'info', __( 'Did not finish', 'agentrypoint' ) );
				echo ' ' . esc_html( '' !== $run['error'] ? $run['error'] : __( 'This run did not finish.', 'agentrypoint' ) );
			}
			echo '</p>';
			if ( 'failed' === $run['status'] && '' !== $run['cause_reason'] ) {
				echo '<p>' . esc_html( $run['cause_reason'] ) . '</p>';
			}
			if ( 'failed' === $run['status'] && '' !== $run['fix_title'] ) {
				echo '<p><strong>' . esc_html__( 'What to change:', 'agentrypoint' ) . '</strong> ' . esc_html( $run['fix_title'] ) . '</p>';
				if ( '' !== $run['fix_summary'] ) {
					echo '<p>' . esc_html( $run['fix_summary'] ) . '</p>';
				}
			}
			if ( '' !== $run['agent'] ) {
				echo '<p class="agentrypoint-muted">';
				/* translators: 1: an agent's name, 2: a model's name. */
				echo esc_html( '' !== $run['model'] ? sprintf( __( 'Agent: %1$s, with %2$s.', 'agentrypoint' ), $run['agent'], $run['model'] ) : sprintf( __( 'Agent: %s.', 'agentrypoint' ), $run['agent'] ) );
				echo '</p>';
			}
		}
		echo '<p class="agentrypoint-muted">';
		/* translators: %s: a date and a time. */
		echo esc_html( sprintf( __( 'Started on %s.', 'agentrypoint' ), AgentryPoint_Admin::when( $kept['started'] ) ) );
		echo '</p>';
		if ( '' !== $link ) {
			echo '<p><a href="' . esc_url( $link ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'See every step, with its pictures, on agentrypoint.com', 'agentrypoint' ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'agentrypoint' ) . '</span></a></p>';
		}
		echo '</div>';
	}
}
