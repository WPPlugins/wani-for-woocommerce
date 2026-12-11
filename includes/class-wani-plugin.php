<?php
/**
 * Wires everything together.
 *
 * @package WaniForWooCommerce
 */

defined( 'ABSPATH' ) || exit;

final class Wani_Plugin {

	/**
	 * plugins_loaded callback.
	 */
	public static function boot() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action( 'admin_notices', array( __CLASS__, 'missing_woocommerce_notice' ) );
			return;
		}

		Wani_DB::maybe_upgrade();

		Wani_Queue::init();
		Wani_Connection::init();
		Wani_Orders::init();
		Wani_Coupons::init();
		Wani_Products::init();
		Wani_Cart::init();
		Wani_Admin::init();

		self::ensure_cron();
	}

	/**
	 * Admin notice when WooCommerce is not active.
	 */
	public static function missing_woocommerce_notice() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		echo '<div class="notice notice-error"><p>' . esc_html__( 'Wani for WooCommerce needs WooCommerce to be installed and active.', 'wani-for-woocommerce' ) . '</p></div>';
	}

	/**
	 * Activation: create tables and schedule recurring jobs.
	 */
	public static function activate() {
		Wani_DB::install();
		self::ensure_cron();
	}

	/**
	 * Deactivation: stop recurring jobs (data is kept until uninstall).
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( Wani_Connection::CRON_HEARTBEAT );
		wp_clear_scheduled_hook( 'wani_housekeeping' );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), Wani_Queue::GROUP );
		}
	}

	/**
	 * Make sure the recurring jobs exist.
	 */
	public static function ensure_cron() {
		if ( ! wp_next_scheduled( Wani_Connection::CRON_HEARTBEAT ) ) {
			wp_schedule_event( time() + 300, 'twicedaily', Wani_Connection::CRON_HEARTBEAT );
		}
		if ( ! wp_next_scheduled( 'wani_housekeeping' ) ) {
			wp_schedule_event( time() + 600, 'hourly', 'wani_housekeeping' );
		}
	}
}
