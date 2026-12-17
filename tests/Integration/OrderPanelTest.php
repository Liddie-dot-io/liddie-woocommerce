<?php
/**
 * The Liddie box on the order screen names what Liddie invoiced next to the order total.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Tests\Integration;

use Liddie\WooCommerce\Admin\OrderPanel;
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
		self::assertStringContainsString( '0.42498687 LTC (31.00 EUR)', $html, 'Invoiced names what Liddie invoiced, not the order total' );
		self::assertStringContainsString( 'Order total</dt><dd class="liddie-order-panel__mismatch">32.00 EUR', $html );
		self::assertStringContainsString( 'Does not match the amount Liddie invoiced.', $html );
		self::assertStringNotContainsString( '(32.00 EUR)', $html );
	}

	public function test_a_matching_invoice_is_not_flagged(): void {
		$order = $this->order( '40.00', 'EUR' );
		$this->payment_for( $order, array( 'status' => 'WAITING' ) );
		CoreFactory::core()->returnHandler()->handle( (string) $order->get_id() );

		$html = self::panel( $order );

		self::assertStringContainsString( '0.5 LTC (40.00 EUR)', $html );
		self::assertStringContainsString( 'Order total</dt><dd>40.00 EUR', $html );
		self::assertStringNotContainsString( 'Does not match', $html );
		self::assertStringContainsString( '<dd>' . Terms::STATUS_AWAITING_PAYMENT . '</dd>', $html, 'the term table status word' );
	}
}
