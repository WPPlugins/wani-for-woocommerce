<?php
/**
 * Small stateless helpers.
 *
 * @package WaniForWooCommerce
 */

defined( 'ABSPATH' ) || exit;

final class Wani_Util {

	/**
	 * Convert Arabic-Indic and Persian digits to ASCII digits.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public static function ascii_digits( $value ) {
		return strtr(
			(string) $value,
			array(
				'٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
				'٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
				'۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
				'۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
			)
		);
	}

	/**
	 * Calling code (digits only) for an ISO country code, or an empty string.
	 *
	 * @param string $country ISO 3166-1 alpha-2.
	 * @return string
	 */
	public static function dial_code( $country ) {
		$country = strtoupper( (string) $country );
		if ( '' === $country || ! function_exists( 'WC' ) || ! WC()->countries ) {
			return '';
		}
		$code = WC()->countries->get_country_calling_code( $country );
		if ( is_array( $code ) ) {
			$code = reset( $code );
		}
		return preg_replace( '/\D+/', '', (string) $code );
	}

	/**
	 * Best-effort conversion of a phone number to E.164 digits (no "+").
	 * Wani normalises again on its side; this only removes the ambiguity of
	 * local numbers by using the customer's own country.
	 *
	 * @param string $raw     Phone as typed by the customer.
	 * @param string $country ISO country code of the customer.
	 * @return string Digits only, or '' when the value is unusable.
	 */
	public static function e164( $raw, $country = '' ) {
		$value = trim( self::ascii_digits( $raw ) );
		if ( '' === $value ) {
			return '';
		}
		$has_plus = ( 0 === strpos( $value, '+' ) );
		$digits   = preg_replace( '/\D+/', '', $value );
		if ( '' === $digits ) {
			return '';
		}
		if ( $has_plus ) {
			return $digits;
		}
		if ( 0 === strpos( $digits, '00' ) ) {
			return substr( $digits, 2 );
		}
		$dial = self::dial_code( $country );
		if ( '' === $dial ) {
			return ltrim( $digits, '0' );
		}
		if ( 0 === strpos( $digits, '0' ) ) {
			return $dial . ltrim( $digits, '0' );
		}
		if ( 0 === strpos( $digits, $dial ) && strlen( $digits ) >= strlen( $dial ) + 7 ) {
			return $digits;
		}
		return $dial . $digits;
	}

	/**
	 * Current UTC time in MySQL format.
	 *
	 * @param int $offset Seconds to add.
	 * @return string
	 */
	public static function now_mysql( $offset = 0 ) {
		return gmdate( 'Y-m-d H:i:s', time() + (int) $offset );
	}

	/**
	 * Convert a UTC MySQL datetime to ISO 8601.
	 *
	 * @param string|null $mysql_utc Datetime in UTC.
	 * @return string|null
	 */
	public static function iso_from_mysql( $mysql_utc ) {
		if ( empty( $mysql_utc ) ) {
			return null;
		}
		$ts = strtotime( $mysql_utc . ' UTC' );
		return $ts ? gmdate( 'c', $ts ) : null;
	}

	/**
	 * ISO 8601 string (with offset) for a WC_DateTime / DateTime, or null.
	 *
	 * @param mixed $date Date object.
	 * @return string|null
	 */
	public static function iso( $date ) {
		return ( $date instanceof DateTimeInterface ) ? $date->format( 'c' ) : null;
	}

	/**
	 * Strip tags and cut a string to a maximum number of characters.
	 *
	 * @param string $text Text.
	 * @param int    $max  Maximum length.
	 * @return string
	 */
	public static function plain( $text, $max = 0 ) {
		$text = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) $text ) ) );
		if ( $max > 0 ) {
			$text = function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $max ) : substr( $text, 0, $max );
		}
		return $text;
	}
}
