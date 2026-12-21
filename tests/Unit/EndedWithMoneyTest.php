<?php
/**
 * The adapter's view of the core's received marker and of the Underpaid status word.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Tests\Unit;

use Liddie\WooCommerce\Admin\OrderPanel;
use Liddie\WooCommerce\Store\ProcessedEventsTable;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\I18n\Terms;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\ReadBackDecision;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\SettlementApplier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EndedWithMoneyTest extends TestCase {

	private const ID = '65a1b2c3d4e5f60718293a4b';

	public function test_the_received_marker_key_is_the_one_the_core_writes(): void {
		$core = ( new \ReflectionMethod( SettlementApplier::class, 'eventKey' ) )->invoke( null, '87', 'received:' . self::ID );

		self::assertSame( $core, ProcessedEventsTable::received_key_for( 87, self::ID ) );
	}

	public function test_the_status_row_of_an_unpaid_order_held_for_review_says_under_review(): void {
		// A payment that settled without matching the order (final7 capture 24): never a bare "Paid".
		self::assertSame( Terms::REVIEW_LABEL . ' (' . Terms::STATUS_PAID . ')', OrderPanel::status_text( 'FINISHED', false, true ) );
		self::assertSame( Terms::REVIEW_LABEL, OrderPanel::status_text( '', false, true ) );
		self::assertSame( Terms::STATUS_PAID, OrderPanel::status_text( 'FINISHED', false ), 'not held: Liddie\'s word' );
		self::assertSame( Terms::STATUS_UNDERPAID . ' (' . Terms::STATUS_EXPIRED . ')', OrderPanel::status_text( 'EXPIRED', true, true ), 'a held Underpaid stays Underpaid' );
	}

	public function test_the_status_row_names_underpaid_with_the_status_it_ended_with(): void {
		self::assertSame( Terms::STATUS_UNDERPAID . ' (' . Terms::STATUS_EXPIRED . ')', OrderPanel::status_text( 'EXPIRED', true ) );
		self::assertSame( Terms::STATUS_UNDERPAID . ' (' . Terms::STATUS_CANCELLED . ')', OrderPanel::status_text( 'CANCELLED', true ) );
		self::assertSame( Terms::STATUS_UNDERPAID, OrderPanel::status_text( '', true ) );
		self::assertSame( Terms::STATUS_EXPIRED, OrderPanel::status_text( 'EXPIRED', false ), 'a clean expiry keeps its word' );
	}

	/** @return iterable<string, array{array<string, mixed>, bool, bool}> */
	public static function stored_snapshots(): iterable {
		yield 'late partial' => array( array( 'status' => 'EXPIRED', 'amountExact' => '0.5', 'amountPaidExact' => '0.2' ), false, true );
		yield 'stale zero with the marker' => array( array( 'status' => 'EXPIRED', 'amountExact' => '0.5', 'amountPaidExact' => '0' ), true, true );
		yield 'missing amount with the marker' => array( array( 'status' => 'CANCELLED', 'amountExact' => '0.5', 'amountPaidExact' => '' ), true, true );
		yield 'inflated, failed' => array( array( 'status' => 'FAILED', 'amountExact' => '0.5', 'amountPaidExact' => '0.9' ), false, true );
		yield 'clean expiry' => array( array( 'status' => 'EXPIRED', 'amountExact' => '0.5', 'amountPaidExact' => '0' ), false, false );
		yield 'attacker-shaped amount' => array( array( 'status' => 'EXPIRED', 'amountExact' => '0.5', 'amountPaidExact' => '-0.2' ), false, false );
		yield 'open partial is not ended' => array( array( 'status' => 'PARTIALLY_PAID', 'amountExact' => '0.5', 'amountPaidExact' => '0.2' ), true, false );
	}

	/**
	 * The stored snapshot OrderRepository::ended_with_money() hands to the core, in the meta
	 * shape the plugin keeps (exact strings, '' for a missing figure).
	 *
	 * @param array<string, mixed> $snapshot Stored fields.
	 * @param bool                 $marker   Whether the received marker is recorded.
	 * @param bool                 $ended    Expected answer.
	 */
	#[DataProvider( 'stored_snapshots' )]
	public function test_a_stored_snapshot_is_read_by_the_core_rule( array $snapshot, bool $marker, bool $ended ): void {
		self::assertSame( $ended, null !== ReadBackDecision::endedWithMoney( $snapshot, $marker ) );
	}
}
