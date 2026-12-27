<?php
/**
 * The admin screen: one page under its own menu, with two tabs, Readiness and Agent tests.
 *
 * Every action needs the manage_options capability and its own nonce. Nothing is shown outside
 * this screen but the widget on the admin home screen.
 *
 * @package AgentryPoint
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Menu, assets, form handlers and the screen itself.
 */
class AgentryPoint_Admin {

	const SLUG       = 'agentrypoint';
	const FLASH      = 'agentrypoint_flash';
	const POLL_NONCE = 'agentrypoint_poll';

	/** The product's website, where the two free checks and the plans are. */
	const SITE = 'https://agentrypoint.com';

	/** The most months the count of re-tests after updates shows. */
	const REPORT_MONTHS = 6;

	/**
	 * The actions a form on the screen can ask for.
	 *
	 * @var string[]
	 */
	private static $actions = array( 'run_readiness', 'save_token', 'remove_token', 'save_key', 'remove_key', 'load_journeys', 'save_journey', 'run_check', 'refresh_check', 'save_auto' );

	/**
	 * Hook into WordPress.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		foreach ( self::$actions as $action ) {
			add_action( 'admin_post_agentrypoint_' . $action, array( __CLASS__, 'handle_' . $action ) );
		}
		add_action( 'wp_ajax_agentrypoint_poll_check', array( __CLASS__, 'poll_check' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( AGENTRYPOINT_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * The address of one tab of the screen.
	 *
	 * @param string $tab readiness, outside or tests.
	 * @return string
	 */
	public static function url( $tab = 'readiness' ) {
		$args = array( 'page' => self::SLUG );
		if ( 'tests' === $tab || 'outside' === $tab ) {
			$args['tab'] = $tab;
		}
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * Add the menu.
	 */
	public static function menu() {
		add_menu_page(
			__( 'AgentryPoint', 'agentrypoint' ),
			__( 'AgentryPoint', 'agentrypoint' ),
			'manage_options',
			self::SLUG,
			array( __CLASS__, 'render_page' ),
			'dashicons-store',
			58
		);
	}

	/**
	 * A link to the screen in the list of plugins.
	 *
	 * @param string[] $links The plugin's links.
	 * @return string[]
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Check this store', 'agentrypoint' ) . '</a>' );
		return $links;
	}

	/**
	 * Load the screen's style and script: on this plugin's screen, and the style on the admin home screen for the widget.
	 *
	 * @param string $hook The screen being loaded.
	 */
	public static function assets( $hook ) {
		$own = 'toplevel_page_' . self::SLUG === $hook;
		if ( ! $own && 'index.php' !== $hook ) {
			return;
		}
		wp_enqueue_style( 'agentrypoint-admin', plugins_url( 'assets/admin.css', AGENTRYPOINT_FILE ), array( 'dashicons' ), AGENTRYPOINT_VERSION );
		if ( ! $own ) {
			return;
		}
		wp_enqueue_script( 'agentrypoint-admin', plugins_url( 'assets/admin.js', AGENTRYPOINT_FILE ), array(), AGENTRYPOINT_VERSION, true );
		// The API key is never among what a script is given.
		wp_localize_script(
			'agentrypoint-admin',
			'agentrypointAdmin',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( self::POLL_NONCE ),
				'every'   => 5,
				'i18n'    => array(
					'watching' => __( 'Reading the progress every 5 seconds.', 'agentrypoint' ),
					'reading'  => __( 'Reading the progress…', 'agentrypoint' ),
					'paused'   => __( 'Paused while this tab is hidden.', 'agentrypoint' ),
					'stopped'  => __( 'Stopped reading after 15 minutes. Press “Read progress now” to look again.', 'agentrypoint' ),
					'failed'   => __( 'The progress could not be read. Press “Read progress now” to try again.', 'agentrypoint' ),
					'done'     => __( 'It has finished.', 'agentrypoint' ),
					'copied'   => __( 'Copied.', 'agentrypoint' ),
					'uncopied' => __( 'Not copied. The line is selected: copy it with the keyboard.', 'agentrypoint' ),
				),
			)
		);
	}

	// ---------------------------------------------------------------------------------------
	// Messages carried over a redirect.
	// ---------------------------------------------------------------------------------------

	/**
	 * Keep a message for the next page the same person opens.
	 *
	 * @param string $type    success, warning or error.
	 * @param string $message The message.
	 * @param string $code    The service's code for an error, when it gave one.
	 */
	public static function flash( $type, $message, $code = '' ) {
		set_transient(
			self::FLASH,
			array(
				'user'    => get_current_user_id(),
				'type'    => $type,
				'message' => $message,
				'code'    => $code,
			),
			5 * MINUTE_IN_SECONDS
		);
	}

	/**
	 * The message kept for this person, removed as it is read.
	 *
	 * @return array|null type, message, code.
	 */
	private static function take_flash() {
		$flash = get_transient( self::FLASH );
		if ( ! is_array( $flash ) || ! isset( $flash['user'], $flash['type'], $flash['message'] ) || get_current_user_id() !== (int) $flash['user'] ) {
			return null;
		}
		delete_transient( self::FLASH );
		return $flash;
	}

	/**
	 * Whether the service refused because of the plan or its allowance.
	 *
	 * @param string $code The service's code.
	 * @return bool
	 */
	private static function is_plan_refusal( $code ) {
		return 'allowance_exceeded' === $code || 0 === strpos( (string) $code, 'plan_lacks_' );
	}

	// ---------------------------------------------------------------------------------------
	// Form handlers. Each checks the capability and its own nonce, then redirects back.
	// ---------------------------------------------------------------------------------------

