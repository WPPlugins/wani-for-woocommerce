<?php
/**
 * HTTP client for the Wani plugin API. Every authenticated request is signed:
 *   X-Wani-Signature: sha256=HMAC_SHA256(secret, timestamp . "." . raw_body)
 *
 * @package WaniForWooCommerce
 */

defined( 'ABSPATH' ) || exit;

final class Wani_Client {

	/**
	 * Absolute URL of a plugin API endpoint.
	 *
	 * @param string $path Endpoint path, e.g. "events".
	 * @return string
	 */
	public static function endpoint( $path ) {
		return Wani_Settings::api_base() . '/api/woocommerce/plugin/' . ltrim( $path, '/' );
	}

	/**
	 * Signature header value.
	 *
	 * @param string $secret    Shared secret.
	 * @param string $timestamp Unix timestamp as a string.
	 * @param string $body      Raw JSON body.
	 * @return string
	 */
	public static function signature( $secret, $timestamp, $body ) {
		return 'sha256=' . hash_hmac( 'sha256', $timestamp . '.' . $body, $secret );
	}

	/**
	 * POST JSON to Wani.
	 *
	 * @param string       $path    Endpoint path.
	 * @param array|string $payload Array (encoded here) or an already encoded JSON string.
	 * @param bool         $signed  Sign the request with the shared secret.
	 * @param int          $timeout Seconds.
	 * @return array { ok:bool, code:int, data:array|null, error:string|null, retryable:bool }
	 */
	public static function post( $path, $payload, $signed = true, $timeout = 20 ) {
		$body = is_string( $payload ) ? $payload : wp_json_encode( $payload );
		if ( ! is_string( $body ) || '' === $body ) {
			return self::result( false, 0, null, 'Could not encode the request body.', false );
		}

		$headers = array(
			'Content-Type'          => 'application/json; charset=utf-8',
			'Accept'                => 'application/json',
			'X-Wani-Plugin-Version' => WANI_WC_VERSION,
			'User-Agent'            => 'WaniForWooCommerce/' . WANI_WC_VERSION . '; ' . home_url(),
		);

		if ( $signed ) {
			$connection = Wani_Settings::connection();
			if ( empty( $connection['store_id'] ) || empty( $connection['secret'] ) ) {
				return self::result( false, 0, null, 'Not connected.', false );
			}
			$timestamp                  = (string) time();
			$headers['X-Wani-Store']     = (string) $connection['store_id'];
			$headers['X-Wani-Timestamp'] = $timestamp;
			$headers['X-Wani-Signature'] = self::signature( (string) $connection['secret'], $timestamp, $body );
		}

		$response = wp_remote_post(
			self::endpoint( $path ),
			array(
				'timeout'     => (int) $timeout,
				'redirection' => 0,
				'headers'     => $headers,
				'body'        => $body,
			)
		);

		if ( is_wp_error( $response ) ) {
			return self::result( false, 0, null, $response->get_error_message(), true );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		$ok   = ( $code >= 200 && $code < 300 );

		if ( $ok ) {
			if ( $signed ) {
				Wani_Settings::set_health( 'ok' );
			}
			return self::result( true, $code, is_array( $data ) ? $data : array(), null, false );
		}

		$error = ( is_array( $data ) && ! empty( $data['error'] ) ) ? (string) $data['error'] : 'HTTP ' . $code;

		if ( $signed && ( 401 === $code || 403 === $code ) ) {
			Wani_Settings::set_health( 'auth_error', $error );
		}
		if ( $signed && 410 === $code ) {
			// The store was disconnected from the Wani side.
			Wani_Connection::local_disconnect();
			Wani_Settings::set_health( 'disconnected', $error );
		}

		$retryable = ( in_array( $code, array( 408, 425, 429 ), true ) || $code >= 500 );
		return self::result( false, $code, is_array( $data ) ? $data : null, $error, $retryable );
	}

	/**
	 * Result shape.
	 *
	 * @param bool        $ok        Success.
	 * @param int         $code      HTTP status (0 on transport errors).
	 * @param array|null  $data      Decoded JSON.
	 * @param string|null $error     Error message.
	 * @param bool        $retryable Whether retrying later makes sense.
	 * @return array
	 */
	private static function result( $ok, $code, $data, $error, $retryable ) {
		return array(
			'ok'        => (bool) $ok,
			'code'      => (int) $code,
			'data'      => $data,
			'error'     => $error,
			'retryable' => (bool) $retryable,
		);
	}
}
