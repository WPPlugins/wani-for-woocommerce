<?php
/**
 * Pairing with a Wani account, heartbeat and disconnect.
 *
 * Flow: the merchant generates a one-time connection code in the Wani
 * dashboard and pastes it here. We exchange it for a store id + shared
 * secret that signs every later request. No WooCommerce REST keys and no
 * manual webhooks are needed.
 *
 * @package WaniForWooCommerce
 */

defined( 'ABSPATH' ) || exit;

final class Wani_Connection {

	const CRON_HEARTBEAT = 'wani_heartbeat';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( self::CRON_HEARTBEAT, array( __CLASS__, 'heartbeat' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	/**
	 * Route Wani calls to send a command ("resync_products", "cancel_order").
	 * Authenticated with the same HMAC secret as everything else.
	 */
	public static function register_routes() {
		register_rest_route(
			'wani/v1',
			'/command',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'rest_command' ),
				'permission_callback' => array( __CLASS__, 'verify_request' ),
			)
		);
	}

	/**
	 * Permission check for the command route: only a request signed with the
	 * shared secret (HMAC, recent timestamp) is allowed through.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public static function verify_request( WP_REST_Request $request ) {
		$forbidden  = new WP_Error( 'wani_forbidden', 'Forbidden.', array( 'status' => 403 ) );
		$connection = Wani_Settings::connection();
		if ( empty( $connection['secret'] ) ) {
			return $forbidden;
		}

		$timestamp = (string) $request->get_header( 'x-wani-timestamp' );
		$signature = (string) $request->get_header( 'x-wani-signature' );
		$body      = (string) $request->get_body();

		$fresh    = ctype_digit( $timestamp ) && abs( time() - (int) $timestamp ) <= 300;
		$expected = Wani_Client::signature( (string) $connection['secret'], $timestamp, $body );
		if ( ! $fresh || '' === $signature || ! hash_equals( $expected, $signature ) ) {
			return $forbidden;
		}

		// Each signed command is accepted once: a captured request cannot be replayed inside the time window.
		$replay_key = 'wani_cmd_' . md5( $signature );
		if ( false !== get_transient( $replay_key ) ) {
			return $forbidden;
		}
		set_transient( $replay_key, 1, 15 * MINUTE_IN_SECONDS );

		return true;
	}

	/**
	 * Run a command from Wani (the request was already verified).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function rest_command( WP_REST_Request $request ) {
		$body    = (string) $request->get_body();
		$data    = json_decode( $body, true );
		$command = ( is_array( $data ) && isset( $data['command'] ) ) ? (string) $data['command'] : '';

		if ( 'resync_products' === $command && Wani_Settings::feature( 'products' ) ) {
			Wani_Products::start_full_sync();
			return new WP_REST_Response( array( 'ok' => true ), 200 );
		}

		if ( 'cancel_order' === $command ) {
			$params = ( is_array( $data ) && isset( $data['params'] ) && is_array( $data['params'] ) ) ? $data['params'] : array();
			$result = Wani_Orders::cancel_from_wani(
				isset( $params['order_id'] ) ? absint( $params['order_id'] ) : 0,
				isset( $params['phone'] ) ? sanitize_text_field( (string) $params['phone'] ) : ''
			);
			return new WP_REST_Response( array( 'ok' => true, 'result' => $result ), 200 );
		}

		return new WP_REST_Response( array( 'ok' => false, 'error' => 'unknown_command' ), 400 );
	}

	/**
	 * Facts about this site that Wani shows in its dashboard and uses for support.
	 *
	 * @return array
	 */
	public static function site_info() {
		global $wp_version;

		$uses_blocks = false;
		$checkout_id = function_exists( 'wc_get_page_id' ) ? (int) wc_get_page_id( 'checkout' ) : 0;
		if ( $checkout_id > 0 ) {
			$page        = get_post( $checkout_id );
			$uses_blocks = ( $page && has_block( 'woocommerce/checkout', $page ) );
		}

		$hpos = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();

		$country = '';
		if ( function_exists( 'wc_get_base_location' ) ) {
			$base    = wc_get_base_location();
			$country = isset( $base['country'] ) ? (string) $base['country'] : '';
		}

		return array(
			'site_url'       => home_url(),
			'site_name'      => get_bloginfo( 'name' ),
			'wp_version'     => (string) $wp_version,
			'wc_version'     => defined( 'WC_VERSION' ) ? WC_VERSION : '',
			'plugin_version' => WANI_WC_VERSION,
			'php_version'    => PHP_VERSION,
			'currency'       => get_woocommerce_currency(),
			'country'        => $country,
			'timezone'       => wp_timezone_string(),
			'locale'         => get_locale(),
			'hpos'           => (bool) $hpos,
			'checkout'       => $uses_blocks ? 'blocks' : 'classic',
		);
	}

