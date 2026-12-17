<?php
/**
 * Base class: fixture settings, the fake API, order helpers and signed deliveries.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Tests\Integration;

use Liddie\WooCommerce\CoreFactory;
use Liddie\WooCommerce\Settings\GatewayOptions;
use Liddie\WooCommerce\Store\OrderRepository;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\PaymentBinding;
use PHPUnit\Framework\TestCase;

abstract class IntegrationCase extends TestCase {

	/** Obviously fake values with the real shapes. */
	protected const API_KEY = 'lid_test_FAKEfakeFAKEfake0123456789abcdef';
	protected const SECRET  = '0f1e2d3c4b5a69788796a5b4c3d2e1f00f1e2d3c4b5a69788796a5b4c3d2e1f0';
	protected const STORE   = 'st-itest0123456789abcdef0';

	/** The plugin's options, served from memory by isolate_plugin_options(). */
	private const ISOLATED_OPTIONS = array( GatewayOptions::OPTION, GatewayOptions::CREDENTIALS_OPTION, GatewayOptions::STORE_ID_OPTION );

	/** @var array<string, mixed> Fixture values of the plugin's options for the current test. */
	private static array $options = array();

	/** @var array<string, string|null> The lab's stored option rows when the run started. */
	private static array $lab_rows = array();

	protected RoutedTransport $api;

	/** @var list<int> Orders created by the test, deleted afterwards. */
	private array $orders = array();

	/**
	 * Serves the plugin's options from memory: reads come from self::$options, writes land in
	 * self::$options and never reach the database. Called once by the bootstrap.
	 */
	public static function isolate_plugin_options(): void {
		foreach ( self::ISOLATED_OPTIONS as $name ) {
			self::$lab_rows[ $name ] = self::stored_row( $name );
			add_filter( 'pre_option_' . $name, static fn (): mixed => self::$options[ $name ] ?? array(), PHP_INT_MAX );
			add_filter(
				'pre_update_option_' . $name,
				static function ( mixed $value, mixed $old ) use ( $name ): mixed {
					self::$options[ $name ] = $value;
					return $old; // Same as the stored value: update_option() writes nothing.
				},
				PHP_INT_MAX,
				2
			);
		}
	}

	/** The raw stored row of an option, bypassing every filter and cache. */
	private static function stored_row( string $name ): ?string {
		$wpdb  = $GLOBALS['wpdb'];
		$value = $wpdb->get_var( (string) $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $name ) );
		return is_string( $value ) ? $value : null;
	}

	protected function setUp(): void {
		self::$options = array(
			GatewayOptions::STORE_ID_OPTION    => self::STORE,
			GatewayOptions::CREDENTIALS_OPTION => array( 'api_key' => self::API_KEY, 'webhook_secret' => self::SECRET ),
			GatewayOptions::OPTION             => array(
				'enabled'      => 'yes',
				'title'        => 'Pay with crypto',
				'environment'  => 'sandbox',
				'currencies'   => array( 'LTC', 'USDT_TRC20' ),
				'order_prefix' => 'itest-',
				'expires_in'   => '',
			),
		);
		$this->api     = new RoutedTransport();
		$api           = $this->api;
		\Liddie\WooCommerce\Checkout\Minimums::forget_learned();
		$orders        = &$this->orders;
		CoreFactory::use_test_doubles(
			static fn (): RoutedTransport => $api,
			null,
			static function () use ( &$orders ): array {
				return $orders;
			}
		);
	}

	protected function tearDown(): void {
		\Liddie\WooCommerce\Checkout\Minimums::forget_learned();
		CoreFactory::use_test_doubles( null );
		foreach ( $this->orders as $id ) {
			$order = wc_get_order( $id );
			if ( $order instanceof \WC_Order ) {
				$order->delete( true );
			}
			$GLOBALS['wpdb']->delete( $GLOBALS['wpdb']->prefix . 'liddie_wc_paid_orders', array( 'order_id' => $id ) );
		}
		$this->orders = array();
		foreach ( self::ISOLATED_OPTIONS as $name ) {
			self::assertSame( self::$lab_rows[ $name ], self::stored_row( $name ), 'the lab setting ' . $name . ' must never be written by a test' );
		}
	}

	/** Registers an order created outside order() (by a checkout) for cleanup and the reconcile scope. */
	protected function own( int $order_id ): void {
		if ( ! in_array( $order_id, $this->orders, true ) ) {
			$this->orders[] = $order_id;
		}
	}

	/**
	 * A pending Liddie order.
	 */
	protected function order( string $total = '49.90', string $currency = 'USD' ): \WC_Order {
		$order = wc_create_order();
		self::assertInstanceOf( \WC_Order::class, $order );
		$order->set_currency( $currency );
		$order->set_payment_method( 'liddie' );
		$order->set_billing_email( 'itest@example.com' );
		$order->set_total( $total );
		$order->set_status( 'pending' );
		$order->save();
		$this->orders[] = $order->get_id();
		return $order;
	}

	/**
	 * A payment Liddie "created" for the order, attached to it like the checkout does.
	 *
	 * @param array<string, mixed> $override Fields of the stored payment.
	 */
	protected function payment_for( \WC_Order $order, array $override = array() ): string {
		$id                         = '6a' . bin2hex( random_bytes( 11 ) );
		$this->api->payments[ $id ] = array_merge(
			array(
				'_id'             => $id,
				'status'          => 'WAITING',
				'currency'        => 'LTC',
				'amount'          => 0.5,
				'amountExact'     => '0.5',
				'amountPaid'      => 0,
				'fiatAmount'      => (float) $order->get_total( 'edit' ),
				'fiatCurrency'    => $order->get_currency(),
				'merchantOrderId' => OrderRepository::reference_for( $order ),
				'invoiceUrl'      => '/invoice/' . $id,
				'metadata'        => array(
					PaymentBinding::META_STORE    => self::STORE,
					PaymentBinding::META_ORDER    => (string) $order->get_id(),
					PaymentBinding::META_PLATFORM => 'woocommerce',
				),
			),
			$override
		);
		( new OrderRepository() )->attachPayment( (string) $order->get_id(), $id );
		return $id;
	}

	/**
	 * Delivers a webhook through the real REST route.
	 *
	 * @param array<string, mixed> $payload   Body.
	 * @param int|null             $timestamp Signature timestamp (now by default).
	 * @param string|null          $secret    Signing secret (the configured one by default).
	 */
	protected function deliver( array $payload, ?int $timestamp = null, ?string $secret = null ): \WP_REST_Response {
		$raw       = (string) json_encode( $payload, JSON_PRESERVE_ZERO_FRACTION );
		$timestamp = $timestamp ?? time();
		$request   = new \WP_REST_Request( 'POST', '/liddie/v1/webhook' );
		$request->set_body( $raw );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_header( 'X-Liddie-Sig', hash_hmac( 'sha256', $timestamp . '.' . $raw, $secret ?? self::SECRET ) );
		$request->set_header( 'X-Liddie-Timestamp', (string) $timestamp );
		$request->set_header( 'X-Liddie-Event', (string) ( $payload['event'] ?? '' ) );
		$request->set_header( 'X-Liddie-Delivery-Id', 'dlv_' . bin2hex( random_bytes( 4 ) ) );
		$response = rest_do_request( $request );
		self::assertInstanceOf( \WP_REST_Response::class, $response );
		return $response;
	}

	/**
	 * @return array<string, mixed>
	 */
	protected static function finished( string $payment_id ): array {
		return array(
			'event'      => 'payment.finished',
			'paymentId'  => $payment_id,
			'status'     => 'FINISHED',
			'amountPaid' => 0.5,
			'underpaid'  => false,
			'livemode'   => false,
		);
	}

	protected static function fresh( \WC_Order $order ): \WC_Order {
		$fresh = wc_get_order( $order->get_id() );
		self::assertInstanceOf( \WC_Order::class, $fresh );
		return $fresh;
	}

	/** How many times the order became paid (WooCommerce's "Payment via" note). */
	protected static function paid_transitions( \WC_Order $order ): int {
		$via     = 0;
		$changed = 0;
		foreach ( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ) as $note ) {
			$content  = (string) $note->content;
			$via     += 1 === preg_match( '/^Payment (via |complete)/', $content ) ? 1 : 0;
			$changed += 1 === preg_match( '/Order status changed from .+ to (Processing|Completed)\./', $content ) ? 1 : 0;
		}
		return max( $via, $changed );
	}
}
