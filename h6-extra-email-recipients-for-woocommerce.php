<?php
/**
 * Plugin Name: H6 Extra Email Recipients for WooCommerce
 * Description: Let customers add extra email addresses to their orders, choose which emails go to them, send each team only the orders that matter to them, and change the addresses after the order.
 * Author: Hut Six Digital
 * Author URI: https://hutsixdigital.co.uk/plugins
 * Version: 1.0.0
 * Text Domain: h6-extra-email-recipients-for-woocommerce
 * Domain Path: /languages
 * Requires PHP: 7.4
 * Requires at least: 6.0
 * Requires Plugins: woocommerce
 * WC requires at least: 8.0
 * WC tested up to: 11.2
 * License: GPLv2 or later
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

if ( ! defined( 'H6EER_VERSION' ) ) { define( 'H6EER_VERSION', '1.0.0' ); }
define( 'H6EER_PLUGIN_FILE', __FILE__ );
define( 'H6EER_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'H6EER_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

register_activation_hook( __FILE__, function() {
	if ( ! class_exists( 'WooCommerce' ) ) {
		deactivate_plugins( plugin_basename( __FILE__ ) );
		wp_die( esc_html__( 'H6 Extra Email Recipients for WooCommerce requires WooCommerce to be active.', 'h6-extra-email-recipients-for-woocommerce' ) );
	}
} );

add_action( 'before_woocommerce_init', function() {
	if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
	}
} );

$h6eer_includes = [
	// Settings and the addresses everything else reads and writes.
	'class-h6eer-settings.php',
	'class-h6eer-addresses.php',
	// Collecting the addresses.
	'class-h6eer-customer.php',
	// Who each email goes to.
	'class-h6eer-rules.php',
	'class-h6eer-emails.php',
	// After the order.
	'class-h6eer-order-edit.php',
	'class-h6eer-orders-list.php',
	// Checking and moving over.
	'class-h6eer-tester.php',
	'class-h6eer-admin.php',
];
foreach ( $h6eer_includes as $h6eer_file ) {
	require_once H6EER_PLUGIN_DIR . 'includes/' . $h6eer_file;
}
unset( $h6eer_includes, $h6eer_file );

add_action( 'plugins_loaded', function() {
	if ( ! class_exists( 'WooCommerce' ) ) {
		add_action( 'admin_notices', function() {
			if ( current_user_can( 'activate_plugins' ) ) {
				echo '<div class="notice notice-error"><p>' . esc_html__( 'H6 Extra Email Recipients for WooCommerce requires WooCommerce to be active.', 'h6-extra-email-recipients-for-woocommerce' ) . '</p></div>';
			}
		} );
		return;
	}

	H6EER_Customer::init();
	H6EER_Emails::init();
	H6EER_Order_Edit::init();
	H6EER_Orders_List::init();

	if ( is_admin() ) {
		H6EER_Admin::init();
		H6EER_Tester::init();
	}

	do_action( 'h6eer_initialised' );
}, 20 );

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once H6EER_PLUGIN_DIR . 'includes/class-h6eer-cli.php';
	WP_CLI::add_command( 'h6eer', 'H6EER_CLI' );
}

add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), function( $links ) {
	$url = admin_url( 'admin.php?page=h6-extra-email-recipients' );
	array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'h6-extra-email-recipients-for-woocommerce' ) . '</a>' );
	return $links;
} );
