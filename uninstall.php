<?php
/**
 * Runs when the plugin is deleted from the Plugins screen.
 *
 * @package WaniForWooCommerce
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

foreach ( array( 'wani_wc_settings', 'wani_wc_connection', 'wani_wc_health', 'wani_wc_db_version', 'wani_wc_products_sync' ) as $wani_option ) {
	delete_option( $wani_option );
}

wp_clear_scheduled_hook( 'wani_heartbeat' );
wp_clear_scheduled_hook( 'wani_housekeeping' );

foreach ( array( 'wani_outbox', 'wani_carts' ) as $wani_table ) {
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . $wani_table ) ); // phpcs:ignore WordPress.DB
}
