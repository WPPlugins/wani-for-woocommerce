<?php
/**
 * Plugin settings, connection credentials and health state.
 *
 * @package WaniForWooCommerce
 */

defined( 'ABSPATH' ) || exit;

final class Wani_Settings {

	const OPTION     = 'wani_wc_settings';
	const CONNECTION = 'wani_wc_connection';
	const HEALTH     = 'wani_wc_health';

	/**
	 * Default values.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'feature_orders'   => 1,
			'feature_coupons'  => 1,
			'feature_products' => 1,
			'feature_carts'    => 1,
			// Let Wani cancel an order when the customer taps "Cancel" in the WhatsApp confirmation.
			'feature_cancel'   => 1,
			// Statuses that make an order "confirmed" (first time only => order.created).
			'confirm_statuses' => array( 'processing', 'on-hold', 'completed' ),
			// Statuses that mean "shipped" (drives the shipping WhatsApp message).
			'shipped_statuses' => array( 'completed' ),
			'cart_notice'      => '',
			'recovery_ttl'     => 30,
			// Seconds to wait so several cart changes are sent as one snapshot.
			'cart_delay'       => 45,
		);
	}

	/**
	 * All settings merged with defaults.
	 *
	 * @return array
	 */
	public static function all() {
		$saved = get_option( self::OPTION, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		return array_merge( self::defaults(), $saved );
	}

	/**
	 * Single setting.
	 *
	 * @param string $key     Key.
	 * @param mixed  $default Fallback.
	 * @return mixed
	 */
	public static function get( $key, $default = null ) {
		$all = self::all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : $default;
	}

	/**
	 * Whether a feature toggle is on.
	 *
	 * @param string $name orders|coupons|products|carts|cancel.
	 * @return bool
	 */
	public static function feature( $name ) {
		return (bool) self::get( 'feature_' . $name, 0 );
	}

	/**
	 * Merge and save settings.
	 *
	 * @param array $values New values.
	 */
	public static function update( array $values ) {
		update_option( self::OPTION, array_merge( self::all(), $values ), false );
	}

	/**
	 * Stored connection (store_id, secret, store_name, connected_at).
	 *
	 * @return array
	 */
	public static function connection() {
		$connection = get_option( self::CONNECTION, array() );
		return is_array( $connection ) ? $connection : array();
	}

	/**
	 * Whether this site is paired with a Wani account.
	 *
	 * @return bool
	 */
	public static function is_connected() {
		$connection = self::connection();
		return ! empty( $connection['store_id'] ) && ! empty( $connection['secret'] );
	}

	/**
	 * Save credentials (not autoloaded on purpose).
	 *
	 * @param array $connection Credentials.
	 */
	public static function save_connection( array $connection ) {
		update_option( self::CONNECTION, $connection, false );
	}

	/**
	 * Forget credentials and health state.
	 */
	public static function clear_connection() {
		delete_option( self::CONNECTION );
		delete_option( self::HEALTH );
	}

	/**
	 * Base URL of the Wani API. Override with the WANI_API_BASE constant
	 * (wp-config.php) or the wani_api_base filter for staging.
	 * Plain HTTP is only accepted for localhost / *.test / *.local hosts.
	 *
	 * @return string
	 */
	public static function api_base() {
		$default = 'https://aiwni.com';
		$base    = defined( 'WANI_API_BASE' ) ? (string) WANI_API_BASE : $default;
		$base    = untrailingslashit( esc_url_raw( (string) apply_filters( 'wani_api_base', $base ) ) );
		if ( '' === $base ) {
			return $default;
		}
		$parts  = wp_parse_url( $base );
		$scheme = isset( $parts['scheme'] ) ? $parts['scheme'] : '';
		$host   = isset( $parts['host'] ) ? $parts['host'] : '';
		if ( 'https' === $scheme ) {
			return $base;
		}
		$local = ( 'localhost' === $host || '127.0.0.1' === $host || preg_match( '/\.(test|local|localhost)$/', $host ) );
		return ( 'http' === $scheme && $local ) ? $base : $default;
	}

	/**
	 * Record the last known state of the link with Wani.
	 *
	 * @param string $state   ok|auth_error|disconnected|error.
	 * @param string $message Optional detail.
	 */
	public static function set_health( $state, $message = '' ) {
		update_option(
			self::HEALTH,
			array(
				'state'   => $state,
				'message' => substr( (string) $message, 0, 200 ),
				'time'    => time(),
			),
			false
		);
	}

	/**
	 * Last known health.
	 *
	 * @return array
	 */
	public static function health() {
		$health = get_option( self::HEALTH, array() );
		return is_array( $health ) ? $health : array();
	}
}
