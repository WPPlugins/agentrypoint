<?php
/**
 * Plugin Name:       AgentryPoint
 * Plugin URI:        https://agentrypoint.com/woocommerce/
 * Description:       AI agent readiness for WooCommerce: checks what AI shopping agents need from this store, tests it from outside for free, and runs agent tests with a free AgentryPoint account.
 * Version:           1.1.0
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            AgentryPoint
 * Author URI:        https://agentrypoint.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       agentrypoint
 * Domain Path:       /languages
 *
 * @package AgentryPoint
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'AGENTRYPOINT_VERSION', '1.1.0' );
define( 'AGENTRYPOINT_FILE', __FILE__ );
define( 'AGENTRYPOINT_DIR', plugin_dir_path( __FILE__ ) );

/*
 * The address of the AgentryPoint service. It is not a setting: a developer may define it in
 * wp-config.php to test against another address. An address that is not https is refused unless
 * its host is localhost or 127.0.0.1 (AgentryPoint_Service::base()).
 */
if ( ! defined( 'AGENTRYPOINT_APP_URL' ) ) {
	define( 'AGENTRYPOINT_APP_URL', 'https://app.agentrypoint.com' );
}

require_once AGENTRYPOINT_DIR . 'includes/class-agentrypoint-robots.php';
require_once AGENTRYPOINT_DIR . 'includes/class-agentrypoint-json-ld.php';
require_once AGENTRYPOINT_DIR . 'includes/class-agentrypoint-readiness.php';
require_once AGENTRYPOINT_DIR . 'includes/class-agentrypoint-service.php';
require_once AGENTRYPOINT_DIR . 'includes/class-agentrypoint-auto-log.php';
require_once AGENTRYPOINT_DIR . 'includes/class-agentrypoint-tests.php';
require_once AGENTRYPOINT_DIR . 'includes/class-agentrypoint-outside.php';
require_once AGENTRYPOINT_DIR . 'includes/class-agentrypoint-admin.php';
require_once AGENTRYPOINT_DIR . 'includes/class-agentrypoint-widget.php';

AgentryPoint_Tests::init();
AgentryPoint_Outside::init();
AgentryPoint_Admin::init();
AgentryPoint_Widget::init();

register_deactivation_hook( __FILE__, array( 'AgentryPoint_Tests', 'on_deactivate' ) );

/**
 * Tell WooCommerce this plugin works with its order storage: it reads no orders and writes none.
 */
function agentrypoint_declare_woocommerce_compatibility() {
	if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
	}
}
add_action( 'before_woocommerce_init', 'agentrypoint_declare_woocommerce_compatibility' );
