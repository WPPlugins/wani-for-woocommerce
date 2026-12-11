<?php
/**
 * Product sync for the Wani AI sales agent. The store PUSHES products, so Wani
 * never needs WooCommerce REST keys.
 *
 *  - Full sync: batches of 40 published products, driven by Action Scheduler.
 *    The last batch carries is_last=true so Wani can deactivate products that
 *    no longer exist.
 *  - Incremental: any product/variation/stock change is coalesced for 60
 *    seconds and pushed as product.updated.
 *
 * Field names follow the WooCommerce REST v3 product shape.
 *
 * @package WaniForWooCommerce
 */

defined( 'ABSPATH' ) || exit;

final class Wani_Products {

	const HOOK_BATCH = 'wani_products_sync_batch';
	const HOOK_PUSH  = 'wani_product_push';
	const HOOK_FULL  = 'wani_products_full_sync';
	const OPT_SYNC   = 'wani_wc_products_sync';
	const BATCH_SIZE = 40;

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( self::HOOK_BATCH, array( __CLASS__, 'run_batch' ), 10, 3 );
		add_action( self::HOOK_PUSH, array( __CLASS__, 'run_push' ), 10, 1 );
		add_action( self::HOOK_FULL, array( __CLASS__, 'start_full_sync' ), 10, 0 );

