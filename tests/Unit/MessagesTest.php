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
	public function test_creation_failure_text_matches_the_core( string $reason ): void {
		$failure = new PaymentCreationFailed( $reason, 'internal detail that must never reach the payer' );
		self::assertSame( CustomerMessages::forCreationFailure( $failure ), Messages::for_creation_failure( $failure ) );
	}

	public function test_below_minimum_names_the_minimum_for_a_usd_order(): void {
		$failure = new PaymentCreationFailed( PaymentCreationFailed::BELOW_MINIMUM, 'x', null, '24.5' );
		self::assertSame( sprintf( CustomerMessages::BELOW_MINIMUM_WITH_FIGURE, '24.50', 'USD' ), Messages::for_creation_failure( $failure, 'USD' ) );
	}

	public function test_below_minimum_names_the_eur_minimum_liddie_stated(): void {
		// The sandbox answer for 4.50 EUR in Litecoin: minimumAmount 4.6 EUR, minimumUsd 5.
		$failure = new PaymentCreationFailed( PaymentCreationFailed::BELOW_MINIMUM, 'x', null, '5', true, '4.6', 'EUR' );
		$text    = Messages::for_creation_failure( $failure, 'EUR' );
		self::assertSame( sprintf( CustomerMessages::BELOW_MINIMUM_WITH_FIGURE, '4.60', 'EUR' ), $text );
		self::assertStringContainsString( '(minimum 4.60 EUR)', $text );
		self::assertStringNotContainsString( 'USD', $text );
	}

	public function test_below_minimum_never_names_a_usd_figure_on_a_eur_order(): void {
		$failure = new PaymentCreationFailed( PaymentCreationFailed::BELOW_MINIMUM, 'x', null, '25' );
		self::assertSame( CustomerMessages::BELOW_MINIMUM, Messages::for_creation_failure( $failure, 'EUR' ) );
	}

	public function test_a_possibly_below_minimum_refusal_says_may_be(): void {
		$with    = new PaymentCreationFailed( PaymentCreationFailed::BELOW_MINIMUM, 'x', null, '25', false );
		$without = new PaymentCreationFailed( PaymentCreationFailed::BELOW_MINIMUM, 'x', null, null, false );
		self::assertSame( sprintf( CustomerMessages::POSSIBLY_BELOW_MINIMUM_WITH_AMOUNT, '25.00' ), Messages::for_creation_failure( $with, 'USD' ) );
		self::assertSame( CustomerMessages::POSSIBLY_BELOW_MINIMUM, Messages::for_creation_failure( $with, 'EUR' ) );
		self::assertSame( CustomerMessages::POSSIBLY_BELOW_MINIMUM, Messages::for_creation_failure( $without ) );
	}

	public function test_below_minimum_with_an_attacker_shaped_minimum_falls_back_to_the_plain_text(): void {
		foreach ( array( '<script>', '1e9', '-5', '25,00', '', '12345678901' ) as $lie ) {
			$failure = new PaymentCreationFailed( PaymentCreationFailed::BELOW_MINIMUM, 'x', null, $lie );
			self::assertSame( CustomerMessages::BELOW_MINIMUM, Messages::for_creation_failure( $failure ), $lie );
			$stated = new PaymentCreationFailed( PaymentCreationFailed::BELOW_MINIMUM, 'x', null, null, true, $lie, 'EUR' );
			self::assertSame( CustomerMessages::BELOW_MINIMUM, Messages::for_creation_failure( $stated, 'EUR' ), $lie );
		}
		$odd_currency = new PaymentCreationFailed( PaymentCreationFailed::BELOW_MINIMUM, 'x', null, null, true, '4.6', '<b>' );
		self::assertSame( CustomerMessages::BELOW_MINIMUM, Messages::for_creation_failure( $odd_currency ) );
	}

	public function test_customer_messages_never_leak_the_exception_message(): void {
		$failure = new PaymentCreationFailed( PaymentCreationFailed::TEMPORARY, 'HTTP 503 from upstream lid_test_secret' );
		self::assertStringNotContainsString( 'lid_test', Messages::for_creation_failure( $failure ) );
		self::assertStringNotContainsString( '503', Messages::for_creation_failure( $failure ) );
	}

	public function test_status_text_matches_the_core(): void {
		foreach ( CustomerStatus::cases() as $status ) {
			self::assertSame( CustomerMessages::forStatus( $status ), Messages::for_status( $status ), $status->name );
		}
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

	public function test_term_helpers_say_exactly_what_the_core_term_table_says(): void {
		self::assertSame( Terms::PAYMENT_METHOD_TITLE, Messages::method_title() );
		self::assertSame( Terms::PAYMENT_METHOD_DESCRIPTION, Messages::method_description() );
		self::assertSame( Terms::PAYMENT_METHOD_NAME, Messages::method_name() );
		self::assertSame( Terms::CHOOSE_COIN, Messages::choose_coin() );
		self::assertSame( Terms::COIN_UNAVAILABLE, Messages::coin_unavailable() );
		foreach ( CustomerStatus::cases() as $status ) {
			self::assertSame( Terms::statusLabel( $status ), Messages::status_label( $status ), $status->name );
		}
		self::assertSame( Terms::shopperMessages()['belowMinimum'], Messages::below_minimum( null ) );
		self::assertSame( sprintf( Terms::shopperMessages()['belowMinimumWithFigure'], '23.00', 'EUR' ), Messages::below_minimum( array( '23.00', 'EUR' ) ) );
	}

	/**
	 * The plugin's source files (PHP and the blocks script) that render text.
	 *
	 * @return list<string>
	 */
	private static function source_files(): array {
		$root  = dirname( __DIR__, 2 );
		$files = array( $root . '/assets/js/blocks.js', $root . '/assets/js/admin.js' );
		$it    = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . '/src', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $file ) {
			if ( $file instanceof \SplFileInfo && 'php' === $file->getExtension() ) {
				$files[] = $file->getPathname();
			}
		}
		return $files;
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
			'Payment not found',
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
		);
		foreach ( self::source_files() as $file ) {
			$source = (string) file_get_contents( $file );
			foreach ( $banned as $variant ) {
				self::assertStringNotContainsString( $variant, $source, basename( $file ) . ' still says ' . $variant );
			}
		}
	}

	public function test_every_term_msgid_in_the_source_is_the_term_table_string(): void {
		$terms = array( Terms::PAYMENT_METHOD_TITLE, Terms::CHOOSE_COIN, Terms::MINIMUM_LINE, Terms::COIN_UNAVAILABLE, CustomerMessages::BELOW_MINIMUM, CustomerMessages::BELOW_MINIMUM_WITH_FIGURE );
		$js    = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/js/blocks.js' );
		foreach ( $terms as $term ) {
			self::assertStringContainsString( "__( '" . $term . "', 'liddie-for-woocommerce' )", $js, $term );
		}
	}
}
