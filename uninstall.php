<?php
/**
 * Removes the plugin's own settings only. Addresses saved on orders and customers
 * are never removed: other plugins, exports and a later reinstall still use them.
 */
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'h6eer_options' );
