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
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain\PaymentSnapshot;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\I18n\CustomerMessages;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\I18n\Terms;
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
	 * Queues the public minimum orders list (USD), as Liddie publishes it.
	 *
	 * @param array<string, int|float|string> $minimums Ticker => USD minimum.
	 */
	private static function publish( array $minimums ): void {
		$rows = array();
		foreach ( $minimums as $ticker => $usd ) {
			$rows[] = array( 'currency' => $ticker, 'minAmountUsd' => $usd );
		}
		Wp::$http_answers[] = array(
			'response' => array( 'code' => 200 ),
			'body'     => (string) json_encode( array( 'ok' => true, 'data' => $rows ) ),
		);
	}

	/** The sandbox list (2026-12-17). */
	private static function publish_sandbox(): void {
		self::publish( array( 'BTC' => 25, 'USDT_TRC20' => 25, 'LTC' => 5, 'ETH' => 10 ) );
	}

	/**
	 * Queues the list as Liddie answers min-orders?fiat=EUR since 2026-12-20: every row also
	 * states minimumAmount, the exact floor the payment request enforces in EUR.
	 *
	 * @param array<string, array{0: int|float, 1: int|float}> $minimums Ticker => [EUR minimum, USD minimum].
	 */
	private static function publish_in_eur( array $minimums ): void {
		$rows = array();
		foreach ( $minimums as $ticker => [ $eur, $usd ] ) {
			$rows[] = array(
				'currency'        => $ticker,
				'minAmountUsd'    => $usd,
				'feeBps'          => 40,
				'minimumAmount'   => $eur,
				'minimumCurrency' => 'EUR',
				'minimumUsd'      => $usd,
			);
		}
		Wp::$http_answers[] = array(
			'response' => array( 'code' => 200 ),
			'body'     => (string) json_encode( array( 'ok' => true, 'data' => $rows ) ),
		);
	}

	/** The live sandbox ?fiat=EUR list (2026-12-20). */
	private static function publish_sandbox_in_eur(): void {
		self::publish_in_eur(
			array(
				'BTC'        => array( 23, 25 ),
				'USDT_TRC20' => array( 23, 25 ),
				'LTC'        => array( 4.6, 5 ),
				'ETH'        => array( 9.2, 10 ),
			)
		);
	}

	/**
	 * The hint of one accepted coin for a total, read through the checkout path.
	 */
	private static function hint_for( string $ticker, string $total ): \LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\MinimumHint {
		foreach ( CurrencyPicker::choices() as $choice ) {
			if ( $choice['ticker'] === $ticker ) {
				return CurrencyPicker::hint( $choice, $total );
			}
		}
		self::fail( 'not accepted: ' . $ticker );
	}

	/**
	 * The coded refusal the sandbox answered for 22.00 EUR in Bitcoin (recorded 2026-12-17).
	 */
	private static function btc_refusal( string $amount = '23', string $currency = 'EUR', ?string $usd = '25' ): PaymentCreationFailed {
		return new PaymentCreationFailed( PaymentCreationFailed::BELOW_MINIMUM, 'x', null, $usd, true, $amount, $currency );
	}

	public function test_the_checkout_reads_the_core_prefetch_once_without_the_api_key(): void {
		self::accept( 'LTC', 'BTC', 'ETH' );
		Wp::$options[ GatewayOptions::CREDENTIALS_OPTION ] = array( 'api_key' => 'lid_test_FAKE0123456789', 'webhook_secret' => '' );
		self::publish_sandbox();

		$choices = CurrencyPicker::choices();
		CurrencyPicker::choices();

		self::assertCount( 3, $choices );
		self::assertCount( 1, Wp::$http_requests, 'one read for every coin, then the cache' );
		self::assertStringEndsWith( '/api/v1/min-orders?fiat=EUR', Wp::$http_requests[0]['url'], 'the list is read in the store currency' );
		$headers = Wp::$http_requests[0]['args']['headers'] ?? array();
		self::assertIsArray( $headers );
		self::assertArrayNotHasKey( 'Authorization', $headers );
		self::assertArrayNotHasKey( 'X-API-Key', $headers );
		self::assertStringNotContainsString( 'lid_test_', (string) json_encode( Wp::$http_requests ) );
	}

	public function test_a_eur_store_disables_a_coin_below_the_eur_minimum_liddie_states_in_the_list(): void {
		self::accept( 'LTC', 'BTC', 'ETH' );
		self::publish_sandbox_in_eur();

		$btc = self::hint_for( 'BTC', '8.00' );
		self::assertTrue( $btc->isDisabled(), 'the exact EUR floor needs no band and no earlier refusal' );
		self::assertSame( 'Minimum 23.00 EUR', CurrencyPicker::hint_text( $btc ) );
		self::assertStringNotContainsString( 'USD', (string) CurrencyPicker::hint_text( $btc ) );
		self::assertSame( 'Minimum 9.20 EUR', CurrencyPicker::hint_text( self::hint_for( 'ETH', '8.00' ) ) );
		self::assertFalse( self::hint_for( 'LTC', '8.00' )->isDisabled() );
		self::assertTrue( self::hint_for( 'BTC', '22.99' )->isDisabled(), 'one cent below the stated floor is below' );
		self::assertFalse( self::hint_for( 'BTC', '23.00' )->isDisabled(), 'the stated floor itself passes, like the API' );
		self::assertCount( 1, Wp::$http_requests );
		self::assertStringEndsWith( '/api/v1/min-orders?fiat=EUR', Wp::$http_requests[0]['url'] );
	}

	public function test_every_coin_below_the_stated_eur_minimums_names_the_lowest_eur_figure(): void {
		self::accept( 'LTC', 'BTC', 'ETH' );
		self::publish_sandbox_in_eur();
		Wp::$cart_total = 3.0;

		self::assertSame( sprintf( CustomerMessages::BELOW_MINIMUM_ANY_COIN_WITH_FIGURE, '4.60', 'EUR' ), CurrencyPicker::nothing_payable_message() );
	}

	public function test_the_scheduled_refresh_warms_the_list_of_the_store_currency(): void {
		self::accept( 'LTC', 'BTC' );
		self::publish_sandbox_in_eur();

		Minimums::refresh();
		self::assertCount( 1, Wp::$http_requests );
		self::assertStringEndsWith( '/api/v1/min-orders?fiat=EUR', Wp::$http_requests[0]['url'] );
		self::assertSame( 'Minimum 23.00 EUR', CurrencyPicker::hint_text( self::hint_for( 'BTC', '8.00' ) ) );
		self::assertCount( 1, Wp::$http_requests, 'the checkout reads the list the refresh warmed, without a request' );
	}

	public function test_the_scheduled_refresh_of_a_usd_store_reads_the_usd_list(): void {
		Wp::$options['woocommerce_currency'] = 'USD';
		self::publish_sandbox();

		Minimums::refresh();
		self::assertStringEndsWith( '/api/v1/min-orders?fiat=USD', Wp::$http_requests[0]['url'] ?? '' );
	}

	public function test_a_usd_store_disables_a_coin_below_its_published_minimum_before_the_click(): void {
		self::accept( 'LTC', 'BTC' );
		Wp::$options['woocommerce_currency'] = 'USD';
		self::publish_sandbox();

		$btc = self::hint_for( 'BTC', '22.00' );
		self::assertTrue( $btc->isDisabled() );
		self::assertSame( 'Minimum 25.00 USD', CurrencyPicker::hint_text( $btc ) );
		self::assertFalse( self::hint_for( 'BTC', '25.00' )->isDisabled(), 'the boundary is inclusive, like the API' );
		self::assertFalse( self::hint_for( 'LTC', '22.00' )->isDisabled() );
		self::assertNull( CurrencyPicker::hint_text( self::hint_for( 'LTC', '22.00' ) ) );
	}

	public function test_a_eur_store_disables_only_what_the_band_proves_and_quotes_liddies_own_usd_figure(): void {
		self::accept( 'LTC', 'BTC' );
		self::publish_sandbox();

		$btc = self::hint_for( 'BTC', '22.00' );
		self::assertFalse( $btc->isDisabled(), 'fresh cache: 22 EUR in BTC stays selectable (the API refusal is the final word)' );
		self::assertNull( CurrencyPicker::hint_text( $btc ) );
		$tiny = self::hint_for( 'BTC', '3.00' );
		self::assertTrue( $tiny->isDisabled() );
		// Core 802131a: no EUR figure is known, so the disabled coin is quoted with the USD
		// minimum Liddie published (MinimumHint::quote()), never a EUR figure converted at a guess.
		self::assertSame( 'Minimum 25.00 USD', CurrencyPicker::hint_text( $tiny ) );
		self::assertStringNotContainsString( 'EUR', (string) CurrencyPicker::hint_text( $tiny ) );
	}

	public function test_a_single_coin_below_its_minimum_in_a_eur_store_names_liddies_usd_figure(): void {
		self::accept( 'BTC' );
		self::publish_sandbox();
		Wp::$cart_total = 3.0;

		self::assertSame( sprintf( CustomerMessages::BELOW_MINIMUM_WITH_FIGURE, '25.00', 'USD' ), CurrencyPicker::nothing_payable_message() );
	}

	public function test_several_coins_below_in_a_eur_store_never_compare_usd_quotes_as_the_lowest_figure(): void {
		// Every coin is disabled by the band and quoted in USD only: the "lowest minimum" is
		// compared on order-currency figures alone, so the sentence names none.
		self::accept( 'LTC', 'BTC' );
		self::publish_sandbox();
		Wp::$cart_total = 1.0;

		self::assertSame( CustomerMessages::BELOW_MINIMUM_ANY_COIN, CurrencyPicker::nothing_payable_message() );
	}

	public function test_one_learned_refusal_disables_btc_at_22_eur_with_its_eur_figure(): void {
		self::accept( 'LTC', 'BTC', 'ETH' );
		self::publish_sandbox();
		// LTC refused at 4.50 EUR: 4.60 EUR = 5 USD.
		self::assertTrue( Minimums::remember_refusal( new PaymentCreationFailed( PaymentCreationFailed::BELOW_MINIMUM, 'x', null, '5', true, '4.6', 'EUR' ), 'LTC', 'EUR', '4.50' ) );

		$btc = self::hint_for( 'BTC', '22.00' );
		self::assertTrue( $btc->isDisabled() );
		self::assertSame( 'Minimum 23.00 EUR', CurrencyPicker::hint_text( $btc ) );
		$eth = self::hint_for( 'ETH', '8.41' );
		self::assertTrue( $eth->isDisabled() );
		self::assertSame( 'Minimum 9.20 EUR', CurrencyPicker::hint_text( $eth ) );
		self::assertSame( 'Minimum 4.60 EUR', CurrencyPicker::hint_text( self::hint_for( 'LTC', '4.50' ) ) );
		self::assertNull( CurrencyPicker::hint_text( self::hint_for( 'BTC', '30.00' ) ) );
	}

	public function test_a_coin_tile_never_breaks_the_minimum_figure_from_its_currency(): void {
		self::accept( 'LTC', 'BTC' );
		self::publish_sandbox();
		Minimums::remember_refusal( self::btc_refusal(), 'BTC', 'EUR', '22.00' );
		Wp::$cart_total = 22.0;

		ob_start();
		CurrencyPicker::render_classic( '' );
		$html = (string) ob_get_clean();

		self::assertStringContainsString( "Minimum 23.00\u{00A0}EUR", $html );
		self::assertStringNotContainsString( '23.00 EUR', $html, 'a plain space lets a narrow tile wrap "EUR" alone' );
	}

	public function test_the_single_coin_notice_keeps_its_figure_together(): void {
		self::accept( 'BTC' );
		self::publish_sandbox();
		Minimums::remember_refusal( self::btc_refusal(), 'BTC', 'EUR', '22.00' );
		Wp::$cart_total = 22.0;

		ob_start();
		CurrencyPicker::render_classic( '' );
		$html = (string) ob_get_clean();

		self::assertStringContainsString( "(minimum 23.00\u{00A0}EUR)", $html );
		self::assertStringNotContainsString( '23.00 EUR', $html );
	}

	public function test_the_classic_checkout_shows_the_test_mode_notice_only_in_the_sandbox(): void {
		self::accept( 'LTC', 'BTC' );
		self::publish_sandbox();
		Wp::$cart_total = 40.0;

		foreach ( array( 'sandbox' => true, 'staging' => true, 'production' => false ) as $environment => $shown ) {
			Wp::$options[ GatewayOptions::OPTION ]['environment'] = $environment;
			ob_start();
			CurrencyPicker::render_classic( '' );
			$html = (string) ob_get_clean();
			self::assertSame( $shown, str_contains( $html, '<p class="liddie-checkout__test-mode">' . Terms::TEST_MODE_NOTICE . '</p>' ), $environment );
			if ( $shown ) {
				// Above the coins, as in the PrestaShop and OpenCart modules.
				$notice = strpos( $html, 'liddie-checkout__test-mode' );
				$coins  = strpos( $html, '<fieldset class="liddie-currencies">' );
				self::assertIsInt( $notice );
				self::assertIsInt( $coins );
				self::assertLessThan( $coins, $notice, $environment );
			}
		}
	}

	public function test_several_coins_all_below_say_to_pay_with_crypto_and_one_coin_names_the_selected_method(): void {
		self::accept( 'LTC', 'BTC' );
		Wp::$options['woocommerce_currency'] = 'USD';
		self::publish_sandbox();
		Wp::$cart_total = 3.0;
		self::assertSame( sprintf( CustomerMessages::BELOW_MINIMUM_ANY_COIN_WITH_FIGURE, '5.00', 'USD' ), CurrencyPicker::nothing_payable_message() );

		self::accept( 'BTC' );
		self::assertSame( sprintf( CustomerMessages::BELOW_MINIMUM_WITH_FIGURE, '25.00', 'USD' ), CurrencyPicker::nothing_payable_message() );
	}

	public function test_a_usd_store_keeps_the_usd_figure_liddie_stated_over_a_lagging_list(): void {
		// Core 5ccd305: the cached list (20 USD) was read before Liddie refused 24 USD against a
		// 25 USD minimum. The refusal is the final word: the coin stays disabled at 24 USD, with
		// the figure Liddie stated, instead of being re-enabled by the older list.
		self::accept( 'LTC', 'BTC' );
		Wp::$options['woocommerce_currency'] = 'USD';
		self::publish( array( 'BTC' => 20, 'LTC' => 5 ) );
		self::assertFalse( self::hint_for( 'BTC', '24.00' )->isDisabled(), 'the lagging list proves 24 USD enough' );

		$refusal = new PaymentCreationFailed( PaymentCreationFailed::BELOW_MINIMUM, 'x', null, '25', true, '25', 'USD' );
		self::assertTrue( Minimums::remember_refusal( $refusal, 'BTC', 'USD', '24.00' ) );

		$btc = self::hint_for( 'BTC', '24.00' );
		self::assertTrue( $btc->isDisabled() );
		self::assertSame( 'Minimum 25.00 USD', CurrencyPicker::hint_text( $btc ) );
		self::assertFalse( self::hint_for( 'BTC', '25.00' )->isDisabled(), 'the stated figure is met' );
	}

	public function test_a_eur_figure_without_its_usd_minimum_keeps_only_the_refused_total(): void {
		// Core 5ccd305: a stated EUR figure with no USD anchor is not kept as a figure (it could
		// never be told out of date); the certain refusal still marks the refused total. Core
		// 0.3.1: that refused total is quoted with the figure its own refusal stated.
		self::accept( 'LTC', 'BTC' );
		self::publish_sandbox();
		$refusal = new PaymentCreationFailed( PaymentCreationFailed::BELOW_MINIMUM, 'x', null, null, true, '23', 'EUR' );
		self::assertTrue( Minimums::remember_refusal( $refusal, 'BTC', 'EUR', '22.00' ) );

		$btc = self::hint_for( 'BTC', '22.00' );
		self::assertTrue( $btc->isDisabled() );
		self::assertSame( 'Minimum 23.00 EUR', CurrencyPicker::hint_text( $btc ), 'the refusal is quoted with its own figure' );
		self::assertFalse( self::hint_for( 'BTC', '22.50' )->isDisabled(), 'a larger total: Liddie answers' );
	}

	public function test_a_minimum_liddie_stated_in_eur_is_exact(): void {
		self::accept( 'LTC', 'BTC' );
		self::publish_sandbox();
		Minimums::remember_refusal( self::btc_refusal(), 'BTC', 'EUR', '22.00' );

		self::assertTrue( self::hint_for( 'BTC', '22.99' )->isDisabled() );
		self::assertFalse( self::hint_for( 'BTC', '23.00' )->isDisabled() );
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
		self::accept( 'LTC', 'ETH' );
		self::publish_sandbox();
		Minimums::remember_refusal( $failure, null, 'EUR', '4.00' );
		self::assertNull( self::hint_for( 'ETH', '8.00' )->amount );
	}

	/** @return iterable<string, array{array<string, mixed>|\WP_Error}> */
	public static function lying_lists(): iterable {
		yield 'network error' => array( new \WP_Error( 'http_request_failed', 'timeout' ) );
		yield 'edge challenge' => array( array( 'response' => array( 'code' => 403 ), 'body' => '<html>challenge</html>' ) );
		yield 'not a list' => array( array( 'response' => array( 'code' => 200 ), 'body' => '{"ok":true,"data":{"currency":"BTC"}}' ) );
		yield 'absurd figure' => array( array( 'response' => array( 'code' => 200 ), 'body' => '{"ok":true,"data":[{"currency":"BTC","minAmountUsd":1e12}]}' ) );
	}

	/**
	 * @param array<string, mixed>|\WP_Error $answer
	 */
	#[DataProvider( 'lying_lists' )]
	public function test_a_list_that_cannot_be_trusted_never_disables_a_coin( array|\WP_Error $answer ): void {
		self::accept( 'LTC', 'BTC' );
		Wp::$options['woocommerce_currency'] = 'USD';
		Wp::$http_answers[]                  = $answer;

		self::assertFalse( self::hint_for( 'BTC', '1.00' )->isDisabled() );
		self::assertNull( CurrencyPicker::hint_text( self::hint_for( 'BTC', '1.00' ) ) );
		self::assertCount( 1, Wp::$http_requests, 'a failed read backs off instead of reading on every render' );
	}

	public function test_a_certain_refusal_without_a_figure_disables_the_coin_for_that_total(): void {
		self::accept( 'LTC', 'BTC' );
		self::publish_sandbox();
		self::assertFalse( self::hint_for( 'BTC', '22.00' )->isDisabled(), 'fresh list, EUR: 22 EUR is not provably below' );

		// Liddie refused 22.00 EUR in BTC as below the minimum, without stating a figure.
		$refused = new PaymentCreationFailed( PaymentCreationFailed::BELOW_MINIMUM, 'x', null, null, true );
		self::assertTrue( Minimums::remember_refusal( $refused, 'BTC', 'EUR', '22.00' ) );

		self::assertTrue( self::hint_for( 'BTC', '22.00' )->isDisabled(), 'the next checkout of that total disables the coin before the click' );
		self::assertTrue( self::hint_for( 'BTC', '21.50' )->isDisabled(), 'a smaller total is below too' );
		self::assertFalse( self::hint_for( 'BTC', '22.01' )->isDisabled(), 'a larger total may meet it: Liddie answers' );
		self::assertFalse( self::hint_for( 'LTC', '22.00' )->isDisabled(), 'only that coin' );
		Wp::$cart_total = 22.0;
		$btc             = array_values( array_filter( CurrencyPicker::choices(), static fn ( array $c ): bool => 'BTC' === $c['ticker'] ) )[0] ?? null;
		self::assertNotNull( $btc );
		self::assertTrue( $btc['hint']->isDisabled(), 'the checkout render uses the same core assessment' );
	}

	/** @return iterable<string, array{PaymentCreationFailed, string}> */
	public static function refusals_that_mark_nothing(): iterable {
		yield 'probably the minimum, not certainly' => array( new PaymentCreationFailed( PaymentCreationFailed::BELOW_MINIMUM, 'x', null, null, false ), '22.00' );
		yield 'another reason' => array( new PaymentCreationFailed( PaymentCreationFailed::TEMPORARY, 'x' ), '22.00' );
		yield 'unreadable total' => array( new PaymentCreationFailed( PaymentCreationFailed::BELOW_MINIMUM, 'x', null, null, true ), Minimums::UNKNOWN_TOTAL );
		yield 'exponent total' => array( new PaymentCreationFailed( PaymentCreationFailed::BELOW_MINIMUM, 'x', null, null, true ), '2.2e1' );
		yield 'absurd total' => array( new PaymentCreationFailed( PaymentCreationFailed::BELOW_MINIMUM, 'x', null, null, true ), '99999999999' );
	}

	#[DataProvider( 'refusals_that_mark_nothing' )]
	public function test_a_refusal_that_proves_nothing_disables_nothing( PaymentCreationFailed $failure, string $total ): void {
		self::accept( 'LTC', 'BTC' );
		self::publish_sandbox();

		self::assertFalse( Minimums::remember_refusal( $failure, 'BTC', 'EUR', $total ) );
		self::assertFalse( self::hint_for( 'BTC', '22.00' )->isDisabled() );
		self::assertFalse( self::hint_for( 'BTC', '16.00' )->isDisabled(), 'above what the EUR band proves below' );
	}

	/** @return iterable<string, array{mixed, string}> */
	public static function raw_totals(): iterable {
		yield 'string' => array( '22.00', '22' );
		yield 'string with cents' => array( ' 22.50 ', '22.5' );
		yield 'float' => array( 22.5, '22.5' );
		yield 'float sum' => array( 0.1 + 0.2, '0.3' );
		yield 'float sum one ulp under a whole' => array( 22.999999999999996, '23' );
		yield 'float sum one ulp over' => array( 23.000000000000004, '23' );
		yield 'float cents' => array( 0.07 + 22.92, '22.99' );
		yield 'tiny float' => array( 1.5E-7, '0' );
		yield 'string keeps every decimal' => array( '22.999999999999996', '22.999999999999996' );
		yield 'int' => array( 40, '40' );
		yield 'negative' => array( -1.0, Minimums::UNKNOWN_TOTAL );
		yield 'exponent string' => array( '1e3', Minimums::UNKNOWN_TOTAL );
		yield 'comma decimal' => array( '12,50', Minimums::UNKNOWN_TOTAL );
		yield 'not a number' => array( NAN, Minimums::UNKNOWN_TOTAL );
		yield 'infinite' => array( INF, Minimums::UNKNOWN_TOTAL );
		yield 'null' => array( null, Minimums::UNKNOWN_TOTAL );
		yield 'array' => array( array( '22.00' ), Minimums::UNKNOWN_TOTAL );
		yield 'empty' => array( '', Minimums::UNKNOWN_TOTAL );
	}

	#[DataProvider( 'raw_totals' )]
	public function test_a_total_is_read_exactly_or_not_at_all( mixed $raw, string $expected ): void {
		self::assertSame( $expected, Minimums::exact_total( $raw, 'EUR' ) );
	}

	public function test_a_float_total_is_rounded_to_the_store_price_decimals_never_below_the_currency_minor_units(): void {
		// The float WooCommerce returns for 23.00 after a sum: read as 22.99 it was one cent
		// low and disabled a coin whose minimum the total meets.
		self::assertSame( 2299, \LiddieWooCommerce\Vendor\Liddie\PluginCore\Support\Decimal::toUnits( '22.999999999999996', 2, false ), 'the bug: the raw float truncates to 22.99' );
		self::assertSame( '23', Minimums::exact_total( 22.999999999999996, 'EUR' ) );
		Wp::$options['woocommerce_price_num_decimals'] = 3;
		self::assertSame( '22.995', Minimums::exact_total( 22.995, 'EUR' ), 'a store with three price decimals keeps the third' );
		self::assertSame( 3, Minimums::total_decimals( 'EUR' ) );
		Wp::$options['woocommerce_price_num_decimals'] = 0;
		self::assertSame( '22.5', Minimums::exact_total( 22.5, 'EUR' ), 'never fewer decimals than the currency has (EUR: 2)' );
		Wp::$options['woocommerce_price_num_decimals'] = 40;
		self::assertSame( 8, Minimums::total_decimals( 'EUR' ), 'an absurd setting is capped' );
	}

	public function test_a_float_cart_total_one_ulp_under_the_minimum_keeps_the_coin_selectable(): void {
		self::accept( 'LTC', 'BTC' );
		Wp::$options['woocommerce_currency'] = 'USD';
		self::publish_sandbox();
		Wp::$cart_total = 22.999999999999996 + 2.0; // 25 USD as WooCommerce's float sum returns it.

		self::assertSame( '25', CurrencyPicker::current_total()[0] );
		foreach ( CurrencyPicker::choices() as $choice ) {
			self::assertFalse( $choice['hint']->isDisabled(), $choice['ticker'] . ' meets its 25 USD minimum' );
		}
	}

	public function test_an_unreadable_cart_total_disables_no_coin(): void {
		self::accept( 'LTC', 'BTC' );
		Wp::$options['woocommerce_currency'] = 'USD';
		self::publish_sandbox();

		Wp::$cart_total = 'not a number';
		foreach ( CurrencyPicker::choices() as $choice ) {
			self::assertFalse( $choice['hint']->isDisabled(), $choice['ticker'] );
		}
		self::assertNull( CurrencyPicker::nothing_payable_message() );
		Wp::$cart_total = 3.0;
		self::assertSame( 'USD', CurrencyPicker::current_total()[1] );
		self::assertSame( '3', CurrencyPicker::current_total()[0] );
		self::assertNotNull( CurrencyPicker::nothing_payable_message(), '3 USD is below every published minimum' );
	}

	public function test_the_blocks_script_gets_minor_unit_thresholds_and_no_usd_figure_in_a_eur_store(): void {
		self::accept( 'LTC', 'BTC' );
		self::publish_sandbox();

		$choices = CurrencyPicker::script_choices();
		self::assertSame( 'BTC', $choices[1]['ticker'] );
		self::assertSame( 'BTC (Bitcoin)', $choices[1]['label'] );
		self::assertStringEndsWith( 'lib/liddie-core/assets/coins/btc.svg', $choices[1]['icon'] );
		self::assertSame(
			array(
				'amount'     => null,
				'currency'   => 'EUR',
				'decimals'   => 2,
				'belowUnits' => 1563,
				'hintUnits'  => null,
			),
			$choices[1]['minimum']
		);
		self::assertNull( $choices[1]['assessed']['totalUnits'], 'no cart: no total assessed' );
		self::assertFalse( $choices[1]['assessed']['disabled'] );
	}

	public function test_the_blocks_script_gets_the_core_assessment_of_a_refused_total(): void {
		// Liddie refused 22.00 EUR in BTC without a figure: the thresholds alone (belowUnits 1563)
		// keep BTC selectable at 22.00 EUR, the classic checkout disables it.
		self::accept( 'LTC', 'BTC' );
		self::publish_sandbox();
		Minimums::remember_refusal( new PaymentCreationFailed( PaymentCreationFailed::BELOW_MINIMUM, 'x', null, null, true ), 'BTC', 'EUR', '22.00' );
		Wp::$cart_total = 22.0;

		$choices = CurrencyPicker::script_choices();
		self::assertSame( 'BTC', $choices[1]['ticker'] );
		self::assertSame( 1563, $choices[1]['minimum']['belowUnits'], 'the thresholds do not know the refused total' );
		self::assertSame(
			array(
				'totalUnits' => 2200,
				'status'     => 'below',
				'disabled'   => true,
				'amount'     => null,
			),
			$choices[1]['assessed']
		);
		self::assertSame( array( 'totalUnits' => 2200, 'status' => 'met', 'disabled' => false, 'amount' => null ), $choices[0]['assessed'] );
	}

	public function test_return_page_tells_awaiting_partial_and_confirming_apart(): void {
		self::assertSame( ReturnPage::AWAITING, ReturnPage::stage_of( 'WAITING' ) );
		self::assertSame( ReturnPage::AWAITING, ReturnPage::stage_of( 'AWAITING_CURRENCY' ) );
		self::assertSame( ReturnPage::PARTIAL, ReturnPage::stage_of( 'PARTIALLY_PAID' ) );
		self::assertSame( ReturnPage::CONFIRMING, ReturnPage::stage_of( 'CONFIRMING' ) );
		self::assertSame( ReturnPage::CONFIRMING, ReturnPage::stage_of( 'SWEEPING' ) );
		self::assertSame( ReturnPage::CHECKING, ReturnPage::stage_of( '' ) );
		self::assertSame( ReturnPage::CHECKING, ReturnPage::stage_of( '<script>' ) );
		self::assertSame( CustomerMessages::STATUS_AWAITING_PAYMENT, ReturnPage::processing_text( ReturnPage::AWAITING, true ) );
		self::assertSame( CustomerMessages::STATUS_PARTIALLY_PAID, ReturnPage::processing_text( ReturnPage::PARTIAL, false ) );
		self::assertStringContainsString( 'being confirmed', ReturnPage::processing_text( ReturnPage::CONFIRMING, true ) );
	}

	public function test_last_confirmed_figures_never_tell_the_payer_to_send_more_to_an_ended_payment(): void {
		$snapshot = new PaymentSnapshot( str_repeat( 'a', 24 ), CustomerStatus::PartiallyPaid, '0.5', '0.2', 'USDT_TRC20', 1 );
		self::assertSame(
			array( array( 'Requested', '0.5 USDT' ), array( 'Received', '0.2 USDT' ), array( 'Remaining', '0.3 USDT' ) ),
			ReturnPage::last_confirmed_figures( $snapshot, CustomerStatus::Processing ),
			'an open payment: the rest may still be sent'
		);
		foreach ( array( CustomerStatus::Underpaid, CustomerStatus::UnderReview, CustomerStatus::Expired, CustomerStatus::Cancelled ) as $status ) {
			self::assertSame(
				array( array( 'Requested', '0.5 USDT' ), array( 'Received', '0.2 USDT' ) ),
				ReturnPage::last_confirmed_figures( $snapshot, $status ),
				$status->name
			);
		}
		self::assertSame( array(), ReturnPage::last_confirmed_figures( null, CustomerStatus::Underpaid ), 'nothing stored: no figures, never a guess' );
		$unknown = new PaymentSnapshot( str_repeat( 'b', 24 ), CustomerStatus::PartiallyPaid, '0.5', null, 'LTC', 1 );
		self::assertSame( array( array( 'Requested', '0.5 LTC' ) ), ReturnPage::last_confirmed_figures( $unknown, CustomerStatus::Processing ), 'an unknown Received is left out, and so is a Remaining built on it' );
		$nothing = new PaymentSnapshot( str_repeat( 'c', 24 ), CustomerStatus::AwaitingPayment, '0.5', '0', 'LTC', 1 );
		self::assertSame( array( array( 'Requested', '0.5 LTC' ), array( 'Received', '0 LTC' ) ), ReturnPage::last_confirmed_figures( $nothing, CustomerStatus::Processing ), 'nothing received: no Remaining equal to the total' );
	}

	public function test_return_page_names_what_is_still_due_on_a_partial_payment(): void {
		$figures = ReturnPage::partial_figures(
			array(
				'received' => '0.28767097',
				'invoiced' => '0.57534194',
				'due'      => '0.28767100',
				'unit'     => 'USDT_POLYGON',
			)
		);
		self::assertSame( array( array( 'Received', '0.28767097 USDT' ), array( 'Remaining', '0.28767100 USDT' ) ), $figures );

		$html = ReturnPage::render( CustomerMessages::STATUS_PARTIALLY_PAID, $figures, 'http://127.0.0.1/checkout/order-pay/9/?pay_for_order=true&key=wc_order_x', 'Return to the payment page' );
		self::assertStringStartsWith( '<span class="liddie-return"><span class="liddie-return__message">' . CustomerMessages::STATUS_PARTIALLY_PAID . '</span>', $html );
		self::assertStringContainsString( "<span class=\"liddie-return__label\">Received</span><span class=\"liddie-return__value\">0.28767097\u{00A0}USDT</span>", $html );
		self::assertStringContainsString( "<span class=\"liddie-return__label\">Remaining</span><span class=\"liddie-return__value\">0.28767100\u{00A0}USDT</span>", $html );
		self::assertStringContainsString( '<a class="button wp-element-button liddie-return__pay" href="http://127.0.0.1/checkout/order-pay/9/', $html );
		self::assertStringNotContainsString( '<p', $html, 'WooCommerce prints it inside a paragraph' );
		self::assertStringNotContainsString( '<div', $html );
		self::assertStringNotContainsString( '<dl', $html );
	}

	public function test_return_page_markup_escapes_and_drops_an_empty_action(): void {
		$html = ReturnPage::render( '<b>x</b>', array( array( 'Received', '<i>1</i> LTC' ) ), '', 'Pay' );
		self::assertStringNotContainsString( '<b>', $html );
		self::assertStringNotContainsString( '<i>', $html );
		self::assertStringNotContainsString( '<a ', $html );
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
		self::assertSame( '0.00', OrderPanel::fiat_share( '0', '1', '42.00' ), 'nothing received is worth nothing' );
		self::assertSame( '0.05', OrderPanel::fiat_share( '1', '1000', '50.00' ), 'leading zeros of the cents are kept' );
		self::assertSame( '42.00', OrderPanel::fiat_share( '1', '1', '42' ), 'a whole total gets its cents' );
	}

	public function test_return_page_heading_says_what_happened_to_the_payment(): void {
		// The status words of the core term table, one per state.
		self::assertSame( Terms::STATUS_EXPIRED, ReturnPage::title_for( CustomerStatus::Expired, ReturnPage::CHECKING ) );
		self::assertSame( Terms::STATUS_CANCELLED, ReturnPage::title_for( CustomerStatus::Cancelled, ReturnPage::CHECKING ) );
		self::assertSame( Terms::STATUS_PARTIALLY_PAID, ReturnPage::title_for( CustomerStatus::Processing, ReturnPage::PARTIAL ) );
		self::assertSame( Terms::STATUS_AWAITING_PAYMENT, ReturnPage::title_for( CustomerStatus::Processing, ReturnPage::AWAITING ) );
		self::assertSame( Terms::STATUS_CONFIRMING, ReturnPage::title_for( CustomerStatus::Processing, ReturnPage::CONFIRMING ) );
		self::assertSame( Terms::STATUS_UNDER_REVIEW, ReturnPage::title_for( CustomerStatus::UnderReview, ReturnPage::CHECKING ) );
		self::assertNull( ReturnPage::title_for( CustomerStatus::Paid, ReturnPage::CHECKING ), 'a paid order keeps "Order received"' );
	}

	public function test_return_page_reloads_until_the_payment_arrives_and_at_most_the_cap(): void {
		self::assertTrue( ReturnPage::should_refresh( ReturnPage::AWAITING, 0 ), 'the awaiting sentence promises the page updates when the payment arrives' );
		self::assertFalse( ReturnPage::should_refresh( ReturnPage::AWAITING, ReturnPage::MAX_REFRESHES ) );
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
			self::assertSame( Terms::displayName( $ticker ), Currencies::label( $ticker ) );
			self::assertFileExists( dirname( __DIR__, 2 ) . '/' . Currencies::icon_path( $ticker ), $ticker );
		}
		self::assertSame( 'USDT (Tron)', Currencies::label( 'USDT_TRC20' ) );
		self::assertNull( Currencies::icon_path( 'FAKECOIN' ) );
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
