<?php
/**
 * Remembers the last Liddie status read for an order's payment.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Http;

use LiddieWooCommerce\Vendor\Liddie\PluginCore\Port\Logger;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Support\Decimal;
use Liddie\WooCommerce\Store\OrderRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Observes the payment read-backs the core makes (GET /api/v1/payments/{id}, 200) and
 * stores the payment's Liddie status on the order it is attached to, for the order screen
 * ("Liddie status: Partially paid"). It is display information only: it never decides
 * anything about money, never attaches a payment, and only touches an order whose latest
 * attached payment is the one read (a repeat-deposit child is never attached, so it is
 * never recorded).
 */
final class PaymentStatusRecorder {

	/**
	 * Constructor.
	 *
	 * @param OrderRepository $orders Order access.
	 * @param Logger          $logger Logger (redacting).
	 */
	public function __construct(
		private readonly OrderRepository $orders,
		private readonly Logger $logger,
	) {
	}

	/**
	 * Transport observer.
	 *
	 * @param string $method HTTP method.
	 * @param string $url    Request URL.
	 * @param int    $status HTTP status.
	 * @param string $body   Response body.
	 */
	public function observe( string $method, string $url, int $status, string $body ): void {
		$parsed = self::parse( $method, $url, $status, $body );
		if ( null === $parsed ) {
			return;
		}
		try {
			$this->orders->record_liddie_status( $parsed['paymentId'], $parsed );
		} catch ( \Throwable $e ) {
			// Display data only: never let it break a webhook or a checkout, but leave a trace.
			$this->logger->log( 'warning', 'Could not record the Liddie payment status on the order', array( 'exception' => $e::class ) );
		}
	}

	/**
	 * Extracts the payment id and status from a successful payment read, or null.
	 *
	 * @param string $method HTTP method.
	 * @param string $url    Request URL.
	 * @param int    $status HTTP status.
	 * @param string $body   Response body.
	 * @return array{paymentId: string, status: string, amount: ?string, amountPaid: ?string, currency: ?string, fiatAmount: ?string, fiatCurrency: ?string}|null
	 */
	public static function parse( string $method, string $url, int $status, string $body ): ?array {
		if ( 'GET' !== $method || 200 !== $status ) {
			return null;
		}
		$path = wp_parse_url( $url, PHP_URL_PATH );
		if ( ! is_string( $path ) || 1 !== preg_match( '#^/api/v1/payments/([0-9a-fA-F]{24})$#D', $path, $match ) ) {
			return null;
		}
		$data = json_decode( $body, true );
		if ( ! is_array( $data ) ) {
			return null;
		}
		// Payment reads answer a bare object; accept the { ok, data } envelope too.
		if ( isset( $data['data'] ) && is_array( $data['data'] ) ) {
			$data = $data['data'];
		}
		$payment_status = $data['status'] ?? null;
		$id             = $data['_id'] ?? $data['paymentId'] ?? $match[1];
		if ( ! is_string( $payment_status ) || 1 !== preg_match( '/^[A-Z_]{2,32}$/D', $payment_status ) || ! is_string( $id ) || strtolower( $id ) !== strtolower( $match[1] ) ) {
			return null;
		}
		$currency      = $data['currency'] ?? null;
		$fiat_currency = $data['fiatCurrency'] ?? null;
		return array(
			'paymentId'    => $match[1],
			'status'       => $payment_status,
			'amount'       => Decimal::field( $data, 'amount' ),
			'amountPaid'   => Decimal::field( $data, 'amountPaid' ),
			'currency'     => is_string( $currency ) && 1 === preg_match( '/^[A-Z0-9_]{2,20}$/D', $currency ) ? $currency : null,
			// What Liddie invoiced in the order currency, shown next to the order total so a
			// mismatch (the reason an order is held for review) is visible on the order screen.
			'fiatAmount'   => Decimal::field( $data, 'fiatAmount' ),
			'fiatCurrency' => is_string( $fiat_currency ) && 1 === preg_match( '/^[A-Za-z]{3}$/D', $fiat_currency ) ? strtoupper( $fiat_currency ) : null,
		);
	}
}
