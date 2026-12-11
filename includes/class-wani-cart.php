<?php
/**
 * Abandoned cart support — the piece WooCommerce does not provide natively.
 *
 * 1. Identify: JS on the checkout page sends the phone/email as soon as the
 *    customer types them (classic checkout and the Cart & Checkout blocks).
 *    Logged-in customers with a saved phone are identified server-side.
 * 2. Snapshot: every cart change (after identification) is stored in
 *    {prefix}wani_carts and, 45 seconds later, sent to Wani as cart.updated
 *    together with a short recovery link.
 * 3. Recover: /?wani_cart=TOKEN rebuilds the cart and sends the customer to
 *    checkout (optionally applying ?wani_coupon=CODE).
 * 4. Convert: when the order is confirmed, cart.converted is sent so Wani
 *    stops reminding and attributes the sale.
 *
 * Wani (not this plugin) decides when a cart counts as abandoned.
 *
 * @package WaniForWooCommerce
 */

defined( 'ABSPATH' ) || exit;

final class Wani_Cart {

	const HOOK_SYNC     = 'wani_cart_sync';
	const SESSION_ID    = 'wani_cart_id';
	const SESSION_IDENT = 'wani_identity';
	const SESSION_LINK  = 'wani_via_link';

	/** @var bool Cart changed during this request. */
	private static $dirty = false;

	/** @var bool Shutdown flush already registered. */
	private static $shutdown_hooked = false;

