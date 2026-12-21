<?php
/**
 * The order-received page: a partly paid order and an order Liddie refused as below the minimum.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Tests\Integration;

use Liddie\WooCommerce\Checkout\CurrencyPicker;
use Liddie\WooCommerce\Checkout\ReturnPage;
use Liddie\WooCommerce\Gateway;
use Liddie\WooCommerce\Store\RefusalRecord;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\I18n\CustomerMessages;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\I18n\Terms;

final class ReturnPageTest extends IntegrationCase {

	protected function tearDown(): void {
		try {
			// The page keeps per-request state; one request shows one order, so clear it.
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
	 * Visits the order-received page of an order as its owner and returns the status markup
	 * and the heading.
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
	 * Starts the payment of an order in a coin, with Liddie refusing it as the override says.
	 *
	 * @param array<string, mixed>|null $refusal Override of the coded refusal; null: Liddie accepts.
	 */
	private function checkout( \WC_Order $order, string $ticker, ?array $refusal ): string {
		$_POST[ CurrencyPicker::FIELD ] = $ticker;
		if ( null === $refusal ) {
			unset( $this->api->overrides['POST /api/v1/payments'] );
		} else {
			$this->api->overrides['POST /api/v1/payments'] = static fn (): array => RoutedTransport::below_minimum( $refusal );
		}
		return ( new Gateway() )->process_payment( $order->get_id() )['result'];
	}

	public function test_a_partly_paid_order_shows_the_sentence_the_figures_and_a_button(): void {
		$order = $this->order( '35.00', 'EUR' );
		$this->payment_for(
			$order,
			array(
				'status'          => 'PARTIALLY_PAID',
				'amount'          => 0.57534194,
				'amountExact'     => '0.57534194',
				'amountPaid'      => 0.28767097,
				'amountPaidExact' => '0.28767097',
			)
		);

		[ $html, $heading ] = $this->visit( $order );

		self::assertSame( Terms::STATUS_PARTIALLY_PAID, $heading );
		self::assertStringContainsString( '<span class="liddie-return__message">' . esc_html( CustomerMessages::STATUS_PARTIALLY_PAID ) . '</span>', $html );
		self::assertStringContainsString( "<span class=\"liddie-return__label\">Received</span><span class=\"liddie-return__value\">0.28767097\u{00A0}LTC</span>", $html );
		self::assertStringContainsString( "<span class=\"liddie-return__label\">Remaining</span><span class=\"liddie-return__value\">0.28767097\u{00A0}LTC</span>", $html );
		self::assertStringContainsString( '<a class="button wp-element-button liddie-return__pay" href="' . esc_url( self::fresh( $order )->get_checkout_payment_url() ) . '">Return to the payment page</a>', $html );
		self::assertSame( str_replace( '&#038;', '&#38;', $html ), wp_kses_post( $html ), 'the Order Confirmation block passes it through wp_kses_post unchanged (only the entity spelling differs)' );
		self::assertStringNotContainsString( 'Received:', $html, 'no long run-on paragraph' );
	}

	public function test_a_below_minimum_order_says_why_instead_of_payment_not_found(): void {
		$order = $this->order( '22.00', 'EUR' );
		self::assertSame( 'failure', $this->checkout( $order, 'USDT_TRC20', array() ) );

		[ $html, $heading ] = $this->visit( $order );

		self::assertSame( Terms::STATUS_BELOW_MINIMUM, $heading, 'the heading says what the sentence below it says' );
		self::assertNotSame( Terms::STATUS_AWAITING_PAYMENT, $heading );
		self::assertNotSame( Terms::STATUS_PAYMENT_NOT_FOUND, $heading );
		self::assertStringContainsString( sprintf( CustomerMessages::BELOW_MINIMUM_WITH_FIGURE, '23.00', 'EUR' ), str_replace( "\u{00A0}", ' ', $html ) );
		self::assertStringNotContainsString( CustomerMessages::STATUS_UNKNOWN, $html );
		self::assertStringContainsString( '<a class="button wp-element-button liddie-return__pay" href="' . esc_url( wc_get_checkout_url() ) . '">Return to checkout</a>', $html );
		self::assertSame( array( '/api/v1/payments' ), array_values( array_unique( array_filter( array_column( $this->api->requests, 'path' ), static fn ( string $p ): bool => str_starts_with( $p, '/api/v1/payments' ) ) ) ), 'only the refused creation: no payment to read' );
	}

	public function test_a_below_minimum_refusal_without_a_figure_says_so_without_one(): void {
		// Liddie stated no figure and its published list has none for the coin either: no
		// figure is known anywhere, so the sentence names none (never a guess).
		unset( $this->api->minimums['USDT_TRC20'] );
		$this->api->overrides['GET /api/v1/min-orders/USDT_TRC20'] = static fn (): array => RoutedTransport::json( 404, array( 'ok' => false ) );
		$order = $this->order( '22.00', 'EUR' );
		$this->checkout(
			$order,
			'USDT_TRC20',
			array(
				'minimumAmount'   => null,
				'minimumCurrency' => null,
				'minimumUsd'      => null,
			)
		);

		[ $html ] = $this->visit( $order );

		self::assertStringContainsString( esc_html( CustomerMessages::BELOW_MINIMUM ), $html );
	}

	public function test_a_later_payment_or_another_failure_removes_the_refusal(): void {
		$order = $this->order( '30.00', 'EUR' );
		$this->checkout( $order, 'USDT_TRC20', array() );
		self::assertNotNull( RefusalRecord::read( self::fresh( $order ) ) );

		$this->api->overrides['POST /api/v1/payments'] = static fn (): array => RoutedTransport::json( 503, array() );
		$_POST[ CurrencyPicker::FIELD ]                = 'LTC';
		( new Gateway() )->process_payment( $order->get_id() );
		self::assertNull( RefusalRecord::read( self::fresh( $order ) ), 'a temporary failure is not a refusal of the total' );

		$this->checkout( $order, 'USDT_TRC20', array() );
		self::assertNotNull( RefusalRecord::read( self::fresh( $order ) ) );
		self::assertSame( 'success', $this->checkout( $order, 'LTC', null ) );
		self::assertNull( RefusalRecord::read( self::fresh( $order ) ), 'a payment exists now' );
		self::assertNotSame( '', self::fresh( $order )->get_meta( '_liddie_payment_id' ), 'clearing the refusal kept the payment the core attached' );
	}

	/** @return iterable<string, array{mixed}> */
	public static function tampered_records(): iterable {
		yield 'a string' => array( 'below' );
		yield 'an unknown coin' => array( array( 'ticker' => 'FAKECOIN', 'certain' => 'yes', 'amount' => '23.00', 'currency' => 'EUR' ) );
		yield 'a certain flag that is not yes or no' => array( array( 'ticker' => 'BTC', 'certain' => true, 'amount' => '23.00', 'currency' => 'EUR' ) );
	}

	/**
	 * @param mixed $record What the order meta holds.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'tampered_records' )]
	public function test_a_record_that_does_not_read_back_cleanly_is_ignored( mixed $record ): void {
		$order = $this->order( '22.00', 'EUR' );
		$order->update_meta_data( RefusalRecord::META_REFUSAL, $record );
		$order->save();

		[ $html, $heading ] = $this->visit( $order );

		self::assertSame( Terms::STATUS_PAYMENT_NOT_FOUND, $heading );
		self::assertStringContainsString( esc_html( CustomerMessages::STATUS_UNKNOWN ), $html );
	}

	public function test_a_figure_in_a_third_currency_or_attacker_shaped_is_not_named(): void {
		$order = $this->order( '22.00', 'EUR' );
		// USD is Liddie's own figure (the core quote when no EUR figure was known) and is named;
		// any other currency or a malformed amount is not.
		foreach ( array( array( '25.00', 'GBP' ), array( '<b>1</b>', 'EUR' ), array( '1e9', 'EUR' ), array( '1e9', 'USD' ) ) as [ $amount, $currency ] ) {
			$order->update_meta_data( RefusalRecord::META_REFUSAL, array( 'ticker' => 'BTC', 'certain' => 'yes', 'amount' => $amount, 'currency' => $currency ) );
			$order->save();
			self::assertSame( CustomerMessages::BELOW_MINIMUM, RefusalRecord::message( self::fresh( $order ) ), $amount . ' ' . $currency );
		}
		$order->update_meta_data( RefusalRecord::META_REFUSAL, array( 'ticker' => 'BTC', 'certain' => 'yes', 'amount' => '25.00', 'currency' => 'USD' ) );
		$order->save();
		self::assertSame( sprintf( CustomerMessages::BELOW_MINIMUM_WITH_FIGURE, '25.00', 'USD' ), RefusalRecord::message( self::fresh( $order ) ) );
		$order->update_meta_data( RefusalRecord::META_REFUSAL, array( 'ticker' => '', 'certain' => 'no', 'amount' => '23.00', 'currency' => 'EUR' ) );
		$order->save();
		self::assertSame( CustomerMessages::POSSIBLY_BELOW_MINIMUM_ANY_COIN, RefusalRecord::message( self::fresh( $order ) ), 'uncertain: never a figure; no coin: to pay with crypto' );
	}

	public function test_a_paid_order_never_shows_an_old_refusal(): void {
		$order = $this->order( '22.00', 'EUR' );
		$this->checkout( $order, 'USDT_TRC20', array() );
		$fresh = self::fresh( $order );
		$fresh->set_status( 'processing' );
		$fresh->save();

		[ $html ] = $this->visit( $order );

		self::assertStringNotContainsString( 'below the minimum', $html );
	}
}
