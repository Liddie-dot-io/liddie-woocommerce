<?php
/**
 * The block theme's order confirmation heading follows the Liddie payment.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Tests\Integration;

use Liddie\WooCommerce\Checkout\ReturnPage;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\I18n\Terms;

final class BlockReturnHeadingTest extends IntegrationCase {

	protected function tearDown(): void {
		try {
			// The page keeps per-request state; one request shows one order, so clear it.
			foreach ( array( 'statuses', 'stages', 'pay_urls', 'remaining', 'reloading', 'refusals', 'received', 'stored' ) as $property ) {
				( new \ReflectionProperty( ReturnPage::class, $property ) )->setValue( null, array() );
			}
		} finally {
			parent::tearDown();
		}
	}

	public function test_the_block_theme_heading_says_what_happened_to_the_payment(): void {
		$order = $this->order( '35.00', 'EUR' );
		$this->payment_for( $order, array( 'status' => 'EXPIRED' ) );
		set_query_var( 'order-received', (string) $order->get_id() );
		$_GET['key'] = $order->get_order_key();
		add_filter( 'woocommerce_is_order_received_page', '__return_true' );
		try {
			ReturnPage::on_template_redirect();
			$heading = apply_filters( 'woocommerce_thankyou_order_received_title', 'Order received', self::fresh( $order ) );
		} finally {
			remove_filter( 'woocommerce_is_order_received_page', '__return_true' );
			unset( $_GET['key'] );
			set_query_var( 'order-received', '' );
		}

		self::assertSame( Terms::STATUS_EXPIRED, $heading );
	}

	public function test_a_paid_order_keeps_the_woocommerce_heading(): void {
		self::assertSame( 'Order received', ReturnPage::block_title( 'Order received', null ) );
	}
}