	/**
	 * Exchange a one-time connection code for credentials.
	 *
	 * @param string $code Code copied from the Wani dashboard.
	 * @return true|WP_Error
	 */
	public static function connect( $code ) {
		$code = trim( (string) $code );
		if ( strlen( $code ) < 8 || strlen( $code ) > 200 || ! preg_match( '/^[A-Za-z0-9_.\-]+$/', $code ) ) {
			return new WP_Error( 'wani_bad_code', __( 'The connection code looks invalid. Copy it again from your Wani dashboard.', 'wani-for-woocommerce' ) );
		}

		$payload         = self::site_info();
		$payload['code'] = $code;

		$result = Wani_Client::post( 'connect', $payload, false, 30 );
		if ( ! $result['ok'] ) {
			$message = $result['error'] ? $result['error'] : __( 'Could not reach Wani. Please try again.', 'wani-for-woocommerce' );
			return new WP_Error( 'wani_connect_failed', $message );
		}

		$data = $result['data'];
		if ( ! is_array( $data ) || empty( $data['store_id'] ) || empty( $data['secret'] ) ) {
			return new WP_Error( 'wani_bad_response', __( 'Wani returned an unexpected response.', 'wani-for-woocommerce' ) );
		}

		Wani_Settings::save_connection(
			array(
				'store_id'     => sanitize_text_field( (string) $data['store_id'] ),
				'secret'       => (string) $data['secret'],
				'store_name'   => sanitize_text_field( isset( $data['store_name'] ) ? (string) $data['store_name'] : get_bloginfo( 'name' ) ),
				'connected_at' => time(),
			)
		);
		Wani_Settings::set_health( 'ok' );

		if ( Wani_Settings::feature( 'products' ) ) {
			Wani_Products::start_full_sync();
		}
		return true;
	}

	/**
	 * Tell Wani we are leaving (best effort) and forget the credentials.
	 */
	public static function disconnect() {
		if ( Wani_Settings::is_connected() ) {
			Wani_Client::post( 'disconnect', array( 'site_url' => home_url() ), true, 10 );
		}
		self::local_disconnect();
	}

	/**
	 * Forget credentials and cancel pending work, without calling Wani.
	 */
	public static function local_disconnect() {
		Wani_Settings::clear_connection();
		Wani_Queue::purge();
		Wani_Products::cancel();
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), Wani_Queue::GROUP );
		}
	}

	/**
	 * Periodic check-in. Wani may answer with actions to run (e.g. re-sync products).
	 *
	 * @return array Same shape as Wani_Client::post().
	 */
	public static function heartbeat() {
		if ( ! Wani_Settings::is_connected() ) {
			return array(
				'ok'        => false,
				'code'      => 0,
				'data'      => null,
				'error'     => 'Not connected.',
				'retryable' => false,
			);
		}

		$payload             = self::site_info();
		$payload['queue']    = Wani_Queue::stats();
		$payload['features'] = array(
			'orders'   => Wani_Settings::feature( 'orders' ),
			'coupons'  => Wani_Settings::feature( 'coupons' ),
			'products' => Wani_Settings::feature( 'products' ),
			'carts'    => Wani_Settings::feature( 'carts' ),
			'cancel'   => Wani_Settings::feature( 'cancel' ),
		);

		$result = Wani_Client::post( 'heartbeat', $payload, true, 20 );

		if ( $result['ok'] && is_array( $result['data'] ) && ! empty( $result['data']['actions'] ) && is_array( $result['data']['actions'] ) ) {
			if ( in_array( 'resync_products', $result['data']['actions'], true ) && Wani_Settings::feature( 'products' ) ) {
				Wani_Products::start_full_sync();
			}
		}
		return $result;
	}
}