	/** @var bool An order is being placed from this cart (the cart is about to be emptied). */
	private static $order_in_progress = false;

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'wani_carts';
	}

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( self::HOOK_SYNC, array( __CLASS__, 'sync_cart' ), 10, 1 );

		// Cart changes (classic, AJAX and Store API all go through WC_Cart).
		add_action( 'woocommerce_add_to_cart', array( __CLASS__, 'mark_dirty' ), 20, 0 );
		add_action( 'woocommerce_cart_item_removed', array( __CLASS__, 'mark_dirty' ), 20, 0 );
		add_action( 'woocommerce_cart_item_restored', array( __CLASS__, 'mark_dirty' ), 20, 0 );
		add_action( 'woocommerce_after_cart_item_quantity_update', array( __CLASS__, 'mark_dirty' ), 20, 0 );
		add_action( 'woocommerce_applied_coupon', array( __CLASS__, 'mark_dirty' ), 20, 0 );
		add_action( 'woocommerce_removed_coupon', array( __CLASS__, 'mark_dirty' ), 20, 0 );
		add_action( 'woocommerce_cart_emptied', array( __CLASS__, 'on_emptied' ), 20, 0 );

		// Link the order to the cart (classic checkout / blocks checkout).
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'attach_to_order' ), 10, 1 );
		add_action( 'woocommerce_store_api_checkout_update_order_meta', array( __CLASS__, 'attach_to_order' ), 10, 1 );
		add_action( 'woocommerce_thankyou', array( __CLASS__, 'reset_session' ), 5, 0 );

		add_action( 'template_redirect', array( __CLASS__, 'maybe_recover' ), 1 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_scripts' ) );
		add_action( 'woocommerce_after_checkout_billing_form', array( __CLASS__, 'render_notice' ) );

		// Privacy tools (GDPR / Egypt PDPL).
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
	}

	/**
	 * Whether cart capture is active.
	 *
	 * @return bool
	 */
	public static function enabled() {
		return Wani_Settings::is_connected() && Wani_Settings::feature( 'carts' );
	}

	// -------------------------------------------------------------------------
	// Change tracking
	// -------------------------------------------------------------------------

	/**
	 * Remember that the cart changed; the snapshot is taken once at shutdown.
	 */
	public static function mark_dirty() {
		if ( ! self::enabled() ) {
			return;
		}
		self::$dirty = true;
		if ( ! self::$shutdown_hooked ) {
			self::$shutdown_hooked = true;
			add_action( 'shutdown', array( __CLASS__, 'flush' ), 5 );
		}
	}

	/**
	 * Cart emptied: either the customer cleared it or an order was placed.
	 */
	public static function on_emptied() {
		if ( self::$order_in_progress ) {
			return;
		}
		self::mark_dirty();
	}

	/**
	 * Shutdown: take the snapshot.
	 */
	public static function flush() {
		if ( ! self::$dirty ) {
			return;
		}
		self::$dirty = false;
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return;
		}
		if ( WC()->cart->is_empty() ) {
			self::handle_empty();
			return;
		}
		self::snapshot();
	}

	/**
	 * The customer emptied the cart: it is no longer a candidate for recovery.
	 */
	private static function handle_empty() {
		if ( ! WC()->session ) {
			return;
		}
		$cart_id = (string) WC()->session->get( self::SESSION_ID );
		if ( '' === $cart_id ) {
			return;
		}
		$row = self::get_row( $cart_id );
		if ( $row && 'active' === $row['status'] ) {
			self::update_row( (int) $row['id'], array( 'status' => 'emptied', 'updated_at' => Wani_Util::now_mysql() ) );
			Wani_Queue::enqueue( 'cart.cleared', array( 'cart_id' => $cart_id ) );
		}
		WC()->session->__unset( self::SESSION_ID );
	}

	// -------------------------------------------------------------------------
	// Identity
	// -------------------------------------------------------------------------

	/**
	 * Who owns the current cart: session data typed at checkout, then the
	 * saved WooCommerce customer. Returns null when we cannot contact them.
	 *
	 * @return array|null
	 */
	public static function identity() {
		$ident = array(
			'phone'      => '',
			'email'      => '',
			'first_name' => '',
			'last_name'  => '',
			'country'    => '',
		);

		if ( WC()->session ) {
			$stored = WC()->session->get( self::SESSION_IDENT );
			if ( is_array( $stored ) ) {
				$ident = array_merge( $ident, $stored );
			}
		}

		if ( WC()->customer ) {
			$customer = WC()->customer;
			foreach ( array( 'phone', 'email', 'first_name', 'last_name' ) as $field ) {
				if ( '' === (string) $ident[ $field ] ) {
					$getter          = 'get_billing_' . $field;
					$ident[ $field ] = (string) $customer->$getter();
				}
			}
			if ( '' === (string) $ident['country'] ) {
				$ident['country'] = (string) $customer->get_billing_country();
			}
		}

		if ( '' === (string) $ident['email'] && is_user_logged_in() ) {
			$user            = wp_get_current_user();
			$ident['email'] = (string) $user->user_email;
		}
		if ( '' === (string) $ident['country'] && function_exists( 'wc_get_base_location' ) ) {
			$base             = wc_get_base_location();
			$ident['country'] = isset( $base['country'] ) ? (string) $base['country'] : '';
		}

		$ident['phone']      = trim( Wani_Util::ascii_digits( $ident['phone'] ) );
		$ident['phone_e164'] = Wani_Util::e164( $ident['phone'], $ident['country'] );
		if ( strlen( $ident['phone_e164'] ) < 8 ) {
			$ident['phone']      = '';
			$ident['phone_e164'] = '';
		}
		if ( ! is_email( $ident['email'] ) ) {
			$ident['email'] = '';
		}

		if ( '' === $ident['phone_e164'] && '' === $ident['email'] ) {
			return null;
		}
		return $ident;
	}

	/**
	 * Session cart id (a UUID that survives until the order is placed).
	 *
	 * @param bool $create Create one when missing.
	 * @return string
	 */
	private static function session_cart_id( $create ) {
		if ( ! WC()->session ) {
			return '';
		}
		$cart_id = (string) WC()->session->get( self::SESSION_ID );
		if ( '' === $cart_id && $create ) {
			$cart_id = wp_generate_uuid4();
			WC()->session->set( self::SESSION_ID, $cart_id );
			if ( ! WC()->session->has_session() ) {
				WC()->session->set_customer_session_cookie( true );
			}
		}
		return $cart_id;
	}

	// -------------------------------------------------------------------------
	// Snapshot
	// -------------------------------------------------------------------------

	/**
	 * Cart line items in a compact, recovery-friendly form.
	 *
	 * @param WC_Cart $cart Cart.
	 * @return array
	 */
	private static function items( $cart ) {
		$items = array();
		foreach ( $cart->get_cart() as $cart_item ) {
			if ( empty( $cart_item['data'] ) || ! $cart_item['data'] instanceof WC_Product ) {
				continue;
			}
			$product  = $cart_item['data'];
			$quantity = isset( $cart_item['quantity'] ) ? (int) $cart_item['quantity'] : 1;
			$price    = (float) $product->get_price();
			$image_id = $product->get_image_id();
			$title    = Wani_Util::plain( $product->get_name() );

			$items[] = array(
				'product_id'   => (int) $cart_item['product_id'],
				'variation_id' => isset( $cart_item['variation_id'] ) ? (int) $cart_item['variation_id'] : 0,
				'variation'    => ( isset( $cart_item['variation'] ) && is_array( $cart_item['variation'] ) ) ? $cart_item['variation'] : array(),
				'title'        => $title,
				'name'         => $title,
				'quantity'     => $quantity,
				'price'        => $price,
				'line_total'   => isset( $cart_item['line_total'] ) ? (float) $cart_item['line_total'] : $price * $quantity,
				'sku'          => $product->get_sku(),
				'image'        => $image_id ? (string) wp_get_attachment_image_url( (int) $image_id, 'large' ) : '',
				'url'          => get_permalink( (int) $cart_item['product_id'] ),
			);
		}
		return $items;
	}

	/**
	 * Cart total, with a fallback when totals were not calculated yet.
	 *
	 * @param WC_Cart $cart  Cart.
	 * @param array   $items Items from self::items().
	 * @return float
	 */
	private static function cart_total( $cart, array $items ) {
		$total = (float) $cart->get_total( 'edit' );
		if ( $total <= 0 ) {
			foreach ( $items as $item ) {
				$total += (float) $item['line_total'];
			}
		}
		return round( $total, 2 );
	}

	/**
	 * Store the current cart for an identified customer and schedule the sync.
	 */
	private static function snapshot() {
		$ident = self::identity();
		if ( ! $ident ) {
			return;
		}
		$cart  = WC()->cart;
		$items = self::items( $cart );
		if ( empty( $items ) ) {
			return;
		}

		$cart_id = self::session_cart_id( true );
		if ( '' === $cart_id ) {
			return;
		}

		$fields = array(
			'phone'      => substr( $ident['phone'], 0, 40 ),
			'phone_e164' => substr( $ident['phone_e164'], 0, 24 ),
			'email'      => substr( $ident['email'], 0, 190 ),
			'first_name' => substr( (string) $ident['first_name'], 0, 100 ),
			'last_name'  => substr( (string) $ident['last_name'], 0, 100 ),
			'user_id'    => (int) get_current_user_id(),
			'items'      => wp_json_encode( $items ),
			'coupons'    => wp_json_encode( array_values( array_map( 'strval', $cart->get_applied_coupons() ) ) ),
			'total'      => self::cart_total( $cart, $items ),
			'currency'   => get_woocommerce_currency(),
			'status'     => 'active',
			'updated_at' => Wani_Util::now_mysql(),
		);

		$row = self::get_row( $cart_id );
		if ( $row ) {
			self::update_row( (int) $row['id'], $fields );
		} else {
			global $wpdb;
			$fields['cart_id']    = $cart_id;
			$fields['token']      = self::new_token();
			$fields['created_at'] = Wani_Util::now_mysql();
			$wpdb->insert( self::table(), $fields ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}

		self::schedule_sync( $cart_id );
	}

	/**
	 * One pending sync per cart: later changes are folded into the same job.
	 *
	 * @param string $cart_id Cart id.
	 */
	private static function schedule_sync( $cart_id ) {
		$delay = max( 10, (int) Wani_Settings::get( 'cart_delay', 45 ) );
		$args  = array( $cart_id );

		if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::HOOK_SYNC, $args, Wani_Queue::GROUP ) ) {
			return;
		}
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + $delay, self::HOOK_SYNC, $args, Wani_Queue::GROUP );
		} else {
			wp_schedule_single_event( time() + $delay, self::HOOK_SYNC, $args );
		}
	}

	/**
	 * Job: send the latest snapshot if it changed since the last one.
	 *
	 * @param string $cart_id Cart id.
	 */
	public static function sync_cart( $cart_id ) {
		if ( ! self::enabled() ) {
			return;
		}
		$row = self::get_row( (string) $cart_id );
		if ( ! $row || 'active' !== $row['status'] ) {
			return;
		}

		$payload = self::row_payload( $row );
		$hash    = md5( (string) wp_json_encode( array( $payload['customer'], $payload['items'], $payload['total'], $payload['coupons'] ) ) );
		if ( $hash === $row['last_hash'] ) {
			return;
		}

		if ( Wani_Queue::enqueue( 'cart.updated', $payload ) ) {
			self::update_row( (int) $row['id'], array( 'last_hash' => $hash ) );
		}
	}

	/**
	 * Event payload for a stored cart.
	 *
	 * @param array $row Database row.
	 * @return array
	 */
	private static function row_payload( array $row ) {
		$items   = json_decode( (string) $row['items'], true );
		$coupons = json_decode( (string) $row['coupons'], true );
		$items   = is_array( $items ) ? $items : array();
		$count   = 0;
		foreach ( $items as $item ) {
			$count += isset( $item['quantity'] ) ? (int) $item['quantity'] : 0;
		}

		return array(
			'cart_id'      => $row['cart_id'],
			'recovery_url' => self::recovery_url( $row['token'] ),
			'customer'     => array(
				'phone'      => $row['phone'],
				'phone_e164' => $row['phone_e164'],
				'email'      => $row['email'],
				'first_name' => $row['first_name'],
				'last_name'  => $row['last_name'],
				'user_id'    => (int) $row['user_id'],
			),
			'items'        => $items,
			'item_count'   => $count,
			'total'        => (float) $row['total'],
			'currency'     => $row['currency'],
			'coupons'      => is_array( $coupons ) ? $coupons : array(),
			'created_at'   => Wani_Util::iso_from_mysql( $row['created_at'] ),
			'updated_at'   => Wani_Util::iso_from_mysql( $row['updated_at'] ),
		);
	}

	/**
	 * Short recovery URL.
	 *
	 * @param string $token Token.
	 * @return string
	 */
	public static function recovery_url( $token ) {
		return add_query_arg( 'wani_cart', rawurlencode( $token ), home_url( '/' ) );
	}

	// -------------------------------------------------------------------------
	// Identify endpoint + checkout script
	// -------------------------------------------------------------------------

	/**
	 * REST route used by the checkout script.
	 */
	public static function register_routes() {
		register_rest_route(
			'wani/v1',
			'/identify',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'rest_identify' ),
				'permission_callback' => '__return_true', // Public by design: it only affects the visitor's own cart session.
			)
		);
	}

	/**
	 * Same-site check against CSRF-style abuse (browsers always send Origin on POST).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool
	 */
	private static function same_origin( WP_REST_Request $request ) {
		$origin = $request->get_header( 'origin' );
		if ( ! $origin ) {
			return true;
		}
		$host    = strtolower( (string) wp_parse_url( $origin, PHP_URL_HOST ) );
		$allowed = array(
			strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ),
			strtolower( (string) wp_parse_url( site_url(), PHP_URL_HOST ) ),
		);
		return '' !== $host && in_array( $host, $allowed, true );
	}

	/**
	 * Save what the customer typed and refresh the snapshot.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function rest_identify( WP_REST_Request $request ) {
		if ( ! self::enabled() ) {
			return new WP_REST_Response( array( 'ok' => false ), 200 );
		}
		if ( ! self::same_origin( $request ) ) {
			return new WP_REST_Response( array( 'ok' => false ), 403 );
		}
		if ( function_exists( 'wc_load_cart' ) ) {
			wc_load_cart();
		}
		if ( ! function_exists( 'WC' ) || ! WC()->cart || ! WC()->session ) {
			return new WP_REST_Response( array( 'ok' => false ), 200 );
		}
		if ( WC()->cart->is_empty() ) {
			return new WP_REST_Response( array( 'ok' => false, 'reason' => 'empty_cart' ), 200 );
		}

		// Rate limit per session: 40 updates per hour.
		$limit_key = 'wani_idr_' . md5( (string) WC()->session->get_customer_id() );
		$count     = (int) get_transient( $limit_key );
		if ( $count >= 40 ) {
			return new WP_REST_Response( array( 'ok' => false, 'reason' => 'rate_limited' ), 429 );
		}
		set_transient( $limit_key, $count + 1, HOUR_IN_SECONDS );

		$params = $request->get_json_params();
		if ( ! is_array( $params ) ) {
			$params = $request->get_params();
		}

		$phone = isset( $params['phone'] ) ? preg_replace( '/[^\d+]/', '', Wani_Util::ascii_digits( sanitize_text_field( (string) $params['phone'] ) ) ) : '';
		if ( strlen( preg_replace( '/\D/', '', (string) $phone ) ) < 8 || strlen( (string) $phone ) > 20 ) {
			$phone = '';
		}
		$email = isset( $params['email'] ) ? sanitize_email( (string) $params['email'] ) : '';
		if ( ! is_email( $email ) ) {
			$email = '';
		}
		$country = isset( $params['country'] ) ? strtoupper( preg_replace( '/[^A-Za-z]/', '', (string) $params['country'] ) ) : '';
		if ( 2 !== strlen( $country ) ) {
			$country = '';
		}

		$incoming = array(
			'phone'      => $phone,
			'email'      => $email,
			'first_name' => isset( $params['first_name'] ) ? substr( sanitize_text_field( (string) $params['first_name'] ), 0, 100 ) : '',
			'last_name'  => isset( $params['last_name'] ) ? substr( sanitize_text_field( (string) $params['last_name'] ), 0, 100 ) : '',
			'country'    => $country,
		);
		if ( '' === $incoming['phone'] && '' === $incoming['email'] ) {
			return new WP_REST_Response( array( 'ok' => false, 'reason' => 'no_contact' ), 200 );
		}

		$stored = WC()->session->get( self::SESSION_IDENT );
		$stored = is_array( $stored ) ? $stored : array();
		foreach ( $incoming as $key => $value ) {
			if ( '' !== $value ) {
				$stored[ $key ] = $value;
			}
		}
		WC()->session->set( self::SESSION_IDENT, $stored );
		if ( ! WC()->session->has_session() ) {
			WC()->session->set_customer_session_cookie( true );
		}

		self::$dirty = true;
		self::flush();

		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}

	/**
	 * Load the capture script on the checkout page only.
	 */
	public static function enqueue_scripts() {
		if ( ! self::enabled() || ! function_exists( 'is_checkout' ) || ! is_checkout() || is_order_received_page() ) {
			return;
		}
		$blocks = has_block( 'woocommerce/checkout' );

		wp_register_script( 'wani-cart-capture', WANI_WC_URL . 'assets/js/cart-capture.js', $blocks ? array( 'wp-data' ) : array(), WANI_WC_VERSION, true );
		wp_add_inline_script(
			'wani-cart-capture',
			'window.waniCapture = ' . wp_json_encode(
				array(
					'endpoint' => esc_url_raw( rest_url( 'wani/v1/identify' ) ),
					'debounce' => 900,
					'mode'     => $blocks ? 'blocks' : 'classic',
				)
			) . ';',
			'before'
		);
		wp_enqueue_script( 'wani-cart-capture' );
	}

	/**
	 * Optional notice under the billing form (classic checkout).
	 */
	public static function render_notice() {
		$notice = trim( (string) Wani_Settings::get( 'cart_notice', '' ) );
		if ( '' === $notice || ! self::enabled() ) {
			return;
		}
		echo '<p class="wani-checkout-notice" style="font-size:.85em;opacity:.8;margin:.5em 0;">' . esc_html( $notice ) . '</p>';
	}

	// -------------------------------------------------------------------------
	// Recovery link
	// -------------------------------------------------------------------------

	/**
	 * Handle /?wani_cart=TOKEN: rebuild the cart and go to checkout.
	 *
	 * The link is e-mailed / messaged to the customer, so it cannot carry a WordPress
	 * nonce: the unguessable single-cart token is the credential. To keep it from
	 * being used against someone else:
	 * - a logged-in customer is only served a cart that belongs to them (matching
	 *   e-mail or phone); any other cart is ignored and nothing on the account or
	 *   session is changed;
	 * - customer details are never written to a logged-in account; guests only get
	 *   empty checkout fields pre-filled in their own session.
	 */
	public static function maybe_recover() {
		if ( empty( $_GET['wani_cart'] ) || ! function_exists( 'WC' ) || is_admin() ) { // phpcs:ignore WordPress.Security.NonceVerification -- capability link: the token is the credential, and a logged-in user can only restore their own cart (see user_owns_row()).
			return;
		}
		$token = preg_replace( '/[^A-Za-z0-9]/', '', sanitize_text_field( wp_unslash( $_GET['wani_cart'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( strlen( $token ) < 8 || strlen( $token ) > 32 ) {
			return;
		}
		if ( null === WC()->cart && function_exists( 'wc_load_cart' ) ) {
			wc_load_cart();
		}
		if ( ! WC()->cart || ! WC()->session ) {
			return;
		}

		nocache_headers();

		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE token = %s', self::table(), $token ), ARRAY_A ); // phpcs:ignore WordPress.DB

		$ttl_days = max( 1, (int) Wani_Settings::get( 'recovery_ttl', 30 ) );
		$expired  = $row && ( strtotime( $row['updated_at'] . ' UTC' ) < time() - $ttl_days * DAY_IN_SECONDS );
		if ( ! $row || $expired || 'converted' === $row['status'] ) {
			wp_safe_redirect( wc_get_cart_url() );
			exit;
		}

		// A logged-in customer must never be attached to somebody else's cart.
		$logged_in = is_user_logged_in();
		if ( $logged_in && ! self::user_owns_row( $row ) ) {
			wp_safe_redirect( wc_get_cart_url() );
			exit;
		}

		// Bind this browser session to the stored cart before touching the cart,
		// so every change is recorded against the same cart id.
		WC()->session->set( self::SESSION_ID, $row['cart_id'] );
		WC()->session->set( self::SESSION_LINK, 1 );
		WC()->session->set(
			self::SESSION_IDENT,
			array(
				'phone'      => $row['phone'],
				'email'      => $row['email'],
				'first_name' => $row['first_name'],
				'last_name'  => $row['last_name'],
			)
		);
		if ( ! WC()->session->has_session() ) {
			WC()->session->set_customer_session_cookie( true );
		}

		$items = json_decode( (string) $row['items'], true );
		foreach ( (array) $items as $item ) {
			$product_id   = isset( $item['product_id'] ) ? (int) $item['product_id'] : 0;
			$variation_id = isset( $item['variation_id'] ) ? (int) $item['variation_id'] : 0;
			$quantity     = isset( $item['quantity'] ) ? max( 1, (int) $item['quantity'] ) : 1;
			$variation    = ( isset( $item['variation'] ) && is_array( $item['variation'] ) ) ? $item['variation'] : array();
			if ( $product_id <= 0 || self::cart_has( $product_id, $variation_id ) ) {
				continue;
			}
			WC()->cart->add_to_cart( $product_id, $quantity, $variation_id, $variation );
		}

		// Optional discount: /?wani_cart=TOKEN&wani_coupon=SAVE10
		if ( ! empty( $_GET['wani_coupon'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			$code = wc_format_coupon_code( sanitize_text_field( wp_unslash( $_GET['wani_coupon'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
			if ( '' !== $code && ! WC()->cart->has_discount( $code ) ) {
				WC()->cart->apply_coupon( $code );
			}
		}

		// Pre-fill checkout fields that are still empty (guests only: nothing is ever written to a customer account).
		if ( ! $logged_in && WC()->customer ) {
			if ( '' === (string) WC()->customer->get_billing_phone() && '' !== $row['phone'] ) {
				WC()->customer->set_billing_phone( $row['phone'] );
			}
			if ( '' === (string) WC()->customer->get_billing_email() && '' !== $row['email'] ) {
				WC()->customer->set_billing_email( $row['email'] );
			}
			if ( '' === (string) WC()->customer->get_billing_first_name() && '' !== $row['first_name'] ) {
				WC()->customer->set_billing_first_name( $row['first_name'] );
			}
			if ( '' === (string) WC()->customer->get_billing_last_name() && '' !== $row['last_name'] ) {
				WC()->customer->set_billing_last_name( $row['last_name'] );
			}
			WC()->customer->save();
		}

		self::update_row( (int) $row['id'], array( 'clicked_at' => Wani_Util::now_mysql() ) );
		Wani_Queue::enqueue(
			'cart.link_clicked',
			array(
				'cart_id'    => $row['cart_id'],
				'clicked_at' => gmdate( 'c' ),
			)
		);

		do_action( 'wani_cart_recovery_link_used', $row );

		$target = add_query_arg(
			array(
				'utm_source'   => 'wani',
				'utm_medium'   => 'whatsapp',
				'utm_campaign' => 'cart_recovery',
			),
			wc_get_checkout_url()
		);
		wp_safe_redirect( $target );
		exit;
	}

	/**
	 * Whether the current logged-in user is the person the stored cart belongs to.
	 *
	 * @param array $row Stored cart row.
	 * @return bool
	 */
	private static function user_owns_row( array $row ) {
		$user = wp_get_current_user();
		if ( ! $user->exists() ) {
			return false;
		}

		$row_email = strtolower( trim( (string) $row['email'] ) );
		if ( '' !== $row_email ) {
			$mine = array( strtolower( (string) $user->user_email ) );
			if ( WC()->customer ) {
				$mine[] = strtolower( (string) WC()->customer->get_billing_email() );
			}
			if ( in_array( $row_email, $mine, true ) ) {
				return true;
			}
		}

		$row_phone = trim( (string) $row['phone'] );
		if ( '' !== $row_phone && WC()->customer ) {
			$country = (string) WC()->customer->get_billing_country();
			$mine    = Wani_Util::e164( Wani_Util::ascii_digits( (string) WC()->customer->get_billing_phone() ), $country );
			$theirs  = Wani_Util::e164( Wani_Util::ascii_digits( $row_phone ), $country );
			if ( strlen( $mine ) >= 8 && $mine === $theirs ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the product (or variation) is already in the cart.
	 *
	 * @param int $product_id   Product id.
	 * @param int $variation_id Variation id.
	 * @return bool
	 */
	private static function cart_has( $product_id, $variation_id ) {
		foreach ( WC()->cart->get_cart() as $cart_item ) {
			if ( (int) $cart_item['product_id'] === $product_id && (int) $cart_item['variation_id'] === $variation_id ) {
				return true;
			}
		}
		return false;
	}

	// -------------------------------------------------------------------------
	// Conversion
	// -------------------------------------------------------------------------

	/**
	 * Remember which cart an order came from (classic and blocks checkout).
	 *
	 * @param WC_Order $order Order being created.
	 */
	public static function attach_to_order( $order ) {
		if ( ! $order instanceof WC_Order || ! function_exists( 'WC' ) || ! WC()->session ) {
			return;
		}
		$cart_id = (string) WC()->session->get( self::SESSION_ID );
		if ( '' === $cart_id ) {
			return;
		}
		$order->update_meta_data( Wani_Orders::META_CART, $cart_id );
		if ( WC()->session->get( self::SESSION_LINK ) ) {
			$order->update_meta_data( Wani_Orders::META_LINK, '1' );
		}
		self::$order_in_progress = true;
	}

	/**
	 * Order received page: start a fresh cart identity next time.
	 */
	public static function reset_session() {
		if ( function_exists( 'WC' ) && WC()->session ) {
			WC()->session->__unset( self::SESSION_ID );
			WC()->session->__unset( self::SESSION_LINK );
		}
	}

	/**
	 * An order was confirmed: close the cart and tell Wani.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function mark_converted( $order ) {
		if ( ! $order instanceof WC_Order || ! Wani_Settings::is_connected() ) {
			return;
		}
		$cart_id = (string) $order->get_meta( Wani_Orders::META_CART );
		if ( '' === $cart_id ) {
			return;
		}
		$row = self::get_row( $cart_id );
		if ( $row ) {
			self::update_row( (int) $row['id'], array( 'status' => 'converted', 'updated_at' => Wani_Util::now_mysql() ) );
		}

		$country = $order->get_billing_country();
		$phone   = $order->get_billing_phone();
		Wani_Queue::enqueue(
			'cart.converted',
			array(
				'cart_id'           => $cart_id,
				'order_id'          => (int) $order->get_id(),
				'order_number'      => (string) $order->get_order_number(),
				'total'             => (float) $order->get_total(),
				'currency'          => $order->get_currency(),
				'phone_e164'        => Wani_Util::e164( $phone, $country ),
				'email'             => $order->get_billing_email(),
				'via_recovery_link' => (bool) $order->get_meta( Wani_Orders::META_LINK ),
			)
		);
	}

	// -------------------------------------------------------------------------
	// Storage helpers
	// -------------------------------------------------------------------------

	/**
	 * @param string $cart_id Cart id.
	 * @return array|null
	 */
	private static function get_row( $cart_id ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE cart_id = %s', self::table(), $cart_id ), ARRAY_A ); // phpcs:ignore WordPress.DB
		return $row ? $row : null;
	}

	/**
	 * @param int   $id     Row id.
	 * @param array $fields Columns to update.
	 */
	private static function update_row( $id, array $fields ) {
		global $wpdb;
		$wpdb->update( self::table(), $fields, array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Unique, URL-safe token.
	 *
	 * @return string
	 */
	private static function new_token() {
		global $wpdb;
		do {
			$token  = wp_generate_password( 10, false, false );
			$exists = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE token = %s', self::table(), $token ) ); // phpcs:ignore WordPress.DB
		} while ( $exists );
		return $token;
	}

	/**
	 * Delete carts that can no longer be recovered.
	 */
	public static function cleanup() {
		global $wpdb;
		$days = max( 1, (int) Wani_Settings::get( 'recovery_ttl', 30 ) ) * 2;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE updated_at < %s', self::table(), Wani_Util::now_mysql( -$days * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB
	}

	// -------------------------------------------------------------------------
	// Privacy exporter / eraser
	// -------------------------------------------------------------------------

	/**
	 * @param array $exporters Registered exporters.
	 * @return array
	 */
	public static function register_exporter( $exporters ) {
		$exporters['wani-for-woocommerce'] = array(
			'exporter_friendly_name' => __( 'Wani abandoned carts', 'wani-for-woocommerce' ),
			'callback'               => array( __CLASS__, 'export_personal_data' ),
		);
		return $exporters;
	}

	/**
	 * @param array $erasers Registered erasers.
	 * @return array
	 */
	public static function register_eraser( $erasers ) {
		$erasers['wani-for-woocommerce'] = array(
			'eraser_friendly_name' => __( 'Wani abandoned carts', 'wani-for-woocommerce' ),
			'callback'             => array( __CLASS__, 'erase_personal_data' ),
		);
		return $erasers;
	}

	/**
	 * @param string $email Email address of the data subject.
	 * @return array
	 */
	public static function export_personal_data( $email ) {
		global $wpdb;
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE email = %s', self::table(), $email ), ARRAY_A ); // phpcs:ignore WordPress.DB
		$items = array();
		foreach ( (array) $rows as $row ) {
			$items[] = array(
				'group_id'    => 'wani-carts',
				'group_label' => __( 'Wani abandoned carts', 'wani-for-woocommerce' ),
				'item_id'     => 'wani-cart-' . $row['id'],
				'data'        => array(
					array( 'name' => __( 'Phone', 'wani-for-woocommerce' ), 'value' => $row['phone'] ),
					array( 'name' => __( 'Email', 'wani-for-woocommerce' ), 'value' => $row['email'] ),
					array( 'name' => __( 'Total', 'wani-for-woocommerce' ), 'value' => $row['total'] . ' ' . $row['currency'] ),
					array( 'name' => __( 'Last updated', 'wani-for-woocommerce' ), 'value' => $row['updated_at'] . ' UTC' ),
				),
			);
		}
		return array( 'data' => $items, 'done' => true );
	}

	/**
	 * @param string $email Email address of the data subject.
	 * @return array
	 */
	public static function erase_personal_data( $email ) {
		global $wpdb;
		$removed = (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE email = %s', self::table(), $email ) ); // phpcs:ignore WordPress.DB
		return array(
			'items_removed'  => $removed > 0,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}
}
