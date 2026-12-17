<?php
/**
 * The core's processed-events port over a plugin table.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Store;

use LiddieWooCommerce\Vendor\Liddie\PluginCore\Port\ProcessedEvents;

defined( 'ABSPATH' ) || exit;

/**
 * A durable set of keys, stored as SHA-256 hashes under a primary key, so remember() is one
 * INSERT IGNORE that only one request can win. It guards merchant notes only; money state
 * is guarded by OrderRepository::markPaid().
 */
final class ProcessedEventsTable implements ProcessedEvents {

	/**
	 * Records a key.
	 *
	 * @param string $key Event key (at most 200 printable ASCII characters).
	 * @return bool True when the key was new.
	 * @throws \RuntimeException When the table cannot be written.
	 */
	public function remember( string $key ): bool {
		$wpdb     = Db::wpdb();
		$inserted = Db::affected(
			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table, prepared inline; the compare-and-set must not be cached.
				(string) $wpdb->prepare(
					'INSERT IGNORE INTO %i (event_hash, created_at) VALUES (%s, %s)',
					Schema::events_table(),
					hash( 'sha256', $key ),
					gmdate( 'Y-m-d H:i:s' )
				)
			)
		);
		return 1 === $inserted;
	}

	/** Keys older than this are dropped: webhook replays are refused by their timestamp long before. */
	private const RETENTION_DAYS = 90;

	/**
	 * Drops keys older than the retention (scheduled), so the table does not grow without bound.
	 */
	public static function prune(): void {
		$wpdb = Db::wpdb();
		Db::affected(
			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table, prepared inline.
				(string) $wpdb->prepare(
					'DELETE FROM %i WHERE created_at < %s LIMIT 1000',
					Schema::events_table(),
					gmdate( 'Y-m-d H:i:s', time() - self::RETENTION_DAYS * DAY_IN_SECONDS )
				)
			)
		);
	}

	/**
	 * Removes a key whose note could not be written, so a retry writes it.
	 *
	 * @param string $key Event key.
	 */
	public function forget( string $key ): void {
		$wpdb = Db::wpdb();
		Db::affected(
			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table, prepared inline; the compare-and-set must not be cached.
				(string) $wpdb->prepare( 'DELETE FROM %i WHERE event_hash = %s', Schema::events_table(), hash( 'sha256', $key ) )
			)
		);
	}
}
