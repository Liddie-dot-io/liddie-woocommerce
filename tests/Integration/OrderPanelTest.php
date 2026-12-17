<?php
/**
 * The Liddie box on the order screen names what Liddie invoiced next to the order total.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Tests\Integration;

use Liddie\WooCommerce\Admin\OrderPanel;
use Liddie\WooCommerce\Checkout\ReturnPage;
use Liddie\WooCommerce\CoreFactory;
use Liddie\WooCommerce\Store\OrderRepository;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\I18n\Terms;

final class OrderPanelTest extends IntegrationCase {

	protected function tearDown(): void {
		try {
			wp_set_current_user( 0 );
		} finally {
			parent::tearDown();
		}
	}

	private static function panel( \WC_Order $order ): string {
		ob_start();
		OrderPanel::render( self::fresh( $order ) );
		return (string) ob_get_clean();
	}

	public function test_the_order_panel_shows_what_liddie_invoiced_next_to_the_order_total(): void {
		// The audit case: Liddie invoiced 31 EUR for a 32.00 EUR order, so it was held for review.
		$order = $this->order( '32.00', 'EUR' );
		$this->payment_for(
			$order,
			array(
				'status'      => 'FINISHED',
				'amount'      => 0.42498687,
				'amountExact' => '0.42498687',
				'amountPaid'  => 0.42498687,
				'fiatAmount'  => 31,
			)
		);
		CoreFactory::core()->returnHandler()->handle( (string) $order->get_id() );

		$html = self::panel( $order );

		self::assertTrue( OrderRepository::needs_review( self::fresh( $order ) ), 'the mismatch is held for review' );
		self::assertStringContainsString( "<dt>Requested</dt><dd>0.42498687\u{00A0}LTC (31.00\u{00A0}EUR)", $html, 'Requested names what Liddie asked for, not the order total' );
		self::assertStringContainsString( "Order total</dt><dd class=\"liddie-order-panel__mismatch\">32.00\u{00A0}EUR", $html );
		self::assertStringContainsString( 'Does not match the amount Liddie requested.', $html );
		self::assertStringNotContainsString( 'Invoiced', $html, 'one word per concept: Terms::REQUESTED' );
		self::assertStringNotContainsString( "(32.00\u{00A0}EUR)", $html );
		self::assertStringNotContainsString( '<dt>Remaining</dt>', $html, 'paid in full: nothing remaining, not a zero row' );
		self::assertNull( ReturnPage::remaining_text( self::fresh( $order ) ), 'nothing due' );
	}

	public function test_a_matching_invoice_is_not_flagged(): void {
		$order = $this->order( '40.00', 'EUR' );
		$this->payment_for( $order, array( 'status' => 'WAITING' ) );
		CoreFactory::core()->returnHandler()->handle( (string) $order->get_id() );

		$html = self::panel( $order );

		self::assertStringContainsString( "0.5\u{00A0}LTC (40.00\u{00A0}EUR)", $html );
		self::assertStringContainsString( "Order total</dt><dd>40.00\u{00A0}EUR", $html );
		self::assertStringNotContainsString( 'Does not match', $html );
		self::assertStringContainsString( '<dd>' . Terms::STATUS_AWAITING_PAYMENT . '</dd>', $html, 'the term table status word' );
		self::assertStringContainsString( "<dt>Received</dt><dd>0\u{00A0}LTC", $html, 'nothing received yet: 0' );
	}

	public function test_the_payment_rows_are_coin_requested_received_remaining_in_that_order(): void {
		$order   = $this->order( '35.00', 'EUR' );
		$payment = $this->payment_for( $order );
		$this->api->settle(
			$payment,
			'PARTIALLY_PAID',
			array(
				'amountPaid'      => 0.25,
				'amountPaidExact' => '0.25',
			)
		);
		CoreFactory::core()->returnHandler()->handle( (string) $order->get_id() );

		$html      = self::panel( $order );
		$positions = array();
		foreach ( array( Terms::COIN, Terms::REQUESTED, Terms::RECEIVED, Terms::REMAINING ) as $term ) {
			$at = strpos( $html, '<dt>' . $term . '</dt>' );
			self::assertIsInt( $at, $term );
			$positions[] = $at;
		}
		$sorted = $positions;
		sort( $sorted );
		self::assertSame( $sorted, $positions );
	}

	public function test_no_amount_in_the_panel_can_wrap_apart_from_its_currency(): void {
		$order   = $this->order( '35.00', 'EUR' );
		$payment = $this->payment_for( $order );
		$this->api->settle(
			$payment,
			'PARTIALLY_PAID',
			array(
				'amountPaid'      => 0.25,
				'amountPaidExact' => '0.25',
			)
		);
		CoreFactory::core()->returnHandler()->handle( (string) $order->get_id() );

		$html = self::panel( $order );

		self::assertStringContainsString( "0.25\u{00A0}LTC (about 17.50\u{00A0}EUR)", $html, 'Received' );
		self::assertStringContainsString( "<dt>Remaining</dt><dd>0.25\u{00A0}LTC (about 17.50\u{00A0}EUR)", $html );
		self::assertSame(
			array(
				'received' => '0.25',
				'invoiced' => '0.5',
				'due'      => '0.25',
				'unit'     => 'LTC',
			),
			ReturnPage::remaining_text( self::fresh( $order ) )
		);
		self::assertDoesNotMatchRegularExpression( '/\\d [A-Z]{3}/', $html, 'a plain space inside a figure lets the cell wrap the currency alone' );
	}
}
