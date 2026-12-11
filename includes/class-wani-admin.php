<?php
/**
 * Admin screen: WooCommerce > Wani.
 *
 * @package WaniForWooCommerce
 */

defined( 'ABSPATH' ) || exit;

final class Wani_Admin {

	const SLUG = 'wani-for-woocommerce';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_init', array( __CLASS__, 'privacy_content' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( WANI_WC_FILE ), array( __CLASS__, 'action_links' ) );

		$actions = array( 'connect', 'disconnect', 'save', 'test', 'resync', 'retry' );
		foreach ( $actions as $action ) {
			add_action( 'admin_post_wani_' . $action, array( __CLASS__, 'handle_' . $action ) );
		}
	}

	/**
	 * URL of the settings page.
	 *
	 * @return string
	 */
	public static function url() {
		return admin_url( 'admin.php?page=' . self::SLUG );
	}

	/**
	 * Menu entry under WooCommerce.
	 */
	public static function menu() {
		add_submenu_page(
			'woocommerce',
			__( 'Wani', 'wani-for-woocommerce' ),
			__( 'Wani', 'wani-for-woocommerce' ),
			'manage_woocommerce',
			self::SLUG,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * Styles and the connection-code helper, for our screen only.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public static function assets( $hook ) {
		if ( 'woocommerce_page_' . self::SLUG !== $hook ) {
			return;
		}
		wp_enqueue_style( 'wani-admin', WANI_WC_URL . 'assets/css/admin.css', array(), WANI_WC_VERSION );
		// Pre-fills the connection code when the Wani dashboard opens this page with #code=...
		wp_enqueue_script( 'wani-admin-connect', WANI_WC_URL . 'assets/js/admin-connect.js', array(), WANI_WC_VERSION, true );
	}

	/**
	 * "Settings" link on the Plugins screen.
	 *
	 * @param array $links Existing links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'wani-for-woocommerce' ) . '</a>' );
		return $links;
	}

	/**
	 * Suggested text for the site's privacy policy page.
	 */
	public static function privacy_content() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text = __( 'When you use this store, the contents of your cart, your phone number, email and name (as typed at checkout), and your order details are sent to Wani (aiwni.com), our messaging provider, so we can send you order updates and reminders about items you left in your cart over WhatsApp or email. You can ask us to erase this data at any time.', 'wani-for-woocommerce' );
		wp_add_privacy_policy_content( 'Wani for WooCommerce', wp_kses_post( wpautop( $text ) ) );
	}

	// -------------------------------------------------------------------------
	// Form handlers
	// -------------------------------------------------------------------------

	/**
	 * Capability check shared by every admin-post handler (each handler verifies its own nonce).
	 */
	private static function require_capability() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'wani-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * Show a message on the next page load.
	 *
	 * @param string $type    success|error|info.
	 * @param string $message Text.
	 */
	private static function flash( $type, $message ) {
		set_transient( 'wani_flash_' . get_current_user_id(), array( $type, $message ), 60 );
	}

	/**
	 * Back to the settings page.
	 */
	private static function back() {
		wp_safe_redirect( self::url() );
		exit;
	}

	public static function handle_connect() {
		check_admin_referer( 'wani_connect' );
		self::require_capability();
		$code   = isset( $_POST['wani_code'] ) ? sanitize_text_field( wp_unslash( $_POST['wani_code'] ) ) : '';
		$result = Wani_Connection::connect( $code );
		if ( is_wp_error( $result ) ) {
			self::flash( 'error', $result->get_error_message() );
		} else {
			self::flash( 'success', __( 'Connected to Wani. Your products are syncing in the background.', 'wani-for-woocommerce' ) );
		}
		self::back();
	}

	public static function handle_disconnect() {
		check_admin_referer( 'wani_disconnect' );
		self::require_capability();
		Wani_Connection::disconnect();
		self::flash( 'success', __( 'Disconnected from Wani.', 'wani-for-woocommerce' ) );
		self::back();
	}

	/**
	 * Keep only known order statuses.
	 *
	 * @param array $raw     Submitted values.
	 * @param array $allowed Valid status slugs (without the wc- prefix).
	 * @return string[]
	 */
	private static function pick_statuses( array $raw, array $allowed ) {
		return array_values( array_intersect( array_map( 'sanitize_key', $raw ), $allowed ) );
	}

	public static function handle_save() {
		check_admin_referer( 'wani_save' );
		self::require_capability();

		$statuses = array();
		foreach ( array_keys( wc_get_order_statuses() ) as $key ) {
			$statuses[] = preg_replace( '/^wc-/', '', $key );
		}
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised in pick_statuses().
		$confirm_raw = isset( $_POST['confirm_statuses'] ) ? (array) wp_unslash( $_POST['confirm_statuses'] ) : array();
		$shipped_raw = isset( $_POST['shipped_statuses'] ) ? (array) wp_unslash( $_POST['shipped_statuses'] ) : array();
		// phpcs:enable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		Wani_Settings::update(
			array(
				'feature_orders'   => empty( $_POST['feature_orders'] ) ? 0 : 1,
				'feature_coupons'  => empty( $_POST['feature_coupons'] ) ? 0 : 1,
				'feature_products' => empty( $_POST['feature_products'] ) ? 0 : 1,
				'feature_carts'    => empty( $_POST['feature_carts'] ) ? 0 : 1,
				'feature_cancel'   => empty( $_POST['feature_cancel'] ) ? 0 : 1,
				'confirm_statuses' => self::pick_statuses( $confirm_raw, $statuses ),
				'shipped_statuses' => self::pick_statuses( $shipped_raw, $statuses ),
				'cart_notice'      => isset( $_POST['cart_notice'] ) ? sanitize_text_field( wp_unslash( $_POST['cart_notice'] ) ) : '',
				'recovery_ttl'     => isset( $_POST['recovery_ttl'] ) ? min( 90, max( 1, absint( $_POST['recovery_ttl'] ) ) ) : 30,
			)
		);
		self::flash( 'success', __( 'Settings saved.', 'wani-for-woocommerce' ) );
		self::back();
	}

	public static function handle_test() {
		check_admin_referer( 'wani_test' );
		self::require_capability();
		$result = Wani_Connection::heartbeat();
		if ( $result['ok'] ) {
			self::flash( 'success', __( 'Connection is working.', 'wani-for-woocommerce' ) );
		} else {
			/* translators: %s: error message */
			self::flash( 'error', sprintf( __( 'Connection test failed: %s', 'wani-for-woocommerce' ), (string) $result['error'] ) );
		}
		self::back();
	}

	public static function handle_resync() {
		check_admin_referer( 'wani_resync' );
		self::require_capability();
		if ( Wani_Products::start_full_sync() ) {
			self::flash( 'success', __( 'Product sync started. It runs in the background.', 'wani-for-woocommerce' ) );
		} else {
			self::flash( 'error', __( 'Product sync is turned off or the store is not connected.', 'wani-for-woocommerce' ) );
		}
		self::back();
	}

	public static function handle_retry() {
		check_admin_referer( 'wani_retry' );
		self::require_capability();
		$count = Wani_Queue::retry_failed();
		/* translators: %d: number of events */
		self::flash( 'success', sprintf( _n( '%d failed event was queued again.', '%d failed events were queued again.', $count, 'wani-for-woocommerce' ), $count ) );
		self::back();
	}

	// -------------------------------------------------------------------------
	// Rendering
	// -------------------------------------------------------------------------

	/**
	 * Render a form that posts to admin-post.php.
	 *
	 * @param string $action  Action name without the "wani_" prefix.
	 * @param string $label   Button label.
	 * @param string $class   Button class.
	 * @param string $confirm Optional JS confirm text.
	 */
	private static function button_form( $action, $label, $class = 'button', $confirm = '' ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="wani-inline-form">';
		echo '<input type="hidden" name="action" value="wani_' . esc_attr( $action ) . '" />';
		wp_nonce_field( 'wani_' . $action );
		$onclick = '' !== $confirm ? ' onclick="return confirm(' . esc_attr( wp_json_encode( $confirm ) ) . ');"' : '';
		echo '<button type="submit" class="' . esc_attr( $class ) . '"' . $onclick . '>' . esc_html( $label ) . '</button>'; // phpcs:ignore WordPress.Security.EscapeOutput -- $onclick is escaped above.
		echo '</form>';
	}

	/**
	 * Checkbox list of order statuses.
	 *
	 * @param string $name     Field name.
	 * @param array  $selected Selected slugs.
	 */
	private static function status_checkboxes( $name, array $selected ) {
		echo '<div class="wani-checks">';
		foreach ( wc_get_order_statuses() as $key => $label ) {
			$slug = preg_replace( '/^wc-/', '', $key );
			printf(
				'<label><input type="checkbox" name="%s[]" value="%s" %s /> %s</label>',
				esc_attr( $name ),
				esc_attr( $slug ),
				checked( in_array( $slug, $selected, true ), true, false ),
				esc_html( $label )
			);
		}
		echo '</div>';
	}

	/**
	 * Environment checks shown at the bottom of the page.
	 *
	 * @return array List of array( label, value, level ).
	 */
	private static function diagnostics() {
		$info  = Wani_Connection::site_info();
		$rows  = array();
		$https = ( 0 === strpos( home_url(), 'https://' ) );

		$rows[] = array( __( 'Plugin version', 'wani-for-woocommerce' ), WANI_WC_VERSION, 'ok' );
		$rows[] = array( 'WordPress / WooCommerce / PHP', $info['wp_version'] . ' / ' . $info['wc_version'] . ' / ' . $info['php_version'], 'ok' );
		$rows[] = array( __( 'Checkout type', 'wani-for-woocommerce' ), 'blocks' === $info['checkout'] ? __( 'Checkout block', 'wani-for-woocommerce' ) : __( 'Classic checkout', 'wani-for-woocommerce' ), 'ok' );
		$rows[] = array( __( 'Order storage', 'wani-for-woocommerce' ), $info['hpos'] ? 'HPOS' : 'Posts', 'ok' );
		$rows[] = array( __( 'HTTPS', 'wani-for-woocommerce' ), $https ? __( 'Yes', 'wani-for-woocommerce' ) : __( 'No (recovery links should use HTTPS)', 'wani-for-woocommerce' ), $https ? 'ok' : 'warn' );
		$rows[] = array(
			__( 'Background jobs', 'wani-for-woocommerce' ),
			function_exists( 'as_schedule_single_action' ) ? __( 'Action Scheduler available', 'wani-for-woocommerce' ) : __( 'Action Scheduler missing (falling back to WP-Cron)', 'wani-for-woocommerce' ),
			function_exists( 'as_schedule_single_action' ) ? 'ok' : 'warn',
		);
		$cron_off = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		$rows[]   = array(
			__( 'WP-Cron', 'wani-for-woocommerce' ),
			$cron_off ? __( 'Disabled in wp-config.php: make sure a real cron calls wp-cron.php', 'wani-for-woocommerce' ) : __( 'Enabled', 'wani-for-woocommerce' ),
			$cron_off ? 'warn' : 'ok',
		);
		$rows[] = array( __( 'Wani API', 'wani-for-woocommerce' ), Wani_Settings::api_base(), 'ok' );
		return $rows;
	}

	/**
	 * Page output.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$connected  = Wani_Settings::is_connected();
		$connection = Wani_Settings::connection();
		$settings   = Wani_Settings::all();
		$health     = Wani_Settings::health();
		$queue      = Wani_Queue::stats();
		$sync       = Wani_Products::state();

		echo '<div class="wrap wani-wrap">';
		echo '<h1>' . esc_html__( 'Wani for WooCommerce', 'wani-for-woocommerce' ) . '</h1>';

		$flash = get_transient( 'wani_flash_' . get_current_user_id() );
		if ( is_array( $flash ) ) {
			delete_transient( 'wani_flash_' . get_current_user_id() );
			printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $flash[0] ), esc_html( $flash[1] ) );
		}

		// --- Connection card -------------------------------------------------
		echo '<div class="wani-card">';
		echo '<h2>' . esc_html__( 'Connection', 'wani-for-woocommerce' ) . '</h2>';

		if ( ! $connected ) {
			echo '<p><span class="wani-badge wani-bad">' . esc_html__( 'Not connected', 'wani-for-woocommerce' ) . '</span></p>';
			echo '<ol class="wani-steps">';
			echo '<li>' . esc_html__( 'Open your Wani dashboard and go to Channels > WooCommerce.', 'wani-for-woocommerce' ) . '</li>';
			echo '<li>' . esc_html__( 'Click "Generate connection code" and copy the code.', 'wani-for-woocommerce' ) . '</li>';
			echo '<li>' . esc_html__( 'Paste it below and press Connect. That is all: no API keys and no webhooks to create.', 'wani-for-woocommerce' ) . '</li>';
			echo '</ol>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			echo '<input type="hidden" name="action" value="wani_connect" />';
			wp_nonce_field( 'wani_connect' );
			echo '<p><input type="text" name="wani_code" class="regular-text" dir="ltr" autocomplete="off" placeholder="wani_xxxxxxxxxxxx" required /> ';
			echo '<button type="submit" class="button button-primary">' . esc_html__( 'Connect', 'wani-for-woocommerce' ) . '</button></p>';
			echo '</form>';
		} else {
			$state = isset( $health['state'] ) ? $health['state'] : 'ok';
			if ( 'ok' === $state ) {
				echo '<p><span class="wani-badge wani-good">' . esc_html__( 'Connected', 'wani-for-woocommerce' ) . '</span> ';
			} else {
				echo '<p><span class="wani-badge wani-bad">' . esc_html__( 'Problem', 'wani-for-woocommerce' ) . '</span> ';
				if ( ! empty( $health['message'] ) ) {
					echo esc_html( $health['message'] ) . ' ';
				}
			}
			if ( ! empty( $connection['store_name'] ) ) {
				echo '<strong>' . esc_html( $connection['store_name'] ) . '</strong>';
			}
			echo '</p>';
			if ( ! empty( $connection['connected_at'] ) ) {
				echo '<p class="description">' . esc_html(
					sprintf(
						/* translators: %s: date */
						__( 'Connected on %s', 'wani-for-woocommerce' ),
						wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $connection['connected_at'] )
					)
				) . '</p>';
			}
			echo '<div class="wani-actions">';
			self::button_form( 'test', __( 'Test connection', 'wani-for-woocommerce' ) );
			self::button_form( 'disconnect', __( 'Disconnect', 'wani-for-woocommerce' ), 'button button-link-delete', __( 'Disconnect this store from Wani?', 'wani-for-woocommerce' ) );
			echo '</div>';
		}
		echo '</div>';

		if ( $connected ) {
			// --- Settings ----------------------------------------------------
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			echo '<input type="hidden" name="action" value="wani_save" />';
			wp_nonce_field( 'wani_save' );

			echo '<div class="wani-card"><h2>' . esc_html__( 'What to send to Wani', 'wani-for-woocommerce' ) . '</h2>';
			$features = array(
				'orders'   => array( __( 'Orders', 'wani-for-woocommerce' ), __( 'Order confirmation and shipping updates.', 'wani-for-woocommerce' ) ),
				'carts'    => array( __( 'Abandoned carts', 'wani-for-woocommerce' ), __( 'Capture the cart once the customer types a phone or email at checkout, and create a recovery link.', 'wani-for-woocommerce' ) ),
				'products' => array( __( 'Products', 'wani-for-woocommerce' ), __( 'Keep the AI sales agent up to date with your catalog and stock.', 'wani-for-woocommerce' ) ),
				'coupons'  => array( __( 'Coupons', 'wani-for-woocommerce' ), __( 'Let Wani know your active discount codes.', 'wani-for-woocommerce' ) ),
				'cancel'   => array( __( 'Cancel orders from WhatsApp', 'wani-for-woocommerce' ), __( 'When a customer taps Cancel on a Wani message, cancel the order here. Only unpaid, on-hold and cash-on-delivery orders are cancelled; orders paid online get a note for you to review and refund.', 'wani-for-woocommerce' ) ),
			);
			foreach ( $features as $key => $feature ) {
				printf(
					'<p><label><input type="checkbox" name="feature_%1$s" value="1" %2$s /> <strong>%3$s</strong></label><br /><span class="description">%4$s</span></p>',
					esc_attr( $key ),
					checked( ! empty( $settings[ 'feature_' . $key ] ), true, false ),
					esc_html( $feature[0] ),
					esc_html( $feature[1] )
				);
			}
			echo '</div>';

			echo '<div class="wani-card"><h2>' . esc_html__( 'Order statuses', 'wani-for-woocommerce' ) . '</h2>';
			echo '<p><strong>' . esc_html__( 'Confirm the order when it first reaches:', 'wani-for-woocommerce' ) . '</strong><br /><span class="description">' . esc_html__( 'Unpaid (pending), failed and cancelled orders are not announced unless you select them.', 'wani-for-woocommerce' ) . '</span></p>';
			self::status_checkboxes( 'confirm_statuses', (array) $settings['confirm_statuses'] );
			echo '<p><strong>' . esc_html__( 'Treat these statuses as "shipped":', 'wani-for-woocommerce' ) . '</strong><br /><span class="description">' . esc_html__( 'Select your own status here if you use one such as "Shipped" or "Out for delivery".', 'wani-for-woocommerce' ) . '</span></p>';
			self::status_checkboxes( 'shipped_statuses', (array) $settings['shipped_statuses'] );
			echo '</div>';

			echo '<div class="wani-card"><h2>' . esc_html__( 'Abandoned cart options', 'wani-for-woocommerce' ) . '</h2>';
			echo '<p><label for="cart_notice"><strong>' . esc_html__( 'Notice under the checkout phone field (optional)', 'wani-for-woocommerce' ) . '</strong></label><br />';
			printf( '<input type="text" id="cart_notice" name="cart_notice" class="large-text" value="%s" />', esc_attr( (string) $settings['cart_notice'] ) );
			echo '<br /><span class="description">' . esc_html__( 'Example: We may contact you on WhatsApp about your order. Shown on the classic checkout only.', 'wani-for-woocommerce' ) . '</span></p>';
			echo '<p><label for="recovery_ttl"><strong>' . esc_html__( 'Recovery link validity (days)', 'wani-for-woocommerce' ) . '</strong></label><br />';
			printf( '<input type="number" id="recovery_ttl" name="recovery_ttl" min="1" max="90" value="%d" /></p>', (int) $settings['recovery_ttl'] );
			echo '</div>';

			echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Save changes', 'wani-for-woocommerce' ) . '</button></p>';
			echo '</form>';

			// --- Status & tools ---------------------------------------------
			echo '<div class="wani-card"><h2>' . esc_html__( 'Sync status', 'wani-for-woocommerce' ) . '</h2>';
			$sync_label = __( 'Never run', 'wani-for-woocommerce' );
			if ( ! empty( $sync['status'] ) ) {
				if ( 'running' === $sync['status'] ) {
					/* translators: %d: number of products */
					$sync_label = sprintf( __( 'Running (%d products sent so far)', 'wani-for-woocommerce' ), (int) $sync['sent'] );
				} elseif ( 'done' === $sync['status'] ) {
					/* translators: 1: number of products, 2: date */
					$sync_label = sprintf( __( 'Done: %1$d products, %2$s', 'wani-for-woocommerce' ), (int) $sync['sent'], wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $sync['finished_at'] ) );
				} else {
					/* translators: %s: error */
					$sync_label = sprintf( __( 'Failed: %s', 'wani-for-woocommerce' ), (string) $sync['error'] );
				}
			}
			echo '<table class="widefat striped wani-table"><tbody>';
			echo '<tr><td>' . esc_html__( 'Products', 'wani-for-woocommerce' ) . '</td><td>' . esc_html( $sync_label ) . '</td></tr>';
			echo '<tr><td>' . esc_html__( 'Events waiting to be sent', 'wani-for-woocommerce' ) . '</td><td>' . (int) ( $queue['pending'] + $queue['sending'] ) . '</td></tr>';
			echo '<tr><td>' . esc_html__( 'Events that failed', 'wani-for-woocommerce' ) . '</td><td>' . (int) $queue['failed'];
			$last_error = Wani_Queue::last_error();
			if ( '' !== $last_error && $queue['failed'] > 0 ) {
				echo ' <span class="description">(' . esc_html( $last_error ) . ')</span>';
			}
			echo '</td></tr>';
			echo '</tbody></table>';
			echo '<div class="wani-actions">';
			self::button_form( 'resync', __( 'Sync products now', 'wani-for-woocommerce' ) );
			if ( $queue['failed'] > 0 ) {
				self::button_form( 'retry', __( 'Retry failed events', 'wani-for-woocommerce' ) );
			}
			echo '</div></div>';
		}

		// --- Diagnostics ------------------------------------------------------
		echo '<div class="wani-card"><h2>' . esc_html__( 'System check', 'wani-for-woocommerce' ) . '</h2>';
		echo '<table class="widefat striped wani-table"><tbody>';
		foreach ( self::diagnostics() as $row ) {
			echo '<tr><td>' . esc_html( $row[0] ) . '</td><td>' . esc_html( $row[1] ) . ' <span class="wani-dot wani-' . esc_attr( $row[2] ) . '"></span></td></tr>';
		}
		echo '</tbody></table></div>';

		echo '</div>';
	}
}
