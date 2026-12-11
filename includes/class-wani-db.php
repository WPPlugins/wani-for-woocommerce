<?php
/**
 * Custom tables: delivery outbox and captured carts.
 *
 * @package WaniForWooCommerce
 */

defined( 'ABSPATH' ) || exit;

final class Wani_DB {

	const VERSION_OPTION = 'wani_wc_db_version';

	/**
	 * Create or update the tables.
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$outbox  = $wpdb->prefix . 'wani_outbox';
		$carts   = $wpdb->prefix . 'wani_carts';

		$sql_outbox = "CREATE TABLE {$outbox} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  delivery_id char(36) NOT NULL,
  event varchar(64) NOT NULL,
  payload longtext NOT NULL,
  status varchar(16) NOT NULL DEFAULT 'pending',
  attempts smallint(5) unsigned NOT NULL DEFAULT 0,
  last_error varchar(255) DEFAULT NULL,
  created_at datetime NOT NULL,
  next_attempt_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY status_next (status,next_attempt_at)
) {$charset};";

		$sql_carts = "CREATE TABLE {$carts} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  cart_id char(36) NOT NULL,
  token varchar(32) NOT NULL,
  phone varchar(40) NOT NULL DEFAULT '',
  phone_e164 varchar(24) NOT NULL DEFAULT '',
  email varchar(190) NOT NULL DEFAULT '',
  first_name varchar(100) NOT NULL DEFAULT '',
  last_name varchar(100) NOT NULL DEFAULT '',
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  items longtext,
  coupons text,
  total decimal(20,4) NOT NULL DEFAULT 0,
  currency varchar(8) NOT NULL DEFAULT '',
  status varchar(16) NOT NULL DEFAULT 'active',
  last_hash char(32) NOT NULL DEFAULT '',
  clicked_at datetime DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY cart_id (cart_id),
  UNIQUE KEY token (token),
  KEY email (email),
  KEY updated_at (updated_at)
) {$charset};";

		dbDelta( $sql_outbox );
		dbDelta( $sql_carts );

		update_option( self::VERSION_OPTION, WANI_WC_DB_VERSION, false );
	}

	/**
	 * Run install() when the stored schema version is outdated.
	 */
	public static function maybe_upgrade() {
		if ( get_option( self::VERSION_OPTION ) !== WANI_WC_DB_VERSION ) {
			self::install();
		}
	}

	/**
	 * Drop the tables (used by uninstall.php).
	 */
	public static function drop() {
		global $wpdb;
		foreach ( array( 'wani_outbox', 'wani_carts' ) as $table ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		}
		delete_option( self::VERSION_OPTION );
	}
}
