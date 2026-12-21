<?php
/**
 * The last confirmed state of an order's payment (core 0.3.1): kept as order meta, shown on
 * the return page and in the order panel when Liddie cannot be read, never with a payment step.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Tests\Integration;

use Liddie\WooCommerce\Admin\OrderPanel;
use Liddie\WooCommerce\Checkout\ReturnPage;
use Liddie\WooCommerce\CoreFactory;
use Liddie\WooCommerce\Reconcile\Scheduler;
use Liddie\WooCommerce\Store\OrderRepository;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain\CustomerStatus;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain\PaymentSnapshot;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\I18n\CustomerMessages;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\I18n\Terms;

final class LastConfirmedTest extends IntegrationCase {

	/** @var (\Closure(string): string)|null Breaks queries of the events table while set. */
	private ?\Closure $broken_events = null;

	protected function tearDown(): void {
		try {
			if ( null !== $this->broken_events ) {
				remove_filter( 'query', $this->broken_events );
				$this->broken_events = null;
			}
			self::forget_page_state();
			wp_set_current_user( 0 );
		} finally {
			parent::tearDown();
		}
	}

	private static function forget_page_state(): void {
		foreach ( array( 'statuses', 'stages', 'pay_urls', 'remaining', 'reloading', 'refusals', 'received', 'stored' ) as $property ) {
			( new \ReflectionProperty( ReturnPage::class, $property ) )->setValue( null, array() );
		}
	}

	/**
	 * The order-received page of an order as its owner: the status markup and the heading.
	 *
	 * @return array{0: string, 1: string}
	 */
	private function visit( \WC_Order $order ): array {
		self::forget_page_state();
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

	private static function panel( \WC_Order $order ): string {
		ob_start();
		OrderPanel::render( self::fresh( $order ) );
		return (string) ob_get_clean();
	}

	/** Every read of the payment now dies on the network, as when Liddie cannot be reached. */
	private function fail_reads( string $payment ): void {
		$this->api->overrides[ 'GET /api/v1/payments/' . $payment ] = static function (): array {
			RoutedTransport::dead_network();
		};
	}

	private static function forget_throttle( \WC_Order $order ): void {
		delete_transient( 'liddie_wc_return_' . $order->get_id() );
	}

	/** A payment that received 0.2 of 0.5 LTC and is still open. */
	private function partial( \WC_Order $order ): string {
		return $this->payment_for(
			$order,
			array(
				'status'          => 'PARTIALLY_PAID',
				'amountPaid'      => 0.2,
				'amountPaidExact' => '0.2',
			)
		);
	}

	public function test_the_order_store_keeps_the_last_confirmed_state_as_order_meta(): void {
		$order   = $this->order();
		$payment = $this->partial( $order );
		CoreFactory::core()->returnHandler()->handle( (string) $order->get_id() );

		$repository = new OrderRepository();
		$text       = $repository->loadLiddieSnapshot( (string) $order->get_id() );
		self::assertNotNull( $text );
		self::assertSame( $text, self::fresh( $order )->get_meta( OrderRepository::META_SNAPSHOT ), 'one order meta value, through the order API (HPOS and posts)' );
		$snapshot = PaymentSnapshot::fromJson( $text );
		self::assertNotNull( $snapshot );
		self::assertSame( $payment, $snapshot->paymentId );
		self::assertSame( CustomerStatus::PartiallyPaid, $snapshot->status );
		self::assertSame( '0.5', $snapshot->requested );
		self::assertSame( '0.2', $snapshot->received );
		self::assertSame( '0.3', $snapshot->remaining() );
		self::assertSame( 'LTC', $snapshot->coin );
		self::assertEquals( $snapshot, CoreFactory::core()->lastConfirmedPayment( (string) $order->get_id() ) );

		// The core treats what it reads back as untrusted: a foreign text shows nothing.
		$repository->saveLiddieSnapshot( (string) $order->get_id(), '{"v":1,"p":"forged"}' );
		self::assertSame( '{"v":1,"p":"forged"}', $repository->loadLiddieSnapshot( (string) $order->get_id() ) );
		self::assertNull( CoreFactory::core()->lastConfirmedPayment( (string) $order->get_id() ) );

		try {
			$repository->saveLiddieSnapshot( (string) $order->get_id(), str_repeat( 'a', PaymentSnapshot::MAX_JSON_BYTES + 1 ) );
			self::fail( 'an oversized text is refused' );
		} catch ( \RuntimeException $e ) {
			self::assertSame( '{"v":1,"p":"forged"}', $repository->loadLiddieSnapshot( (string) $order->get_id() ), 'and nothing is written' );
		}
		self::assertNull( $repository->loadLiddieSnapshot( '999999999' ) );
		$this->expectException( \RuntimeException::class );
		$repository->saveLiddieSnapshot( '999999999', $text );
	}

	public function test_a_stale_read_never_lowers_the_last_confirmed_received_figure(): void {
		$order   = $this->order();
		$payment = $this->partial( $order );
		CoreFactory::core()->returnHandler()->handle( (string) $order->get_id() );
		// The node lags: the same payment now reads as nothing received.
		$this->api->payments[ $payment ]['amountPaid']      = 0;
		$this->api->payments[ $payment ]['amountPaidExact'] = '0';
		CoreFactory::core()->returnHandler()->handle( (string) $order->get_id() );

		self::assertSame( '0.2', CoreFactory::core()->lastConfirmedPayment( (string) $order->get_id() )?->received );
	}

	public function test_a_stale_partial_read_never_lowers_received_or_raises_remaining_on_the_live_page(): void {
		// The verified finding: two PARTIALLY_PAID reads, 0.3 then a stale 0.1, showed Received
		// 0.1 / Remaining 0.4 and invited the payer to send too much.
		$order   = $this->order();
		$payment = $this->payment_for(
			$order,
			array(
				'status'          => 'PARTIALLY_PAID',
				'amountPaid'      => 0.3,
				'amountPaidExact' => '0.3',
			)
		);
		self::forget_throttle( $order );
		[ $first ] = $this->visit( $order );
		self::assertStringContainsString( "<span class=\"liddie-return__label\">Received</span><span class=\"liddie-return__value\">0.3\u{00A0}LTC</span>", $first );
		self::assertStringContainsString( "<span class=\"liddie-return__label\">Remaining</span><span class=\"liddie-return__value\">0.2\u{00A0}LTC</span>", $first );

		$this->api->payments[ $payment ]['amountPaid']      = 0.1;
		$this->api->payments[ $payment ]['amountPaidExact'] = '0.1';
		self::forget_throttle( $order );
		[ $text ] = $this->visit( $order );

		self::assertStringContainsString( esc_html( CustomerMessages::STATUS_PARTIALLY_PAID ), $text, 'a live view, not a failed read' );
		self::assertStringNotContainsString( esc_html( CustomerMessages::STATUS_LAST_CONFIRMED ), $text );
		self::assertStringContainsString( "<span class=\"liddie-return__label\">Received</span><span class=\"liddie-return__value\">0.3\u{00A0}LTC</span>", $text );
		self::assertStringContainsString( "<span class=\"liddie-return__label\">Remaining</span><span class=\"liddie-return__value\">0.2\u{00A0}LTC</span>", $text );
		self::assertStringNotContainsString( '0.4', $text, 'never a Remaining built on the stale read' );
		self::assertStringContainsString( 'href=', $text, 'the live partial still offers the payment page' );
	}

	public function test_a_stale_zero_after_a_signed_delivery_never_prints_received_zero(): void {
		// final7 captures 16 and 27: WAITING stored Received 0, a signed delivery reported 0.2
		// and expired the payment, then a stale read said EXPIRED with 0.
		$order   = $this->order();
		$payment = $this->payment_for( $order );
		self::forget_throttle( $order );
		$this->visit( $order );
		self::assertSame( '0', CoreFactory::core()->lastConfirmedPayment( (string) $order->get_id() )?->received, 'the WAITING read stored Received 0' );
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
		self::forget_throttle( $order );

		[ $text, $heading ] = $this->visit( $order );

		self::assertSame( Terms::STATUS_UNDERPAID, $heading );
		self::assertStringContainsString( esc_html( CustomerMessages::STATUS_UNDERPAID ), $text );
		self::assertDoesNotMatchRegularExpression( '/Received<\/span><span class="liddie-return__value">0\x{00A0}LTC/u', $text, 'never "Received 0" next to "your payment was received"' );
		self::assertStringNotContainsString( 'Remaining', $text );
		self::assertStringNotContainsString( 'href=', $text );
	}

	public function test_a_failed_read_shows_the_stored_underpaid_state_without_a_payment_step(): void {
		$order   = $this->order();
		$payment = $this->payment_for( $order );
		$this->api->settle(
			$payment,
			'EXPIRED',
			array(
				'amountPaid'      => 0.2,
				'amountPaidExact' => '0.2',
			)
		);
		Scheduler::run();
		self::assertSame( 'on-hold', self::fresh( $order )->get_status() );
		$this->fail_reads( $payment );
		self::forget_throttle( $order );

		[ $text, $heading ] = $this->visit( $order );

		self::assertSame( Terms::STATUS_UNDERPAID, $heading );
		self::assertStringContainsString( '<span class="liddie-return__notice">' . esc_html( CustomerMessages::STATUS_LAST_CONFIRMED ) . '</span>', $text );
		self::assertStringContainsString( esc_html( CustomerMessages::STATUS_UNDERPAID ), $text );
		self::assertStringContainsString( "<span class=\"liddie-return__label\">Requested</span><span class=\"liddie-return__value\">0.5\u{00A0}LTC</span>", $text );
		self::assertStringContainsString( "<span class=\"liddie-return__label\">Received</span><span class=\"liddie-return__value\">0.2\u{00A0}LTC</span>", $text );
		self::assertStringNotContainsString( 'Remaining', $text, 'the payment ended: the payer is never told to send more to it' );
		self::assertStringNotContainsString( 'href=', $text, 'no payment step after a failed read' );
		self::assertNotNull( OrderRepository::read_failed_at( self::fresh( $order ) ), 'remembered for the order panel' );

		[ $again ] = $this->visit( $order );
		self::assertStringContainsString( esc_html( CustomerMessages::STATUS_LAST_CONFIRMED ), $again, 'a throttled repeat still says it is the last confirmed state' );
		self::assertStringNotContainsString( 'href=', $again );
	}

	public function test_a_held_order_with_a_stored_underpaid_state_never_reads_under_review(): void {
		$order   = $this->order();
		$payment = $this->payment_for( $order );
		( new OrderRepository() )->holdForReview( (string) $order->get_id() );
		( new OrderRepository() )->saveLiddieSnapshot(
			(string) $order->get_id(),
			( new PaymentSnapshot( $payment, CustomerStatus::Underpaid, '0.5', '0.2', 'LTC', time() - 60 ) )->toJson()
		);
		$this->fail_reads( $payment );
		self::forget_throttle( $order );

		[ $text, $heading ] = $this->visit( $order );

		self::assertSame( 'on-hold', self::fresh( $order )->get_status() );
		self::assertSame( Terms::STATUS_UNDERPAID, $heading, 'the held order keeps its stored Underpaid, not a generic Under review' );
		self::assertStringContainsString( esc_html( CustomerMessages::STATUS_UNDERPAID ), $text );
		self::assertStringNotContainsString( esc_html( CustomerMessages::STATUS_UNDER_REVIEW ), $text );
		self::assertStringNotContainsString( 'href=', $text );
	}

	public function test_a_failed_read_of_an_open_partial_payment_offers_no_payment_step(): void {
		$order   = $this->order();
		$payment = $this->partial( $order );
		self::forget_throttle( $order );
		[ $live ] = $this->visit( $order );
		self::assertStringContainsString( 'Return to the payment page</a>', $live, 'a live read offers the payment page' );

		$this->fail_reads( $payment );
		self::forget_throttle( $order );
		[ $text, $heading ] = $this->visit( $order );

		self::assertSame( Terms::STATUS_PARTIALLY_PAID, $heading, 'a stored part payment stays Partially paid after a failed read (the core rule)' );
		self::assertStringContainsString( esc_html( CustomerMessages::STATUS_LAST_CONFIRMED ), $text );
		self::assertStringContainsString( esc_html( CustomerMessages::STATUS_PARTIALLY_PAID_CHECK_AGAIN ), $text, 'the sentence promises no payment step' );
		self::assertStringNotContainsString( 'Return to the payment page', $text );
		self::assertStringNotContainsString( 'href=', $text, 'never a payment step after a failed read' );
		self::assertStringContainsString( "<span class=\"liddie-return__label\">Received</span><span class=\"liddie-return__value\">0.2\u{00A0}LTC</span>", $text );
		self::assertStringContainsString( "<span class=\"liddie-return__label\">Remaining</span><span class=\"liddie-return__value\">0.3\u{00A0}LTC</span>", $text );
	}

	public function test_a_failed_read_of_a_clean_expiry_offers_no_new_payment(): void {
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
		self::forget_throttle( $order );
		[ $live ] = $this->visit( $order );
		self::assertStringContainsString( 'Pay for this order</a>', $live );

		$this->fail_reads( $payment );
		self::forget_throttle( $order );
		[ $text, $heading ] = $this->visit( $order );

		self::assertSame( Terms::STATUS_EXPIRED, $heading );
		self::assertStringContainsString( esc_html( CustomerMessages::STATUS_LAST_CONFIRMED ), $text );
		self::assertStringNotContainsString( 'href=', $text );
		self::assertStringContainsString( esc_html( CustomerMessages::STATUS_EXPIRED_CHECK_AGAIN ), $text );
		self::assertStringNotContainsString( 'pay the order again', $text, 'no promise of a step the page does not show' );
	}

	public function test_a_payment_liddie_does_not_know_is_a_failed_read_with_the_stored_expiry(): void {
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
		self::forget_throttle( $order );
		$this->visit( $order );

		// The lie: Liddie now answers 404 for the order's latest payment.
		$this->api->overrides[ 'GET /api/v1/payments/' . $payment ] = static fn (): array => RoutedTransport::json( 404, array( 'ok' => false, 'error' => array( 'code' => 'PAYMENT_NOT_FOUND', 'message' => 'Payment not found' ) ) );
		self::forget_throttle( $order );
		[ $text, $heading ] = $this->visit( $order );

		self::assertSame( Terms::STATUS_EXPIRED, $heading );
		self::assertStringContainsString( esc_html( CustomerMessages::STATUS_LAST_CONFIRMED ), $text );
		self::assertStringContainsString( esc_html( CustomerMessages::STATUS_EXPIRED_CHECK_AGAIN ), $text );
		self::assertStringNotContainsString( 'href=', $text, 'never a payment step when the latest payment is unknown' );
	}

	public function test_a_store_error_during_the_read_offers_no_payment_step(): void {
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
		// The events table answers nothing: the core throws something other than an API failure.
		$this->broken_events = static fn ( string $query ): string => str_contains( $query, 'liddie_wc_events' ) ? 'SELECT broken FROM no_such_table_liddie_itest' : $query;
		add_filter( 'query', $this->broken_events );
		self::forget_throttle( $order );

		[ $text ] = $this->visit( $order );

		self::assertStringContainsString( esc_html( CustomerMessages::STATUS_LAST_CONFIRMED ), $text );
		self::assertStringNotContainsString( 'href=', $text );
		self::assertFalse( self::fresh( $order )->is_paid() );
	}

	public function test_the_panel_shows_the_last_confirmed_figures_after_a_failed_check(): void {
		$order   = $this->order();
		$payment = $this->partial( $order );
		CoreFactory::core()->returnHandler()->handle( (string) $order->get_id() );
		// The recorded display figure lies (a later, lagging read): the panel must not show it.
		$fresh = self::fresh( $order );
		$fresh->update_meta_data( OrderRepository::META_AMOUNT_PAID, '0.1' );
		$fresh->save_meta_data();
		$this->fail_reads( $payment );
		wp_set_current_user( 1 );

		OrderPanel::check_payment( self::fresh( $order ) );

		$notes = implode( "\n", array_map( static fn ( $n ): string => (string) $n->content, wc_get_order_notes( array( 'order_id' => $order->get_id() ) ) ) );
		self::assertStringContainsString( Terms::LAST_CONFIRMED_NOTICE, $notes );
		$html = self::panel( $order );
		self::assertStringContainsString( '<p class="liddie-order-panel__stale">' . esc_html( Terms::LAST_CONFIRMED_NOTICE ) . '</p>', $html );
		self::assertStringContainsString( '<dt>' . Terms::LAST_CONFIRMED . '</dt>', $html );
		self::assertStringContainsString( '<dt>Status</dt><dd>' . Terms::STATUS_PARTIALLY_PAID . '</dd>', $html );
		self::assertMatchesRegularExpression( '#<dt>Requested</dt><dd>0\.5\x{00A0}LTC#u', $html );
		self::assertMatchesRegularExpression( '#<dt>Received</dt><dd>0\.2\x{00A0}LTC#u', $html );
		self::assertMatchesRegularExpression( '#<dt>Remaining</dt><dd>0\.3\x{00A0}LTC#u', $html );
		self::assertStringNotContainsString( '0.1', $html, 'never the unconfirmed display figure' );

		// Liddie answers again: live figures, no notice.
		unset( $this->api->overrides[ 'GET /api/v1/payments/' . $payment ] );
		CoreFactory::core()->returnHandler()->handle( (string) $order->get_id() );
		self::assertNull( OrderRepository::read_failed_at( self::fresh( $order ) ) );
		$live = self::panel( $order );
		self::assertStringNotContainsString( 'liddie-order-panel__stale', $live );
		self::assertStringNotContainsString( '<dt>' . Terms::LAST_CONFIRMED . '</dt>', $live );
	}

	public function test_the_panel_of_an_order_with_no_figures_shows_the_last_confirmed_ones(): void {
		$order = $this->order();
		$this->partial( $order );
		CoreFactory::core()->returnHandler()->handle( (string) $order->get_id() );
		$fresh = self::fresh( $order );
		$fresh->delete_meta_data( OrderRepository::META_AMOUNT );
		$fresh->delete_meta_data( OrderRepository::META_AMOUNT_PAID );
		$fresh->save_meta_data();

		$html = self::panel( $order );

		self::assertStringNotContainsString( 'liddie-order-panel__stale', $html, 'no failed read: no "could not be reached" sentence' );
		self::assertStringContainsString( '<dt>' . Terms::LAST_CONFIRMED . '</dt>', $html );
		self::assertMatchesRegularExpression( '#<dt>Received</dt><dd>0\.2\x{00A0}LTC#u', $html );
	}

	public function test_the_panel_of_a_paid_order_names_the_payment_once(): void {
		$order   = $this->order();
		$payment = $this->payment_for( $order );
		$this->api->settle( $payment );
		CoreFactory::core()->returnHandler()->handle( (string) $order->get_id() );
		self::assertTrue( self::fresh( $order )->is_paid() );

		$html = self::panel( $order );

		self::assertStringNotContainsString( '<dt>Paid by</dt>', $html, 'the payment that paid it is the one shown as Payment id' );
		self::assertSame( 1, substr_count( $html, '>' . $payment . '</' ), 'the id is shown once' );
	}

	public function test_the_panel_names_another_payment_that_paid_the_order(): void {
		$order = $this->order();
		$first = $this->payment_for( $order );
		$this->api->settle( $first );
		CoreFactory::core()->returnHandler()->handle( (string) $order->get_id() );
		self::assertTrue( self::fresh( $order )->is_paid() );
		// A second payment was attached later (a repeat checkout): the panel must still say which one paid.
		$second = $this->payment_for( $order );

		$html = self::panel( $order );

		self::assertStringContainsString( '<dt>Paid by</dt><dd>' . $first . '</dd>', $html );
		self::assertStringContainsString( '>' . $second . '</a>', $html );
	}

	public function test_the_review_badge_uses_the_term_table_word(): void {
		$order = $this->order();
		$this->payment_for( $order );
		( new OrderRepository() )->holdForReview( (string) $order->get_id() );

		$html = self::panel( $order );

		self::assertStringContainsString( '<p class="liddie-order-panel__review">' . Terms::REVIEW_LABEL . ': read the order notes', $html );
		self::assertStringNotContainsString( 'Needs review', $html );
	}
}
