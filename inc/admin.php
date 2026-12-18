<?php
/**
 * Admin dashboard notice showing the plugin name and version.
 *
 * @package iworks-test-plugin
 */

defined( 'ABSPATH' ) || exit;

/**
 * Register the admin hooks for the dashboard message.
 *
 * @return void
 * @since 1.0.0
 */
function iworks_test_plugin_admin_init() {
	add_action( 'admin_notices', 'iworks_test_plugin_admin_notice' );
}

/**
 * Render the dashboard message with the plugin name and version.
 *
 * @return void
 * @since 1.0.0
 */
function iworks_test_plugin_admin_notice() {
	printf(
		'<div class="notice notice-info is-dismissible"><p>%s</p></div>',
		esc_html(
			sprintf(
				/* translators: 1: plugin name, 2: plugin version. */
				__( '%1$s — version %2$s', 'iworks-test-plugin' ),
				__( 'iWorks Test Plugin', 'iworks-test-plugin' ),
				IWORKS_TEST_PLUGIN_VERSION
			)
		)
	);
}
