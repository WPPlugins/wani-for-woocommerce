<?php
/**
 * Order events. The payload mirrors the WooCommerce REST v3 order shape that
 * Wani already understands, plus a few extras under "wani" (E.164 phone,
 * cart id, shipped flag) so the server needs no guessing.
 *
 * Why status-change based: one hook covers classic checkout, the Cart &
 * Checkout blocks, admin-created orders, REST and subscriptions, and it never
 * fires for draft orders.
 *
 * @package WaniForWooCommerce
 */

defined( 'ABSPATH' ) || exit;

final class Wani_Orders {

	const META_SENT = '_wani_created_sent';
	const META_CART = '_wani_cart_id';
	const META_LINK = '_wani_recovered_via_link';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'on_status_changed' ), 20, 4 );
		add_action( 'woocommerce_trash_order', array( __CLASS__, 'on_trashed' ), 10, 1 );
		add_action( 'woocommerce_delete_order', array( __CLASS__, 'on_deleted' ), 10, 1 );
	}

	/**
	 * Status transition handler.
	 *
	 * @param int           $order_id Order id.
	 * @param string        $from     Previous status (no "wc-" prefix).
	 * @param string        $to       New status (no "wc-" prefix).
	 * @param WC_Order|null $order    Order.
	 */
	public static function on_status_changed( $order_id, $from, $to, $order = null ) {
		if ( ! Wani_Settings::is_connected() || ! Wani_Settings::feature( 'orders' ) ) {
			return;
		}
		if ( ! $order instanceof WC_Order ) {
			$order = wc_get_order( $order_id );
		}
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		// First time the order reaches a "confirmed" status => order.created.
		if ( ! $order->get_meta( self::META_SENT ) ) {
			$confirm = (array) apply_filters( 'wani_order_confirm_statuses', (array) Wani_Settings::get( 'confirm_statuses', array() ), $order );
			if ( ! in_array( $to, $confirm, true ) ) {
				// Drafts, unpaid, failed or cancelled-before-confirmation orders are not announced.
				return;
			}
			$order->update_meta_data( self::META_SENT, gmdate( 'c' ) );
			$order->save_meta_data();
			Wani_Queue::enqueue( 'order.created', self::payload( $order, $from ) );
			Wani_Cart::mark_converted( $order );
			return;
		}

		Wani_Queue::enqueue( 'order.updated', self::payload( $order, $from ) );
	}

	/**
	 * Order moved to the trash.
	 *
	 * @param int $order_id Order id.
	 */
	public static function on_trashed( $order_id ) {
		self::send_removed( $order_id, 'trashed' );
	}

	/**
	 * Order permanently deleted.
	 *
	 * @param int $order_id Order id.
	 */
	public static function on_deleted( $order_id ) {
		self::send_removed( $order_id, 'deleted' );
	}

	/**
	 * Tell Wani an order is gone (only for orders we announced before).
	 *
	 * @param int    $order_id Order id.
	 * @param string $state    trashed|deleted.
	 */
	private static function send_removed( $order_id, $state ) {
		if ( ! Wani_Settings::is_connected() || ! Wani_Settings::feature( 'orders' ) ) {
			return;
		}
		$order_id = (int) $order_id;
		$order    = wc_get_order( $order_id );
		if ( $order instanceof WC_Order && ! $order->get_meta( self::META_SENT ) ) {
			return;
		}
		Wani_Queue::enqueue(
			'order.deleted',
			array(
				'id'     => $order_id,
				'number' => $order instanceof WC_Order ? (string) $order->get_order_number() : (string) $order_id,
				'status' => $state,
			)
		);
	}

	/**
	 * Build the order payload.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $from  Previous status.
	 * @return array
	 */
	public static function payload( WC_Order $order, $from = '' ) {
		$status  = $order->get_status();
		$billing = array(
			'first_name' => $order->get_billing_first_name(),
			'last_name'  => $order->get_billing_last_name(),
			'email'      => $order->get_billing_email(),
			'phone'      => $order->get_billing_phone(),
			'address_1'  => $order->get_billing_address_1(),
			'city'       => $order->get_billing_city(),
			'state'      => $order->get_billing_state(),
			'postcode'   => $order->get_billing_postcode(),
			'country'    => $order->get_billing_country(),
		);
		$shipping = array(
			'first_name' => $order->get_shipping_first_name(),
			'last_name'  => $order->get_shipping_last_name(),
			'phone'      => $order->get_shipping_phone(),
			'address_1'  => $order->get_shipping_address_1(),
			'city'       => $order->get_shipping_city(),
			'state'      => $order->get_shipping_state(),
			'postcode'   => $order->get_shipping_postcode(),
			'country'    => $order->get_shipping_country(),
		);

		$raw_phone = '' !== $billing['phone'] ? $billing['phone'] : $shipping['phone'];
		$country   = '' !== $billing['country'] ? $billing['country'] : $shipping['country'];

		$line_items = array();
		foreach ( $order->get_items() as $item_id => $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}
			$product      = $item->get_product();
			$line_items[] = array(
				'id'           => (int) $item_id,
				'name'         => $item->get_name(),
				'quantity'     => (int) $item->get_quantity(),
				'total'        => (string) $item->get_total(),
				'subtotal'     => (string) $item->get_subtotal(),
				'sku'          => $product ? $product->get_sku() : '',
				'product_id'   => (int) $item->get_product_id(),
				'variation_id' => (int) $item->get_variation_id(),
			);
		}

		$coupon_lines = array();
		foreach ( $order->get_items( 'coupon' ) as $item_id => $item ) {
			$coupon_lines[] = array(
				'id'       => (int) $item_id,
				'code'     => $item->get_code(),
				'discount' => (string) $item->get_discount(),
			);
		}

		$shipping_lines = array();
		foreach ( $order->get_items( 'shipping' ) as $item_id => $item ) {
			$shipping_lines[] = array(
				'id'           => (int) $item_id,
				'method_title' => $item->get_method_title(),
				'method_id'    => $item->get_method_id(),
				'total'        => (string) $item->get_total(),
			);
		}

		$tracking = self::tracking( $order );
		$meta     = array();
		if ( '' !== $tracking['url'] ) {
			$meta[] = array( 'key' => '_wc_shipment_tracking_url', 'value' => $tracking['url'] );
		}
		if ( '' !== $tracking['number'] ) {
			$meta[] = array( 'key' => '_wc_shipment_tracking_number', 'value' => $tracking['number'] );
		}
		if ( '' !== $tracking['provider'] ) {
			$meta[] = array( 'key' => '_wc_shipment_tracking_provider', 'value' => $tracking['provider'] );
		}

		$shipped = (array) apply_filters( 'wani_order_shipped_statuses', (array) Wani_Settings::get( 'shipped_statuses', array() ), $order );

		$data = array(
			'id'                   => (int) $order->get_id(),
			'number'               => (string) $order->get_order_number(),
			'status'               => $status,
			'currency'             => $order->get_currency(),
			'total'                => (string) $order->get_total(),
			'subtotal'             => (string) $order->get_subtotal(),
			'total_tax'            => (string) $order->get_total_tax(),
			'shipping_total'       => (string) $order->get_shipping_total(),
			'discount_total'       => (string) $order->get_discount_total(),
			'payment_method'       => $order->get_payment_method(),
			'payment_method_title' => $order->get_payment_method_title(),
			'customer_id'          => (int) $order->get_customer_id(),
			'customer_note'        => $order->get_customer_note(),
			'date_created'         => Wani_Util::iso( $order->get_date_created() ),
			'date_modified'        => Wani_Util::iso( $order->get_date_modified() ),
			'billing'              => $billing,
			'shipping'             => $shipping,
			'line_items'           => $line_items,
			'coupon_lines'         => $coupon_lines,
			'shipping_lines'       => $shipping_lines,
			'meta_data'            => $meta,
			'tracking'             => $tracking,
			'wani'                 => array(
				'source'            => 'plugin',
				'previous_status'   => (string) $from,
				'phone_e164'        => Wani_Util::e164( $raw_phone, $country ),
				'cart_id'           => (string) $order->get_meta( self::META_CART ),
				'via_recovery_link' => (bool) $order->get_meta( self::META_LINK ),
				'is_shipped_status' => in_array( $status, $shipped, true ),
			),
		);

		return (array) apply_filters( 'wani_order_payload', $data, $order );
	}

	/**
	 * Tracking info, read from the popular "Shipment Tracking" meta or from
	 * simple meta keys. Extend with the wani_order_tracking filter.
	 *
	 * @param WC_Order $order Order.
	 * @return array { url, number, provider }
	 */
	public static function tracking( WC_Order $order ) {
		$tracking = array(
			'url'      => '',
			'number'   => '',
			'provider' => '',
		);

		$items = $order->get_meta( '_wc_shipment_tracking_items' );
		if ( is_array( $items ) && ! empty( $items ) ) {
			$first = reset( $items );
			if ( is_array( $first ) ) {
				$tracking['number']   = isset( $first['tracking_number'] ) ? (string) $first['tracking_number'] : '';
				$tracking['url']      = isset( $first['custom_tracking_link'] ) ? (string) $first['custom_tracking_link'] : '';
				$tracking['provider'] = ! empty( $first['tracking_provider'] ) ? (string) $first['tracking_provider'] : ( isset( $first['custom_tracking_provider'] ) ? (string) $first['custom_tracking_provider'] : '' );
			}
		}

		if ( '' === $tracking['url'] ) {
			$tracking['url'] = (string) $order->get_meta( 'tracking_url' );
		}
		if ( '' === $tracking['number'] ) {
			$tracking['number'] = (string) $order->get_meta( 'tracking_number' );
		}
		if ( '' === $tracking['provider'] ) {
			$lines = $order->get_items( 'shipping' );
			if ( ! empty( $lines ) ) {
				$line                 = reset( $lines );
				$tracking['provider'] = (string) $line->get_method_title();
			}
		}

		return (array) apply_filters( 'wani_order_tracking', $tracking, $order );
	}

	/**
	 * Cancel an order because the customer chose "Cancel" in the Wani WhatsApp message.
	 *
	 * Deliberately conservative: only unpaid / on-hold orders and cash-on-delivery orders are
	 * cancelled. An order already paid online is left for the store owner (order note only),
	 * because it needs a refund. The customer's phone must match the order, so a wrong id can
	 * never cancel somebody else's order.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $phone    Customer phone as known by Wani.
	 * @return string cancelled|already_cancelled|needs_review|not_cancellable|not_found|phone_mismatch|disabled
	 */
	public static function cancel_from_wani( $order_id, $phone ) {
		if ( ! Wani_Settings::feature( 'cancel' ) ) {
			return 'disabled';
		}

		$order = $order_id ? wc_get_order( absint( $order_id ) ) : false;
		if ( ! $order instanceof WC_Order ) {
			return 'not_found';
		}

		if ( ! self::phone_matches( $order, $phone ) ) {
			return 'phone_mismatch';
		}

		$status = $order->get_status();
		if ( 'cancelled' === $status ) {
			return 'already_cancelled';
		}

		$is_cod = 'cod' === $order->get_payment_method();
		if ( in_array( $status, array( 'pending', 'on-hold' ), true ) || ( 'processing' === $status && $is_cod ) ) {
			$order->update_status(
				'cancelled',
				__( 'Cancelled because the customer chose "Cancel" in the Wani WhatsApp message.', 'wani-for-woocommerce' )
			);
			return 'cancelled';
		}

		if ( 'processing' === $status ) {
			$order->add_order_note(
				__( 'The customer chose "Cancel" in the Wani WhatsApp message, but this order is already paid online, so it was not cancelled automatically. Please review it and refund if needed.', 'wani-for-woocommerce' )
			);
			return 'needs_review';
		}

		return 'not_cancellable';
	}

	/**
	 * Whether the given phone belongs to the order (compares the last 8 digits so country-code
	 * and leading-zero formats match).
	 *
	 * @param WC_Order $order Order.
	 * @param string   $phone Phone to check.
	 * @return bool
	 */
	private static function phone_matches( $order, $phone ) {
		$expected = preg_replace( '/\D+/', '', Wani_Util::ascii_digits( $phone ) );
		if ( strlen( $expected ) < 8 ) {
			return false;
		}
		$expected = substr( $expected, -8 );

		foreach ( array( $order->get_billing_phone(), $order->get_shipping_phone() ) as $candidate ) {
			$digits = preg_replace( '/\D+/', '', Wani_Util::ascii_digits( (string) $candidate ) );
			if ( strlen( $digits ) >= 8 && substr( $digits, -8 ) === $expected ) {
				return true;
			}
		}
		return false;
	}
}
