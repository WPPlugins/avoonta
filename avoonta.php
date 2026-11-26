<?php
/**
 * Plugin Name:       Avoonta
 * Plugin URI:        https://avoonta.com/integrations
 * Description:       Your AI voice agent calls new form leads within seconds. Works with Contact Form 7, WPForms, Gravity Forms, Elementor Pro Forms, Ninja Forms, Fluent Forms and Formidable Forms. Leads are only sent when they ticked your consent box.
 * Version:           1.0.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Avoonta
 * Author URI:        https://avoonta.com
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       avoonta
 * Domain Path:       /languages
 *
 * @package Avoonta
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'AVOONTA_VERSION', '1.0.0' );
define( 'AVOONTA_FILE', __FILE__ );
define( 'AVOONTA_DIR', plugin_dir_path( __FILE__ ) );
define( 'AVOONTA_URL', plugin_dir_url( __FILE__ ) );

require_once AVOONTA_DIR . 'includes/class-avoonta-core.php';
require_once AVOONTA_DIR . 'includes/class-avoonta-settings.php';
require_once AVOONTA_DIR . 'includes/class-avoonta-api.php';
require_once AVOONTA_DIR . 'includes/class-avoonta-log.php';
require_once AVOONTA_DIR . 'includes/class-avoonta-queue.php';
require_once AVOONTA_DIR . 'includes/class-avoonta-capture.php';
require_once AVOONTA_DIR . 'includes/integrations/class-avoonta-integration.php';
require_once AVOONTA_DIR . 'includes/integrations/class-avoonta-integration-cf7.php';
require_once AVOONTA_DIR . 'includes/integrations/class-avoonta-integration-wpforms.php';
require_once AVOONTA_DIR . 'includes/integrations/class-avoonta-integration-gravity.php';
require_once AVOONTA_DIR . 'includes/integrations/class-avoonta-integration-elementor.php';
require_once AVOONTA_DIR . 'includes/integrations/class-avoonta-integration-ninja.php';
require_once AVOONTA_DIR . 'includes/integrations/class-avoonta-integration-fluent.php';
require_once AVOONTA_DIR . 'includes/integrations/class-avoonta-integration-formidable.php';

if ( is_admin() ) {
	require_once AVOONTA_DIR . 'includes/class-avoonta-admin.php';
}

/**
 * Every supported form plugin, keyed by integration id.
 *
 * @return Avoonta_Integration[]
 */
function avoonta_integrations() {
	static $list = null;
	if ( null === $list ) {
		$list = array();
		$all  = array(
			new Avoonta_Integration_CF7(),
			new Avoonta_Integration_WPForms(),
			new Avoonta_Integration_Gravity(),
			new Avoonta_Integration_Elementor(),
			new Avoonta_Integration_Ninja(),
			new Avoonta_Integration_Fluent(),
			new Avoonta_Integration_Formidable(),
		);
		foreach ( $all as $integration ) {
			$list[ $integration->id() ] = $integration;
		}
	}
	return $list;
}

/**
 * Hooks into every form plugin that is active. Runs after all plugins load.
 */
function avoonta_boot() {
	Avoonta_Log::maybe_install();
	Avoonta_Queue::register();
	foreach ( avoonta_integrations() as $integration ) {
		if ( $integration->is_available() ) {
			$integration->register();
		}
	}
	if ( is_admin() ) {
		Avoonta_Admin::register();
	}
}
add_action( 'plugins_loaded', 'avoonta_boot', 20 );

/**
 * Activation: create the log table.
 */
function avoonta_activate() {
	Avoonta_Log::install();
}
register_activation_hook( __FILE__, 'avoonta_activate' );

/**
 * Deactivation: stop pending sends. Settings and the log stay until uninstall.
 */
function avoonta_deactivate() {
	Avoonta_Queue::unschedule_all();
}
register_deactivation_hook( __FILE__, 'avoonta_deactivate' );
