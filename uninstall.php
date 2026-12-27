<?php
/**
 * Runs when the plugin is deleted: removes every option, transient and scheduled event it made.
 *
 * @package AgentryPoint
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Remove what the plugin stored on the current site.
 */
function agentrypoint_uninstall_site() {
	$options = array(
		'agentrypoint_readiness',
		'agentrypoint_verification_token',
		'agentrypoint_api_key',
		'agentrypoint_settings',
		'agentrypoint_journeys',
		'agentrypoint_checks',
		'agentrypoint_auto_log',
		'agentrypoint_outside_access',
		'agentrypoint_free_test',
	);
	foreach ( $options as $option ) {
		delete_option( $option );
	}
	delete_transient( 'agentrypoint_flash' );
	delete_transient( 'agentrypoint_auto_lock' );
	delete_transient( 'agentrypoint_proof' );
	wp_clear_scheduled_hook( 'agentrypoint_auto_check' );
}

/**
 * Remove what the plugin stored, on every site of a network.
 */
function agentrypoint_uninstall() {
	if ( is_multisite() ) {
		$sites = get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		);
		foreach ( $sites as $site_id ) {
			switch_to_blog( (int) $site_id );
			agentrypoint_uninstall_site();
			restore_current_blog();
		}
		return;
	}
	agentrypoint_uninstall_site();
}

agentrypoint_uninstall();
