<?php
/**
 * The reconcile selection reaches every awaiting order within a bounded number of runs: the
 * newest never-checked orders first, then the least recently checked ones. Before, the scan
 * loaded only the newest orders, so an order outside them (a lost webhook on an older order)
 * was never read again.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Tests\Integration;

use Liddie\WooCommerce\Store\OrderRepository;

final class ReconcileReachTest extends IntegrationCase {

	/** A scan window far smaller than the orders, as 200 is in a store with more than 200. */
	private const SCAN = 3;

	/**
	 * @param list<int> $ids Orders the repository may see.
	 */
	private static function repository( array $ids ): OrderRepository {
		return new OrderRepository( static fn (): array => $ids, self::SCAN );
	}

	/**
	 * @param list<\LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain\Order> $orders Selection.
	 * @return list<int>
	 */
	private static function ids( array $orders ): array {
		return array_map( static fn ( $order ): int => (int) $order->id, $orders );
	}

	public function test_an_old_order_outside_the_scan_window_is_reached_within_bounded_runs(): void {
		$ids = array();
		foreach ( range( 1, 7 ) as $unused ) {
			$order = $this->order( '10.00', 'EUR' );
			$this->payment_for( $order );
			$ids[] = $order->get_id();
		}
		$repository = self::repository( $ids );
		$lost       = $ids[0];
		$now        = new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
		$since      = $now->modify( '-14 days' );
		// The oldest order was read long ago; its webhook was lost after that read. The six
		// newer ones were never read (the backlog a webhook-less period leaves).
		$repository->markChecked( (string) $lost, $now->modify( '-6 days' ) );

		$reached = null;
		for ( $run = 1; $run <= 6; $run++ ) {
			$batch = self::ids( $repository->findAwaitingPayment( $since, 2 ) );
			self::assertCount( 2, $batch, 'every run fills its batch' );
			self::assertSame( array_unique( $batch ), $batch, 'the lanes never return one order twice' );
			if ( in_array( $lost, $batch, true ) ) {
				$reached = $run;
				break;
			}
			foreach ( $batch as $i => $id ) {
				$repository->markChecked( (string) $id, $now->modify( sprintf( '+%d seconds', $run * 10 + $i ) ) );
			}
		}
		self::assertNotNull( $reached, 'the old order whose webhook was lost is read within bounded runs' );
	}

	public function test_the_newest_never_checked_order_is_read_on_the_next_run(): void {
		$ids = array();
		foreach ( range( 1, 5 ) as $unused ) {
			$order = $this->order( '10.00', 'EUR' );
			$this->payment_for( $order );
			$ids[] = $order->get_id();
		}
		$repository = self::repository( $ids );
		$since      = ( new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) ) )->modify( '-14 days' );

		self::assertSame( array( $ids[4] ), self::ids( $repository->findAwaitingPayment( $since, 1 ) ), 'the newest never-checked order comes first' );
		self::assertSame( array( $ids[4], $ids[0] ), self::ids( $repository->findAwaitingPayment( $since, 2 ) ), 'then the oldest never-checked order (never checked counts as least recently checked)' );
	}

	public function test_checked_orders_come_least_recently_checked_first(): void {
		$ids = array();
		foreach ( range( 1, 3 ) as $unused ) {
			$order = $this->order( '10.00', 'EUR' );
			$this->payment_for( $order );
			$ids[] = $order->get_id();
		}
		$repository = self::repository( $ids );
		$now        = new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
		$repository->markChecked( (string) $ids[0], $now->modify( '-1 minute' ) );
		$repository->markChecked( (string) $ids[1], $now->modify( '-3 minutes' ) );
		$repository->markChecked( (string) $ids[2], $now->modify( '-2 minutes' ) );

		self::assertSame( array( $ids[1], $ids[2], $ids[0] ), self::ids( $repository->findAwaitingPayment( $now->modify( '-14 days' ), 10 ) ) );
	}

	public function test_an_order_not_worth_reading_moves_to_the_back_instead_of_filling_the_scan(): void {
		$ids = array();
		foreach ( range( 1, 4 ) as $unused ) {
			$order = $this->order( '10.00', 'EUR' );
			$this->payment_for( $order );
			$ids[] = $order->get_id();
		}
		// The three oldest are cancelled orders already flagged for review: the reconcile has no
		// reason to read them, and they fill a scan window of three.
		foreach ( array_slice( $ids, 0, 3 ) as $id ) {
			$order = wc_get_order( $id );
			self::assertInstanceOf( \WC_Order::class, $order );
			$order->update_meta_data( OrderRepository::META_NEEDS_REVIEW, 'yes' );
			$order->set_status( 'cancelled' );
			$order->save();
		}
		$repository = self::repository( $ids );
		$since      = ( new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) ) )->modify( '-14 days' );

		self::assertSame( array( $ids[3] ), self::ids( $repository->findAwaitingPayment( $since, 10 ) ) );
		foreach ( array_slice( $ids, 0, 3 ) as $id ) {
			self::assertNotSame( '', OrderRepository::meta_string( self::fresh_by_id( $id ), OrderRepository::META_CHECKED_AT ), 'a skipped order counts as checked' );
		}
	}

	private static function fresh_by_id( int $id ): \WC_Order {
		$order = wc_get_order( $id );
		self::assertInstanceOf( \WC_Order::class, $order );
		return $order;
	}
}
