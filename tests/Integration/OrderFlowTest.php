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
		self::assertSame( sprintf( CustomerMessages::BELOW_MINIMUM_WITH_AMOUNT, '10.00' ), $notices[0]['notice'] );
		self::assertSame( 'pending', self::fresh( $order )->get_status() );
		$notes = implode( "\n", array_map( static fn ( $n ): string => (string) $n->content, wc_get_order_notes( array( 'order_id' => $order->get_id() ) ) ) );
		self::assertStringContainsString( 'USDT_TRC20', $notes );
		self::assertStringContainsString( '10.00', $notes );
	}

	public function test_a_coded_minimum_refusal_is_explained_too(): void {
		$order                          = $this->order( '1.00' );
		$_POST[ CurrencyPicker::FIELD ] = 'USDT_TRC20';
		$this->api->overrides['POST /api/v1/payments'] = static fn (): array => RoutedTransport::json( 400, array( 'ok' => false, 'error' => array( 'code' => 'AMOUNT_BELOW_MINIMUM', 'message' => 'x' ) ) );

		( new Gateway() )->process_payment( $order->get_id() );
		self::assertSame( sprintf( CustomerMessages::BELOW_MINIMUM_WITH_AMOUNT, '10.00' ), wc_get_notices( 'error' )[0]['notice'] ?? null );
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
		self::assertSame( CustomerStatus::Processing, ReturnPage::status_for( self::fresh( $order ) ) );

		$this->api->settle( $payment );
		self::assertSame( CustomerStatus::Processing, ReturnPage::status_for( self::fresh( $order ) ), 'throttled: no second read within seconds' );
		delete_transient( 'liddie_wc_return_' . $order->get_id() );
		self::assertSame( CustomerStatus::Paid, ReturnPage::status_for( self::fresh( $order ) ) );
		self::assertTrue( self::fresh( $order )->is_paid() );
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
