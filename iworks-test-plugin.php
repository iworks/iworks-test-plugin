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
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 */

defined( 'ABSPATH' ) || exit;

define( 'IWORKS_TEST_PLUGIN_VERSION', '1.0.0' );

/**
 * License server URL. Development default — the release build replaces
 * it with the production URL.
 */
define( 'IWORKS_TEST_PLUGIN_UPDATE_URL', 'https://wordpress.test/' );

/**
 * Load the plugin modules on plugins_loaded.
 *
 * Real logic hooks here, not at file scope, so WordPress is fully loaded.
 *
 * @return void
 * @since 1.0.0
 */
function iworks_test_plugin_init() {
	/**
	 * iWorks License Gate client (optional, pro marker).
	 */
	if ( ! class_exists( 'iworks_license_gate_client' ) ) {
		$iworks_test_plugin_license_gate_client = __DIR__ . '/inc/class-iworks-license-gate-client.php';
		if ( file_exists( $iworks_test_plugin_license_gate_client ) ) {
			require_once $iworks_test_plugin_license_gate_client;
		}
		unset( $iworks_test_plugin_license_gate_client );
	}

	/**
	 * iWorks License Gate client (pro builds only).
	 */
	if ( class_exists( 'iworks_license_gate_client' ) ) {
		$iworks_test_plugin_license_gate_client = iworks_license_gate_client::get_instance(
			array(
				'slug'       => 'iworks-test-plugin',
				'version'    => IWORKS_TEST_PLUGIN_VERSION,
				'update_url' => IWORKS_TEST_PLUGIN_UPDATE_URL,
			)
		);
		add_filter(
			'iworks/license-gate/licenses',
			function ( $rows ) use ( $iworks_test_plugin_license_gate_client ) {
				$rows[] = array(
					'name'    => __( 'iWorks Test Plugin', 'iworks-test-plugin' ),
					'slug'    => 'iworks-test-plugin',
					'version' => IWORKS_TEST_PLUGIN_VERSION,
					'key'     => $iworks_test_plugin_license_gate_client->get_license_key(),
				);
				return $rows;
			}
		);
	}
}
add_action( 'plugins_loaded', 'iworks_test_plugin_init' );
