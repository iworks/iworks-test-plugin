<?php
/**
 * iWorks Test Plugin
 *
 * @package           iworks-test-plugin
 * @author            iWorks
 * @copyright         2026 iWorks
 * @license           GPL-2.0-or-later
 *
 * @wordpress-plugin
 * Plugin Name:       iWorks Test Plugin
 * Plugin URI:        https://example.com/iworks-test-plugin
 * Description:       Shows a message on the admin dashboard with the plugin name and version.
 * Version:           1.0.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            iWorks
 * Text Domain:       iworks-test-plugin
 * Domain Path:       /languages
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 */

defined( 'ABSPATH' ) || exit;

define( 'IWORKS_TEST_PLUGIN_VERSION', '1.0.0' );

/**
 * Load the plugin modules on plugins_loaded.
 *
 * Real logic hooks here, not at file scope, so WordPress is fully loaded.
 *
 * @return void
 * @since 1.0.0
 */
function iworks_test_plugin_init() {
	load_plugin_textdomain(
		'iworks-test-plugin',
		false,
		dirname( plugin_basename( __FILE__ ) ) . '/languages'
	);

	require_once __DIR__ . '/inc/admin.php';
	iworks_test_plugin_admin_init();

	// Vendor: iWorks License Gate client.
	require_once __DIR__ . '/vendor/iworks-license-gate-client/class-iworks-license-gate-client.php';

	iworks_license_gate_client::get_instance(
		array(
			'slug'       => 'iworks-test-plugin',
			'version'    => IWORKS_TEST_PLUGIN_VERSION,
			'update_url' => 'https://premium.iworks.pl',
		)
	);
}
add_action( 'plugins_loaded', 'iworks_test_plugin_init' );

/**
 * Load the vendored License Gate client text domain.
 *
 * The client registers no translations itself; the host plugin loads them.
 *
 * @return void
 * @since 1.0.0
 */
function iworks_test_plugin_load_client_textdomain() {
	load_plugin_textdomain( 'iworks-license-gate-client', false, dirname( plugin_basename( __FILE__ ) ) . '/vendor/iworks-license-gate-client/languages' );
}
add_action( 'init', 'iworks_test_plugin_load_client_textdomain' );
