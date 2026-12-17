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

	/** @return iterable<string, array{string|null, string|null}> */
	public static function minimums(): iterable {
		yield 'integer' => array( '25', '25.00' );
		yield 'one decimal' => array( '24.5', '24.50' );
		yield 'exact cents' => array( '24.99', '24.99' );
		yield 'never rounds down' => array( '24.991', '25.00' );
		yield 'carry' => array( '0.999', '1.00' );
		yield 'trailing zeros are exact' => array( '3.1000', '3.10' );
		yield 'null' => array( null, null );
		yield 'exponent' => array( '1e3', null );
		yield 'negative' => array( '-1', null );
		yield 'comma' => array( '1,5', null );
	}

	#[DataProvider( 'minimums' )]
	public function test_format_minimum( ?string $input, ?string $expected ): void {
		self::assertSame( $expected, Messages::format_minimum( $input ) );
	}
}
