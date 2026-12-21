<?php
/**
 * A payment that ended (expired, cancelled, failed) after part of the amount arrived is held as
 * Underpaid: never a clean expiry, never a new payment for the full total, from the read-back,
 * the signed delivery, the durable received marker or the stored state alone.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Tests\Integration;

use Liddie\WooCommerce\Admin\OrderPanel;
use Liddie\WooCommerce\Checkout\CurrencyPicker;
use Liddie\WooCommerce\Checkout\PayAgainGuard;
use Liddie\WooCommerce\Checkout\ReturnPage;
use Liddie\WooCommerce\Gateway;
use Liddie\WooCommerce\Reconcile\Scheduler;
use Liddie\WooCommerce\Store\OrderRepository;
use Liddie\WooCommerce\Store\ProcessedEventsTable;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain\CustomerStatus;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\I18n\CustomerMessages;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\I18n\Terms;

final class EndedWithMoneyTest extends IntegrationCase {

	/** @var (\Closure(string): string)|null Breaks reads of the events table while set. */
	private ?\Closure $broken_reads = null;

	protected function tearDown(): void {
		try {
			if ( null !== $this->broken_reads ) {
				remove_filter( 'query', $this->broken_reads );
				$this->broken_reads = null;
			}
			foreach ( array( 'statuses', 'stages', 'pay_urls', 'remaining', 'reloading', 'refusals', 'received', 'stored' ) as $property ) {
				( new \ReflectionProperty( ReturnPage::class, $property ) )->setValue( null, array() );
			}
			unset( $_POST[ CurrencyPicker::FIELD ] );
			wc_clear_notices();
		} finally {
			parent::tearDown();
		}
	}

	/**
	 * The order-received page of an order as its owner: the status markup and the heading.
	 *
	 * @return array{0: string, 1: string}
	 */
	private function visit( \WC_Order $order ): array {
		set_query_var( 'order-received', (string) $order->get_id() );
		$_GET['key'] = $order->get_order_key();
		add_filter( 'woocommerce_is_order_received_page', '__return_true' );
		try {
			ReturnPage::on_template_redirect();
			$text    = ReturnPage::order_received_text( 'Thank you.', self::fresh( $order ) );
			$heading = (string) apply_filters( 'woocommerce_thankyou_order_received_title', 'Order received', self::fresh( $order ) );
		} finally {
			remove_filter( 'woocommerce_is_order_received_page', '__return_true' );
			unset( $_GET['key'] );
			set_query_var( 'order-received', '' );
		}
		return array( $text, $heading );
	}

	/**
	 * The late-partial case: 0.2 of 0.5 LTC arrived, then the payment expired.
	 *
	 * @param array<string, mixed> $override Fields of the read-back.
	 */
	private function late_partial( \WC_Order $order, array $override = array() ): string {
		$payment = $this->payment_for( $order );
		$this->api->settle(
			$payment,
			'EXPIRED',
			array_merge(
				array(
					'amountPaid'      => 0.2,
					'amountPaidExact' => '0.2',
				),
				$override
			)
		);
		return $payment;
	}

	private static function notes( \WC_Order $order ): string {
		return implode( "\n", array_map( static fn ( $n ): string => (string) $n->content, wc_get_order_notes( array( 'order_id' => $order->get_id() ) ) ) );
	}

	/** Makes every read of the plugin's events table fail, as a broken database would. */
	private function break_event_reads(): void {
		$this->broken_reads = static fn ( string $query ): string => str_starts_with( ltrim( $query ), 'SELECT COUNT(*) FROM' ) && str_contains( $query, 'liddie_wc_events' )
			? 'SELECT broken FROM no_such_table_liddie_itest'
			: $query;
		add_filter( 'query', $this->broken_reads );
	}

	public function test_a_late_partial_expiry_is_held_as_underpaid_and_never_payable_again(): void {
		$order   = $this->order();
		$payment = $this->late_partial( $order );

		Scheduler::run();

		$fresh = self::fresh( $order );
		self::assertSame( 'on-hold', $fresh->get_status(), 'held, out of the statuses WooCommerce offers "Pay" for' );
		self::assertTrue( OrderRepository::needs_review( $fresh ) );
		self::assertFalse( $fresh->is_paid() );
		self::assertFalse( $fresh->needs_payment() );
		self::assertArrayNotHasKey( 'pay', wc_get_account_orders_actions( $fresh ) );
		$expected = sprintf( Terms::NOTE_UNDERPAID_ENDED, $payment, '0.5 LTC', '0.2 LTC', '0.3 LTC', Terms::STATUS_EXPIRED );
		self::assertStringContainsString( $expected, self::notes( $order ) );
		self::assertStringNotContainsString( 'settled underpaid', self::notes( $order ) );
		self::assertSame( array( $payment ), OrderRepository::received_payments( $fresh ), 'the marker is kept on the order too' );

		[ $text, $heading ] = $this->visit( $order );
		self::assertSame( Terms::STATUS_UNDERPAID, $heading );
		self::assertStringContainsString( esc_html( CustomerMessages::STATUS_UNDERPAID ), $text );
		self::assertStringContainsString( 'Received', $text );
		self::assertStringContainsString( '0.2', $text );
		self::assertStringNotContainsString( 'Remaining', $text, 'the payment is closed: the payer is never told to send more to it' );
		self::assertStringNotContainsString( 'href=', $text, 'no "Pay for this order" and no return to the payment page' );
		self::assertStringNotContainsString( 'pay again', strtolower( $text ) );
	}

	public function test_a_stale_zero_after_a_partial_reads_as_unknown_not_as_nothing(): void {
		$order   = $this->order();
		$payment = $this->payment_for( $order );
		$this->api->settle(
			$payment,
			'PARTIALLY_PAID',
			array(
				'amountPaid'      => 0.2,
				'amountPaidExact' => '0.2',
			)
		);
		Scheduler::run();
		self::assertSame( 'pending', self::fresh( $order )->get_status(), 'still open: the payer may send the rest' );

		// The payment expires and the next read lost the amount (stale "0").
		$this->api->settle(
			$payment,
			'EXPIRED',
			array(
				'amountPaid'      => 0,
				'amountPaidExact' => '0',
			)
		);
		Scheduler::run();

		$fresh = self::fresh( $order );
		self::assertSame( 'on-hold', $fresh->get_status() );
		self::assertFalse( $fresh->needs_payment() );
		self::assertStringContainsString( sprintf( Terms::NOTE_UNDERPAID_ENDED, $payment, '0.5 LTC', Terms::FIGURE_NOT_CONFIRMED, Terms::FIGURE_NOT_CONFIRMED, Terms::STATUS_EXPIRED ), self::notes( $order ) );
		[ $text ] = $this->visit( $order );
		self::assertStringContainsString( esc_html( CustomerMessages::STATUS_UNDERPAID ), $text );
		self::assertStringNotContainsString( 'href=', $text );
	}

	public function test_a_missing_amount_after_a_partial_reads_as_unknown(): void {
		$order   = $this->order();
		$payment = $this->payment_for( $order );
		$this->api->settle(
			$payment,
			'PARTIALLY_PAID',
			array(
				'amountPaid'      => 0.2,
				'amountPaidExact' => '0.2',
			)
		);
		Scheduler::run();
		$this->api->settle( $payment, 'EXPIRED' );
		unset( $this->api->payments[ $payment ]['amountPaid'], $this->api->payments[ $payment ]['amountPaidExact'] );
		Scheduler::run();

		self::assertSame( 'on-hold', self::fresh( $order )->get_status() );
		self::assertFalse( self::fresh( $order )->needs_payment() );
	}

	public function test_an_expired_payment_claiming_the_whole_amount_goes_to_review_never_to_paid(): void {
		$order = $this->order();
		$this->late_partial(
			$order,
			array(
				'amountPaid'      => 0.7,
				'amountPaidExact' => '0.7',
			)
		);

		Scheduler::run();

		$fresh = self::fresh( $order );
		self::assertSame( 'on-hold', $fresh->get_status() );
		self::assertFalse( $fresh->is_paid() );
		self::assertSame( 0, self::paid_transitions( $fresh ) );
		self::assertStringContainsString( 'needs review', self::notes( $order ) );
		[ $text ] = $this->visit( $order );
		self::assertStringNotContainsString( 'href=', $text );
	}

	public function test_a_clean_expiry_stays_payable(): void {
		$order   = $this->order();
		$payment = $this->payment_for( $order );
		$this->api->settle(
			$payment,
			'EXPIRED',
			array(
				'amountPaid'      => 0,
				'amountPaidExact' => '0',
			)
		);

		Scheduler::run();

		$fresh = self::fresh( $order );
		self::assertSame( 'pending', $fresh->get_status() );
		self::assertTrue( $fresh->needs_payment() );
		[ $text ] = $this->visit( $order );
		self::assertStringContainsString( 'Pay for this order', $text );
	}

	public function test_the_signed_delivery_counts_when_the_read_back_shows_nothing(): void {
		$order   = $this->order();
		$payment = $this->payment_for( $order );
		$this->api->settle(
			$payment,
			'EXPIRED',
			array(
				'amountPaid'      => 0,
				'amountPaidExact' => '0',
			)
		);

		$response = $this->deliver(
			array(
				'event'      => 'payment.expired',
				'paymentId'  => $payment,
				'status'     => 'EXPIRED',
				'amountPaid' => 0.2,
				'livemode'   => false,
			)
		);

		self::assertSame( 200, $response->get_status() );
		self::assertSame( 'on-hold', self::fresh( $order )->get_status() );
		self::assertFalse( self::fresh( $order )->needs_payment() );
	}

	public function test_stored_state_alone_hides_every_pay_link_before_any_read(): void {
		// The reconcile has not run yet: the order is still pending, its last read said EXPIRED
		// with a stale "0", and an earlier read left the received marker.
		$order   = $this->order();
		$payment = $this->payment_for( $order );
		( new ProcessedEventsTable() )->remember( ProcessedEventsTable::received_key_for( $order->get_id(), $payment ) );
		$fresh = self::fresh( $order );
		$fresh->update_meta_data( OrderRepository::META_STATUS, 'EXPIRED' );
		$fresh->update_meta_data( OrderRepository::META_AMOUNT, '0.5' );
		$fresh->update_meta_data( OrderRepository::META_AMOUNT_PAID, '0' );
		$fresh->update_meta_data( OrderRepository::META_CURRENCY, 'LTC' );
		$fresh->save();
		// A throttled repeat of "expired" (no read-back in this request).
		set_transient( 'liddie_wc_return_' . $order->get_id(), CustomerStatus::Expired->value, 10 );

		$fresh = self::fresh( $order );
		self::assertSame( 'pending', $fresh->get_status() );
		self::assertFalse( $fresh->needs_payment(), 'WooCommerce must not offer "Pay" (My account, order-pay, emails)' );
		self::assertArrayNotHasKey( 'pay', wc_get_account_orders_actions( $fresh ) );
		self::assertFalse( apply_filters( 'woocommerce_cancel_unpaid_order', true, $fresh ), 'never closed by the held-stock job' );
		[ $text, $heading ] = $this->visit( $order );
		self::assertSame( Terms::STATUS_UNDERPAID, $heading );
		self::assertStringNotContainsString( 'href=', $text );
		self::assertSame( array(), $this->api->requests, 'all of it from stored state' );
	}

	public function test_an_earlier_attempt_with_money_blocks_a_new_payment(): void {
		$order = $this->order();
		$older = $this->payment_for( $order );
		$this->api->settle(
			$older,
			'EXPIRED',
			array(
				'amountPaid'      => 0,
				'amountPaidExact' => '0',
			)
		);
		( new ProcessedEventsTable() )->remember( ProcessedEventsTable::received_key_for( $order->get_id(), $older ) );
		$newer = $this->payment_for( $order );
		$this->api->settle(
			$newer,
			'EXPIRED',
			array(
				'amountPaid'      => 0,
				'amountPaidExact' => '0',
			)
		);
		$fresh = self::fresh( $order );
		$fresh->update_meta_data( OrderRepository::META_STATUS, 'EXPIRED' );
		$fresh->save();

		self::assertTrue( PayAgainGuard::blocks( self::fresh( $order ) ) );
		$_POST[ CurrencyPicker::FIELD ] = 'LTC';
		$result                         = ( new Gateway() )->process_payment( $order->get_id() );

		self::assertSame( 'failure', $result['result'] );
		self::assertSame( CustomerMessages::STATUS_UNDERPAID, wc_get_notices( 'error' )[0]['notice'] ?? null );
		self::assertCount( 2, ( new OrderRepository() )->payment_ids( self::fresh( $order ) ), 'no new payment for the full total' );
		self::assertNotContains( 'POST /api/v1/payments', array_map( static fn ( array $r ): string => $r['method'] . ' ' . $r['path'], $this->api->requests ) );
	}

	public function test_paying_again_on_a_late_partial_order_shows_the_order_page_not_a_new_payment(): void {
		$order = $this->order();
		$this->late_partial( $order );

		$_POST[ CurrencyPicker::FIELD ] = 'LTC';
		$result                         = ( new Gateway() )->process_payment( $order->get_id() );

		self::assertSame( 'success', $result['result'] );
		self::assertStringContainsString( 'order-received', (string) ( $result['redirect'] ?? '' ) );
		self::assertCount( 1, ( new OrderRepository() )->payment_ids( self::fresh( $order ) ) );
		self::assertSame( 'on-hold', self::fresh( $order )->get_status() );
	}

	public function test_a_received_marker_outlives_the_prune_and_a_lost_table_row(): void {
		$order   = $this->order();
		$payment = $this->payment_for( $order );
		$key     = ProcessedEventsTable::received_key_for( $order->get_id(), $payment );
		$events  = new ProcessedEventsTable();
		self::assertFalse( $events->has( $key ) );

		self::assertTrue( $events->remember( $key ) );
		$events->forget( $key ); // As the 90-day prune or an uninstall would.

		self::assertTrue( $events->has( $key ), 'the order keeps its copy of the marker' );
		self::assertFalse( $events->has( ProcessedEventsTable::received_key_for( $order->get_id(), '6a' . str_repeat( '0', 22 ) ) ) );
		self::assertFalse( $events->has( 'liddie:' . $order->get_id() . ':received:not-a-payment-id' ) );
	}

	public function test_a_store_that_cannot_answer_fails_closed(): void {
		$order   = $this->order();
		$payment = $this->payment_for( $order );
		$fresh   = self::fresh( $order );
		$fresh->update_meta_data( OrderRepository::META_STATUS, 'EXPIRED' );
		$fresh->save();
		$this->break_event_reads();

		try {
			( new ProcessedEventsTable() )->has( ProcessedEventsTable::received_key_for( $order->get_id(), $payment ) );
			self::fail( 'has() must throw, never answer "not recorded"' );
		} catch ( \RuntimeException $e ) {
			self::assertSame( 'A plugin table could not be read', $e->getMessage() );
		}
		self::assertFalse( self::fresh( $order )->needs_payment(), 'unknown: no new payment is offered' );
		self::assertFalse( apply_filters( 'woocommerce_cancel_unpaid_order', true, self::fresh( $order ) ), 'unknown: never closed' );

		$this->late_partial( $order );
		$report = Scheduler::run();
		self::assertGreaterThan( 0, $report->failures, 'the reconcile reports it and retries at the next pass' );
		self::assertFalse( self::fresh( $order )->is_paid() );
	}

	public function test_an_attacker_shaped_stored_amount_is_never_printed(): void {
		$order   = $this->order();
		$payment = $this->payment_for( $order );
		( new ProcessedEventsTable() )->remember( ProcessedEventsTable::received_key_for( $order->get_id(), $payment ) );
		$fresh = self::fresh( $order );
		$fresh->update_meta_data( OrderRepository::META_STATUS, 'EXPIRED' );
		$fresh->update_meta_data( OrderRepository::META_AMOUNT_PAID, '<script>1</script>' );
		$fresh->update_meta_data( OrderRepository::META_CURRENCY, 'LTC' );
		$fresh->save();
		set_transient( 'liddie_wc_return_' . $order->get_id(), CustomerStatus::Expired->value, 10 );

		[ $text ] = $this->visit( $order );
		self::assertStringContainsString( esc_html( CustomerMessages::STATUS_UNDERPAID ), $text );
		self::assertStringNotContainsString( 'script', $text );
		self::assertStringNotContainsString( 'href=', $text );

		ob_start();
		OrderPanel::render( self::fresh( $order ) );
		$panel = (string) ob_get_clean();
		self::assertStringContainsString( 'Underpaid (Expired)', $panel );
		self::assertStringNotContainsString( '<script', $panel );
	}

	public function test_the_admin_panel_shows_underpaid_with_the_three_figures(): void {
		$order = $this->order();
		$this->late_partial( $order );
		Scheduler::run();

		ob_start();
		OrderPanel::render( self::fresh( $order ) );
		$panel = (string) ob_get_clean();

		self::assertStringContainsString( 'Underpaid (Expired)', $panel );
		self::assertMatchesRegularExpression( '#<dt>Requested</dt><dd>0\.5\x{00A0}LTC#u', $panel );
		self::assertMatchesRegularExpression( '#<dt>Received</dt><dd>0\.2\x{00A0}LTC#u', $panel );
		self::assertMatchesRegularExpression( '#<dt>Remaining</dt><dd>0\.3\x{00A0}LTC#u', $panel );
		self::assertStringContainsString( 'Under review: read the order notes', $panel );
	}

	public function test_an_order_woocommerce_already_cancelled_is_read_again_and_flagged(): void {
		// Before this check existed, the held-stock job could cancel a pending order whose
		// payment had expired after a partial deposit.
		$order = $this->order();
		$this->late_partial( $order );
		$fresh = self::fresh( $order );
		$fresh->update_meta_data( OrderRepository::META_STATUS, 'EXPIRED' );
		$fresh->update_meta_data( OrderRepository::META_AMOUNT_PAID, '0.2' );
		$fresh->save();
		$fresh->update_status( 'cancelled' );

		Scheduler::run();

		$fresh = self::fresh( $order );
		self::assertTrue( OrderRepository::needs_review( $fresh ) );
		self::assertSame( 'cancelled', $fresh->get_status(), 'a cancelled order is only flagged, never moved' );
		self::assertFalse( $fresh->needs_payment() );
	}
}
