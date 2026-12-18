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
 * INSERT IGNORE that only one request can win. It guards merchant notes and remembers that a
 * payment once showed money received; money state is guarded by OrderRepository::markPaid().
 *
 * The core's "money was received for this payment" marker (`liddie:<order>:received:<payment>`)
 * is also written on the order itself (OrderRepository::META_RECEIVED), so the scheduled prune
 * of old rows and an uninstall never make an ended payment with money look clean again.
 */
final class ProcessedEventsTable implements ProcessedEvents {

	/** The core's received marker: order id and payment id. */
	private const RECEIVED_KEY = '/^liddie:([1-9]\d{0,18}):received:([0-9a-fA-F]{24})$/D';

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
		$received = self::received_key( $key );
		if ( null !== $received ) {
			OrderRepository::remember_received( $received[0], $received[1] );
		}
		return 1 === $inserted;
	}

	/**
	 * Whether a key is recorded, without recording it. A received marker also counts when
	 * only its copy on the order survived (old rows are pruned, an uninstall drops the table).
	 *
	 * @param string $key Event key.
	 * @throws \RuntimeException When the table cannot be read: never an answer of "not recorded".
	 */
	public function has( string $key ): bool {
		if ( $this->any( array( $key ) ) ) {
			return true;
		}
		$received = self::received_key( $key );
		return null !== $received && OrderRepository::was_received( $received[0], $received[1] );
	}

	/**
	 * Whether any of the keys is recorded in the table (one query).
	 *
	 * @param list<string> $keys Event keys.
	 * @throws \RuntimeException When the table cannot be read.
	 */
	public function any( array $keys ): bool {
		if ( array() === $keys ) {
			return false;
		}
		$wpdb   = Db::wpdb();
		$hashes = array_map( static fn ( string $key ): string => hash( 'sha256', $key ), $keys );
		$value  = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table, prepared inline; a marker must be read from the database itself.
			(string) $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- One %s placeholder per hash, built below.
				'SELECT COUNT(*) FROM %i WHERE event_hash IN (' . implode( ', ', array_fill( 0, count( $hashes ), '%s' ) ) . ')', // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- One %s placeholder per hash.
				Schema::events_table(),
				...$hashes
			)
		);
		if ( '' !== $wpdb->last_error || ! is_numeric( $value ) ) {
			throw new \RuntimeException( 'A plugin table could not be read' );
		}
		return (int) $value > 0;
	}

	/**
	 * The core's received marker of a payment.
	 *
	 * @param int    $order_id   Order id.
	 * @param string $payment_id Payment id.
	 */
	public static function received_key_for( int $order_id, string $payment_id ): string {
		return 'liddie:' . $order_id . ':received:' . $payment_id;
	}

	/**
	 * The order id and payment id of a received marker, or null for any other key.
	 *
	 * @param string $key Event key.
	 * @return array{0: int, 1: string}|null
	 */
	private static function received_key( string $key ): ?array {
		return 1 === preg_match( self::RECEIVED_KEY, $key, $m ) ? array( (int) $m[1], $m[2] ) : null;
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