	/**
	 * Stop unless this person may do this and the form is this screen's own.
	 *
	 * @param string $action The action's name.
	 */
	public static function guard( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'agentrypoint' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'agentrypoint_' . $action );
	}

	/**
	 * Go back to a tab of the screen.
	 *
	 * @param string $tab    readiness, outside or tests.
	 * @param string $anchor A place on the page, with its hash sign.
	 */
	public static function back( $tab, $anchor = '' ) {
		wp_safe_redirect( self::url( $tab ) . $anchor );
		exit;
	}

	/**
	 * A posted field as one line of text.
	 *
	 * @param string $name The field's name.
	 * @return string
	 */
	public static function posted( $name ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Every caller has passed guard(), which verifies the nonce.
		return isset( $_POST[ $name ] ) ? trim( sanitize_text_field( wp_unslash( $_POST[ $name ] ) ) ) : '';
	}

	/**
	 * Check this store.
	 */
	public static function handle_run_readiness() {
		self::guard( 'run_readiness' );
		$facts = AgentryPoint_Readiness::run();
		self::flash(
			'success',
			sprintf(
				/* translators: %s: a count, such as "6 of 8 checks passed". */
				__( 'The store was checked: %s.', 'agentrypoint' ),
				AgentryPoint_Readiness::headline( $facts )
			)
		);
		self::back( 'readiness' );
	}

	/**
	 * Save the verification token.
	 */
	public static function handle_save_token() {
		self::guard( 'save_token' );
		// What is pasted may be the whole tag, which sanitize_text_field() would strip to nothing. It is
		// used only to find 32 hex characters in (AgentryPoint_Tests::token_from()), and never stored or shown.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Missing -- See above; guard() verified the nonce.
		$pasted = isset( $_POST['agentrypoint_token'] ) && is_string( $_POST['agentrypoint_token'] ) ? wp_unslash( $_POST['agentrypoint_token'] ) : '';
		$token  = AgentryPoint_Tests::token_from( $pasted );
		if ( '' === $token ) {
			self::flash( 'error', __( 'That is not a verification token. It is 32 characters long, of the digits 0 to 9 and the letters a to f; copy it from the site’s page in the dashboard. Nothing was saved.', 'agentrypoint' ) );
		} else {
			update_option( AgentryPoint_Tests::OPTION_TOKEN, $token, true );
			self::flash( 'success', __( 'The verification tag is now in the head of the home page. Press “Check now” on the site’s page in the dashboard.', 'agentrypoint' ) );
		}
		self::back( 'tests', '#agentrypoint-step-verify' );
	}

	/**
	 * Remove the verification token, and with it the tag.
	 */
	public static function handle_remove_token() {
		self::guard( 'remove_token' );
		delete_option( AgentryPoint_Tests::OPTION_TOKEN );
		self::flash( 'success', __( 'The verification tag was removed from the home page.', 'agentrypoint' ) );
		self::back( 'tests', '#agentrypoint-step-verify' );
	}

	/**
	 * Words for what reading the journeys came to.
	 *
	 * @param array $journeys What AgentryPoint_Tests::load_journeys() returned.
	 * @return string
	 */
	private static function journeys_sentence( $journeys ) {
		if ( 'manual' === $journeys['mode'] ) {
			return __( 'The service did not list your journeys, so give the journey by its id in step 4. The key is checked when you run a check.', 'agentrypoint' );
		}
		$count = count( $journeys['items'] );
		if ( 0 === $count ) {
			return __( 'The account has no journey yet. Create one in the dashboard, then press “Refresh the list”.', 'agentrypoint' );
		}
		return sprintf(
			/* translators: %d: how many journeys. */
			_n( '%d journey was read from the account.', '%d journeys were read from the account.', $count, 'agentrypoint' ),
			$count
		);
	}

	/**
	 * Save the API key, and read the journeys with it.
	 */
	public static function handle_save_key() {
		self::guard( 'save_key' );
		$key = self::posted( 'agentrypoint_key' );
		if ( ! AgentryPoint_Tests::is_key( $key ) ) {
			self::flash( 'error', __( 'That does not look like an API key: one starts with ap_live_ and has 43 more characters. Nothing was saved and nothing was sent.', 'agentrypoint' ) );
			self::back( 'tests', '#agentrypoint-step-key' );
		}
		$journeys = AgentryPoint_Tests::load_journeys( $key );
		if ( is_wp_error( $journeys ) ) {
			$data = $journeys->get_error_data();
			if ( is_array( $data ) && isset( $data['status'] ) && 401 === (int) $data['status'] ) {
				self::flash( 'error', $journeys->get_error_message() . ' ' . __( 'The key was not saved.', 'agentrypoint' ), $journeys->get_error_code() );
				self::back( 'tests', '#agentrypoint-step-key' );
			}
			update_option( AgentryPoint_Tests::OPTION_KEY, $key, false );
			self::flash( 'warning', __( 'The key was saved, but your journeys could not be read.', 'agentrypoint' ) . ' ' . $journeys->get_error_message(), $journeys->get_error_code() );
			self::back( 'tests', '#agentrypoint-step-key' );
		}
		update_option( AgentryPoint_Tests::OPTION_KEY, $key, false );
		self::flash( 'success', __( 'The key was saved.', 'agentrypoint' ) . ' ' . self::journeys_sentence( $journeys ) );
		self::back( 'tests', '#agentrypoint-step-journey' );
	}

	/**
	 * Remove the API key.
	 */
	public static function handle_remove_key() {
		self::guard( 'remove_key' );
		AgentryPoint_Tests::remove_key();
		self::flash( 'success', __( 'The key was removed from this site. It still works elsewhere until you revoke it in the dashboard.', 'agentrypoint' ) );
		self::back( 'tests', '#agentrypoint-step-key' );
	}

	/**
	 * Read the journeys again.
	 */
	public static function handle_load_journeys() {
		self::guard( 'load_journeys' );
		$key = AgentryPoint_Tests::get_key();
		if ( '' === $key ) {
			self::flash( 'error', __( 'Save an API key first.', 'agentrypoint' ) );
			self::back( 'tests', '#agentrypoint-step-key' );
		}
		$journeys = AgentryPoint_Tests::load_journeys( $key );
		if ( is_wp_error( $journeys ) ) {
			self::flash( 'error', $journeys->get_error_message(), $journeys->get_error_code() );
		} else {
			self::flash( 'success', self::journeys_sentence( $journeys ) );
		}
		self::back( 'tests', '#agentrypoint-step-journey' );
	}

	/**
	 * Save the chosen journey.
	 */
	public static function handle_save_journey() {
		self::guard( 'save_journey' );
		$id       = strtolower( self::posted( 'agentrypoint_journey' ) );
		$journeys = AgentryPoint_Tests::journeys();
		if ( ! AgentryPoint_Service::is_uuid( $id ) ) {
			self::flash( 'error', __( 'That is not a journey’s id. It is written like 123e4567-e89b-12d3-a456-426614174000; copy it from the end of the journey’s address in the dashboard.', 'agentrypoint' ) );
		} elseif ( 'list' === $journeys['mode'] && null === AgentryPoint_Tests::journey( $id ) ) {
			self::flash( 'error', __( 'That journey is not in the list read from the account. Press “Refresh the list” and choose again.', 'agentrypoint' ) );
		} else {
			AgentryPoint_Tests::set( 'journey_id', $id );
			self::flash( 'success', __( 'The journey was saved.', 'agentrypoint' ) );
		}
		self::back( 'tests', '#agentrypoint-step-journey' );
	}

	/**
	 * Run a check.
	 */
	public static function handle_run_check() {
		self::guard( 'run_check' );
		$check = AgentryPoint_Tests::start_check( 'manual' );
		if ( is_wp_error( $check ) ) {
			self::flash( 'error', $check->get_error_message(), $check->get_error_code() );
			self::back( 'tests', '#agentrypoint-step-run' );
		}
		self::flash( 'success', __( 'The check was started. Its progress is shown below.', 'agentrypoint' ) );
		self::back( 'tests', '#agentrypoint-latest' );
	}

	/**
	 * Read a check's progress once, for a browser without scripts.
	 */
	public static function handle_refresh_check() {
		self::guard( 'refresh_check' );
		$check = AgentryPoint_Tests::refresh_check( strtolower( self::posted( 'check_id' ) ) );
		if ( is_wp_error( $check ) ) {
			self::flash( 'error', $check->get_error_message(), $check->get_error_code() );
		}
		self::back( 'tests', '#agentrypoint-latest' );
	}

	/**
	 * Switch the check after updates on or off.
	 */
	public static function handle_save_auto() {
		self::guard( 'save_auto' );
		$on       = '1' === self::posted( 'agentrypoint_auto' );
		$settings = AgentryPoint_Tests::settings();
		if ( $on && ( '' === AgentryPoint_Tests::get_key() || '' === $settings['journey_id'] ) ) {
			self::flash( 'error', __( 'Save an API key and choose a journey first: a check after updates runs that journey.', 'agentrypoint' ) );
			self::back( 'tests', '#agentrypoint-auto' );
		}
		AgentryPoint_Tests::set( 'auto', $on );
		if ( ! $on ) {
			wp_clear_scheduled_hook( AgentryPoint_Tests::CRON_HOOK );
		}
		self::flash( 'success', $on ? __( 'A check will run after plugin, theme and WordPress updates.', 'agentrypoint' ) : __( 'No check will run after updates.', 'agentrypoint' ) );
		self::back( 'tests', '#agentrypoint-auto' );
	}

	/**
	 * Read a check's progress, for the screen's script.
	 */
	public static function poll_check() {
		check_ajax_referer( self::POLL_NONCE );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'agentrypoint' ) ), 403 );
		}
		$id   = strtolower( self::posted( 'check_id' ) );
		$kept = AgentryPoint_Service::is_uuid( $id ) ? AgentryPoint_Tests::check( $id ) : null;
		if ( null === $kept ) {
			wp_send_json_error( array( 'message' => __( 'That check is not one of the last five started from this site.', 'agentrypoint' ) ), 404 );
		}
		// A check that has finished is not asked for again.
		if ( AgentryPoint_Tests::is_active( $kept ) ) {
			$read = AgentryPoint_Tests::refresh_check( $id );
			if ( is_wp_error( $read ) ) {
				wp_send_json_error( array( 'message' => $read->get_error_message() ), 502 );
			}
			$kept = $read;
		}
		ob_start();
		self::render_check( $kept );
		wp_send_json_success(
			array(
				'html'   => ob_get_clean(),
				'active' => AgentryPoint_Tests::is_active( $kept ),
			)
		);
	}

	// ---------------------------------------------------------------------------------------
	// Small pieces of the screen.
	// ---------------------------------------------------------------------------------------

	/**
	 * Open a form that posts one action back to WordPress.
	 *
	 * @param string $action The action's name.
	 * @param string $css    Classes for the form.
	 */
	public static function form_open( $action, $css = '' ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="agentrypoint-form ' . esc_attr( $css ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( 'agentrypoint_' . $action ) . '">';
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( 'agentrypoint_' . $action ) ) . '">';
	}

	/**
	 * A status as an icon and a word.
	 *
	 * @param string $tone One of pass, attention, problem, info, todo.
	 * @param string $word The word.
	 */
	public static function badge( $tone, $word ) {
		$icons = array(
			'pass'      => 'dashicons-yes-alt',
			'attention' => 'dashicons-warning',
			'problem'   => 'dashicons-dismiss',
			'info'      => 'dashicons-info-outline',
			'todo'      => 'dashicons-marker',
			'wait'      => 'dashicons-clock',
		);
		$icon  = isset( $icons[ $tone ] ) ? $icons[ $tone ] : $icons['info'];
		echo '<span class="agentrypoint-badge agentrypoint-badge--' . esc_attr( $tone ) . '"><span class="dashicons ' . esc_attr( $icon ) . '" aria-hidden="true"></span>' . esc_html( $word ) . '</span>';
	}

	/**
	 * A link that opens in a new tab, and says so to a screen reader.
	 *
	 * @param string $url   Where it goes.
	 * @param string $label Its words.
	 * @param string $css   Classes for the link.
	 */
	public static function outside_link( $url, $label, $css = '' ) {
		echo '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer"' . ( '' !== $css ? ' class="' . esc_attr( $css ) . '"' : '' ) . '>' . esc_html( $label ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'agentrypoint' ) . '</span></a>';
	}

	/**
	 * A time as this site writes dates.
	 *
	 * @param int $time A Unix time.
	 * @return string
	 */
	public static function when( $time ) {
		return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $time );
	}

	/**
	 * A month as this site's language writes it, such as "November 2026".
	 *
	 * @param string $month A month's key, such as 2026-11.
	 * @return string
	 */
	public static function month_label( $month ) {
		// Noon on the 15th is in the same month in every time zone.
		return (string) wp_date( 'F Y', gmmktime( 12, 0, 0, (int) substr( $month, 5, 2 ), 15, (int) substr( $month, 0, 4 ) ) );
	}

	/**
	 * Show a message at the top of the tab.
	 *
	 * @param array $flash type, message, code.
	 */
	private static function render_flash( $flash ) {
		$type = in_array( $flash['type'], array( 'success', 'warning', 'error' ), true ) ? $flash['type'] : 'info';
		echo '<div class="notice notice-' . esc_attr( $type ) . ' inline agentrypoint-notice" role="' . esc_attr( 'error' === $type ? 'alert' : 'status' ) . '"><p>' . esc_html( $flash['message'] );
		if ( isset( $flash['code'] ) && 'site_not_verified' === $flash['code'] ) {
			echo ' <a href="#agentrypoint-step-verify">' . esc_html__( 'Go to step 2, verification.', 'agentrypoint' ) . '</a>';
		}
		echo '</p></div>';
	}

	// ---------------------------------------------------------------------------------------
	// The screen.
	// ---------------------------------------------------------------------------------------

	/**
	 * The whole screen.
	 */
	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only chooses which tab to show.
		$tab   = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'readiness';
		$tab   = in_array( $tab, array( 'outside', 'tests' ), true ) ? $tab : 'readiness';
		$flash = self::take_flash();
		$tabs  = array(
			'readiness' => __( 'Readiness', 'agentrypoint' ),
			'outside'   => __( 'From outside', 'agentrypoint' ),
			'tests'     => __( 'Agent tests', 'agentrypoint' ),
		);
		?>
		<div class="wrap agentrypoint">
			<h1 class="agentrypoint-title"><?php esc_html_e( 'AgentryPoint', 'agentrypoint' ); ?></h1>
			<p class="agentrypoint-lede"><?php esc_html_e( 'Find out whether AI shopping agents can find a product on this store, read its price, add it to the basket and reach the checkout.', 'agentrypoint' ); ?></p>
			<hr class="wp-header-end">
			<nav class="nav-tab-wrapper agentrypoint-tabs" aria-label="<?php esc_attr_e( 'AgentryPoint sections', 'agentrypoint' ); ?>">
				<?php foreach ( $tabs as $id => $label ) : ?>
					<a href="<?php echo esc_url( self::url( $id ) ); ?>" class="<?php echo esc_attr( $tab === $id ? 'nav-tab nav-tab-active' : 'nav-tab' ); ?>" <?php echo $tab === $id ? 'aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>
			<?php
			if ( null !== $flash ) {
				self::render_flash( $flash );
			}
			if ( 'tests' === $tab ) {
				self::render_tests( $flash );
			} elseif ( 'outside' === $tab ) {
				AgentryPoint_Outside::render_tab();
			} else {
				self::render_readiness();
			}
			?>
		</div>
		<?php
	}

	// ---------------------------------------------------------------------------------------
	// Readiness.
	// ---------------------------------------------------------------------------------------

	/**
	 * The Readiness tab.
	 */
	private static function render_readiness() {
		$facts = AgentryPoint_Readiness::get();
		?>
		<section class="agentrypoint-card agentrypoint-card--lead" aria-labelledby="agentrypoint-readiness-heading">
			<div class="agentrypoint-card__head">
				<h2 id="agentrypoint-readiness-heading"><?php esc_html_e( 'Check this store', 'agentrypoint' ); ?></h2>
				<p class="agentrypoint-card__about"><?php esc_html_e( 'Reads the store’s robots.txt, one product page and a few settings, on this server. It needs no account and sends nothing to any outside service.', 'agentrypoint' ); ?></p>
			</div>
			<div class="agentrypoint-summary">
				<div class="agentrypoint-summary__count">
					<?php if ( null === $facts ) : ?>
						<p class="agentrypoint-count"><?php esc_html_e( 'Not checked yet', 'agentrypoint' ); ?></p>
						<p class="agentrypoint-muted"><?php esc_html_e( 'The result is kept and shown here until the store is checked again.', 'agentrypoint' ); ?></p>
					<?php else : ?>
						<p class="agentrypoint-count"><?php echo esc_html( AgentryPoint_Readiness::headline( $facts ) ); ?></p>
						<p class="agentrypoint-muted">
							<?php
							printf(
								/* translators: %s: a date and a time. */
								esc_html__( 'Checked on %s. Findings marked “For information” are not counted.', 'agentrypoint' ),
								esc_html( self::when( $facts['time'] ) )
							);
							?>
						</p>
					<?php endif; ?>
				</div>
				<?php self::form_open( 'run_readiness' ); ?>
					<button type="submit" class="button button-primary button-hero"><?php echo null === $facts ? esc_html__( 'Check this store', 'agentrypoint' ) : esc_html__( 'Check this store again', 'agentrypoint' ); ?></button>
				</form>
			</div>
			<div class="agentrypoint-aside">
				<p><strong><?php esc_html_e( 'What this check cannot see.', 'agentrypoint' ); ?></strong> <?php esc_html_e( 'Its requests come from the store’s own server, so a firewall or bot protection in front of the store is not seen by it. Two free checks look from outside, as an AI agent does:', 'agentrypoint' ); ?></p>
				<ul>
					<li><a href="<?php echo esc_url( self::url( 'outside' ) . '#agentrypoint-access' ); ?>"><?php esc_html_e( 'How the store answers a request in an AI agent’s name', 'agentrypoint' ); ?></a></li>
					<li><a href="<?php echo esc_url( self::url( 'outside' ) . '#agentrypoint-free-test' ); ?>"><?php esc_html_e( 'An AI agent tries to shop the store', 'agentrypoint' ); ?></a></li>
				</ul>
				<p class="agentrypoint-muted"><?php esc_html_e( 'Both are free and need no account. They are on the “From outside” tab.', 'agentrypoint' ); ?></p>
			</div>
		</section>
		<?php
		if ( null === $facts ) {
			return;
		}
		$words = AgentryPoint_Readiness::status_words();
		foreach ( AgentryPoint_Readiness::groups( $facts ) as $group ) :
			$heading = 'agentrypoint-group-' . $group['id'];
			?>
			<section class="agentrypoint-card" aria-labelledby="<?php echo esc_attr( $heading ); ?>">
				<div class="agentrypoint-card__head">
					<h2 id="<?php echo esc_attr( $heading ); ?>"><?php echo esc_html( $group['title'] ); ?></h2>
					<p class="agentrypoint-card__about"><?php echo esc_html( $group['about'] ); ?></p>
				</div>
				<ul class="agentrypoint-findings">
					<?php foreach ( $group['findings'] as $finding ) : ?>
						<li class="agentrypoint-finding agentrypoint-finding--<?php echo esc_attr( $finding['status'] ); ?>">
							<div class="agentrypoint-finding__head">
								<h3><?php echo esc_html( $finding['title'] ); ?></h3>
								<?php self::badge( $finding['status'], $words[ $finding['status'] ] ); ?>
							</div>
							<p class="agentrypoint-finding__why"><?php echo esc_html( $finding['why'] ); ?></p>
							<p class="agentrypoint-finding__line"><span class="agentrypoint-label"><?php esc_html_e( 'Found', 'agentrypoint' ); ?></span> <?php echo esc_html( $finding['found'] ); ?></p>
							<?php if ( '' !== $finding['change'] ) : ?>
								<p class="agentrypoint-finding__line"><span class="agentrypoint-label"><?php esc_html_e( 'To change', 'agentrypoint' ); ?></span> <?php echo esc_html( $finding['change'] ); ?></p>
							<?php endif; ?>
							<?php
							if ( 'product_data' === $finding['code'] ) {
								self::render_product_parts( $facts );
							}
							?>
						</li>
					<?php endforeach; ?>
				</ul>
				<?php
				if ( 'access' === $group['id'] ) {
					self::render_robots_table( $facts );
				}
				?>
			</section>
			<?php
		endforeach;
	}

	/**
	 * The parts of the product data, one line each.
	 *
	 * @param array $facts The facts of the check.
	 */
	private static function render_product_parts( $facts ) {
		$parts = AgentryPoint_Readiness::product_parts( $facts );
		if ( 0 === count( $parts ) ) {
			return;
		}
		$words = AgentryPoint_Readiness::part_words();
		$tones = array(
			'found'   => 'pass',
			'missing' => 'attention',
			'unknown' => 'info',
			'none'    => 'info',
		);
		echo '<ul class="agentrypoint-parts">';
		foreach ( $parts as $part ) {
			echo '<li class="agentrypoint-part">';
			echo '<span class="agentrypoint-part__title">' . esc_html( $part['title'] ) . '</span>';
			self::badge( $tones[ $part['state'] ], $words[ $part['state'] ] );
			if ( null !== $part['value'] && '' !== $part['value'] ) {
				echo '<code class="agentrypoint-part__value">' . esc_html( $part['value'] ) . '</code>';
			}
			echo '<span class="agentrypoint-part__sentence">' . esc_html( $part['sentence'] ) . '</span>';
			echo '</li>';
		}
		echo '</ul>';
	}

	/**
	 * What robots.txt says, agent by agent and page by page.
	 *
	 * @param array $facts The facts of the check.
	 */
	private static function render_robots_table( $facts ) {
		$robots = $facts['robots'];
		if ( ! in_array( $robots['state'], array( 'read', 'none' ), true ) ) {
			return;
		}
		$labels  = AgentryPoint_Readiness::agent_labels();
		$columns = array(
			'home'     => __( 'Home page', 'agentrypoint' ),
			'product'  => __( 'Product page', 'agentrypoint' ),
			'basket'   => __( 'Basket', 'agentrypoint' ),
			'checkout' => __( 'Checkout', 'agentrypoint' ),
		);
		$words   = array(
			'allowed'    => array( 'pass', __( 'Lets it in', 'agentrypoint' ) ),
			'disallowed' => array( 'attention', __( 'Asks it to stay out', 'agentrypoint' ) ),
			'no_rule'    => array( 'info', __( 'No rule for it', 'agentrypoint' ) ),
		);
		?>
		<div class="agentrypoint-table-wrap">
			<h3 class="agentrypoint-subheading"><?php esc_html_e( 'Agent by agent', 'agentrypoint' ); ?></h3>
			<p class="agentrypoint-muted"><?php esc_html_e( 'For each name, what robots.txt says about the path of each page. A crawler follows the group that names it, or else the group for every crawler; the longest matching rule decides.', 'agentrypoint' ); ?></p>
			<table class="agentrypoint-table">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Agent', 'agentrypoint' ); ?></th>
						<?php foreach ( $columns as $label ) : ?>
							<th scope="col"><?php echo esc_html( $label ); ?></th>
						<?php endforeach; ?>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( AgentryPoint_Robots::agents() as $agent ) : ?>
						<tr>
							<th scope="row">
								<span class="agentrypoint-token"><?php echo esc_html( $agent['token'] ); ?></span>
								<span class="agentrypoint-muted"><?php echo esc_html( isset( $labels[ $agent['id'] ] ) ? $labels[ $agent['id'] ] : '' ); ?></span>
							</th>
							<?php foreach ( $columns as $page => $label ) : ?>
								<td data-label="<?php echo esc_attr( $label ); ?>">
									<?php
									$verdict = isset( $robots['verdicts'][ $agent['id'] ][ $page ] ) ? $robots['verdicts'][ $agent['id'] ][ $page ] : '';
									if ( isset( $words[ $verdict ] ) ) {
										self::badge( $words[ $verdict ][0], $words[ $verdict ][1] );
									} else {
										echo '<span class="agentrypoint-muted">' . esc_html__( 'Not looked at', 'agentrypoint' ) . '</span>';
									}
									?>
								</td>
							<?php endforeach; ?>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<?php if ( empty( $facts['woocommerce'] ) ) : ?>
				<p class="agentrypoint-muted"><?php esc_html_e( 'The product page, the basket and the checkout were not looked at: WooCommerce is not active.', 'agentrypoint' ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}

	// ---------------------------------------------------------------------------------------
	// Agent tests.
	// ---------------------------------------------------------------------------------------

	/**
	 * Whether a host is one the service can reach over the internet.
	 *
	 * @param string $host A host name.
	 * @return bool
	 */
	private static function is_public_host( $host ) {
		if ( '' === $host || false === strpos( $host, '.' ) || false !== filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return false;
		}
		return 1 !== preg_match( '/\.(local|localhost|test|example|invalid|internal)\z/', $host );
	}

	/**
	 * The Agent tests tab.
	 *
	 * @param array|null $flash The message shown above, when there is one.
	 */
	private static function render_tests( $flash ) {
		$base      = AgentryPoint_Service::base();
		$host      = AgentryPoint_Tests::site_host();
		$token     = AgentryPoint_Tests::get_token();
		$key_hint  = AgentryPoint_Tests::key_hint();
		$has_key   = '' !== $key_hint;
		$settings  = AgentryPoint_Tests::settings();
		$journeys  = AgentryPoint_Tests::journeys();
		$chosen    = '' !== $settings['journey_id'] ? AgentryPoint_Tests::journey( $settings['journey_id'] ) : null;
		$checks    = AgentryPoint_Tests::checks();
		$refused   = null !== $flash && isset( $flash['code'] ) && self::is_plan_refusal( $flash['code'] );
		$base_host = is_wp_error( $base ) ? '' : (string) wp_parse_url( $base, PHP_URL_HOST );

		// Whether the account listed this store's own site as verified, when the journeys were last read. Shown as a sentence, never as the step's status.
		$verified = false;
		foreach ( $journeys['items'] as $item ) {
			if ( ! empty( $item['site_verified'] ) && isset( $item['site_host'] ) && strtolower( $item['site_host'] ) === $host ) {
				$verified = true;
			}
		}
		$home_path = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		?>
		<section class="agentrypoint-card agentrypoint-card--lead" aria-labelledby="agentrypoint-tests-heading">
			<div class="agentrypoint-card__head">
				<h2 id="agentrypoint-tests-heading"><?php esc_html_e( 'Agent tests', 'agentrypoint' ); ?></h2>
				<p class="agentrypoint-card__about"><?php esc_html_e( 'An AI agent tries a journey on this store from outside, as a shopper’s assistant would, and you see how many of its runs passed and why the others failed. It needs a free AgentryPoint account. Nothing is sent anywhere until you save a key and press a button.', 'agentrypoint' ); ?></p>
			</div>
			<?php if ( is_wp_error( $base ) ) : ?>
				<div class="notice notice-error inline agentrypoint-notice" role="alert"><p><?php echo esc_html( $base->get_error_message() ); ?></p></div>
			<?php endif; ?>

			<ol class="agentrypoint-steps">
				<li class="agentrypoint-step" id="agentrypoint-step-account">
					<div class="agentrypoint-step__head">
						<h3><?php esc_html_e( 'Create an account', 'agentrypoint' ); ?></h3>
						<?php $has_key ? self::badge( 'pass', __( 'Done', 'agentrypoint' ) ) : self::badge( 'todo', __( 'To do', 'agentrypoint' ) ); ?>
					</div>
					<p>
						<?php
						printf(
							/* translators: %s: this site's host name, such as shop.example. */
							esc_html__( 'A free account holds the store’s journeys and their results. Add this store to it under exactly this host: %s', 'agentrypoint' ),
							'<code>' . esc_html( $host ) . '</code>'
						);
						?>
					</p>
					<p class="agentrypoint-muted"><?php esc_html_e( 'Verification follows redirects only on the very same host, so example.com and www.example.com are two different sites.', 'agentrypoint' ); ?></p>
					<?php if ( ! self::is_public_host( $host ) ) : ?>
						<p class="agentrypoint-note"><span class="dashicons dashicons-warning" aria-hidden="true"></span> <?php esc_html_e( 'The service reaches a store over the internet. A site at this address cannot be reached that way, so it cannot be verified or tested.', 'agentrypoint' ); ?></p>
					<?php endif; ?>
					<?php if ( ! is_wp_error( $base ) ) : ?>
						<p><?php self::outside_link( $base . '/login?intent=signup&site=' . rawurlencode( $host ), $has_key ? __( 'Open the sign-up page', 'agentrypoint' ) : __( 'Create a free account', 'agentrypoint' ), 'button' ); ?></p>
					<?php endif; ?>
				</li>

				<li class="agentrypoint-step" id="agentrypoint-step-verify">
					<div class="agentrypoint-step__head">
						<h3><?php esc_html_e( 'Verify that the store is yours', 'agentrypoint' ); ?></h3>
						<?php
						// Whether the site is verified is the service's to say, in its dashboard. This step only says what this plugin has done.
						if ( '' !== $token ) {
							self::badge( 'wait', __( 'Tag added', 'agentrypoint' ) );
						} else {
							self::badge( 'todo', __( 'To do', 'agentrypoint' ) );
						}
						?>
					</div>
					<p><?php esc_html_e( 'The site’s page in the dashboard shows a verification token. Paste it here and this plugin puts the tag in the head of the home page. The token is not a secret.', 'agentrypoint' ); ?></p>
					<?php if ( '' !== $token ) : ?>
						<p><?php esc_html_e( 'The home page now carries:', 'agentrypoint' ); ?> <code class="agentrypoint-code"><?php echo esc_html( '<meta name="agentrypoint-verification" content="' . $token . '">' ); ?></code></p>
						<p><?php esc_html_e( 'Now press “Check now” on the site’s page in the dashboard. If a page cache serves the home page, clear it first.', 'agentrypoint' ); ?></p>
						<?php self::form_open( 'remove_token', 'agentrypoint-form--inline' ); ?>
							<button type="submit" class="button"><?php esc_html_e( 'Remove the tag', 'agentrypoint' ); ?></button>
						</form>
					<?php else : ?>
						<?php self::form_open( 'save_token', 'agentrypoint-form--row' ); ?>
							<label for="agentrypoint-token"><?php esc_html_e( 'Verification token', 'agentrypoint' ); ?></label>
							<input type="text" id="agentrypoint-token" name="agentrypoint_token" class="regular-text code" autocomplete="off" spellcheck="false" required aria-describedby="agentrypoint-token-help">
							<button type="submit" class="button button-primary"><?php esc_html_e( 'Add the tag', 'agentrypoint' ); ?></button>
							<span class="agentrypoint-muted agentrypoint-form__help" id="agentrypoint-token-help"><?php esc_html_e( '32 characters, of the digits 0 to 9 and the letters a to f. You can also paste the whole tag.', 'agentrypoint' ); ?></span>
						</form>
					<?php endif; ?>
					<?php if ( $verified ) : ?>
						<p class="agentrypoint-muted"><?php esc_html_e( 'When your journeys were last read, the account listed a site at this host as verified.', 'agentrypoint' ); ?></p>
					<?php endif; ?>
					<?php if ( '' !== trim( $home_path, '/' ) ) : ?>
						<p class="agentrypoint-note"><span class="dashicons dashicons-warning" aria-hidden="true"></span> <?php esc_html_e( 'This WordPress is in a folder of its host, so its home page is not the host’s first page, which is where the tag is looked for. Use the DNS record the dashboard offers.', 'agentrypoint' ); ?></p>
					<?php endif; ?>
				</li>

				<li class="agentrypoint-step" id="agentrypoint-step-key">
					<div class="agentrypoint-step__head">
						<h3><?php esc_html_e( 'Add an API key', 'agentrypoint' ); ?></h3>
						<?php $has_key ? self::badge( 'pass', __( 'Key saved', 'agentrypoint' ) ) : self::badge( 'todo', __( 'To do', 'agentrypoint' ) ); ?>
					</div>
					<?php if ( $has_key ) : ?>
						<p><?php esc_html_e( 'This site holds a key that starts:', 'agentrypoint' ); ?> <code class="agentrypoint-code"><?php echo esc_html( $key_hint ); ?></code></p>
						<p class="agentrypoint-muted">
							<?php
							printf(
								/* translators: %s: the host name of the AgentryPoint service. */
								esc_html__( 'It is stored in this site’s database, is never shown again and is sent only to %s.', 'agentrypoint' ),
								esc_html( $base_host )
							);
							?>
						</p>
						<?php self::form_open( 'remove_key', 'agentrypoint-form--inline' ); ?>
							<button type="submit" class="button"><?php esc_html_e( 'Remove', 'agentrypoint' ); ?><span class="screen-reader-text"> <?php esc_html_e( 'the API key from this site', 'agentrypoint' ); ?></span></button>
						</form>
					<?php else : ?>
						<p><?php esc_html_e( 'In the dashboard, open API and create an API key. It is shown once: copy it and paste it here. Only an owner or admin of the workspace can make one.', 'agentrypoint' ); ?></p>
						<?php self::form_open( 'save_key', 'agentrypoint-form--row' ); ?>
							<label for="agentrypoint-key"><?php esc_html_e( 'API key', 'agentrypoint' ); ?></label>
							<input type="password" id="agentrypoint-key" name="agentrypoint_key" class="regular-text code" autocomplete="off" spellcheck="false" required aria-describedby="agentrypoint-key-help"<?php disabled( is_wp_error( $base ) ); ?>>
							<button type="submit" class="button button-primary"<?php disabled( is_wp_error( $base ) ); ?>><?php esc_html_e( 'Save the key and read my journeys', 'agentrypoint' ); ?></button>
							<span class="agentrypoint-muted agentrypoint-form__help" id="agentrypoint-key-help">
								<?php
								printf(
									/* translators: %s: the host name of the AgentryPoint service. */
									esc_html__( 'Pressing the button sends the key to %s once, to read the list of your journeys. Nothing about this store’s visitors or customers is sent.', 'agentrypoint' ),
									esc_html( $base_host )
								);
								?>
							</span>
						</form>
					<?php endif; ?>
				</li>

				<li class="agentrypoint-step" id="agentrypoint-step-journey">
					<div class="agentrypoint-step__head">
						<h3><?php esc_html_e( 'Choose a journey', 'agentrypoint' ); ?></h3>
						<?php '' !== $settings['journey_id'] ? self::badge( 'pass', __( 'Chosen', 'agentrypoint' ) ) : self::badge( 'todo', __( 'To do', 'agentrypoint' ) ); ?>
					</div>
					<p><?php esc_html_e( 'A journey is what the agent is asked to do on the store, such as finding a product and reaching the checkout. You write it in the dashboard.', 'agentrypoint' ); ?></p>
					<?php if ( ! $has_key ) : ?>
						<p class="agentrypoint-muted"><?php esc_html_e( 'Save an API key first: the journeys are read from the account with it.', 'agentrypoint' ); ?></p>
					<?php elseif ( 'list' === $journeys['mode'] && count( $journeys['items'] ) > 0 ) : ?>
						<?php self::form_open( 'save_journey', 'agentrypoint-form--row' ); ?>
							<label for="agentrypoint-journey"><?php esc_html_e( 'Journey', 'agentrypoint' ); ?></label>
							<select id="agentrypoint-journey" name="agentrypoint_journey">
								<?php foreach ( $journeys['items'] as $item ) : ?>
									<option value="<?php echo esc_attr( $item['id'] ); ?>"<?php selected( $settings['journey_id'], $item['id'] ); ?>>
										<?php
										$label = sprintf(
											/* translators: 1: a journey's name. 2: the host of the site it runs on. */
											__( '%1$s (%2$s)', 'agentrypoint' ),
											$item['name'],
											$item['site_host']
										);
										if ( empty( $item['site_verified'] ) ) {
											/* translators: %s: a journey's name and its site, such as "Buy a mug (shop.example)". */
											$label = sprintf( __( '%s, not verified', 'agentrypoint' ), $label );
										}
										echo esc_html( $label );
										?>
									</option>
								<?php endforeach; ?>
							</select>
							<button type="submit" class="button button-primary"><?php esc_html_e( 'Save the journey', 'agentrypoint' ); ?></button>
						</form>
						<?php if ( null !== $chosen && empty( $chosen['site_verified'] ) ) : ?>
							<p class="agentrypoint-note"><span class="dashicons dashicons-warning" aria-hidden="true"></span> <?php esc_html_e( 'The chosen journey’s site is not verified, so a check of it cannot be started from here.', 'agentrypoint' ); ?> <a href="#agentrypoint-step-verify"><?php esc_html_e( 'Go to step 2, verification.', 'agentrypoint' ); ?></a></p>
						<?php endif; ?>
					<?php elseif ( 'list' === $journeys['mode'] ) : ?>
						<p class="agentrypoint-note"><span class="dashicons dashicons-info-outline" aria-hidden="true"></span> <?php esc_html_e( 'The account has no journey yet. Create one in the dashboard, then refresh the list.', 'agentrypoint' ); ?></p>
					<?php else : ?>
						<?php // No list to choose from: the service has none to give (manual), or it has not been read (none). ?>
						<p class="agentrypoint-muted"><?php echo 'manual' === $journeys['mode'] ? esc_html__( 'The service did not list your journeys, so give the journey by its id: the last part of the journey’s address in the dashboard.', 'agentrypoint' ) : esc_html__( 'Your journeys have not been read from the account. Read them, or give the journey by its id: the last part of the journey’s address in the dashboard.', 'agentrypoint' ); ?></p>
						<?php self::form_open( 'save_journey', 'agentrypoint-form--row' ); ?>
							<label for="agentrypoint-journey"><?php esc_html_e( 'Journey id', 'agentrypoint' ); ?></label>
							<input type="text" id="agentrypoint-journey" name="agentrypoint_journey" class="regular-text code" value="<?php echo esc_attr( $settings['journey_id'] ); ?>" autocomplete="off" spellcheck="false" required placeholder="123e4567-e89b-12d3-a456-426614174000">
							<button type="submit" class="button button-primary"><?php esc_html_e( 'Save the journey', 'agentrypoint' ); ?></button>
						</form>
					<?php endif; ?>
					<?php if ( $has_key ) : ?>
						<?php self::form_open( 'load_journeys', 'agentrypoint-form--inline' ); ?>
							<button type="submit" class="button"><?php echo 'none' === $journeys['mode'] ? esc_html__( 'Read my journeys', 'agentrypoint' ) : esc_html__( 'Refresh the list', 'agentrypoint' ); ?></button>
							<?php if ( $journeys['time'] > 0 ) : ?>
								<span class="agentrypoint-muted">
									<?php
									printf(
										/* translators: %s: a date and a time. */
										esc_html__( 'Last read on %s.', 'agentrypoint' ),
										esc_html( self::when( $journeys['time'] ) )
									);
									?>
								</span>
							<?php endif; ?>
						</form>
					<?php endif; ?>
				</li>

				<li class="agentrypoint-step" id="agentrypoint-step-run">
					<div class="agentrypoint-step__head">
						<h3><?php esc_html_e( 'Run a check', 'agentrypoint' ); ?></h3>
						<?php
						if ( count( $checks ) > 0 ) {
							self::badge( 'pass', __( 'Run', 'agentrypoint' ) );
						} elseif ( $has_key && '' !== $settings['journey_id'] ) {
							self::badge( 'wait', __( 'Ready', 'agentrypoint' ) );
						} else {
							self::badge( 'todo', __( 'To do', 'agentrypoint' ) );
						}
						?>
					</div>
					<p><?php esc_html_e( 'A check runs the chosen journey several times for each agent, and takes a few minutes. Each check uses runs from the month’s allowance.', 'agentrypoint' ); ?></p>
					<?php self::form_open( 'run_check', 'agentrypoint-form--inline' ); ?>
						<button type="submit" class="button button-primary"<?php disabled( ! $has_key || '' === $settings['journey_id'] || is_wp_error( $base ) ); ?>><?php esc_html_e( 'Run a check', 'agentrypoint' ); ?></button>
						<?php if ( ! $has_key || '' === $settings['journey_id'] ) : ?>
							<span class="agentrypoint-muted"><?php esc_html_e( 'Save a key and choose a journey first.', 'agentrypoint' ); ?></span>
						<?php endif; ?>
					</form>
				</li>
			</ol>
		</section>

		<?php
		if ( $refused ) {
			self::render_upgrade_card( true );
		}

		if ( count( $checks ) > 0 ) :
			$latest = $checks[0];
			$active = AgentryPoint_Tests::is_active( $latest );
			?>
			<section class="agentrypoint-card" id="agentrypoint-latest" aria-labelledby="agentrypoint-latest-heading">
				<div class="agentrypoint-card__head">
					<h2 id="agentrypoint-latest-heading"><?php esc_html_e( 'Latest check', 'agentrypoint' ); ?></h2>
					<p class="agentrypoint-card__about"><?php esc_html_e( 'How many runs passed for each agent, and why the others failed. There is no score.', 'agentrypoint' ); ?></p>
				</div>
				<div id="agentrypoint-latest-check" class="agentrypoint-check-box" aria-live="polite" data-check-id="<?php echo esc_attr( $latest['id'] ); ?>" data-active="<?php echo $active ? '1' : '0'; ?>" data-seconds-left="<?php echo esc_attr( (string) AgentryPoint_Tests::watch_seconds_left( $latest ) ); ?>">
					<?php self::render_check( $latest ); ?>
				</div>
				<?php if ( $active ) : ?>
					<?php self::form_open( 'refresh_check', 'agentrypoint-form--inline agentrypoint-refresh' ); ?>
						<input type="hidden" name="check_id" value="<?php echo esc_attr( $latest['id'] ); ?>">
						<button type="submit" class="button"><?php esc_html_e( 'Read progress now', 'agentrypoint' ); ?></button>
						<span class="agentrypoint-muted" id="agentrypoint-poll-note" role="status"></span>
					</form>
				<?php endif; ?>
			</section>

			<?php if ( count( $checks ) > 1 ) : ?>
				<section class="agentrypoint-card" aria-labelledby="agentrypoint-earlier-heading">
					<div class="agentrypoint-card__head">
						<h2 id="agentrypoint-earlier-heading"><?php esc_html_e( 'Earlier checks', 'agentrypoint' ); ?></h2>
						<p class="agentrypoint-card__about"><?php esc_html_e( 'The last five checks started from this site are kept here, as they stood when last read.', 'agentrypoint' ); ?></p>
					</div>
					<ul class="agentrypoint-earlier">
						<?php foreach ( array_slice( $checks, 1 ) as $check ) : ?>
							<li>
								<span class="agentrypoint-earlier__when"><?php echo esc_html( self::when( isset( $check['started'] ) ? $check['started'] : 0 ) ); ?></span>
								<span class="agentrypoint-earlier__what"><?php echo esc_html( self::check_summary( $check ) ); ?></span>
								<?php
								if ( ! empty( $check['url'] ) && AgentryPoint_Service::is_service_url( $check['url'] ) ) {
									self::outside_link( $check['url'], __( 'Open the full result', 'agentrypoint' ) );
								}
								?>
							</li>
						<?php endforeach; ?>
					</ul>
				</section>
			<?php endif; ?>
		<?php endif; ?>

		<section class="agentrypoint-card" id="agentrypoint-auto" aria-labelledby="agentrypoint-auto-heading">
			<div class="agentrypoint-card__head">
				<h2 id="agentrypoint-auto-heading"><?php esc_html_e( 'After updates', 'agentrypoint' ); ?></h2>
				<p class="agentrypoint-card__about"><?php esc_html_e( 'An update to a plugin, a theme or WordPress can change what an agent meets on the store. This is off unless you switch it on.', 'agentrypoint' ); ?></p>
			</div>
			<?php self::form_open( 'save_auto' ); ?>
				<p class="agentrypoint-switch">
					<input type="checkbox" id="agentrypoint-auto-switch" name="agentrypoint_auto" value="1"<?php checked( $settings['auto'] ); ?> aria-describedby="agentrypoint-auto-help">
					<label for="agentrypoint-auto-switch"><?php esc_html_e( 'Run a check after plugin, theme or WordPress updates', 'agentrypoint' ); ?></label>
				</p>
				<p class="agentrypoint-muted" id="agentrypoint-auto-help"><?php esc_html_e( 'The check starts two minutes after an update finishes, at most once an hour, and runs the chosen journey. Each check uses the month’s runs.', 'agentrypoint' ); ?></p>
				<?php if ( ! empty( $settings['auto_note']['time'] ) ) : ?>
					<p class="agentrypoint-muted">
						<?php
						if ( ! empty( $settings['auto_note']['ok'] ) ) {
							printf(
								/* translators: %s: a date and a time. */
								esc_html__( 'The last check after an update was started on %s.', 'agentrypoint' ),
								esc_html( self::when( $settings['auto_note']['time'] ) )
							);
						} else {
							printf(
								/* translators: 1: a date and a time. 2: the reason the service gave. */
								esc_html__( 'The last check after an update, on %1$s, could not be started: %2$s', 'agentrypoint' ),
								esc_html( self::when( $settings['auto_note']['time'] ) ),
								esc_html( isset( $settings['auto_note']['message'] ) ? (string) $settings['auto_note']['message'] : '' )
							);
						}
						?>
					</p>
				<?php endif; ?>
				<button type="submit" class="button"><?php esc_html_e( 'Save', 'agentrypoint' ); ?></button>
			</form>
			<?php self::render_auto_report( $settings['auto'] ); ?>
		</section>

		<?php
		if ( ! $refused ) {
			self::render_upgrade_card( false );
		}
	}

	/**
	 * The monthly count of re-tests after updates, and a line for each of two months to copy into a
	 * monthly report. It shows what the plugin has kept and sends nothing anywhere.
	 *
	 * @param bool $on Whether the check after updates is switched on.
	 */
	private static function render_auto_report( $on ) {
		$log     = AgentryPoint_Tests::auto_log();
		$current = AgentryPoint_Tests::auto_month();
		$any     = AgentryPoint_Auto_Log::has_any( $log );
		$columns = array(
			'started'                      => __( 'Re-tests started', 'agentrypoint' ),
			AgentryPoint_Auto_Log::PASSED  => __( 'Passed every run', 'agentrypoint' ),
			AgentryPoint_Auto_Log::FAILED  => __( 'Found a failure', 'agentrypoint' ),
			AgentryPoint_Auto_Log::UNCLEAR => __( 'No full result', 'agentrypoint' ),
			AgentryPoint_Auto_Log::OPEN    => __( 'Result not read', 'agentrypoint' ),
		);
		// The month that is still going is told apart from those that have ended.
		$name = function ( $month ) use ( $current ) {
			$label = self::month_label( $month );
			/* translators: %s: a month and its year, such as "December 2026". The month has not ended. */
			return $month === $current ? sprintf( __( '%s, so far', 'agentrypoint' ), $label ) : $label;
		};
		?>
		<div class="agentrypoint-report" id="agentrypoint-report">
			<h3 class="agentrypoint-subheading" id="agentrypoint-report-heading"><?php esc_html_e( 'Re-tests after updates, month by month', 'agentrypoint' ); ?></h3>
			<p class="agentrypoint-muted"><?php esc_html_e( 'A re-test is one check that this plugin started after an update. It is not one update: at most one re-test starts in an hour, so several updates can share one, and WordPress counts a new install and a translation update as an update too. Checks you start yourself are not counted, and nor is anything from before version 1.1.0 of this plugin.', 'agentrypoint' ); ?></p>
			<p class="agentrypoint-muted"><?php esc_html_e( 'A result is counted as this site last read it. It reads the latest check while this tab is open and that check is going, or when you press “Read progress now”, so open this tab after an update to have the result of the re-test counted. A re-test it did not read to its end is under “Result not read”. One that ended with no failed run, but without a verdict on every run, is under “No full result”.', 'agentrypoint' ); ?></p>
			<?php if ( ! $on ) : ?>
				<p class="agentrypoint-note"><span class="dashicons dashicons-info-outline" aria-hidden="true"></span> <?php esc_html_e( 'The check after updates is switched off, so no re-test is being started or counted. To switch it on, tick “Run a check after plugin, theme or WordPress updates” above and press “Save”.', 'agentrypoint' ); ?></p>
			<?php elseif ( ! $any ) : ?>
				<p><?php esc_html_e( 'No re-test has been counted yet. The first is counted when a check starts after the next update.', 'agentrypoint' ); ?></p>
			<?php endif; ?>

			<?php if ( $any ) : ?>
				<table class="agentrypoint-table agentrypoint-report__table" aria-labelledby="agentrypoint-report-heading">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Month', 'agentrypoint' ); ?></th>
							<?php foreach ( $columns as $label ) : ?>
								<th scope="col"><?php echo esc_html( $label ); ?></th>
							<?php endforeach; ?>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( AgentryPoint_Auto_Log::shown_months( $log, $current, self::REPORT_MONTHS ) as $month ) : ?>
							<?php $counts = AgentryPoint_Auto_Log::counts( $log, $month ); ?>
							<tr data-month="<?php echo esc_attr( $month ); ?>">
								<th scope="row"><?php echo esc_html( $name( $month ) ); ?></th>
								<?php foreach ( $columns as $key => $label ) : ?>
									<td data-label="<?php echo esc_attr( $label ); ?>"><?php echo esc_html( (string) $counts[ $key ] ); ?></td>
								<?php endforeach; ?>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>

			<?php if ( $on || $any ) : ?>
				<h3 class="agentrypoint-subheading"><?php esc_html_e( 'A line for a monthly report', 'agentrypoint' ); ?></h3>
				<p class="agentrypoint-muted"><?php esc_html_e( 'One line for the month that has just ended and one for this month, to copy into the report you send. Each says how often the store was re-tested and what those re-tests found when they ran, and nothing more.', 'agentrypoint' ); ?></p>
				<?php
				$lines = array(
					'last'    => AgentryPoint_Auto_Log::month_before( $current ),
					'current' => $current,
				);
				foreach ( $lines as $which => $month ) :
					$field = 'agentrypoint-report-' . $which;
					$line  = AgentryPoint_Auto_Log::sentence( self::month_label( $month ), AgentryPoint_Auto_Log::counts( $log, $month ), 'current' === $which );
					/* translators: %s: a month and its year, such as "November 2026". A screen reader reads it after the word "Copy". */
					$which_line = sprintf( __( 'the line for %s', 'agentrypoint' ), self::month_label( $month ) );
					?>
					<div class="agentrypoint-report__line">
						<label for="<?php echo esc_attr( $field ); ?>"><?php echo esc_html( $name( $month ) ); ?></label>
						<textarea id="<?php echo esc_attr( $field ); ?>" class="agentrypoint-report__text" rows="3" readonly><?php echo esc_textarea( $line ); ?></textarea>
						<?php // The button works only with the screen's script, so it stays hidden until that script shows it. ?>
						<button type="button" class="button agentrypoint-copy" data-copy="<?php echo esc_attr( $field ); ?>" hidden><?php esc_html_e( 'Copy', 'agentrypoint' ); ?><span class="screen-reader-text"> <?php echo esc_html( $which_line ); ?></span></button>
						<span class="agentrypoint-muted agentrypoint-copy__note" role="status"></span>
					</div>
				<?php endforeach; ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * The words for a failed run's cause, as the service names its causes.
	 *
	 * @param string $cause The cause's code.
	 * @return string
	 */
	public static function cause_label( $cause ) {
		$labels = array(
			'bot_protection'      => __( 'Blocked by bot protection', 'agentrypoint' ),
			'consent_banner'      => __( 'Cookie or consent banner covers the page', 'agentrypoint' ),
			'element_not_found'   => __( 'Element not found or not labelled', 'agentrypoint' ),
			'form_validation'     => __( 'Form validation rejects the input', 'agentrypoint' ),
			'login_wall'          => __( 'Login wall before checkout', 'agentrypoint' ),
			'limit_reached'       => __( 'Step limit or timeout reached', 'agentrypoint' ),
			'agent_refused'       => __( 'Agent refused the task', 'agentrypoint' ),
			'page_diverted_agent' => __( 'Page content diverted the agent', 'agentrypoint' ),
			'unknown'             => __( 'Cause not determined', 'agentrypoint' ),
		);
		if ( isset( $labels[ $cause ] ) ) {
			return $labels[ $cause ];
		}
		return '' === $cause ? $labels['unknown'] : str_replace( '_', ' ', $cause );
	}

	/**
	 * "3 of 5 runs passed", or what stands in for it when no run has finished with a verdict.
	 *
	 * @param int  $passed How many runs passed.
	 * @param int  $total  How many runs finished with a verdict.
	 * @param bool $active Whether the check is still going.
	 * @return string
	 */
	private static function runs_passed( $passed, $total, $active ) {
		if ( $total <= 0 ) {
			return $active ? __( 'No run has finished yet', 'agentrypoint' ) : __( 'No run finished with a verdict', 'agentrypoint' );
		}
		if ( $active ) {
			/* translators: 1: how many runs passed. 2: how many runs have finished with a verdict. */
			return sprintf( _n( '%1$d of %2$d run passed so far', '%1$d of %2$d runs passed so far', $total, 'agentrypoint' ), $passed, $total );
		}
		/* translators: 1: how many runs passed. 2: how many runs finished with a verdict. */
		return sprintf( _n( '%1$d of %2$d run passed', '%1$d of %2$d runs passed', $total, 'agentrypoint' ), $passed, $total );
	}

	/**
	 * "1 run did not complete", or an empty string when every run did.
	 *
	 * @param int $count How many runs did not complete.
	 * @return string
	 */
	private static function runs_not_completed( $count ) {
		if ( $count <= 0 ) {
			return '';
		}
		return sprintf(
			/* translators: %d: how many runs ended without a verdict. */
			_n( '%d run did not complete', '%d runs did not complete', $count, 'agentrypoint' ),
			$count
		);
	}

	/**
	 * The word for a check's status.
	 *
	 * @param string $status The check's status.
	 * @return array The badge's tone and its word.
	 */
	private static function check_status( $status ) {
		$all = array(
			'queued'    => array( 'wait', __( 'Queued', 'agentrypoint' ) ),
			'running'   => array( 'wait', __( 'Running', 'agentrypoint' ) ),
			'completed' => array( 'pass', __( 'Completed', 'agentrypoint' ) ),
			'cancelled' => array( 'problem', __( 'Cancelled', 'agentrypoint' ) ),
		);
		return isset( $all[ $status ] ) ? $all[ $status ] : $all['queued'];
	}

	/**
	 * One check in a line: its journey, its status and its count.
	 *
	 * @param array $check A kept check.
	 * @return string
	 */
	public static function check_summary( $check ) {
		$status = self::check_status( isset( $check['status'] ) ? $check['status'] : 'queued' );
		$active = AgentryPoint_Tests::is_active( $check );
		$name   = isset( $check['journey_name'] ) && '' !== $check['journey_name'] ? $check['journey_name'] : __( 'A journey', 'agentrypoint' );
		$parts  = array( self::runs_passed( isset( $check['passed_runs'] ) ? (int) $check['passed_runs'] : 0, isset( $check['completed_runs'] ) ? (int) $check['completed_runs'] : 0, $active ) );
		$not    = self::runs_not_completed( isset( $check['not_completed_runs'] ) ? (int) $check['not_completed_runs'] : 0 );
		if ( '' !== $not ) {
			$parts[] = $not;
		}
		return sprintf(
			/* translators: 1: a journey's name. 2: a status, such as "Completed". 3: counts, such as "3 of 5 runs passed, 1 run did not complete". */
			__( '%1$s. %2$s: %3$s.', 'agentrypoint' ),
			$name,
			$status[1],
			implode( ', ', $parts )
		);
	}

	/**
	 * One check in full. Also what the screen's script is sent as the check goes on, so every value
	 * from the service is escaped here.
	 *
	 * @param array $check A kept check.
	 */
	public static function render_check( $check ) {
		$status = self::check_status( isset( $check['status'] ) ? $check['status'] : 'queued' );
		$active = AgentryPoint_Tests::is_active( $check );
		$agents = isset( $check['agents'] ) && is_array( $check['agents'] ) ? $check['agents'] : array();
		$failed = isset( $check['failed_runs'] ) && is_array( $check['failed_runs'] ) ? $check['failed_runs'] : array();
		$name   = isset( $check['journey_name'] ) && '' !== $check['journey_name'] ? $check['journey_name'] : __( 'A journey', 'agentrypoint' );
		$not    = self::runs_not_completed( isset( $check['not_completed_runs'] ) ? (int) $check['not_completed_runs'] : 0 );
		?>
		<div class="agentrypoint-check">
			<div class="agentrypoint-check__head">
				<p class="agentrypoint-check__name">
					<strong><?php echo esc_html( $name ); ?></strong>
					<?php if ( ! empty( $check['site_host'] ) ) : ?>
						<span class="agentrypoint-muted"><?php echo esc_html( $check['site_host'] ); ?></span>
					<?php endif; ?>
				</p>
				<?php self::badge( $status[0], $status[1] ); ?>
			</div>
			<p class="agentrypoint-muted">
				<?php
				printf(
					/* translators: %s: a date and a time. */
					esc_html__( 'Started on %s.', 'agentrypoint' ),
					esc_html( self::when( isset( $check['started'] ) ? $check['started'] : 0 ) )
				);
				if ( isset( $check['trigger'] ) && 'update' === $check['trigger'] ) {
					echo ' ' . esc_html__( 'Started after an update.', 'agentrypoint' );
				}
				if ( $active && ! empty( $check['total_runs'] ) ) {
					echo ' ';
					printf(
						/* translators: 1: how many runs have ended. 2: how many runs the check has. */
						esc_html__( '%1$d of %2$d runs have ended.', 'agentrypoint' ),
						(int) $check['completed_runs'] + (int) $check['not_completed_runs'],
						(int) $check['total_runs']
					);
				}
				?>
			</p>
			<p class="agentrypoint-count agentrypoint-count--small">
				<?php
				echo esc_html( self::runs_passed( isset( $check['passed_runs'] ) ? (int) $check['passed_runs'] : 0, isset( $check['completed_runs'] ) ? (int) $check['completed_runs'] : 0, $active ) );
				?>
			</p>
			<?php if ( '' !== $not ) : ?>
				<p class="agentrypoint-muted"><?php echo esc_html( $not ); ?>. <?php esc_html_e( 'A run that did not complete ended without a verdict, and is not counted as passed or failed.', 'agentrypoint' ); ?></p>
			<?php endif; ?>

			<?php if ( count( $agents ) > 0 ) : ?>
				<h3 class="agentrypoint-subheading"><?php esc_html_e( 'By agent', 'agentrypoint' ); ?></h3>
				<ul class="agentrypoint-agents">
					<?php foreach ( $agents as $agent ) : ?>
						<li>
							<span class="agentrypoint-agents__name">
								<strong><?php echo esc_html( '' !== $agent['label'] ? $agent['label'] : __( 'An agent', 'agentrypoint' ) ); ?></strong>
								<?php if ( '' !== $agent['model'] ) : ?>
									<span class="agentrypoint-muted"><?php echo esc_html( $agent['model'] ); ?></span>
								<?php endif; ?>
							</span>
							<span class="agentrypoint-agents__count">
								<?php
								echo esc_html( self::runs_passed( (int) $agent['passed'], (int) $agent['total'], $active ) );
								$agent_not = self::runs_not_completed( (int) $agent['not_completed'] );
								if ( '' !== $agent_not ) {
									echo '<span class="agentrypoint-muted"> ' . esc_html( $agent_not ) . '</span>';
								}
								?>
							</span>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>

			<?php if ( count( $failed ) > 0 ) : ?>
				<h3 class="agentrypoint-subheading"><?php esc_html_e( 'Runs that failed', 'agentrypoint' ); ?></h3>
				<ul class="agentrypoint-failed">
					<?php foreach ( $failed as $run ) : ?>
						<li>
							<strong><?php echo esc_html( self::cause_label( $run['cause'] ) ); ?></strong>
							<?php if ( '' !== $run['agent'] ) : ?>
								<span class="agentrypoint-muted"><?php echo esc_html( $run['agent'] ); ?></span>
							<?php endif; ?>
							<?php if ( '' !== $run['cause_reason'] ) : ?>
								<span class="agentrypoint-failed__reason"><?php echo esc_html( $run['cause_reason'] ); ?></span>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>

			<?php if ( ! empty( $check['url'] ) && AgentryPoint_Service::is_service_url( $check['url'] ) ) : ?>
				<p class="agentrypoint-check__link">
					<?php self::outside_link( $check['url'], __( 'Open the full result', 'agentrypoint' ), 'button' ); ?>
					<span class="agentrypoint-muted"><?php esc_html_e( 'It opens in the dashboard, and needs you to be signed in as a member of the workspace.', 'agentrypoint' ); ?></span>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * The one card about plans. Shown at the foot of the Agent tests tab, or under the service's
	 * message when it refused because of the plan or its allowance. Every sentence in it is one the
	 * pricing page of the website says, word for word; it states no price.
	 *
	 * @param bool $refused Whether the service has just refused for the plan or its allowance.
	 */
	private static function render_upgrade_card( $refused ) {
		?>
		<section class="agentrypoint-card agentrypoint-card--plans" id="agentrypoint-plans" aria-labelledby="agentrypoint-plans-heading">
			<div class="agentrypoint-card__head">
				<h2 id="agentrypoint-plans-heading"><?php esc_html_e( 'Plans and prices', 'agentrypoint' ); ?></h2>
				<p class="agentrypoint-card__about"><?php esc_html_e( 'Start free, and choose a paid plan in the dashboard when you need one.', 'agentrypoint' ); ?></p>
			</div>
			<?php if ( $refused ) : ?>
				<p><?php esc_html_e( 'The check was not started, for the reason given above.', 'agentrypoint' ); ?></p>
			<?php endif; ?>
			<dl class="agentrypoint-plans">
				<div><dt><?php esc_html_e( 'Free', 'agentrypoint' ); ?></dt><dd><?php esc_html_e( '5 runs a month', 'agentrypoint' ); ?></dd></div>
				<div><dt><?php esc_html_e( 'Pro', 'agentrypoint' ); ?></dt><dd><?php esc_html_e( '750 runs a month', 'agentrypoint' ); ?></dd></div>
				<div><dt><?php esc_html_e( 'Agency', 'agentrypoint' ); ?></dt><dd><?php esc_html_e( '6,000 runs a month', 'agentrypoint' ); ?></dd></div>
			</dl>
			<p class="agentrypoint-muted"><?php esc_html_e( 'By default a journey runs five times for each agent, and the result is how many of those runs passed.', 'agentrypoint' ); ?> <?php esc_html_e( 'Choose a paid plan in the dashboard after you sign up, in Settings, under Plan and usage. You pay by card through Stripe, and you can cancel at any time.', 'agentrypoint' ); ?></p>
			<p><?php self::outside_link( self::SITE . '/pricing/', __( 'See plans', 'agentrypoint' ), 'button' ); ?></p>
		</section>
		<?php
	}
}
