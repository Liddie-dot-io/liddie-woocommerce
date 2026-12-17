<?php
/**
 * Currency choice, minimums, catalog and order references.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Tests\Unit;

use Liddie\WooCommerce\Admin\OrderPanel;
use Liddie\WooCommerce\Checkout\Currencies;
use Liddie\WooCommerce\Checkout\CurrencyPicker;
use Liddie\WooCommerce\Checkout\Minimums;
use Liddie\WooCommerce\Checkout\ReturnPage;
use Liddie\WooCommerce\Settings\GatewayOptions;
use Liddie\WooCommerce\Store\OrderRepository;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain\CustomerStatus;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain\OrderState;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\MinimumCheck;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\PaymentCreationFailed;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CheckoutTest extends TestCase {

	protected function setUp(): void {
		Wp::reset();
	}

	private static function accept( string ...$tickers ): void {
		Wp::$options[ GatewayOptions::OPTION ] = array( 'currencies' => $tickers );
	}

	public function test_no_accepted_currency_lets_the_payer_choose_on_liddie(): void {
		self::assertNull( CurrencyPicker::posted_choice() );
	}

	public function test_a_single_currency_needs_no_posted_choice(): void {
		self::accept( 'USDT_TRC20' );
		$_POST[ CurrencyPicker::FIELD ] = 'BTC';
		self::assertSame( 'USDT_TRC20', CurrencyPicker::posted_choice() );
	}

	public function test_a_posted_choice_must_be_one_the_merchant_accepts(): void {
		self::accept( 'BTC', 'USDT_TRC20' );
		$_POST[ CurrencyPicker::FIELD ] = ' usdt_trc20 ';
		self::assertSame( 'USDT_TRC20', CurrencyPicker::posted_choice() );
		$_POST[ CurrencyPicker::FIELD ] = 'ETH';
		self::assertFalse( CurrencyPicker::posted_choice() );
		$_POST[ CurrencyPicker::FIELD ] = array( 'BTC' );
		self::assertFalse( CurrencyPicker::posted_choice() );
		unset( $_POST[ CurrencyPicker::FIELD ] );
		self::assertFalse( CurrencyPicker::posted_choice() );
	}

	public function test_stored_currencies_drop_unknown_and_duplicate_tickers(): void {
		Wp::$options[ GatewayOptions::OPTION ] = array( 'currencies' => array( 'BTC', 'FAKECOIN', 'BTC', 7, 'LTC' ) );
		self::assertSame( array( 'BTC', 'LTC' ), GatewayOptions::currencies() );
		Wp::$options[ GatewayOptions::OPTION ] = 'corrupted';
		self::assertSame( array(), GatewayOptions::currencies() );
	}

	public function test_order_prefix_falls_back_on_a_malformed_value(): void {
		self::assertSame( 'woo-', GatewayOptions::order_prefix() );
		Wp::$options[ GatewayOptions::OPTION ] = array( 'order_prefix' => 'shop_1-' );
		self::assertSame( 'shop_1-', GatewayOptions::order_prefix() );
		Wp::$options[ GatewayOptions::OPTION ] = array( 'order_prefix' => 'a b' );
		self::assertSame( 'woo-', GatewayOptions::order_prefix() );
	}

	/**
	 * Status of a total against the threshold of a published USD minimum.
	 */
	private static function status_of( string $currency, string $total, ?string $minimum_usd, ?string $ticker = 'BTC' ): string {
		return Minimums::status( Minimums::threshold( $currency, $minimum_usd, $ticker ), $total, $currency );
	}

	/**
	 * The coded refusal the sandbox answered for 22.00 EUR in Bitcoin (recorded 2026-12-17).
	 */
	private static function btc_refusal( string $amount = '23', string $currency = 'EUR', ?string $usd = '25' ): PaymentCreationFailed {
		return new PaymentCreationFailed( PaymentCreationFailed::BELOW_MINIMUM, 'x', null, $usd, true, $amount, $currency );
	}

	public function test_a_usd_store_compares_the_usd_minimum_exactly(): void {
		self::assertSame( MinimumCheck::BELOW, self::status_of( 'USD', '3.00', '25' ) );
		self::assertSame( MinimumCheck::BELOW, self::status_of( 'USD', '24.99', '25' ) );
		self::assertSame( MinimumCheck::MET, self::status_of( 'USD', '25.00', '25' ) );
		self::assertSame( MinimumCheck::UNKNOWN, self::status_of( 'USD', '1.00', null ), 'an unknown minimum never hides a currency' );
		self::assertSame( MinimumCheck::UNKNOWN, self::status_of( 'USD', '-1', '25' ) );
		self::assertSame( MinimumCheck::UNKNOWN, self::status_of( 'GBP', '1.00', '25' ), 'a currency without a figure is never compared' );
		self::assertSame( '25.00', Minimums::threshold( 'USD', '25', 'BTC' )['amount'] );
	}

	public function test_a_eur_store_never_shows_a_usd_figure(): void {
		// Nothing learned yet: no amount at all, and only the certain band disables.
		$threshold = Minimums::threshold( 'EUR', '25', 'BTC' );
		self::assertNull( $threshold['amount'] );
		self::assertSame( MinimumCheck::BELOW, Minimums::status( $threshold, '3.00', 'EUR' ) );
		self::assertSame( MinimumCheck::MET, Minimums::status( $threshold, '22.00', 'EUR' ), 'inside the band: selectable, nothing claimed' );
		self::assertSame( 'Below the minimum', CurrencyPicker::hint_text( $threshold, MinimumCheck::BELOW ) );
		self::assertNull( CurrencyPicker::hint_text( $threshold, MinimumCheck::MET ) );
	}

	public function test_a_minimum_liddie_stated_in_eur_is_shown_and_disables_exactly(): void {
		Minimums::learn( self::btc_refusal(), 'BTC' );

		$threshold = Minimums::threshold( 'EUR', '25', 'BTC' );
		self::assertSame( '23.00', $threshold['amount'] );
		self::assertSame( MinimumCheck::BELOW, Minimums::status( $threshold, '22.00', 'EUR' ), 'the reported 22 EUR cart is disabled for Bitcoin' );
		self::assertSame( MinimumCheck::BELOW, Minimums::status( $threshold, '22.99', 'EUR' ) );
		self::assertSame( MinimumCheck::MET, Minimums::status( $threshold, '23.00', 'EUR' ), 'the boundary is inclusive, like the API' );
		self::assertSame( 'Minimum 23.00 EUR', CurrencyPicker::hint_text( $threshold, MinimumCheck::BELOW ) );
	}

	public function test_the_rate_learned_from_one_refusal_converts_the_other_minimums(): void {
		// LTC refused at 4.50 EUR: 4.60 EUR = 5 USD, so 0.92 EUR per USD.
		Minimums::learn( new PaymentCreationFailed( PaymentCreationFailed::BELOW_MINIMUM, 'x', null, '5', true, '4.6', 'EUR' ), 'LTC' );

		$usdt = Minimums::threshold( 'EUR', '25', 'USDT_TRC20' );
		self::assertSame( '23.00', $usdt['amount'] );
		self::assertSame( MinimumCheck::BELOW, Minimums::status( $usdt, '22.00', 'EUR' ) );
		self::assertSame( MinimumCheck::UNCERTAIN, Minimums::status( $usdt, '22.80', 'EUR' ), 'a converted figure keeps a margin: hint, not disabled' );
		self::assertSame( MinimumCheck::MET, Minimums::status( $usdt, '30.00', 'EUR' ) );
		self::assertSame( '9.20', Minimums::threshold( 'EUR', '10', 'ETH' )['amount'] );
		self::assertSame( '4.60', Minimums::threshold( 'EUR', '5', 'LTC' )['amount'] );
	}

	/** @return iterable<string, array{PaymentCreationFailed}> */
	public static function unusable_refusals(): iterable {
		yield 'no figure' => array( new PaymentCreationFailed( PaymentCreationFailed::BELOW_MINIMUM, 'x', null, '25' ) );
		yield 'another reason' => array( new PaymentCreationFailed( PaymentCreationFailed::TEMPORARY, 'x', null, '25', true, '23', 'EUR' ) );
		yield 'absurd rate' => array( new PaymentCreationFailed( PaymentCreationFailed::BELOW_MINIMUM, 'x', null, '1', true, '23', 'EUR' ) );
		yield 'malformed amount' => array( new PaymentCreationFailed( PaymentCreationFailed::BELOW_MINIMUM, 'x', null, '25', true, '2e1', 'EUR' ) );
	}

	#[DataProvider( 'unusable_refusals' )]
	public function test_a_refusal_without_usable_figures_teaches_no_rate( PaymentCreationFailed $failure ): void {
		Minimums::learn( $failure, null );
		self::assertNull( Minimums::threshold( 'EUR', '10', 'ETH' )['amount'] );
	}

	public function test_a_stated_minimum_is_kept_per_ticker_and_currency(): void {
		Minimums::learn( self::btc_refusal(), 'BTC' );
		self::assertNull( Minimums::threshold( 'USD', null, 'BTC' )['amount'], 'a EUR figure is never used for a USD store' );
		self::assertSame( '23.00', Minimums::threshold( 'EUR', null, 'BTC' )['amount'] );
	}

	public function test_the_minimum_list_parser_drops_lying_rows(): void {
		$raw = (string) json_encode(
			array(
				'ok'   => true,
				'data' => array(
					array( 'currency' => 'USDT_TRC20', 'minAmountUsd' => 25 ),
					array( 'currency' => 'LTC', 'minAmountUsd' => 4.5 ),
					array( 'currency' => 'BTC', 'minAmountUsd' => '25' ),
					array( 'currency' => 'ETH', 'minAmountUsd' => -1 ),
					array( 'currency' => 'DOGE', 'minAmountUsd' => 0 ),
					array( 'currency' => '<b>x</b>', 'minAmountUsd' => 1 ),
					array( 'currency' => 'SOL' ),
					'garbage',
				),
			)
		);
		self::assertSame( array( 'USDT_TRC20' => '25', 'LTC' => '4.5' ), Minimums::parse_list( $raw ) );
		self::assertSame( array(), Minimums::parse_list( '<html>challenge</html>' ) );
		self::assertSame( array(), Minimums::parse_list( '{"ok":true,"data":{"currency":"BTC"}}' ) );
	}

	public function test_return_page_tells_awaiting_partial_and_confirming_apart(): void {
		self::assertSame( ReturnPage::AWAITING, ReturnPage::stage_of( 'WAITING' ) );
		self::assertSame( ReturnPage::AWAITING, ReturnPage::stage_of( 'AWAITING_CURRENCY' ) );
		self::assertSame( ReturnPage::PARTIAL, ReturnPage::stage_of( 'PARTIALLY_PAID' ) );
		self::assertSame( ReturnPage::CONFIRMING, ReturnPage::stage_of( 'CONFIRMING' ) );
		self::assertSame( ReturnPage::CONFIRMING, ReturnPage::stage_of( 'SWEEPING' ) );
		self::assertSame( ReturnPage::CHECKING, ReturnPage::stage_of( '' ) );
		self::assertSame( ReturnPage::CHECKING, ReturnPage::stage_of( '<script>' ) );
		self::assertStringContainsString( 'not received your payment yet', ReturnPage::processing_text( ReturnPage::AWAITING, false ) );
		self::assertStringContainsString( 'part of your payment', ReturnPage::processing_text( ReturnPage::PARTIAL, false ) );
		self::assertStringContainsString( 'being confirmed', ReturnPage::processing_text( ReturnPage::CONFIRMING, true ) );
	}

	public function test_return_page_names_what_is_still_due_on_a_partial_payment(): void {
		self::assertSame( '0.28767097', ReturnPage::subtract( '0.57534194', '0.28767097' ) );
		self::assertSame( '1.5', ReturnPage::subtract( '2', '0.5' ) );
		self::assertNull( ReturnPage::subtract( '1', '1' ), 'nothing due' );
		self::assertNull( ReturnPage::subtract( '1', '2' ) );
		self::assertNull( ReturnPage::subtract( '1e3', '1' ) );
		self::assertNull( ReturnPage::subtract( '', '0' ) );
		self::assertSame(
			'We received 0.28767097 of 0.57534194 LTC. Send the remaining 0.28767097 LTC from the payment page to complete your order.',
			ReturnPage::partial_text(
				array(
					'received' => '0.28767097',
					'invoiced' => '0.57534194',
					'due'      => '0.28767097',
					'unit'     => 'LTC',
				)
			)
		);
	}

	public function test_order_panel_links_the_payment_and_converts_shares_to_the_order_currency(): void {
		self::assertSame( 'https://sandbox.liddie.io/merchant/payments/6b238e8432e2cc1f5ca45a90', OrderPanel::dashboard_url( '6b238e8432e2cc1f5ca45a90' ) );
		Wp::$options[ GatewayOptions::OPTION ] = array( 'environment' => 'production' );
		self::assertSame( 'https://dash.liddie.io/merchant/payments/6b238e8432e2cc1f5ca45a90', OrderPanel::dashboard_url( '6b238e8432e2cc1f5ca45a90' ) );
		self::assertSame( 'https://dash.liddie.io/merchant/payments', OrderPanel::dashboard_url( '"><script>' ) );
		self::assertSame( '21.00', OrderPanel::fiat_share( '0.28767097', '0.57534194', '42.00' ) );
		self::assertNull( OrderPanel::fiat_share( '2', '1', '42.00' ), 'more than invoiced is not a share' );
		self::assertNull( OrderPanel::fiat_share( '1', '0', '42.00' ) );
		self::assertNull( OrderPanel::fiat_share( 'NaN', '1', '42.00' ) );
	}

	public function test_return_page_heading_says_what_happened_to_the_payment(): void {
		self::assertSame( 'Payment expired', ReturnPage::title_for( CustomerStatus::Expired, ReturnPage::CHECKING ) );
		self::assertSame( 'Payment cancelled', ReturnPage::title_for( CustomerStatus::Cancelled, ReturnPage::CHECKING ) );
		self::assertSame( 'Partially paid', ReturnPage::title_for( CustomerStatus::Processing, ReturnPage::PARTIAL ) );
		self::assertSame( 'Awaiting payment', ReturnPage::title_for( CustomerStatus::Processing, ReturnPage::AWAITING ) );
		self::assertNull( ReturnPage::title_for( CustomerStatus::Paid, ReturnPage::CHECKING ), 'a paid order keeps "Order received"' );
	}

	public function test_return_page_reloads_only_while_confirming_and_at_most_the_cap(): void {
		self::assertFalse( ReturnPage::should_refresh( ReturnPage::AWAITING, 0 ), 'nothing paid: no reload loop spending the API budget' );
		self::assertFalse( ReturnPage::should_refresh( ReturnPage::PARTIAL, 0 ) );
		self::assertTrue( ReturnPage::should_refresh( ReturnPage::CONFIRMING, 0 ) );
		self::assertTrue( ReturnPage::should_refresh( ReturnPage::CHECKING, ReturnPage::MAX_REFRESHES - 1 ) );
		self::assertFalse( ReturnPage::should_refresh( ReturnPage::CONFIRMING, ReturnPage::MAX_REFRESHES ) );
		self::assertStringNotContainsString( 'will update', ReturnPage::processing_text( ReturnPage::CONFIRMING, false ), 'no promise of a reload once reloading stopped' );
	}

	public function test_a_stalled_claim_is_only_one_on_an_order_still_awaiting_payment(): void {
		$now = 1_800_000_000;
		self::assertTrue( OrderRepository::claim_stalled( 'pending', $now - OrderRepository::CLAIM_STALL_SECONDS, $now ) );
		self::assertTrue( OrderRepository::claim_stalled( 'on-hold', $now - 3600, $now ) );
		self::assertFalse( OrderRepository::claim_stalled( 'pending', $now - 10, $now ), 'a claim being completed right now is left alone' );
		self::assertFalse( OrderRepository::claim_stalled( 'processing', $now - 3600, $now ) );
		self::assertFalse( OrderRepository::claim_stalled( 'cancelled', $now - 3600, $now ) );
	}

	public function test_catalog_entries_have_labels_and_icons(): void {
		self::assertNotEmpty( Currencies::tickers() );
		foreach ( Currencies::tickers() as $ticker ) {
			self::assertTrue( Currencies::is_ticker( $ticker ) );
			self::assertNotSame( '', Currencies::label( $ticker ) );
			self::assertFileExists( dirname( __DIR__, 2 ) . '/' . Currencies::icon_path( $ticker ), $ticker );
		}
		self::assertSame( 'USDT (TRON)', Currencies::label( 'USDT_TRC20' ) );
		self::assertFalse( Currencies::is_ticker( 'usdt_trc20' ) );
	}

	public function test_order_state_mapping_trusts_the_paid_claim_first(): void {
		self::assertSame( OrderState::Paid, OrderRepository::map_state( 'pending', true ) );
		self::assertSame( OrderState::Pending, OrderRepository::map_state( 'pending', false ) );
		self::assertSame( OrderState::Pending, OrderRepository::map_state( 'failed', false ) );
		self::assertSame( OrderState::OnHold, OrderRepository::map_state( 'on-hold', false ) );
		self::assertSame( OrderState::Paid, OrderRepository::map_state( 'processing', false ) );
		self::assertSame( OrderState::Other, OrderRepository::map_state( 'cancelled', false ) );
		self::assertSame( OrderState::Other, OrderRepository::map_state( 'refunded', false ) );
	}

	public function test_reference_falls_back_to_the_order_id_on_a_hostile_number(): void {
		self::assertSame( 'woo-1042', OrderRepository::build_reference( 'woo-', ' 1042 ', 7 ) );
		self::assertSame( 'woo-7', OrderRepository::build_reference( 'woo-', '', 7 ) );
		self::assertSame( 'woo-7', OrderRepository::build_reference( 'woo-', "10\n42", 7 ) );
		self::assertSame( 'woo-7', OrderRepository::build_reference( 'woo-', str_repeat( '9', 201 ), 7 ) );
	}
}
