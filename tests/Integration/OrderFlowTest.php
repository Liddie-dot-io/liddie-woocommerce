<?php
/**
 * Exactly-once paid, checkout, return page, reconcile and plumbing, on the real stack.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Tests\Integration;

use Liddie\WooCommerce\Admin\AdminNotices;
use Liddie\WooCommerce\Checkout\CurrencyPicker;
use Liddie\WooCommerce\Checkout\Minimums;
use Liddie\WooCommerce\CoreFactory;
use Liddie\WooCommerce\Gateway;
use Liddie\WooCommerce\Reconcile\Scheduler;
use Liddie\WooCommerce\Checkout\ReturnPage;
use Liddie\WooCommerce\Store\Db;
use Liddie\WooCommerce\Store\OrderRepository;
use Liddie\WooCommerce\Store\Schema;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain\CustomerStatus;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain\Environment;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\I18n\CustomerMessages;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\PaymentCreationFailed;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\ConnectionStatus;

final class OrderFlowTest extends IntegrationCase {

	protected function setUp(): void {
		parent::setUp();
		if ( null === WC()->session ) {
			WC()->initialize_session();
		}
		wc_clear_notices();
		$_POST = array();
	}

	protected function tearDown(): void {
		wc_clear_notices();
		$_POST = array();
		parent::tearDown();
	}

	public function test_mark_paid_is_exactly_once(): void {
		$order   = $this->order();
		$payment = $this->payment_for( $order );
		$orders  = new OrderRepository();

		self::assertTrue( $orders->markPaid( (string) $order->get_id(), $payment ) );
		self::assertFalse( $orders->markPaid( (string) $order->get_id(), $payment ) );
		self::assertFalse( $orders->markPaid( (string) $order->get_id(), '6a' . str_repeat( '0', 22 ) ) );
		self::assertSame( 1, self::paid_transitions( self::fresh( $order ) ) );
	}

	public function test_a_claim_won_by_a_concurrent_request_leaves_the_order_alone(): void {
		$order   = $this->order();
		$payment = $this->payment_for( $order );
		// Another PHP process inserted the claim first (same statement the plugin uses).
		$wpdb = Db::wpdb();
		self::assertSame( 1, $wpdb->query( (string) $wpdb->prepare( 'INSERT INTO %i (order_id, payment_id, paid_at) VALUES (%d, %s, %s)', Schema::paid_orders_table(), $order->get_id(), $payment, gmdate( 'Y-m-d H:i:s' ) ) ) );

		self::assertFalse( ( new OrderRepository() )->markPaid( (string) $order->get_id(), $payment ) );
		self::assertSame( 'pending', self::fresh( $order )->get_status() );
		self::assertSame( 0, self::paid_transitions( self::fresh( $order ) ) );
	}

	public function test_hold_for_review_never_downgrades_a_paid_order(): void {
		$order   = $this->order();
		$payment = $this->payment_for( $order );
		$orders  = new OrderRepository();
		$orders->markPaid( (string) $order->get_id(), $payment );

		self::assertFalse( $orders->holdForReview( (string) $order->get_id() ) );
		$fresh = self::fresh( $order );
		self::assertTrue( $fresh->is_paid() );
		self::assertTrue( OrderRepository::needs_review( $fresh ), 'the merchant still sees the review flag' );
	}

	public function test_checkout_starts_a_bound_payment_and_redirects_to_liddie(): void {
		$order                          = $this->order( '49.90' );
		$_POST[ CurrencyPicker::FIELD ] = 'LTC';

		$result = ( new Gateway() )->process_payment( $order->get_id() );
		self::assertSame( 'success', $result['result'] );
		self::assertSame( 'https://sandbox.liddie.io/invoice/', substr( (string) $result['redirect'], 0, 34 ) );

		$create = array_values( array_filter( $this->api->requests, static fn ( array $r ): bool => 'POST' === $r['method'] ) );
		self::assertCount( 1, $create );
		$body = json_decode( (string) $create[0]['body'], true );
		self::assertIsArray( $body );
		self::assertSame( 'LTC', $body['currency'] );
		self::assertSame( 'USD', $body['fiatCurrency'] );
		self::assertSame( 'itest-' . $order->get_order_number(), $body['merchantOrderId'] );
		self::assertSame( self::STORE, $body['metadata']['liddie_store'] );
		self::assertCount( 1, ( new OrderRepository() )->payment_ids( self::fresh( $order ) ) );
	}

	public function test_checkout_refuses_a_currency_the_merchant_does_not_accept(): void {
		$order                          = $this->order();
		$_POST[ CurrencyPicker::FIELD ] = 'BTC';

		self::assertSame( 'failure', ( new Gateway() )->process_payment( $order->get_id() )['result'] );
		self::assertSame( array(), $this->api->requests );
	}

	public function test_a_total_below_the_minimum_tells_the_payer_why_even_when_the_api_gives_no_reason(): void {
		// USDT_TRC20 at 3 USD: the API refuses with a bare 400 and no error code.
		$order                          = $this->order( '3.00' );
		$_POST[ CurrencyPicker::FIELD ] = 'USDT_TRC20';
		$this->api->overrides['POST /api/v1/payments'] = static fn (): array => RoutedTransport::json( 400, array( 'ok' => false, 'error' => array( 'message' => 'Validation failed' ) ) );

		self::assertSame( 'failure', ( new Gateway() )->process_payment( $order->get_id() )['result'] );
		$notices = wc_get_notices( 'error' );
		self::assertCount( 1, $notices );
		self::assertSame( sprintf( CustomerMessages::BELOW_MINIMUM_WITH_FIGURE, '25.00', 'USD' ), $notices[0]['notice'] );
		self::assertSame( 'pending', self::fresh( $order )->get_status() );
		$notes = implode( "\n", array_map( static fn ( $n ): string => (string) $n->content, wc_get_order_notes( array( 'order_id' => $order->get_id() ) ) ) );
		self::assertStringContainsString( 'USDT (Tron) (minimum 25.00 USD)', $notes );
	}

	public function test_a_coded_minimum_refusal_names_the_eur_minimum_liddie_stated(): void {
		$order                          = $this->order( '22.00', 'EUR' );
		$_POST[ CurrencyPicker::FIELD ] = 'USDT_TRC20';
		$this->api->overrides['POST /api/v1/payments'] = static fn (): array => RoutedTransport::below_minimum();
		$this->api->overrides['GET /api/v1/min-orders/USDT_TRC20'] = static fn (): array => RoutedTransport::json( 503, array() );

		self::assertSame( 'failure', ( new Gateway() )->process_payment( $order->get_id() )['result'] );

		$notice = wc_get_notices( 'error' )[0]['notice'] ?? null;
		self::assertSame( sprintf( CustomerMessages::BELOW_MINIMUM_WITH_FIGURE, '23.00', 'EUR' ), $notice );
		self::assertStringNotContainsString( 'USD', (string) $notice );
		self::assertNotContains( '/api/v1/min-orders/USDT_TRC20', array_column( $this->api->requests, 'path' ), 'the coded figures need no extra read' );
		$notes = implode( "\n", array_map( static fn ( $n ): string => (string) $n->content, wc_get_order_notes( array( 'order_id' => $order->get_id() ) ) ) );
		self::assertStringContainsString( 'USDT (Tron) (minimum 23.00 EUR)', $notes );
		self::assertStringNotContainsString( 'USD)', $notes );
		// The picker now shows the stated figure and disables the coin for this total.
		$choice = array_values( array_filter( CurrencyPicker::choices(), static fn ( array $c ): bool => 'USDT_TRC20' === $c['ticker'] ) )[0] ?? null;
		self::assertNotNull( $choice );
		$hint = CurrencyPicker::hint( $choice, '22.00' );
		self::assertTrue( $hint->isDisabled() );
		self::assertSame( 'Minimum 23.00 EUR', CurrencyPicker::hint_text( $hint ) );
	}

	public function test_a_coded_minimum_in_another_currency_than_the_order_is_not_shown(): void {
		$order                          = $this->order( '22.00', 'EUR' );
		$_POST[ CurrencyPicker::FIELD ] = 'USDT_TRC20';
		$this->api->overrides['POST /api/v1/payments'] = static fn (): array => RoutedTransport::below_minimum(
			array(
				'minimumCurrency' => 'USD',
				'minimumUsd'      => 'NaN',
			)
		);
		$this->api->overrides['GET /api/v1/min-orders/USDT_TRC20'] = static fn (): array => RoutedTransport::json( 503, array() );

		( new Gateway() )->process_payment( $order->get_id() );

		self::assertSame( CustomerMessages::BELOW_MINIMUM, wc_get_notices( 'error' )[0]['notice'] ?? null );
	}

	public function test_an_order_below_every_minimum_tells_the_payer_why_instead_of_asking_for_a_choice(): void {
		// Order 97 of the audit: 3.00 EUR, every tile disabled, nothing posted.
		$order = $this->order( '3.00', 'EUR' );
		set_query_var( 'order-pay', (string) $order->get_id() );
		unset( $_POST[ CurrencyPicker::FIELD ] );

		self::assertFalse( ( new Gateway() )->validate_fields() );
		$notice = (string) ( wc_get_notices( 'error' )[0]['notice'] ?? '' );
		self::assertSame( CustomerMessages::BELOW_MINIMUM_ANY_COIN, $notice, 'several coins, none selectable: "to pay with crypto"' );
		wc_clear_notices();

		// Once Liddie stated a minimum in EUR, the lowest one is named.
		self::assertTrue( Minimums::remember_refusal( new PaymentCreationFailed( PaymentCreationFailed::BELOW_MINIMUM, 'x', null, '5', true, '4.6', 'EUR' ), 'LTC', 'EUR', '4.50' ) );
		self::assertSame( 'failure', ( new Gateway() )->process_payment( $order->get_id() )['result'] );
		self::assertSame( sprintf( CustomerMessages::BELOW_MINIMUM_ANY_COIN_WITH_FIGURE, '4.60', 'EUR' ), wc_get_notices( 'error' )[0]['notice'] ?? null, 'the lowest minimum of the accepted coins' );
		self::assertSame( array(), array_values( array_filter( array_column( $this->api->requests, 'path' ), static fn ( string $p ): bool => '/api/v1/payments' === $p ) ) );
		set_query_var( 'order-pay', '' );
	}

	/**
	 * The accepted coin of the current checkout, as CurrencyPicker::choices() builds it.
	 *
	 * @return array{ticker: string, label: string, icon: string, currency: string, hint: \LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\MinimumHint}
	 */
	private static function choice( string $ticker ): array {
		$choice = array_values( array_filter( CurrencyPicker::choices(), static fn ( array $c ): bool => $ticker === $c['ticker'] ) )[0] ?? null;
		self::assertNotNull( $choice, $ticker );
		return $choice;
	}

	public function test_the_pay_for_order_page_judges_the_order_total_in_the_order_currency(): void {
		// The lab store is priced in EUR; this order is in USD (a multi-currency plugin, or a
		// store that changed its currency after the order was placed).
		self::assertSame( 'EUR', get_woocommerce_currency() );
		$order = $this->order( '20.00', 'USD' );
		set_query_var( 'order-pay', (string) $order->get_id() );
		$usd_store = static fn (): string => 'USD';
		try {
			self::assertSame( array( '20', 'USD' ), CurrencyPicker::current_total() );
			$usdt = self::choice( 'USDT_TRC20' );
			self::assertSame( 'USD', $usdt['currency'] );
			self::assertTrue( $usdt['hint']->isDisabled(), '20 USD is below the 25 USD minimum' );
			self::assertSame( 'Minimum 25.00 USD', CurrencyPicker::hint_text( $usdt['hint'] ) );
			self::assertFalse( self::choice( 'LTC' )['hint']->isDisabled() );

			// The other way round: a USD store, an order in EUR. No USD figure reaches the payer
			// of a EUR order, and 20 EUR is not provably below 25 USD.
			add_filter( 'woocommerce_currency', $usd_store );
			$eur_order = $this->order( '20.00', 'EUR' );
			set_query_var( 'order-pay', (string) $eur_order->get_id() );
			self::assertSame( array( '20', 'EUR' ), CurrencyPicker::current_total() );
			$usdt = self::choice( 'USDT_TRC20' );
			self::assertSame( 'EUR', $usdt['currency'] );
			self::assertFalse( $usdt['hint']->isDisabled() );
			self::assertNull( CurrencyPicker::hint_text( $usdt['hint'] ) );
			ob_start();
			CurrencyPicker::render_classic( '' );
			self::assertDoesNotMatchRegularExpression( '/\bUSD\b/', (string) ob_get_clean(), 'no USD figure for a EUR order' );
		} finally {
			remove_filter( 'woocommerce_currency', $usd_store );
			set_query_var( 'order-pay', '' );
		}
	}

	public function test_a_coded_refusal_without_a_figure_disables_the_coin_on_the_next_attempt(): void {
		$order                          = $this->order( '22.00', 'EUR' );
		$_POST[ CurrencyPicker::FIELD ] = 'USDT_TRC20';
		$this->api->overrides['POST /api/v1/payments'] = static fn (): array => RoutedTransport::below_minimum(
			array(
				'message'         => 'Amount below the minimum',
				'minimumAmount'   => null,
				'minimumCurrency' => null,
				'minimumUsd'      => null,
			)
		);
		set_query_var( 'order-pay', (string) $order->get_id() );
		try {
			self::assertFalse( self::choice( 'USDT_TRC20' )['hint']->isDisabled(), 'before: 22 EUR is not provably below 25 USD' );

			self::assertSame( 'failure', ( new Gateway() )->process_payment( $order->get_id() )['result'] );

			self::assertTrue( self::choice( 'USDT_TRC20' )['hint']->isDisabled(), 'Liddie refused this total: the coin is disabled before the next click' );
			self::assertFalse( self::choice( 'LTC' )['hint']->isDisabled() );
		} finally {
			set_query_var( 'order-pay', '' );
		}
	}

	public function test_a_refusal_with_only_a_usd_figure_quotes_liddies_usd_minimum_in_a_eur_store(): void {
		// Core 802131a: Liddie refused 22 EUR in USDT stating only its USD minimum. The payer is
		// quoted that true figure (never a EUR one converted at a guess), at the refusal, under
		// the disabled coin and on the order's return page.
		$order                          = $this->order( '22.00', 'EUR' );
		$_POST[ CurrencyPicker::FIELD ] = 'USDT_TRC20';
		$this->api->overrides['POST /api/v1/payments'] = static fn (): array => RoutedTransport::below_minimum(
			array(
				'message'         => 'Amount below the minimum',
				'minimumAmount'   => null,
				'minimumCurrency' => null,
				'minimumUsd'      => 25,
			)
		);
		set_query_var( 'order-pay', (string) $order->get_id() );
		try {
			self::assertSame( 'failure', ( new Gateway() )->process_payment( $order->get_id() )['result'] );

			$expected = sprintf( CustomerMessages::BELOW_MINIMUM_WITH_FIGURE, '25.00', 'USD' );
			self::assertSame( $expected, wc_get_notices( 'error' )[0]['notice'] ?? null );
			$usdt = self::choice( 'USDT_TRC20' )['hint'];
			self::assertTrue( $usdt->isDisabled() );
			self::assertSame( 'Minimum 25.00 USD', CurrencyPicker::hint_text( $usdt ) );
			self::assertSame( $expected, \Liddie\WooCommerce\Store\RefusalRecord::message( self::fresh( $order ) ) );
			self::assertStringNotContainsString( 'EUR)', $expected );
		} finally {
			set_query_var( 'order-pay', '' );
		}
	}

	public function test_a_payable_order_with_no_choice_still_asks_for_one(): void {
		$order = $this->order( '40.00', 'EUR' );
		set_query_var( 'order-pay', (string) $order->get_id() );
		unset( $_POST[ CurrencyPicker::FIELD ] );

		self::assertFalse( ( new Gateway() )->validate_fields() );
		self::assertSame( 'Choose the coin you want to pay with.', wc_get_notices( 'error' )[0]['notice'] ?? null );
		set_query_var( 'order-pay', '' );
	}

	public function test_an_expired_payment_return_page_links_to_paying_the_order_again(): void {
		// Order 88 of the audit: "You can pay the order again." had no link.
		$order   = $this->order();
		$payment = $this->payment_for( $order );
		$this->api->payments[ $payment ]['status'] = 'EXPIRED';
		set_query_var( 'order-received', (string) $order->get_id() );
		$_GET['key'] = $order->get_order_key();
		add_filter( 'woocommerce_is_order_received_page', '__return_true' );

		ReturnPage::on_template_redirect();
		$text = ReturnPage::order_received_text( 'Thank you.', self::fresh( $order ) );

		remove_filter( 'woocommerce_is_order_received_page', '__return_true' );
		unset( $_GET['key'] );
		set_query_var( 'order-received', '' );
		self::assertStringContainsString( 'The payment expired before it was completed.', $text );
		self::assertStringContainsString( 'Pay for this order</a>', $text );
		self::assertStringContainsString( esc_url( self::fresh( $order )->get_checkout_payment_url() ), $text );
		self::assertSame( 'Expired', ReturnPage::page_title( 'Order received' ) );
	}

	public function test_a_bare_400_above_the_minimum_is_not_blamed_on_the_amount(): void {
		$order                          = $this->order( '30.00' );
		$_POST[ CurrencyPicker::FIELD ] = 'USDT_TRC20';
		$this->api->overrides['POST /api/v1/payments'] = static fn (): array => RoutedTransport::json( 400, array( 'ok' => false, 'error' => array( 'message' => 'Validation failed' ) ) );

		( new Gateway() )->process_payment( $order->get_id() );
		self::assertSame( CustomerMessages::REJECTED, wc_get_notices( 'error' )[0]['notice'] ?? null );
	}

	public function test_a_display_currency_conflict_alerts_the_merchant_not_the_payer(): void {
		$order                          = $this->order();
		$_POST[ CurrencyPicker::FIELD ] = 'LTC';
		$this->api->overrides['POST /api/v1/payments'] = static fn (): array => RoutedTransport::json( 409, array( 'ok' => false, 'error' => array( 'code' => 'DISPLAY_CURRENCY_CHANGED', 'message' => 'Display currency is EUR' ) ) );

		self::assertSame( 'failure', ( new Gateway() )->process_payment( $order->get_id() )['result'] );
		self::assertSame( CustomerMessages::NOT_AVAILABLE, wc_get_notices( 'error' )[0]['notice'] ?? null );
		self::assertSame( 'USD', get_transient( 'liddie_wc_display_currency_conflict' ) );
		AdminNotices::clear_display_currency_conflict();
	}

	public function test_the_return_page_reads_the_payment_back(): void {
		$order   = $this->order();
		$payment = $this->payment_for( $order );
		delete_transient( 'liddie_wc_return_' . $order->get_id() );
		self::assertSame( CustomerStatus::AwaitingPayment, ReturnPage::status_for( self::fresh( $order ) ), 'core 0.2.0 tells an unpaid open payment apart' );

		$this->api->settle( $payment );
		self::assertSame( CustomerStatus::AwaitingPayment, ReturnPage::status_for( self::fresh( $order ) ), 'throttled: no second read within seconds, the last answer is repeated' );
		delete_transient( 'liddie_wc_return_' . $order->get_id() );
		self::assertSame( CustomerStatus::Paid, ReturnPage::status_for( self::fresh( $order ) ) );
		self::assertTrue( self::fresh( $order )->is_paid() );
	}

	public function test_a_reload_within_the_throttle_keeps_naming_an_expired_payment(): void {
		$order   = $this->order();
		$payment = $this->payment_for( $order );
		// Expired with nothing received: a clean end (an ended payment with money is Underpaid).
		$this->api->settle(
			$payment,
			'EXPIRED',
			array(
				'amountPaid'      => 0,
				'amountPaidExact' => '0',
			)
		);
		delete_transient( 'liddie_wc_return_' . $order->get_id() );

		self::assertSame( CustomerStatus::Expired, ReturnPage::status_for( self::fresh( $order ) ) );
		self::assertSame( CustomerStatus::Expired, ReturnPage::status_for( self::fresh( $order ) ), 'a second visit within seconds must not read as "Confirming"' );
	}

	public function test_a_throttled_visit_with_an_unreadable_answer_stays_cautious(): void {
		$order = $this->order();
		set_transient( 'liddie_wc_return_' . $order->get_id(), 'not-a-status', 10 );

		self::assertSame( CustomerStatus::Processing, ReturnPage::status_for( self::fresh( $order ) ) );
		delete_transient( 'liddie_wc_return_' . $order->get_id() );
	}

	public function test_the_reconcile_pays_an_order_whose_webhook_was_lost(): void {
		$order   = $this->order();
		$payment = $this->payment_for( $order );
		$this->api->settle( $payment );

		$report = Scheduler::run();
		self::assertGreaterThanOrEqual( 1, $report->ordersMarkedPaid );
		self::assertTrue( self::fresh( $order )->is_paid() );
		self::assertSame( 1, self::paid_transitions( self::fresh( $order ) ) );
	}

	public function test_the_reconcile_is_scheduled_with_action_scheduler(): void {
		self::assertNotFalse( as_next_scheduled_action( Scheduler::HOOK, array(), Scheduler::GROUP ) );
	}

	public function test_the_plugin_tables_exist(): void {
		$wpdb = Db::wpdb();
		foreach ( array( Schema::paid_orders_table(), Schema::events_table() ) as $table ) {
			self::assertSame( $table, $wpdb->get_var( (string) $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) );
		}
	}

	public function test_the_connection_test_names_an_edge_challenge(): void {
		$this->api->overrides['GET /api/v1/payments'] = static fn (): array => RoutedTransport::edge_challenge();
		$report = CoreFactory::core()->connectionTester()->test( Environment::Sandbox, self::API_KEY, self::SECRET );
		self::assertSame( ConnectionStatus::EdgeChallenge, $report->status );
		self::assertStringNotContainsString( 'Just a moment', $report->detail );
	}

	public function test_the_settings_page_never_renders_the_stored_secrets(): void {
		$gateway = new Gateway();
		ob_start();
		$gateway->admin_options();
		$html = (string) ob_get_clean();
		self::assertStringNotContainsString( self::API_KEY, $html );
		self::assertStringNotContainsString( self::SECRET, $html );
		self::assertStringContainsString( 'liddie', $html );
	}
}
