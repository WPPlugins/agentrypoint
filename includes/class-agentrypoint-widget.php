<?php
/**
 * The widget on the admin home screen: the last readiness count and the last check, in two lines,
 * and how often the store has been re-tested after updates this month, once it has been.
 *
 * It reads what the plugin has stored and sends nothing anywhere.
 *
 * @package AgentryPoint
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The dashboard widget.
 */
class AgentryPoint_Widget {

	/**
	 * Hook into WordPress.
	 */
	public static function init() {
		add_action( 'wp_dashboard_setup', array( __CLASS__, 'register' ) );
	}

	/**
	 * Add the widget, for those who can use the plugin's screen.
	 */
	public static function register() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		wp_add_dashboard_widget( 'agentrypoint_dashboard', __( 'AgentryPoint: AI agent readiness', 'agentrypoint' ), array( __CLASS__, 'render' ) );
	}

	/**
	 * The widget's content.
	 */
	public static function render() {
		$facts    = AgentryPoint_Readiness::get();
		$checks   = AgentryPoint_Tests::checks();
		$retested = AgentryPoint_Auto_Log::counts( AgentryPoint_Tests::auto_log(), AgentryPoint_Tests::auto_month() );
		?>
		<div class="agentrypoint-widget">
			<div class="agentrypoint-widget__row">
				<h3><?php esc_html_e( 'Readiness', 'agentrypoint' ); ?></h3>
				<?php if ( null === $facts ) : ?>
					<p><?php esc_html_e( 'The store has not been checked yet.', 'agentrypoint' ); ?></p>
				<?php else : ?>
					<p class="agentrypoint-count agentrypoint-count--small"><?php echo esc_html( AgentryPoint_Readiness::headline( $facts ) ); ?></p>
					<p class="agentrypoint-muted">
						<?php
						printf(
							/* translators: %s: a date and a time. */
							esc_html__( 'Checked on %s.', 'agentrypoint' ),
							esc_html( AgentryPoint_Admin::when( $facts['time'] ) )
						);
						?>
					</p>
				<?php endif; ?>
				<p><a href="<?php echo esc_url( AgentryPoint_Admin::url( 'readiness' ) ); ?>"><?php echo null === $facts ? esc_html__( 'Check this store', 'agentrypoint' ) : esc_html__( 'See the findings', 'agentrypoint' ); ?></a></p>
			</div>
			<div class="agentrypoint-widget__row">
				<h3><?php esc_html_e( 'Last agent test', 'agentrypoint' ); ?></h3>
				<?php if ( 0 === count( $checks ) ) : ?>
					<p><?php esc_html_e( 'No check has been started from this site.', 'agentrypoint' ); ?></p>
				<?php else : ?>
					<p><?php echo esc_html( AgentryPoint_Admin::check_summary( $checks[0] ) ); ?></p>
					<p class="agentrypoint-muted">
						<?php
						printf(
							/* translators: %s: a date and a time. */
							esc_html__( 'Started on %s.', 'agentrypoint' ),
							esc_html( AgentryPoint_Admin::when( isset( $checks[0]['started'] ) ? $checks[0]['started'] : 0 ) )
						);
						?>
					</p>
				<?php endif; ?>
				<?php if ( $retested['started'] > 0 ) : ?>
					<p class="agentrypoint-muted">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %d: how many times. */
								_n( 'Re-tested after updates %d time so far this month.', 'Re-tested after updates %d times so far this month.', $retested['started'], 'agentrypoint' ),
								$retested['started']
							)
						);
						?>
					</p>
				<?php endif; ?>
				<p><a href="<?php echo esc_url( AgentryPoint_Admin::url( 'tests' ) ); ?>"><?php echo 0 === count( $checks ) ? esc_html__( 'Set up agent tests', 'agentrypoint' ) : esc_html__( 'Open agent tests', 'agentrypoint' ); ?></a></p>
			</div>
		</div>
		<?php
	}
}
