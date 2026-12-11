<?php
/**
 * Reliable delivery: every event is stored in an outbox table first, then sent
 * by an Action Scheduler job (bundled with WooCommerce) with exponential
 * back-off. Nothing is lost if Wani is briefly unreachable.
 *
 * @package WaniForWooCommerce
 */

defined( 'ABSPATH' ) || exit;

final class Wani_Queue {

	const HOOK         = 'wani_deliver_event';
	const GROUP        = 'wani';
	const MAX_ATTEMPTS = 7;

	/**
	 * Outbox table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'wani_outbox';
	}

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( self::HOOK, array( __CLASS__, 'deliver' ), 10, 1 );
		add_action( 'wani_housekeeping', array( __CLASS__, 'housekeeping' ) );
	}

	/**
	 * Store an event and schedule its delivery.
	 *
	 * @param string $event Event name, e.g. "order.created".
	 * @param array  $data  Event data.
	 * @param int    $delay Seconds before the first attempt.
	 * @return bool
	 */
	public static function enqueue( $event, array $data, $delay = 0 ) {
		if ( ! Wani_Settings::is_connected() ) {
			return false;
		}
		global $wpdb;

		$delivery_id = wp_generate_uuid4();
		$json        = wp_json_encode(
			array(
				'event'       => $event,
				'delivery_id' => $delivery_id,
				'occurred_at' => gmdate( 'c' ),
				'data'        => $data,
			)
		);
		if ( ! is_string( $json ) || '' === $json ) {
			return false;
		}

		$inserted = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::table(),
			array(
				'delivery_id' => $delivery_id,
				'event'       => substr( $event, 0, 64 ),
				'payload'     => $json,
				'status'      => 'pending',
				'attempts'    => 0,
				'created_at'  => Wani_Util::now_mysql(),
			),
			array( '%s', '%s', '%s', '%s', '%d', '%s' )
		);
		if ( ! $inserted ) {
			return false;
		}

		self::schedule( (int) $wpdb->insert_id, (int) $delay );
		return true;
	}

	/**
	 * Schedule a delivery job.
	 *
	 * @param int $id    Outbox row id.
	 * @param int $delay Seconds.
	 */
	private static function schedule( $id, $delay ) {
		$when = time() + max( 0, $delay );
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( $when, self::HOOK, array( $id ), self::GROUP );
		} else {
			wp_schedule_single_event( max( $when, time() + 5 ), self::HOOK, array( $id ) );
		}
	}

	/**
	 * Job callback: send one outbox row.
	 *
	 * @param int $id Outbox row id.
	 */
	public static function deliver( $id ) {
		global $wpdb;
		$table = self::table();
		$id    = (int) $id;

		// Claim the row so overlapping jobs never send it twice.
		$claimed = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "UPDATE %i SET status = 'sending', next_attempt_at = %s WHERE id = %d AND status = 'pending'", $table, Wani_Util::now_mysql(), $id )
		);
		if ( ! $claimed ) {
			return;
		}

		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $table, $id ), ARRAY_A ); // phpcs:ignore WordPress.DB
		if ( ! $row ) {
			return;
		}

		if ( ! Wani_Settings::is_connected() ) {
			$wpdb->delete( $table, array( 'id' => $id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return;
		}

		$result = Wani_Client::post( 'events', $row['payload'], true, 20 );

		if ( $result['ok'] ) {
			$wpdb->delete( $table, array( 'id' => $id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return;
		}

		$attempts = (int) $row['attempts'] + 1;
		$error    = substr( (string) $result['error'], 0, 250 );

		if ( $result['retryable'] && $attempts < self::MAX_ATTEMPTS ) {
			$backoff = array( 60, 300, 1800, 7200, 21600, 43200 );
			$delay   = isset( $backoff[ $attempts - 1 ] ) ? $backoff[ $attempts - 1 ] : 86400;
			$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$table,
				array(
					'status'          => 'pending',
					'attempts'        => $attempts,
					'last_error'      => $error,
					'next_attempt_at' => Wani_Util::now_mysql( $delay ),
				),
				array( 'id' => $id ),
				array( '%s', '%d', '%s', '%s' ),
				array( '%d' )
			);
			self::schedule( $id, $delay );
			return;
		}

		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$table,
			array(
				'status'     => 'failed',
				'attempts'   => $attempts,
				'last_error' => $error,
			),
			array( 'id' => $id ),
			array( '%s', '%d', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Row counts per status.
	 *
	 * @return array { pending:int, sending:int, failed:int }
	 */
	public static function stats() {
		global $wpdb;
		$table = self::table();
		$out   = array(
			'pending' => 0,
			'sending' => 0,
			'failed'  => 0,
		);
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) AS c FROM %i GROUP BY status', $table ), ARRAY_A ); // phpcs:ignore WordPress.DB
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				if ( isset( $out[ $row['status'] ] ) ) {
					$out[ $row['status'] ] = (int) $row['c'];
				}
			}
		}
		return $out;
	}

	/**
	 * Most recent failure message, for the admin screen.
	 *
	 * @return string
	 */
	public static function last_error() {
		global $wpdb;
		$table = self::table();
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT last_error FROM %i WHERE last_error IS NOT NULL ORDER BY id DESC LIMIT 1', $table ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Put every failed row back in the queue.
	 *
	 * @return int Number of rows re-queued.
	 */
	public static function retry_failed() {
		global $wpdb;
		$table = self::table();
		$ids   = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE status = 'failed' ORDER BY id ASC LIMIT 500", $table ) ); // phpcs:ignore WordPress.DB
		if ( empty( $ids ) ) {
			return 0;
		}
		foreach ( $ids as $id ) {
			$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$table,
				array(
					'status'          => 'pending',
					'attempts'        => 0,
					'next_attempt_at' => Wani_Util::now_mysql(),
				),
				array( 'id' => (int) $id ),
				array( '%s', '%d', '%s' ),
				array( '%d' )
			);
			self::schedule( (int) $id, 0 );
		}
		return count( $ids );
	}

	/**
	 * Remove everything (on disconnect).
	 */
	public static function purge() {
		global $wpdb;
		$table = self::table();
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $table ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Hourly maintenance: rescue stuck rows, drop old failures and expired carts.
	 */
	public static function housekeeping() {
		global $wpdb;
		$table = self::table();

		// A job that crashed mid-send leaves the row in "sending".
		$wpdb->query( // phpcs:ignore WordPress.DB
			$wpdb->prepare( "UPDATE %i SET status = 'pending' WHERE status = 'sending' AND next_attempt_at < %s", $table, Wani_Util::now_mysql( -600 ) )
		);

		// Pending rows with no scheduled job (e.g. the scheduler lost it).
		$stale = $wpdb->get_col( // phpcs:ignore WordPress.DB
			$wpdb->prepare( "SELECT id FROM %i WHERE status = 'pending' AND COALESCE(next_attempt_at, created_at) < %s ORDER BY id ASC LIMIT 100", $table, Wani_Util::now_mysql( -900 ) )
		);
		foreach ( (array) $stale as $id ) {
			$id = (int) $id;
			if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::HOOK, array( $id ), self::GROUP ) ) {
				continue;
			}
			self::schedule( $id, 0 );
		}

		// Old failures are not worth keeping.
		$wpdb->query( // phpcs:ignore WordPress.DB
			$wpdb->prepare( "DELETE FROM %i WHERE status = 'failed' AND created_at < %s", $table, Wani_Util::now_mysql( -14 * DAY_IN_SECONDS ) )
		);

		Wani_Cart::cleanup();
	}
}
