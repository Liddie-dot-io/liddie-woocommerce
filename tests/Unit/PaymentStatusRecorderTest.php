<?php
/**
 * The status recorder only trusts a well-formed read of the payment it asked for.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Tests\Unit;

use Liddie\WooCommerce\Http\PaymentStatusRecorder;
use PHPUnit\Framework\TestCase;

final class PaymentStatusRecorderTest extends TestCase {

	private const ID  = '65a1b2c3d4e5f60718293a4b';
	private const URL = 'https://api.liddie.io/api/v1/payments/' . self::ID;

	public function test_parses_a_bare_payment(): void {
		$body   = (string) json_encode( array( '_id' => self::ID, 'status' => 'PARTIALLY_PAID', 'amount' => 35.5, 'amountPaid' => 10, 'currency' => 'LTC' ) );
		$parsed = PaymentStatusRecorder::parse( 'GET', self::URL, 200, $body );
		self::assertSame(
			array( 'paymentId' => self::ID, 'status' => 'PARTIALLY_PAID', 'amount' => '35.5', 'amountPaid' => '10', 'currency' => 'LTC', 'fiatAmount' => null, 'fiatCurrency' => null ),
			$parsed
		);
	}

	public function test_keeps_what_liddie_invoiced_in_fiat_and_drops_a_lying_currency(): void {
		$body   = (string) json_encode( array( '_id' => self::ID, 'status' => 'FINISHED', 'fiatAmount' => 31, 'fiatCurrency' => 'eur' ) );
		$parsed = PaymentStatusRecorder::parse( 'GET', self::URL, 200, $body );
		self::assertNotNull( $parsed );
		self::assertSame( '31', $parsed['fiatAmount'] );
		self::assertSame( 'EUR', $parsed['fiatCurrency'] );

		$body   = (string) json_encode( array( '_id' => self::ID, 'status' => 'FINISHED', 'fiatAmount' => 'NaN', 'fiatCurrency' => '<b>EU' ) );
		$parsed = PaymentStatusRecorder::parse( 'GET', self::URL, 200, $body );
		self::assertNotNull( $parsed );
		self::assertNull( $parsed['fiatAmount'] );
		self::assertNull( $parsed['fiatCurrency'] );
	}

	public function test_prefers_the_exact_string_twin_and_accepts_the_envelope(): void {
		$body   = (string) json_encode( array( 'ok' => true, 'data' => array( 'status' => 'CONFIRMED', 'amount' => 0.1, 'amountExact' => '0.10000001' ) ) );
		$parsed = PaymentStatusRecorder::parse( 'GET', self::URL, 200, $body );
		self::assertNotNull( $parsed );
		self::assertSame( '0.10000001', $parsed['amount'] );
		self::assertNull( $parsed['amountPaid'] );
	}

	public function test_ignores_a_body_about_another_payment(): void {
		$body = (string) json_encode( array( '_id' => 'ffffffffffffffffffffffff', 'status' => 'FINISHED' ) );
		self::assertNull( PaymentStatusRecorder::parse( 'GET', self::URL, 200, $body ) );
	}

	public function test_ignores_non_reads_errors_and_other_paths(): void {
		$body = (string) json_encode( array( 'status' => 'FINISHED' ) );
		self::assertNull( PaymentStatusRecorder::parse( 'POST', self::URL, 200, $body ) );
		self::assertNull( PaymentStatusRecorder::parse( 'GET', self::URL, 403, $body ) );
		self::assertNull( PaymentStatusRecorder::parse( 'GET', self::URL . '/refunds', 200, $body ) );
		self::assertNull( PaymentStatusRecorder::parse( 'GET', 'https://api.liddie.io/api/v1/payments/not-an-id', 200, $body ) );
	}

	public function test_rejects_lying_shapes(): void {
		$lies = array(
			'<html>Just a moment...</html>',
			'null',
			(string) json_encode( array( 'status' => 'finished; drop' ) ),
			(string) json_encode( array( 'status' => array( 'FINISHED' ) ) ),
			(string) json_encode( array( 'status' => 1 ) ),
		);
		foreach ( $lies as $body ) {
			self::assertNull( PaymentStatusRecorder::parse( 'GET', self::URL, 200, $body ), $body );
		}
	}

	public function test_drops_inflated_or_malformed_amounts_and_currencies(): void {
		$body   = (string) json_encode( array( 'status' => 'FINISHED', 'amount' => -5, 'amountPaid' => '1e9', 'currency' => 'ltc<script>' ) );
		$parsed = PaymentStatusRecorder::parse( 'GET', self::URL, 200, $body );
		self::assertNotNull( $parsed );
		self::assertNull( $parsed['amount'] );
		self::assertNull( $parsed['amountPaid'] );
		self::assertNull( $parsed['currency'] );
	}
}
