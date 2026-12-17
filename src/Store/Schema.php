<?php
/**
 * The plugin's own tables.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Two small tables give the money path its database-level guarantees:
 *
 * - `liddie_wc_paid_orders`: one row per order that a Liddie payment moved to paid. Its
 *   primary key makes "mark paid" a single INSERT IGNORE that only one request can win,
 *   whatever the order storage (HPOS or posts) and however many deliveries race.
 * - `liddie_wc_events`: the processed-events set of the core (one merchant note per event).
 */
final class Schema {

	private const DB_VERSION        = '1';
	private const DB_VERSION_OPTION = 'liddie_wc_db_version';

	/**
	 * Name of the paid-orders table.
	 */
	public static function paid_orders_table(): string {
		return Db::wpdb()->prefix . 'liddie_wc_paid_orders';
	}

	/**
	 * Name of the processed-events table.
	 */
	public static function events_table(): string {
		return Db::wpdb()->prefix . 'liddie_wc_events';
	}

	/**
	 * Creates or upgrades the tables when the stored schema version is older.
	 */
	public static function maybe_upgrade(): void {
		if ( get_option( self::DB_VERSION_OPTION ) !== self::DB_VERSION ) {
			self::install();
		}
	}

	/**
	 * Creates the tables (idempotent, dbDelta).
	 */
	public static function install(): void {
		$wpdb = Db::wpdb();
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$collate = $wpdb->get_charset_collate();
		$paid    = self::paid_orders_table();
		$events  = self::events_table();

		dbDelta(
			"CREATE TABLE {$paid} (
  order_id bigint(20) unsigned NOT NULL,
  payment_id char(24) NOT NULL,
  paid_at datetime NOT NULL,
  PRIMARY KEY  (order_id)
) {$collate};
CREATE TABLE {$events} (
  event_hash char(64) NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (event_hash)
) {$collate};"
		);

		update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
	}

	/**
	 * Drops the tables (uninstall only).
	 */
	public static function drop(): void {
		$wpdb = Db::wpdb();
		Db::affected(
			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Uninstall only: drops the plugin's own tables.
				(string) $wpdb->prepare( 'DROP TABLE IF EXISTS %i, %i', self::paid_orders_table(), self::events_table() ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- Same statement.
			)
		);
		delete_option( self::DB_VERSION_OPTION );
	}
}
