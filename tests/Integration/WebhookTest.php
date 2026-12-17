<?php
/**
 * The webhook route: a notification, never proof.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Tests\Integration;

use Liddie\WooCommerce\Store\OrderRepository;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\PaymentBinding;

final class WebhookTest extends IntegrationCase {

	public function test_a_signed_delivery_confirmed_by_the_read_back_pays_the_order_once(): void {
		$order   = $this->order();
		$payment = $this->payment_for( $order );
		$this->api->settle( $payment );

		$first = $this->deliver( self::finished( $payment ) );
		self::assertSame( 200, $first->get_status() );
		self::assertTrue( self::fresh( $order )->is_paid() );

		$replay = $this->deliver( self::finished( $payment ) );
		self::assertSame( 200, $replay->get_status() );
		self::assertSame( 1, self::paid_transitions( self::fresh( $order ) ), 'a replay never pays twice' );
		self::assertSame( $payment, ( new OrderRepository() )->paid_claim( $order->get_id() ) );
		self::assertSame( 'no-store', $first->get_headers()['Cache-Control'] ?? null );
	}

	public function test_a_bad_signature_or_a_stale_timestamp_is_rejected_without_a_read(): void {
		$order   = $this->order();
		$payment = $this->payment_for( $order );
		$this->api->settle( $payment );

		self::assertSame( 401, $this->deliver( self::finished( $payment ), null, str_repeat( 'ab', 32 ) )->get_status() );
		self::assertSame( 401, $this->deliver( self::finished( $payment ), time() - 3600 )->get_status() );
		self::assertSame( 401, $this->deliver( self::finished( $payment ), time() + 3600 )->get_status() );
		self::assertSame( array(), $this->api->requests, 'an unverified delivery never reaches Liddie' );
		self::assertSame( 'pending', self::fresh( $order )->get_status() );
	}

	public function test_a_signed_lie_is_acknowledged_but_never_pays(): void {
		$order   = $this->order();
		$payment = $this->payment_for( $order ); // Liddie still says PENDING.

		$response = $this->deliver( self::finished( $payment ) );
		self::assertSame( 200, $response->get_status() );
		self::assertSame( 'pending', self::fresh( $order )->get_status() );
		self::assertNull( ( new OrderRepository() )->paid_claim( $order->get_id() ) );
	}

	public function test_an_inflated_or_wrong_currency_read_back_holds_the_order_for_review(): void {
		foreach ( array( array( 'fiatAmount' => 4.99 ), array( 'fiatCurrency' => 'EUR' ), array( 'merchantOrderId' => 'itest-other' ) ) as $lie ) {
			$order   = $this->order();
			$payment = $this->payment_for( $order, $lie );
			$this->api->settle( $payment );

			self::assertSame( 200, $this->deliver( self::finished( $payment ) )->get_status() );
			$fresh = self::fresh( $order );
			self::assertSame( 'on-hold', $fresh->get_status(), (string) json_encode( $lie ) );
			self::assertTrue( OrderRepository::needs_review( $fresh ) );
			self::assertNull( ( new OrderRepository() )->paid_claim( $order->get_id() ) );
		}
	}

	public function test_a_payment_of_another_store_is_ignored(): void {
		$order   = $this->order();
		$payment = $this->payment_for(
			$order,
			array(
				'metadata' => array(
					PaymentBinding::META_STORE => 'st-anotherstore0000000000',
					PaymentBinding::META_ORDER => (string) $order->get_id(),
				),
			)
		);
		$this->api->settle( $payment );
		// This order never attached the payment: it only shares the order number of another store.
		$fresh = self::fresh( $order );
		$fresh->delete_meta_data( OrderRepository::META_PAYMENT_ID );
		$fresh->save();

		self::assertSame( 200, $this->deliver( self::finished( $payment ) )->get_status() );
		self::assertSame( 'pending', self::fresh( $order )->get_status() );
		self::assertFalse( OrderRepository::needs_review( self::fresh( $order ) ) );
	}

	public function test_a_production_delivery_is_ignored_in_sandbox_mode(): void {
		$order   = $this->order();
		$payment = $this->payment_for( $order );
		$this->api->settle( $payment );

		$payload = self::finished( $payment );
		unset( $payload['livemode'] );
		self::assertSame( 200, $this->deliver( $payload )->get_status() );
		self::assertSame( 'pending', self::fresh( $order )->get_status() );
	}

	public function test_an_edge_challenge_or_a_dead_network_asks_liddie_to_retry(): void {
		$order   = $this->order();
		$payment = $this->payment_for( $order );
		$this->api->settle( $payment );
		$route = 'GET /api/v1/payments/' . $payment;

		$this->api->overrides[ $route ] = static fn (): array => RoutedTransport::edge_challenge();
		$edge                           = $this->deliver( self::finished( $payment ) );
		self::assertSame( 503, $edge->get_status() );
		self::assertStringNotContainsString( 'Just a moment', (string) json_encode( $edge->get_data() ) );

		$this->api->overrides[ $route ] = static fn (): array => RoutedTransport::dead_network();
		self::assertSame( 503, $this->deliver( self::finished( $payment ) )->get_status() );
		self::assertSame( 'pending', self::fresh( $order )->get_status() );

		// The retry after the outage pays the order: the failed attempts consumed nothing.
		unset( $this->api->overrides[ $route ] );
		self::assertSame( 200, $this->deliver( self::finished( $payment ) )->get_status() );
		self::assertTrue( self::fresh( $order )->is_paid() );
	}

	public function test_an_oversized_body_is_refused_before_any_work(): void {
		$request = new \WP_REST_Request( 'POST', '/liddie/v1/webhook' );
		$request->set_body( str_repeat( 'x', 300 * 1024 ) );
		self::assertSame( 413, rest_do_request( $request )->get_status() );
		self::assertSame( array(), $this->api->requests );
	}
}
