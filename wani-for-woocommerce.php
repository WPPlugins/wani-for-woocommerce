<?php
/**
 * Plugin Name:       Wani for WooCommerce
 * Description:       Connect your WooCommerce store to Wani in one step: WhatsApp order confirmations, shipping updates, abandoned cart recovery, coupons and product sync for the AI sales agent.
 * Version:           1.0.5
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * WC requires at least: 7.8
 * Author:            Wani
 * Author URI:        https://aiwni.com
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       wani-for-woocommerce
 *
 * @package WaniForWooCommerce
 */

defined( 'ABSPATH' ) || exit;

define( 'WANI_WC_VERSION', '1.0.5' );
define( 'WANI_WC_DB_VERSION', '1' );
define( 'WANI_WC_FILE', __FILE__ );
define( 'WANI_WC_DIR', plugin_dir_path( __FILE__ ) );
define( 'WANI_WC_URL', plugin_dir_url( __FILE__ ) );

$wani_wc_parts = array( 'util', 'settings', 'db', 'client', 'queue', 'connection', 'orders', 'coupons', 'products', 'cart', 'admin', 'plugin' );
foreach ( $wani_wc_parts as $wani_wc_part ) {
	require_once WANI_WC_DIR . 'includes/class-wani-' . $wani_wc_part . '.php';
}
unset( $wani_wc_parts, $wani_wc_part );

// Declare compatibility with High-Performance Order Storage and the Cart/Checkout blocks.
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', WANI_WC_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', WANI_WC_FILE, true );
		}
	}
);

register_activation_hook( __FILE__, array( 'Wani_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Wani_Plugin', 'deactivate' ) );

// WooCommerce is loaded after us alphabetically, so wait until every plugin file is included.
add_action( 'plugins_loaded', array( 'Wani_Plugin', 'boot' ), 20 );
