<?php
/**
 * The plugin's translated strings say exactly what the core says.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Tests\Unit;

use Liddie\WooCommerce\I18n\Messages;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain\CustomerStatus;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain\Environment;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\I18n\CustomerMessages;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\I18n\PayerContext;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\I18n\Terms;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\ConnectionStatus;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\ConnectionTester;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\PaymentCreationFailed;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MessagesTest extends TestCase {

	/** @return iterable<string, array{string}> */
	public static function reasons(): iterable {
		foreach ( array( 'not_configured', 'configuration', 'order_not_found', 'order_not_payable', 'unsupported_currency', 'invalid_amount', 'below_minimum', 'order_changed', 'temporary', 'rejected', 'something_new' ) as $reason ) {
			yield $reason => array( $reason );
		}
	}

	#[DataProvider( 'reasons' )]
	public function test_creation_failure_text_matches_the_core_with_and_without_a_coin( string $reason ): void {
		$failure = new PaymentCreationFailed( $reason, 'internal detail that must never reach the payer' );
		self::assertSame( CustomerMessages::forRefusal( $failure, PayerContext::Order, 'LTC' ), Messages::for_creation_failure( $failure, 'LTC' ) );
		self::assertSame( CustomerMessages::forRefusal( $failure, PayerContext::Order, null ), Messages::for_creation_failure( $failure, null ) );
	}

	public function test_a_payer_who_picks_the_coin_on_liddie_reads_to_pay_with_crypto(): void {
		$failure = new PaymentCreationFailed( PaymentCreationFailed::BELOW_MINIMUM, 'x', null, '5', true, '4.6', 'EUR' );
		self::assertSame( sprintf( CustomerMessages::BELOW_MINIMUM_ANY_COIN_WITH_FIGURE, '4.60', 'EUR' ), Messages::for_creation_failure( $failure, null, 'EUR' ) );
		self::assertStringNotContainsString( 'selected payment method', Messages::for_creation_failure( $failure, null, 'EUR' ) );
		$uncertain = new PaymentCreationFailed( PaymentCreationFailed::BELOW_MINIMUM, 'x', null, '25', false );
		self::assertSame( CustomerMessages::POSSIBLY_BELOW_MINIMUM_ANY_COIN, Messages::for_creation_failure( $uncertain, null, 'USD' ) );
	}

	/** @return iterable<string, array{string|null, bool, bool}> */
	public static function below_minimum_variants(): iterable {
		foreach ( array( 'BTC', null ) as $ticker ) {
			foreach ( array( true, false ) as $certain ) {
				foreach ( array( true, false ) as $with_figure ) {
					yield ( $ticker ?? 'any coin' ) . ( $certain ? ' certain' : ' possibly' ) . ( $with_figure ? ' with figure' : '' ) => array( $ticker, $certain, $with_figure );
				}
			}
		}
	}

	#[DataProvider( 'below_minimum_variants' )]
	public function test_every_below_minimum_sentence_is_the_core_sentence( ?string $ticker, bool $certain, bool $with_figure ): void {
		$expected = CustomerMessages::belowMinimum( $ticker, $certain, $with_figure, PayerContext::Order );
		$expected = $certain && $with_figure ? sprintf( $expected, '23.00', 'EUR' ) : $expected;
		self::assertSame( $expected, Messages::below_minimum( $ticker, $certain, $with_figure ? array( '23.00', 'EUR' ) : null ) );
	}

	public function test_below_minimum_names_the_minimum_for_a_usd_order(): void {
		$failure = new PaymentCreationFailed( PaymentCreationFailed::BELOW_MINIMUM, 'x', null, '24.5' );
		self::assertSame( sprintf( CustomerMessages::BELOW_MINIMUM_WITH_FIGURE, '24.50', 'USD' ), Messages::for_creation_failure( $failure, 'BTC', 'USD' ) );
	}

	public function test_below_minimum_names_the_eur_minimum_liddie_stated(): void {
		// The sandbox answer for 4.50 EUR in Litecoin: minimumAmount 4.6 EUR, minimumUsd 5.
		$failure = new PaymentCreationFailed( PaymentCreationFailed::BELOW_MINIMUM, 'x', null, '5', true, '4.6', 'EUR' );
		$text    = Messages::for_creation_failure( $failure, 'LTC', 'EUR' );
		self::assertSame( sprintf( CustomerMessages::BELOW_MINIMUM_WITH_FIGURE, '4.60', 'EUR' ), $text );
		self::assertStringContainsString( '(minimum 4.60 EUR)', $text );
		self::assertStringNotContainsString( 'USD', $text );
	}

	public function test_below_minimum_never_names_a_usd_figure_on_a_eur_order(): void {
		$failure = new PaymentCreationFailed( PaymentCreationFailed::BELOW_MINIMUM, 'x', null, '25' );
		self::assertSame( CustomerMessages::BELOW_MINIMUM, Messages::for_creation_failure( $failure, 'BTC', 'EUR' ) );
	}

	public function test_a_refusal_without_a_eur_figure_is_quoted_with_the_core_quote(): void {
		// Core 802131a: the refusal stated only a USD minimum; the core quote for the refused
		// coin is Liddie's own USD figure, never a converted EUR one.
		$failure = new PaymentCreationFailed( PaymentCreationFailed::BELOW_MINIMUM, 'x', null, '25' );
		$quote   = array(
			'amount'   => '25',
			'currency' => 'USD',
		);
		self::assertSame( sprintf( CustomerMessages::BELOW_MINIMUM_WITH_FIGURE, '25.00', 'USD' ), Messages::for_creation_failure( $failure, 'BTC', 'EUR', $quote ) );
		self::assertSame( array( '25.00', 'USD' ), Messages::refusal_figure( $failure, 'EUR', $quote ) );
	}

	public function test_a_refusal_figure_stated_in_the_order_currency_wins_over_the_quote(): void {
		$failure = new PaymentCreationFailed( PaymentCreationFailed::BELOW_MINIMUM, 'x', null, '5', true, '4.6', 'EUR' );
		$quote   = array(
			'amount'   => '5',
			'currency' => 'USD',
		);
		self::assertSame( array( '4.60', 'EUR' ), Messages::refusal_figure( $failure, 'EUR', $quote ) );
	}

	public function test_an_uncertain_or_other_refusal_never_takes_the_quote(): void {
		$quote = array(
			'amount'   => '25',
			'currency' => 'USD',
		);
		self::assertNull( Messages::refusal_figure( new PaymentCreationFailed( PaymentCreationFailed::BELOW_MINIMUM, 'x', null, '25', false ), 'EUR', $quote ) );
		self::assertNull( Messages::refusal_figure( new PaymentCreationFailed( PaymentCreationFailed::TEMPORARY, 'x' ), 'EUR', $quote ) );
		self::assertSame( CustomerMessages::POSSIBLY_BELOW_MINIMUM, Messages::for_creation_failure( new PaymentCreationFailed( PaymentCreationFailed::BELOW_MINIMUM, 'x', null, '25', false ), 'BTC', 'EUR', $quote ) );
	}

	public function test_an_attacker_shaped_quote_is_never_shown(): void {
		self::assertNull( Messages::quote_figure( null ) );
		self::assertNull( Messages::quote_figure( array( 'amount' => '1e9', 'currency' => 'USD' ) ) );
		self::assertNull( Messages::quote_figure( array( 'amount' => '1234567890', 'currency' => 'USD' ) ) );
		self::assertNull( Messages::quote_figure( array( 'amount' => '25', 'currency' => 'usd<b>' ) ) );
		self::assertSame( array( '25.00', 'USD' ), Messages::quote_figure( array( 'amount' => '25', 'currency' => 'USD' ) ) );
	}

	public function test_a_possibly_below_minimum_refusal_says_may_be_and_never_quotes_a_figure(): void {
		// Core 5ccd305: an uncertain refusal never quotes a figure, not even a USD one in a USD store.
		$with    = new PaymentCreationFailed( PaymentCreationFailed::BELOW_MINIMUM, 'x', null, '25', false );
		$without = new PaymentCreationFailed( PaymentCreationFailed::BELOW_MINIMUM, 'x', null, null, false );
		self::assertSame( CustomerMessages::POSSIBLY_BELOW_MINIMUM, Messages::for_creation_failure( $with, 'BTC', 'USD' ) );
		self::assertSame( CustomerMessages::POSSIBLY_BELOW_MINIMUM, Messages::for_creation_failure( $with, 'BTC', 'EUR' ) );
		self::assertSame( CustomerMessages::POSSIBLY_BELOW_MINIMUM, Messages::for_creation_failure( $without, 'BTC' ) );
		self::assertStringNotContainsString( 'USD', Messages::for_creation_failure( $with, 'BTC', 'USD' ) );
	}

	public function test_below_minimum_with_an_attacker_shaped_minimum_falls_back_to_the_plain_text(): void {
		foreach ( array( '<script>', '1e9', '-5', '25,00', '', '12345678901' ) as $lie ) {
			$failure = new PaymentCreationFailed( PaymentCreationFailed::BELOW_MINIMUM, 'x', null, $lie );
			self::assertSame( CustomerMessages::BELOW_MINIMUM, Messages::for_creation_failure( $failure, 'BTC' ), $lie );
			$stated = new PaymentCreationFailed( PaymentCreationFailed::BELOW_MINIMUM, 'x', null, null, true, $lie, 'EUR' );
			self::assertSame( CustomerMessages::BELOW_MINIMUM, Messages::for_creation_failure( $stated, 'BTC', 'EUR' ), $lie );
		}
		$odd_currency = new PaymentCreationFailed( PaymentCreationFailed::BELOW_MINIMUM, 'x', null, null, true, '4.6', '<b>' );
		self::assertSame( CustomerMessages::BELOW_MINIMUM, Messages::for_creation_failure( $odd_currency, 'BTC' ) );
	}

	public function test_customer_messages_never_leak_the_exception_message(): void {
		$failure = new PaymentCreationFailed( PaymentCreationFailed::TEMPORARY, 'HTTP 503 from upstream lid_test_secret' );
		self::assertStringNotContainsString( 'lid_test', Messages::for_creation_failure( $failure, 'BTC' ) );
		self::assertStringNotContainsString( '503', Messages::for_creation_failure( $failure, null ) );
	}

	public function test_status_text_matches_the_core(): void {
		foreach ( CustomerStatus::cases() as $status ) {
			self::assertSame( CustomerMessages::forStatus( $status ), Messages::for_status( $status ), $status->name );
			self::assertSame( CustomerMessages::forStatus( $status, PayerContext::Order, false, false, false ), Messages::for_status( $status, false ), $status->name . ' without a payment step' );
		}
	}

	public function test_a_page_without_a_payment_step_never_promises_one(): void {
		foreach ( CustomerStatus::cases() as $status ) {
			self::assertDoesNotMatchRegularExpression( '/pay the order again|return to the payment page/i', Messages::for_status( $status, false ), $status->name );
		}
		self::assertSame( Terms::shopperMessages()['expiredCheckAgain'], Messages::for_status( CustomerStatus::Expired, false ) );
	}

	public function test_connection_text_matches_the_core(): void {
		foreach ( Environment::cases() as $environment ) {
			foreach ( ConnectionStatus::cases() as $status ) {
				self::assertSame( ConnectionTester::detailFor( $status, $environment ), Messages::for_connection( $status, $environment ), $status->name );
			}
		}
	}

	/** @return iterable<string, array{string, string|null}> */
	public static function minimums(): iterable {
		yield 'integer' => array( '25', 'Minimum 25.00 EUR' );
		yield 'one decimal' => array( '24.5', 'Minimum 24.50 EUR' );
		yield 'never rounds down' => array( '24.991', 'Minimum 25.00 EUR' );
		yield 'carry' => array( '0.999', 'Minimum 1.00 EUR' );
		yield 'exponent' => array( '1e3', null );
		yield 'negative' => array( '-1', null );
		yield 'comma' => array( '1,5', null );
	}

	#[DataProvider( 'minimums' )]
	public function test_minimum_line_is_the_core_line( string $input, ?string $expected ): void {
		self::assertSame( $expected, Messages::minimum_line( $input, 'EUR' ) );
		self::assertSame( $expected, Terms::minimumLine( $input, 'EUR' ) );
	}

	/** @return iterable<string, array{string, string}> */
	public static function figures(): iterable {
		yield 'minimum line' => array( 'Minimum 23.00 EUR', "Minimum 23.00\u{00A0}EUR" );
		yield 'crypto with a fiat share' => array( '0.23983072 LTC (about 17.50 EUR)', "0.23983072\u{00A0}LTC (about 17.50\u{00A0}EUR)" );
		yield 'ticker with a network' => array( '0.5 USDT_POLYGON', "0.5\u{00A0}USDT_POLYGON" );
		yield 'sentence' => array( 'below the minimum (minimum 4.60 EUR). Choose', "below the minimum (minimum 4.60\u{00A0}EUR). Choose" );
		yield 'coin name' => array( 'USDT (BNB Smart Chain)', 'USDT (BNB Smart Chain)' );
		yield 'a count before a word' => array( '15 orders need review', '15 orders need review' );
	}

	#[DataProvider( 'figures' )]
	public function test_a_figure_stays_next_to_its_currency( string $text, string $expected ): void {
		self::assertSame( $expected, Messages::keep_figures_together( $text ) );
	}

	public function test_term_helpers_say_exactly_what_the_core_term_table_says(): void {
		self::assertSame( Terms::PAYMENT_METHOD_TITLE, Messages::method_title() );
		self::assertSame( Terms::PAYMENT_METHOD_DESCRIPTION, Messages::method_description() );
		self::assertSame( Terms::PAYMENT_METHOD_NAME, Messages::method_name() );
		self::assertSame( Terms::CHOOSE_COIN, Messages::choose_coin() );
		self::assertSame( Terms::COIN_UNAVAILABLE, Messages::coin_unavailable() );
		foreach ( CustomerStatus::cases() as $status ) {
			self::assertSame( Terms::statusLabel( $status ), Messages::status_label( $status ), $status->name );
		}
		self::assertSame( Terms::shopperMessages()['belowMinimum'], Messages::below_minimum( 'BTC' ) );
		self::assertSame( sprintf( Terms::shopperMessages()['belowMinimumWithFigure'], '23.00', 'EUR' ), Messages::below_minimum( 'BTC', true, array( '23.00', 'EUR' ) ) );
		self::assertSame( Terms::TEST_MODE_NOTICE, Messages::test_mode_notice() );
		self::assertSame( CustomerMessages::TEST_MODE, Messages::test_mode_notice() );
		self::assertSame( Terms::ACCEPTED_COINS, Messages::accepted_coins() );
		self::assertSame( Terms::REQUESTED, Messages::requested_label() );
		self::assertSame( Terms::STATUS_BELOW_MINIMUM, Messages::below_minimum_heading() );
		self::assertSame( Terms::RECEIVED, Messages::received_label() );
		self::assertSame( Terms::REMAINING, Messages::remaining_label() );
		self::assertSame( Terms::REVIEW_LABEL, Messages::review_label() );
		self::assertSame( Terms::COIN, Messages::coin() );
		self::assertSame( Terms::ENVIRONMENT, Messages::environment() );
		self::assertSame(
			array(
				'label'   => Terms::PAYMENT_LIFETIME_LABEL,
				'default' => Terms::PAYMENT_LIFETIME_DEFAULT,
				'help'    => Terms::PAYMENT_LIFETIME_HELP,
				'error'   => Terms::PAYMENT_LIFETIME_ERROR,
			),
			Messages::payment_lifetime()
		);
		self::assertSame( Terms::REVIEW_NOTICE, Messages::review_notice() );
		self::assertSame( Terms::LAST_CONFIRMED, Messages::last_confirmed() );
		self::assertSame( Terms::LAST_CONFIRMED_NOTICE, Messages::last_confirmed_notice() );
		self::assertSame( CustomerMessages::STATUS_LAST_CONFIRMED, Messages::last_confirmed_payer() );
		self::assertSame( Terms::FIGURE_NOT_CONFIRMED, Messages::figure_not_confirmed() );
		self::assertSame( Terms::shopperMessages()['lastConfirmed'], Messages::last_confirmed_payer() );
		self::assertSame(
			array(
				'sandbox'    => Terms::ENVIRONMENT_SANDBOX,
				'production' => Terms::ENVIRONMENT_PRODUCTION,
			),
			Messages::environment_labels()
		);
	}

	/**
	 * Every shipped file that says something to a payer or a merchant: the PHP and scripts,
	 * any template or XML (.tpl, .twig, .xml) under src and assets, the translation template,
	 * the plugin header, and the READMEs that become the store listing.
	 *
	 * @return list<string>
	 */
	private static function source_files(): array {
		$root  = dirname( __DIR__, 2 );
		$files = array(
			$root . '/liddie-for-woocommerce.php',
			$root . '/uninstall.php',
			$root . '/README.md',
			$root . '/readme.txt',
			$root . '/languages/liddie-for-woocommerce.pot',
		);
		foreach ( array( '/src', '/assets' ) as $dir ) {
			$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . $dir, \FilesystemIterator::SKIP_DOTS ) );
			foreach ( $it as $file ) {
				if ( $file instanceof \SplFileInfo && in_array( $file->getExtension(), array( 'php', 'js', 'tpl', 'twig', 'xml' ), true ) ) {
					$files[] = $file->getPathname();
				}
			}
		}
		foreach ( $files as $file ) {
			self::assertFileIsReadable( $file );
		}
		return $files;
	}

	public function test_the_term_scan_covers_the_scripts_the_readmes_and_the_translation_template(): void {
		$names = array_map( 'basename', self::source_files() );
		foreach ( array( 'blocks.js', 'admin.js', 'README.md', 'readme.txt', 'liddie-for-woocommerce.pot', 'CurrencyPicker.php', 'OrderPanel.php' ) as $expected ) {
			self::assertContains( $expected, $names );
		}
	}

	public function test_no_local_variant_of_a_term_is_left_in_the_source(): void {
		$banned = array(
			'Choose a cryptocurrency',
			'Choose the cryptocurrency',
			'Below the minimum',
			'below the minimum for crypto payments',
			'(lowest minimum',
			"'Liddie Crypto Payments'",
			'Payment expired',
			'Payment cancelled',
			'Payment under review',
			"__( 'Unknown'",
			'Confirming payment',
			'Waiting for the payment',
			'Confirming on the network',
			'Received, settling',
			"'Settled'",
			'(TRON)',
			'BNB Chain',
			"'Ether'",
			'We received part of your payment',
			'If you have not paid, return to the payment page',
			'liddie-currency__network',
			'assets/images/coins',
			'Accepted currencies',
			'With one currency',
			'Each currency has a minimum',
			'Outstanding',
			'Still to pay',
			'Needs review',
			'need review.',
		);
		foreach ( self::source_files() as $file ) {
			$source = (string) file_get_contents( $file );
			foreach ( $banned as $variant ) {
				self::assertStringNotContainsString( $variant, $source, basename( $file ) . ' still says ' . $variant );
			}
		}
	}

	public function test_every_term_msgid_in_the_source_is_the_term_table_string(): void {
		$terms = array( Terms::PAYMENT_METHOD_TITLE, Terms::CHOOSE_COIN, Terms::MINIMUM_LINE, Terms::COIN_UNAVAILABLE, Terms::TEST_MODE_NOTICE, CustomerMessages::BELOW_MINIMUM, CustomerMessages::BELOW_MINIMUM_WITH_FIGURE, CustomerMessages::BELOW_MINIMUM_ANY_COIN, CustomerMessages::BELOW_MINIMUM_ANY_COIN_WITH_FIGURE );
		$js    = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/js/blocks.js' );
		foreach ( $terms as $term ) {
			self::assertStringContainsString( "__( '" . $term . "', 'liddie-for-woocommerce' )", $js, $term );
		}
	}
}
