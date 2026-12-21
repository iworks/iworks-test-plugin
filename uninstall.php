<?php
/**
 * Uninstall handler - the only place where plugin data is deleted.
 *
 * @package iworks-test-plugin
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'iwl_iworks-test-plugin' );
