<?php
/**
 * Coupon events (created / updated / deleted).
 *
 * @package WaniForWooCommerce
 */

defined( 'ABSPATH' ) || exit;

final class Wani_Coupons {

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'woocommerce_new_coupon', array( __CLASS__, 'on_created' ), 20, 2 );
		add_action( 'woocommerce_update_coupon', array( __CLASS__, 'on_updated' ), 20, 2 );
		add_action( 'woocommerce_delete_coupon', array( __CLASS__, 'on_deleted' ), 20, 1 );
	}

	/**
	 * @param int              $coupon_id Coupon id.
	 * @param WC_Coupon|null   $coupon    Coupon.
	 */
	public static function on_created( $coupon_id, $coupon = null ) {
		self::send( 'coupon.created', $coupon_id, $coupon );
	}

	/**
	 * @param int              $coupon_id Coupon id.
	 * @param WC_Coupon|null   $coupon    Coupon.
	 */
	public static function on_updated( $coupon_id, $coupon = null ) {
		self::send( 'coupon.updated', $coupon_id, $coupon );
	}

	/**
	 * @param int $coupon_id Coupon id.
	 */
	public static function on_deleted( $coupon_id ) {
		if ( ! Wani_Settings::is_connected() || ! Wani_Settings::feature( 'coupons' ) ) {
			return;
		}
		Wani_Queue::enqueue( 'coupon.deleted', array( 'id' => (int) $coupon_id ) );
	}

	/**
	 * @param string         $event     Event name.
	 * @param int            $coupon_id Coupon id.
	 * @param WC_Coupon|null $coupon    Coupon.
	 */
	private static function send( $event, $coupon_id, $coupon ) {
		if ( ! Wani_Settings::is_connected() || ! Wani_Settings::feature( 'coupons' ) ) {
			return;
		}
		if ( ! $coupon instanceof WC_Coupon ) {
			$coupon = new WC_Coupon( (int) $coupon_id );
		}
		if ( '' === (string) $coupon->get_code() ) {
			return;
		}
		Wani_Queue::enqueue( $event, self::payload( $coupon ) );
	}

	/**
	 * Coupon payload (REST v3 field names).
	 *
	 * @param WC_Coupon $coupon Coupon.
	 * @return array
	 */
	public static function payload( WC_Coupon $coupon ) {
		$limit = (int) $coupon->get_usage_limit();
		return array(
			'id'            => (int) $coupon->get_id(),
			'code'          => $coupon->get_code(),
			'discount_type' => $coupon->get_discount_type(),
			'amount'        => (string) $coupon->get_amount(),
			'date_expires'  => Wani_Util::iso( $coupon->get_date_expires() ),
			'usage_count'   => (int) $coupon->get_usage_count(),
			'usage_limit'   => $limit > 0 ? $limit : null,
			'free_shipping' => (bool) $coupon->get_free_shipping(),
			'status'        => (string) get_post_status( $coupon->get_id() ),
		);
	}
}
