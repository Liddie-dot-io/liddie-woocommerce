<?php
/**
 * Currency choice, minimums, catalog and order references.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Tests\Unit;

use Liddie\WooCommerce\Checkout\Currencies;
use Liddie\WooCommerce\Checkout\CurrencyPicker;
use Liddie\WooCommerce\Checkout\Minimums;
use Liddie\WooCommerce\Settings\GatewayOptions;
use Liddie\WooCommerce\Store\OrderRepository;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain\OrderState;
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

	public function test_is_below_only_decides_on_a_known_usd_minimum(): void {
		self::assertTrue( Minimums::is_below( 'USD', '3.00', '25' ) );
		self::assertTrue( Minimums::is_below( 'usd', '24.99', '25' ) );
		self::assertFalse( Minimums::is_below( 'USD', '25.00', '25' ) );
		self::assertFalse( Minimums::is_below( 'USD', '30', '25' ) );
		self::assertFalse( Minimums::is_below( 'EUR', '1.00', '25' ), 'a EUR total is never compared with a USD minimum' );
		self::assertFalse( Minimums::is_below( 'USD', '1.00', null ), 'an unknown minimum never hides a currency' );
		self::assertFalse( Minimums::is_below( 'USD', '-1', '25' ) );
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