		add_action( 'woocommerce_new_product', array( __CLASS__, 'on_product_saved' ), 20, 1 );
		add_action( 'woocommerce_update_product', array( __CLASS__, 'on_product_saved' ), 20, 1 );
		add_action( 'woocommerce_new_product_variation', array( __CLASS__, 'on_variation_saved' ), 20, 1 );
		add_action( 'woocommerce_update_product_variation', array( __CLASS__, 'on_variation_saved' ), 20, 1 );
		add_action( 'woocommerce_product_set_stock', array( __CLASS__, 'on_stock_changed' ), 20, 1 );
		add_action( 'woocommerce_variation_set_stock', array( __CLASS__, 'on_stock_changed' ), 20, 1 );
		add_action( 'wp_trash_post', array( __CLASS__, 'on_post_removed' ), 10, 1 );
		add_action( 'before_delete_post', array( __CLASS__, 'on_post_removed' ), 10, 1 );
	}

	/**
	 * Whether product sync is active.
	 *
	 * @return bool
	 */
	private static function enabled() {
		return Wani_Settings::is_connected() && Wani_Settings::feature( 'products' );
	}

	/**
	 * Last full-sync state for the admin screen.
	 *
	 * @return array
	 */
	public static function state() {
		$state = get_option( self::OPT_SYNC, array() );
		return is_array( $state ) ? $state : array();
	}

	/**
	 * @param int $product_id Product id.
	 */
	public static function on_product_saved( $product_id ) {
		if ( self::enabled() ) {
			self::schedule_push( (int) $product_id );
		}
	}

	/**
	 * @param int $variation_id Variation id.
	 */
	public static function on_variation_saved( $variation_id ) {
		if ( ! self::enabled() ) {
			return;
		}
		$parent_id = (int) wp_get_post_parent_id( (int) $variation_id );
		if ( $parent_id > 0 ) {
			self::schedule_push( $parent_id );
		}
	}

	/**
	 * @param WC_Product $product Product or variation whose stock changed.
	 */
	public static function on_stock_changed( $product ) {
		if ( ! self::enabled() || ! $product instanceof WC_Product ) {
			return;
		}
		$parent = (int) $product->get_parent_id();
		self::schedule_push( $parent > 0 ? $parent : (int) $product->get_id() );
	}

	/**
	 * @param int $post_id Post id being trashed or deleted.
	 */
	public static function on_post_removed( $post_id ) {
		if ( ! self::enabled() || 'product' !== get_post_type( $post_id ) ) {
			return;
		}
		Wani_Queue::enqueue( 'product.deleted', array( 'id' => (int) $post_id ) );
	}

	/**
	 * Coalesce changes: at most one pending push per product. A burst (CSV
	 * import, bulk edit) falls back to one full re-sync instead of thousands of jobs.
	 *
	 * @param int $product_id Product id.
	 */
	private static function schedule_push( $product_id ) {
		if ( $product_id <= 0 ) {
			return;
		}

		$burst = (int) get_transient( 'wani_push_burst' );
		set_transient( 'wani_push_burst', $burst + 1, 10 * MINUTE_IN_SECONDS );
		if ( $burst > 200 ) {
			if ( function_exists( 'as_has_scheduled_action' ) && function_exists( 'as_schedule_single_action' )
				&& ! as_has_scheduled_action( self::HOOK_FULL, array(), Wani_Queue::GROUP ) ) {
				as_schedule_single_action( time() + 15 * MINUTE_IN_SECONDS, self::HOOK_FULL, array(), Wani_Queue::GROUP );
			}
			return;
		}

		if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::HOOK_PUSH, array( $product_id ), Wani_Queue::GROUP ) ) {
			return;
		}
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + 60, self::HOOK_PUSH, array( $product_id ), Wani_Queue::GROUP );
		} else {
			wp_schedule_single_event( time() + 60, self::HOOK_PUSH, array( $product_id ) );
		}
	}

	/**
	 * Job: push one product.
	 *
	 * @param int $product_id Product id.
	 */
	public static function run_push( $product_id ) {
		if ( ! self::enabled() ) {
			return;
		}
		$product = wc_get_product( (int) $product_id );
		if ( $product instanceof WC_Product && $product->is_type( 'variation' ) ) {
			$product = wc_get_product( $product->get_parent_id() );
		}
		if ( ! $product instanceof WC_Product || 'trash' === $product->get_status() ) {
			Wani_Queue::enqueue( 'product.deleted', array( 'id' => (int) $product_id ) );
			return;
		}
		Wani_Queue::enqueue( 'product.updated', self::payload( $product ) );
	}

	/**
	 * Start a full re-sync.
	 *
	 * @param int $delay Seconds before the first batch.
	 * @return bool
	 */
	public static function start_full_sync( $delay = 0 ) {
		if ( ! self::enabled() ) {
			return false;
		}
		$sync_id = wp_generate_uuid4();
		update_option(
			self::OPT_SYNC,
			array(
				'sync_id'     => $sync_id,
				'status'      => 'running',
				'started_at'  => time(),
				'finished_at' => 0,
				'sent'        => 0,
				'total'       => 0,
				'error'       => '',
			),
			false
		);
		self::schedule_batch( $sync_id, 1, 0, (int) $delay );
		return true;
	}

	/**
	 * Abort a running sync (on disconnect).
	 */
	public static function cancel() {
		delete_option( self::OPT_SYNC );
	}

	/**
	 * @param string $sync_id Sync id.
	 * @param int    $page    Page number (1-based).
	 * @param int    $attempt Retry counter.
	 * @param int    $delay   Seconds.
	 */
	private static function schedule_batch( $sync_id, $page, $attempt, $delay = 0 ) {
		$args = array( $sync_id, (int) $page, (int) $attempt );
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + max( 0, (int) $delay ), self::HOOK_BATCH, $args, Wani_Queue::GROUP );
		} else {
			wp_schedule_single_event( time() + max( 1, (int) $delay ), self::HOOK_BATCH, $args );
		}
	}

	/**
	 * Job: send one batch of a full sync.
	 *
	 * @param string $sync_id Sync id.
	 * @param int    $page    Page number.
	 * @param int    $attempt Retry counter.
	 */
	public static function run_batch( $sync_id, $page = 1, $attempt = 0 ) {
		$state = self::state();
		if ( empty( $state['sync_id'] ) || $state['sync_id'] !== $sync_id || 'running' !== $state['status'] ) {
			return;
		}
		if ( ! self::enabled() ) {
			self::finish( $state, 'failed', 'Product sync is disabled or the store is disconnected.' );
			return;
		}

		$page   = max( 1, (int) $page );
		$result = wc_get_products(
			array(
				'status'   => 'publish',
				'limit'    => self::BATCH_SIZE,
				'page'     => $page,
				'paginate' => true,
				'orderby'  => 'ID',
				'order'    => 'ASC',
			)
		);

		$products = array();
		foreach ( $result->products as $product ) {
			$products[] = self::payload( $product );
		}
		$total_pages = max( 1, (int) $result->max_num_pages );
		$is_last     = ( $page >= $total_pages );

		$response = Wani_Client::post(
			'products',
			array(
				'sync_id'     => $sync_id,
				'page'        => $page,
				'total_pages' => $total_pages,
				'total'       => (int) $result->total,
				'is_last'     => $is_last,
				'products'    => $products,
			),
			true,
			45
		);

		if ( $response['ok'] ) {
			$state['sent']  = (int) $state['sent'] + count( $products );
			$state['total'] = (int) $result->total;
			if ( $is_last ) {
				self::finish( $state, 'done', '' );
			} else {
				update_option( self::OPT_SYNC, $state, false );
				self::schedule_batch( $sync_id, $page + 1, 0, 1 );
			}
			return;
		}

		$backoff = array( 60, 300, 1800, 7200 );
		if ( $response['retryable'] && (int) $attempt < count( $backoff ) ) {
			self::schedule_batch( $sync_id, $page, (int) $attempt + 1, $backoff[ (int) $attempt ] );
			return;
		}
		self::finish( $state, 'failed', (string) $response['error'] );
	}

	/**
	 * @param array  $state  Sync state.
	 * @param string $status done|failed.
	 * @param string $error  Error message.
	 */
	private static function finish( array $state, $status, $error ) {
		$state['status']      = $status;
		$state['finished_at'] = time();
		$state['error']       = substr( (string) $error, 0, 200 );
		update_option( self::OPT_SYNC, $state, false );
	}

	/**
	 * Product payload (REST v3 field names).
	 *
	 * @param WC_Product $product Product.
	 * @return array
	 */
	public static function payload( WC_Product $product ) {
		$price         = $product->get_price();
		$regular_price = $product->get_regular_price();
		$sale_price    = $product->get_sale_price();

		if ( $product->is_type( 'variable' ) && method_exists( $product, 'get_variation_price' ) ) {
			$price         = $product->get_variation_price( 'min', false );
			$regular_price = $product->get_variation_regular_price( 'min', false );
			$sale_price    = '';
		}

		$image_ids = array_merge( array( $product->get_image_id() ), $product->get_gallery_image_ids() );
		$images    = array();
		foreach ( $image_ids as $image_id ) {
			$src = $image_id ? wp_get_attachment_image_url( (int) $image_id, 'large' ) : '';
			if ( $src ) {
				$images[] = array( 'src' => $src );
			}
		}

		$categories = array();
		foreach ( (array) wc_get_product_terms( $product->get_id(), 'product_cat', array( 'fields' => 'names' ) ) as $name ) {
			$categories[] = array( 'name' => (string) $name );
		}
		$tags = array();
		foreach ( (array) wc_get_product_terms( $product->get_id(), 'product_tag', array( 'fields' => 'names' ) ) as $name ) {
			$tags[] = array( 'name' => (string) $name );
		}

		$variations = array();
		if ( $product->is_type( 'variable' ) ) {
			foreach ( array_slice( $product->get_children(), 0, 50 ) as $variation_id ) {
				$variation = wc_get_product( $variation_id );
				if ( ! $variation instanceof WC_Product_Variation ) {
					continue;
				}
				$variations[] = array(
					'id'             => (int) $variation->get_id(),
					'sku'            => $variation->get_sku(),
					'price'          => (string) $variation->get_price(),
					'regular_price'  => (string) $variation->get_regular_price(),
					'sale_price'     => (string) $variation->get_sale_price(),
					'stock_quantity' => $variation->get_manage_stock() ? $variation->get_stock_quantity() : null,
					'stock_status'   => $variation->get_stock_status(),
					'attributes'     => Wani_Util::plain( wc_get_formatted_variation( $variation, true, true, false ) ),
				);
			}
		}

		$data = array(
			'id'                => (int) $product->get_id(),
			'type'              => $product->get_type(),
			'name'              => $product->get_name(),
			'sku'               => $product->get_sku(),
			'status'            => $product->get_status(),
			'permalink'         => $product->get_permalink(),
			'description'       => Wani_Util::plain( $product->get_description(), 5000 ),
			'short_description' => Wani_Util::plain( $product->get_short_description(), 1000 ),
			'price'             => (string) $price,
			'regular_price'     => (string) $regular_price,
			'sale_price'        => (string) $sale_price,
			'currency'          => get_woocommerce_currency(),
			'stock_quantity'    => $product->get_manage_stock() ? $product->get_stock_quantity() : null,
			'stock_status'      => $product->get_stock_status(),
			'images'            => $images,
			'categories'        => $categories,
			'tags'              => $tags,
			'variations'        => $variations,
			'date_modified'     => Wani_Util::iso( $product->get_date_modified() ),
		);

		return (array) apply_filters( 'wani_product_payload', $data, $product );
	}
}
