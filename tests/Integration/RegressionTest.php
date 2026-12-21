<?php
/**
 * Regressions found by the adversarial verification of 0.1.0, each on the real stack.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Tests\Integration;

use Liddie\WooCommerce\Checkout\CurrencyPicker;
use Liddie\WooCommerce\Checkout\Minimums;
use Liddie\WooCommerce\Gateway;
use Liddie\WooCommerce\Reconcile\Scheduler;
use Liddie\WooCommerce\Settings\GatewayOptions;
use Liddie\WooCommerce\Store\Db;
use Liddie\WooCommerce\Store\OrderRepository;
use Liddie\WooCommerce\Store\Schema;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\I18n\CustomerMessages;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\PaymentBinding;

final class RegressionTest extends IntegrationCase {

	protected function setUp(): void {
		parent::setUp();
		if ( null === WC()->session ) {
			WC()->initialize_session();
		}
		wc_clear_notices();
		$_POST = array();
	}

	protected function tearDown(): void {
		remove_all_actions( 'woocommerce_payment_complete' );
		wc_clear_notices();
		$_POST = array();
		parent::tearDown();
	}

	public function test_plugin_settings_written_by_a_test_never_reach_the_lab_database(): void {
		GatewayOptions::save_store_id( 'st-written0123456789abcdef' );
		GatewayOptions::save_credentials( 'lid_test_WRITTENwritten0123456789abcdef', str_repeat( 'cd', 32 ) );

		self::assertSame( 'st-written0123456789abcdef', GatewayOptions::store_id(), 'the plugin reads what it wrote' );
		// tearDown() asserts the stored rows are byte-identical to the ones found at bootstrap.
	}

	public function test_the_reconcile_only_reads_the_orders_of_the_test(): void {
		$order   = $this->order();
		$payment = $this->payment_for( $order );
		$this->api->settle( $payment );

		$report = Scheduler::run();

		self::assertSame( 1, $report->ordersChecked, 'the lab orders are invisible to the test reconcile' );
		self::assertTrue( self::fresh( $order )->is_paid() );
	}

	public function test_a_changed_cryptocurrency_replaces_the_unfunded_payment(): void {
		$order                          = $this->order();
		$_POST[ CurrencyPicker::FIELD ] = 'LTC';
		$first                          = ( new Gateway() )->process_payment( $order->get_id() );
		self::assertSame( 'success', $first['result'] );

		$_POST[ CurrencyPicker::FIELD ] = 'USDT_TRC20';
		$second                         = ( new Gateway() )->process_payment( $order->get_id() );

		self::assertSame( 'success', $second['result'] );
		self::assertNotSame( $first['redirect'], $second['redirect'], 'the payer lands on a payment in the coin chosen now' );
		$ids = ( new OrderRepository() )->payment_ids( self::fresh( $order ) );
		self::assertCount( 2, $ids );
		self::assertSame( 'CANCELLED', $this->api->payments[ $ids[0] ]['status'], 'oldest first: the LTC payment was retired' );
		self::assertSame( 'USDT_TRC20', $this->api->payments[ $ids[1] ]['currency'] );
	}

	public function test_a_coin_already_receiving_money_is_kept_when_the_payer_picks_another(): void {
		$order                          = $this->order();
		$_POST[ CurrencyPicker::FIELD ] = 'LTC';
		$first                          = ( new Gateway() )->process_payment( $order->get_id() );
		$ids                            = ( new OrderRepository() )->payment_ids( self::fresh( $order ) );
		$this->api->payments[ $ids[0] ]['status'] = 'CONFIRMING';

		$_POST[ CurrencyPicker::FIELD ] = 'USDT_TRC20';
		$second                         = ( new Gateway() )->process_payment( $order->get_id() );

		self::assertSame( $first['redirect'], $second['redirect'] );
		self::assertCount( 1, ( new OrderRepository() )->payment_ids( self::fresh( $order ) ) );
	}

	public function test_a_eur_total_below_the_minimum_never_names_a_converted_figure(): void {
		// The reported case: USDT (TRON) with a 3 EUR order and a code-less 400 from Liddie.
		// Core 802131a: no EUR figure is known, so the refusal names Liddie's own published USD
		// minimum, never a EUR figure converted at a guessed rate.
		$order                          = $this->order( '3.00', 'EUR' );
		$_POST[ CurrencyPicker::FIELD ] = 'USDT_TRC20';
		$this->api->overrides['POST /api/v1/payments'] = static fn (): array => RoutedTransport::json( 400, array( 'error' => 'Payment creation failed' ) );

		self::assertSame( 'failure', ( new Gateway() )->process_payment( $order->get_id() )['result'] );
		$notice = wc_get_notices( 'error' )[0]['notice'] ?? null;
		self::assertSame( sprintf( CustomerMessages::BELOW_MINIMUM_WITH_FIGURE, '25.00', 'USD' ), $notice );
		self::assertStringNotContainsString( 'EUR', (string) $notice );
	}

	public function test_a_cold_minimum_cache_costs_one_request_for_every_currency(): void {
		GatewayOptions::save_store_id( 'st-' . bin2hex( random_bytes( 12 ) ) ); // A cache nobody filled yet.

		$hints = Minimums::service()->assessAll( array( 'LTC', 'USDT_TRC20', 'BTC' ), 'USD', '10.00' );

		self::assertSame( '5.00', $hints['LTC']->amount );
		self::assertSame( '25.00', $hints['USDT_TRC20']->amount );
		self::assertTrue( $hints['USDT_TRC20']->isDisabled() );
		self::assertNull( $hints['BTC']->amount, 'a coin the list does not publish has no minimum' );
		self::assertSame( array( '/api/v1/min-orders' ), array_column( $this->api->requests, 'path' ) );
		self::assertSame( array( 'fiat=USD' ), array_column( $this->api->requests, 'query' ), 'the list is read in the order currency' );
		Minimums::service()->assessAll( array( 'LTC', 'USDT_TRC20', 'BTC' ), 'USD', '10.00' );
		self::assertCount( 1, $this->api->requests, 'warm: no request at all' );
	}

	public function test_a_eur_store_reads_the_minimums_liddie_states_in_eur(): void {
		GatewayOptions::save_store_id( 'st-' . bin2hex( random_bytes( 12 ) ) ); // A cache nobody filled yet.
		$this->api->eur_minimums = array(
			'LTC'        => '4.6',
			'USDT_TRC20' => '23',
		);

		$hints = Minimums::service()->assessAll( array( 'LTC', 'USDT_TRC20' ), 'EUR', '8.00' );

		self::assertTrue( $hints['USDT_TRC20']->isDisabled(), 'the stated EUR floor needs no band' );
		self::assertSame( '23.00', $hints['USDT_TRC20']->amount );
		self::assertSame( 'EUR', $hints['USDT_TRC20']->currency );
		self::assertFalse( $hints['LTC']->isDisabled() );
		self::assertFalse( Minimums::service()->assess( 'USDT_TRC20', 'EUR', '23.00' )->isDisabled(), 'the stated floor itself passes' );
		self::assertSame( array( 'fiat=EUR' ), array_column( $this->api->requests, 'query' ) );
	}

	public function test_the_scheduled_refresh_reads_the_list_in_the_store_currency(): void {
		GatewayOptions::save_store_id( 'st-' . bin2hex( random_bytes( 12 ) ) );

		Minimums::refresh( 'EUR' );
		Minimums::service()->assessAll( array( 'LTC' ), 'EUR', '8.00' );

		self::assertSame( array( '/api/v1/min-orders' ), array_column( $this->api->requests, 'path' ), 'the checkout reads the list the refresh warmed' );
		self::assertSame( array( 'fiat=EUR' ), array_column( $this->api->requests, 'query' ) );
	}

	public function test_woocommerce_does_not_cancel_a_liddie_order_whose_payment_can_still_settle(): void {
		$order = $this->order();
		self::assertTrue( apply_filters( 'woocommerce_cancel_unpaid_order', true, $order ), 'no payment started: WooCommerce may release the stock' );

		$this->payment_for( $order );
		self::assertFalse( apply_filters( 'woocommerce_cancel_unpaid_order', true, self::fresh( $order ) ) );

		$fresh = self::fresh( $order );
		$fresh->update_meta_data( OrderRepository::META_STATUS, 'EXPIRED' );
		$fresh->save();
		self::assertTrue( apply_filters( 'woocommerce_cancel_unpaid_order', true, self::fresh( $order ) ), 'a closed payment no longer holds the stock' );
	}

	public function test_money_settled_on_a_cancelled_order_raises_the_review_flag_even_without_a_webhook(): void {
		$order   = $this->order();
		$payment = $this->payment_for( $order );
		self::fresh( $order )->update_status( 'cancelled' );
		$this->api->settle( $payment );

		Scheduler::run();

		$fresh = self::fresh( $order );
		self::assertSame( 'cancelled', $fresh->get_status() );
		self::assertFalse( $fresh->is_paid() );
		self::assertTrue( OrderRepository::needs_review( $fresh ) );
	}

	public function test_a_throwing_payment_complete_listener_never_turns_the_payment_into_a_duplicate(): void {
		$order   = $this->order();
		$payment = $this->payment_for( $order );
		$this->api->settle( $payment );
		add_action(
			'woocommerce_payment_complete',
			static function (): void {
				throw new \Exception( 'A mailer or ERP plugin failed' );
			}
		);

		self::assertSame( 200, $this->deliver( self::finished( $payment ) )->get_status() );
		self::assertSame( 200, $this->deliver( self::finished( $payment ), time() - 5 )->get_status() );

		$fresh = self::fresh( $order );
		self::assertTrue( $fresh->is_paid() );
		self::assertSame( $payment, ( new OrderRepository() )->paid_claim( $order->get_id() ), 'the claim stays with the order WooCommerce saved as paid' );
		self::assertSame( 1, preg_match_all( '/^Payment complete\.$/m', self::notes( $order ) ), 'paid exactly once' );
		self::assertStringContainsString( 'The order is marked as paid', self::notes( $order ) );
		self::assertStringNotContainsString( 'refund', self::notes( $order ) );
	}

	public function test_a_claim_stranded_half_way_is_completed_by_the_next_read(): void {
		$order   = $this->order();
		$payment = $this->payment_for( $order );
		$wpdb    = Db::wpdb();
		$wpdb->query( (string) $wpdb->prepare( 'INSERT INTO %i (order_id, payment_id, paid_at) VALUES (%d, %s, %s)', Schema::paid_orders_table(), $order->get_id(), $payment, gmdate( 'Y-m-d H:i:s', time() - OrderRepository::CLAIM_STALL_SECONDS - 60 ) ) );
		$this->api->settle( $payment );

		$report = Scheduler::run();

		self::assertSame( 1, $report->ordersMarkedPaid );
		self::assertTrue( self::fresh( $order )->is_paid() );
		self::assertSame( 1, self::paid_transitions( self::fresh( $order ) ) );
	}

	/**
	 * Audit finding WOO-01: a paid order the merchant moved back to on-hold (or pending or
	 * failed) must never be fulfilled a second time once the claim is older than the stall
	 * window, by a webhook, the return page or the reconcile.
	 *
	 * @return iterable<string, array{string, string}>
	 */
	public static function held_paid_orders(): iterable {
		foreach ( array( 'on-hold', 'pending', 'failed' ) as $status ) {
			foreach ( array( 'webhook', 'return', 'reconcile' ) as $path ) {
				yield $status . ' via ' . $path => array( $status, $path );
			}
		}
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'held_paid_orders' )]
	public function test_a_paid_order_moved_back_by_the_merchant_is_never_fulfilled_twice( string $status, string $path ): void {
		$order   = $this->order();
		$payment = $this->payment_for( $order );
		$this->api->settle( $payment );
		self::assertSame( 200, $this->deliver( self::finished( $payment ) )->get_status() );
		self::assertSame( 1, self::paid_transitions( self::fresh( $order ) ) );

		self::fresh( $order )->update_status( $status, 'Merchant holds the paid order.' );
		self::age_claim( $order );
		$this->trigger( $path, $order, $payment );

		$fresh = self::fresh( $order );
		self::assertSame( $status, $fresh->get_status(), 'the merchant status is kept' );
		self::assertSame( 1, self::paid_transitions( $fresh ), 'payment_complete() ran once' );
		self::assertSame( $payment, ( new OrderRepository() )->paid_claim( $order->get_id() ) );
	}

	public function test_a_reinstall_that_dropped_the_claim_table_never_fulfils_a_paid_order_again(): void {
		$order   = $this->order();
		$payment = $this->payment_for( $order );
		$this->api->settle( $payment );
		$this->deliver( self::finished( $payment ) );
		self::fresh( $order )->update_status( 'on-hold', 'Merchant holds the paid order.' );
		$wpdb = Db::wpdb();
		$wpdb->delete( Schema::paid_orders_table(), array( 'order_id' => $order->get_id() ) ); // What uninstall + reinstall does.

		$this->deliver( self::finished( $payment ), time() - 1 );
		Scheduler::run();

		$fresh = self::fresh( $order );
		self::assertSame( 'on-hold', $fresh->get_status() );
		self::assertSame( 1, self::paid_transitions( $fresh ) );
		self::assertSame( $payment, ( new OrderRepository() )->paid_claim( $order->get_id() ), 'the paid marker on the order survives the table' );
	}

	public function test_a_partial_payment_note_is_written_once_even_after_the_note_memory_was_lost(): void {
		// Order 87 of the audit: a reinstall dropped the events table, and the next read wrote
		// the same partial-payment note again.
		$order   = $this->order();
		$payment = $this->payment_for( $order );
		$this->api->settle(
			$payment,
			'PARTIALLY_PAID',
			array(
				'amountPaid'      => 0.25,
				'amountPaidExact' => '0.25',
			)
		);
		$handler = \Liddie\WooCommerce\CoreFactory::core()->returnHandler();

		$handler->handle( (string) $order->get_id() );
		( new \Liddie\WooCommerce\Store\ProcessedEventsTable() )->forget( 'liddie:' . $order->get_id() . ':partial:' . $payment . ':0.25' );
		$handler->handle( (string) $order->get_id() );

		self::assertSame( 1, substr_count( self::notes( $order ), ' status: Partially paid. Requested: ' ) );
		// The note speaks in the order panel words (core Terms::NOTE_PARTIALLY_PAID), never "x of y received so far".
		self::assertMatchesRegularExpression( '/ status: Partially paid\. Requested: [0-9.]+ [A-Z0-9_]+\. Received: 0\.25 [A-Z0-9_]+\. Remaining: [0-9.]+ [A-Z0-9_]+\. The payer can still send the remaining amount\./', self::notes( $order ) );
		self::assertStringNotContainsString( 'received so far', self::notes( $order ) );
		self::assertSame( 'pending', self::fresh( $order )->get_status(), 'the payer can still send the rest from the payment page' );
	}

	/** @return iterable<string, array{string}> */
	public static function closing_statuses(): iterable {
		yield 'cancelled' => array( 'cancelled' );
		yield 'refunded' => array( 'refunded' );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'closing_statuses' )]
	public function test_cancelling_an_unpaid_order_cancels_its_unfunded_liddie_payment( string $status ): void {
		// Order 104 of the audit: the payment stayed WAITING and could still be paid.
		$order   = $this->order();
		$payment = $this->payment_for( $order );

		self::fresh( $order )->update_status( $status, 'Merchant closes the order.' );

		self::assertContains( '/api/v1/payments/' . $payment . '/cancel', array_column( $this->api->requests, 'path' ) );
		self::assertSame( 'CANCELLED', $this->api->payments[ $payment ]['status'] );
		self::assertStringContainsString( 'The unpaid Liddie payment ' . $payment . ' was cancelled', self::notes( $order ) );
	}

	public function test_a_payment_already_receiving_money_is_never_cancelled(): void {
		$order   = $this->order();
		$payment = $this->payment_for( $order );
		$this->api->payments[ $payment ]['status'] = 'CONFIRMING';

		self::fresh( $order )->update_status( 'cancelled', 'Merchant closes the order.' );

		self::assertNotContains( '/api/v1/payments/' . $payment . '/cancel', array_column( $this->api->requests, 'path' ) );
		self::assertSame( 'CONFIRMING', $this->api->payments[ $payment ]['status'] );
		self::assertStringContainsString( 'is already receiving money, so it was left open', self::notes( $order ) );
	}

	public function test_a_payment_of_another_store_is_never_cancelled(): void {
		$order   = $this->order();
		$payment = $this->payment_for( $order, array( 'metadata' => array( PaymentBinding::META_STORE => 'st-anotherstore0123456789', PaymentBinding::META_ORDER => (string) $order->get_id() ) ) );

		self::fresh( $order )->update_status( 'cancelled', 'Merchant closes the order.' );

		self::assertNotContains( '/api/v1/payments/' . $payment . '/cancel', array_column( $this->api->requests, 'path' ) );
	}

	public function test_an_unreachable_liddie_leaves_a_note_and_changes_nothing(): void {
		$order   = $this->order();
		$payment = $this->payment_for( $order );
		$this->api->overrides[ 'GET /api/v1/payments/' . $payment ] = static fn (): array => RoutedTransport::json( 503, array() );

		self::fresh( $order )->update_status( 'cancelled', 'Merchant closes the order.' );

		self::assertSame( 'cancelled', self::fresh( $order )->get_status() );
		self::assertSame( 'WAITING', $this->api->payments[ $payment ]['status'] );
		self::assertStringContainsString( 'could not be cancelled right now', self::notes( $order ) );
	}

	/** Makes the order's claim older than the stall window. */
	private static function age_claim( \WC_Order $order ): void {
		$wpdb = Db::wpdb();
		$wpdb->query( (string) $wpdb->prepare( 'UPDATE %i SET paid_at = %s WHERE order_id = %d', Schema::paid_orders_table(), gmdate( 'Y-m-d H:i:s', time() - OrderRepository::CLAIM_STALL_SECONDS - 60 ), $order->get_id() ) );
	}

	/** Reads the payment back through one entry point. */
	private function trigger( string $path, \WC_Order $order, string $payment ): void {
		match ( $path ) {
			'webhook' => $this->deliver( self::finished( $payment ), time() - 2 ),
			'return' => \Liddie\WooCommerce\CoreFactory::core()->returnHandler()->handle( (string) $order->get_id() ),
			default => Scheduler::run(),
		};
	}

	public function test_a_signed_not_underpaid_bit_never_covers_a_large_shortfall(): void {
		$order   = $this->order();
		$payment = $this->payment_for( $order );
		$this->api->settle( $payment, 'FINISHED', array( 'amountPaid' => 0.3, 'amountPaidExact' => '0.3' ) );

		$payload = array( 'amountPaid' => 0.3 ) + self::finished( $payment );
		self::assertSame( 200, $this->deliver( $payload )->get_status() );

		$fresh = self::fresh( $order );
		self::assertFalse( $fresh->is_paid() );
		self::assertSame( 'on-hold', $fresh->get_status() );
	}

	public function test_an_exact_replay_of_a_delivery_costs_no_second_read(): void {
		$order   = $this->order();
		$payment = $this->payment_for( $order );
		$this->api->settle( $payment );
		$raw       = (string) json_encode( self::finished( $payment ), JSON_PRESERVE_ZERO_FRACTION );
		$timestamp = time();

		for ( $i = 0; $i < 3; $i++ ) {
			$request = new \WP_REST_Request( 'POST', '/liddie/v1/webhook' );
			$request->set_body( $raw );
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_header( 'X-Liddie-Sig', hash_hmac( 'sha256', $timestamp . '.' . $raw, self::SECRET ) );
			$request->set_header( 'X-Liddie-Timestamp', (string) $timestamp );
			$request->set_header( 'X-Liddie-Event', 'payment.finished' );
			$request->set_header( 'X-Liddie-Delivery-Id', 'dlv_replay' );
			$response = rest_do_request( $request );
			self::assertSame( 200, $response->get_status() );
		}

		$reads = array_filter( $this->api->requests, static fn ( array $r ): bool => 'GET' === $r['method'] );
		self::assertCount( 1, $reads );
		self::assertSame( 1, self::paid_transitions( self::fresh( $order ) ) );
	}

	public function test_a_payment_under_an_old_store_id_is_flagged_on_its_order(): void {
		$order   = $this->order();
		$payment = $this->payment_for( $order, array( 'metadata' => array( PaymentBinding::META_STORE => 'st-beforereinstall0123456', PaymentBinding::META_ORDER => '' ) ) );
		$this->api->payments[ $payment ]['metadata'][ PaymentBinding::META_ORDER ] = (string) $order->get_id();
		$this->api->settle( $payment );

		self::assertSame( 200, $this->deliver( self::finished( $payment ) )->get_status() );

		$fresh = self::fresh( $order );
		self::assertFalse( $fresh->is_paid() );
		self::assertTrue( OrderRepository::needs_review( $fresh ) );
		self::assertStringContainsString( 'another store id', self::notes( $order ) );
	}

	/** Every order note, newest first, as one string. */
	private static function notes( \WC_Order $order ): string {
		return implode( "\n", array_map( static fn ( $n ): string => (string) $n->content, wc_get_order_notes( array( 'order_id' => $order->get_id() ) ) ) );
	}
}
