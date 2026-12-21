<?php
/**
 * A fake Liddie API behind the SDK transport port.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Tests\Integration;

use LiddieWooCommerce\Vendor\Liddie\Http\Transport;
use LiddieWooCommerce\Vendor\Liddie\Http\TransportException;

/**
 * Keeps payments in memory and answers like Liddie, or lies on purpose: each test can
 * override the next answer for a route (an edge challenge page, a dead network, a payment
 * read that disagrees with the webhook).
 */
final class RoutedTransport implements Transport {

	/** @var array<string, array<string, mixed>> Payments by id. */
	public array $payments = array();

	/** @var list<array{method: string, path: string, query: string, body: ?string}> */
	public array $requests = array();

	/** @var array<string, \Closure(string, ?string): (array{0: int, 1: string})> Overrides by "METHOD /path". */
	public array $overrides = array();

	/** @var array<string, string> Minimum order in USD per ticker (the sandbox list, read 2026-12-17). */
	public array $minimums = array(
		'LTC'        => '5',
		'USDT_TRC20' => '25',
	);

	/**
	 * Minimum order in EUR per ticker that min-orders?fiat=EUR states as minimumAmount (the
	 * answer since 2026-12-20). Empty: the list has the older shape, USD figures only.
	 *
	 * @var array<string, string>
	 */
	public array $eur_minimums = array();

	/**
	 * The coded refusal the sandbox answers below the minimum (recorded 2026-12-17 for
	 * 22.00 EUR in Bitcoin; the figures are those of USDT (TRON), which has the same minimum).
	 *
	 * @param array<string, mixed> $override Fields to replace, to model a lying answer.
	 * @return array{0: int, 1: string}
	 */
	public static function below_minimum( array $override = array() ): array {
		return self::json(
			400,
			array(
				'ok'    => false,
				'error' => array_merge(
					array(
						'code'            => 'AMOUNT_BELOW_MINIMUM',
						'message'         => 'Minimum amount for USDT (TRC-20) is 23.00 EUR',
						'currency'        => 'USDT_TRC20',
						'minimumAmount'   => 23,
						'minimumCurrency' => 'EUR',
						'minimumUsd'      => 25,
					),
					$override
				),
			)
		);
	}

	public function send( string $method, string $url, #[\SensitiveParameter] array $headers, ?string $body, float $timeout_seconds ): array {
		$path             = (string) parse_url( $url, PHP_URL_PATH );
		$query            = (string) parse_url( $url, PHP_URL_QUERY );
		$this->requests[] = array( 'method' => $method, 'path' => $path, 'query' => $query, 'body' => $body );
		$route            = $method . ' ' . $path;
		if ( isset( $this->overrides[ $route ] ) ) {
			return ( $this->overrides[ $route ] )( $path, $body );
		}
		if ( 'POST' === $method && '/api/v1/payments' === $path ) {
			return $this->create( (string) $body );
		}
		if ( 'POST' === $method && 1 === preg_match( '#^/api/v1/payments/([0-9a-f]{24})/cancel$#', $path, $m ) && isset( $this->payments[ $m[1] ] ) ) {
			$this->payments[ $m[1] ]['status'] = 'CANCELLED';
			return self::json( 200, $this->payments[ $m[1] ] );
		}
		if ( 'GET' === $method && 1 === preg_match( '#^/api/v1/payments/([0-9a-f]{24})$#', $path, $m ) ) {
			return isset( $this->payments[ $m[1] ] )
				? self::json( 200, $this->payments[ $m[1] ] )
				: self::json( 404, array( 'ok' => false, 'error' => array( 'code' => 'PAYMENT_NOT_FOUND', 'message' => 'Payment not found' ) ) );
		}
		if ( 'GET' === $method && str_starts_with( $path, '/api/v1/payments' ) ) {
			return self::json( 200, array( 'ok' => true, 'data' => array(), 'pagination' => array( 'total' => 0, 'page' => 1, 'limit' => 1, 'hasMore' => false ) ) );
		}
		if ( 'GET' === $method && 1 === preg_match( '#^/api/v1/min-orders/([A-Z0-9_]+)$#', $path, $m ) ) {
			return self::json( 200, array( 'ok' => true, 'data' => array( 'currency' => $m[1], 'minAmountUsd' => (float) ( $this->minimums[ $m[1] ] ?? '1' ) ) ) );
		}
		if ( 'GET' === $method && '/api/v1/min-orders' === $path ) {
			$rows = array();
			$stated = 'fiat=EUR' === $query;
			foreach ( $this->minimums as $ticker => $usd ) {
				$row = array( 'currency' => $ticker, 'minAmountUsd' => (float) $usd );
				if ( $stated && isset( $this->eur_minimums[ $ticker ] ) ) {
					$row += array(
						'minimumAmount'   => (float) $this->eur_minimums[ $ticker ],
						'minimumCurrency' => 'EUR',
						'minimumUsd'      => (float) $usd,
					);
				}
				$rows[] = $row;
			}
			return self::json( 200, array( 'ok' => true, 'data' => $rows ) );
		}
		throw new \LogicException( 'The fake Liddie API has no route for ' . $route );
	}

	/**
	 * Creates a payment from the request, like Liddie, and returns it.
	 *
	 * @return array{0: int, 1: string}
	 */
	private function create( string $raw ): array {
		$body = json_decode( $raw, true );
		if ( ! is_array( $body ) ) {
			return self::json( 400, array( 'ok' => false, 'error' => array( 'code' => 'VALIDATION_ERROR', 'message' => 'Invalid body' ) ) );
		}
		$id                    = '6a' . bin2hex( random_bytes( 11 ) );
		$payment               = array(
			'_id'             => $id,
			'status'          => 'WAITING',
			'currency'        => $body['currency'] ?? 'LTC',
			'amount'          => 0.5,
			'amountExact'     => '0.5',
			'amountPaid'      => 0,
			'fiatAmount'      => (float) $body['amount'],
			'fiatCurrency'    => $body['fiatCurrency'] ?? 'USD',
			'merchantOrderId' => $body['merchantOrderId'] ?? null,
			'invoiceUrl'      => '/invoice/' . $id,
			'expiresAt'       => gmdate( 'Y-m-d\TH:i:s\Z', time() + 3600 ),
			'metadata'        => $body['metadata'] ?? array(),
		);
		$this->payments[ $id ] = $payment;
		// The creation answer names the id paymentId (reads use _id).
		return self::json( 201, array( 'paymentId' => $id ) + $payment );
	}

	/**
	 * Marks a stored payment as settled on Liddie's side.
	 *
	 * @param array<string, mixed> $override Fields to change, for lying read-backs.
	 */
	public function settle( string $payment_id, string $status = 'FINISHED', array $override = array() ): void {
		$this->payments[ $payment_id ] = array_merge(
			$this->payments[ $payment_id ],
			array(
				'status'          => $status,
				'amountPaid'      => 0.5,
				'amountPaidExact' => '0.5',
			),
			$override
		);
	}

	/**
	 * @param array<string, mixed> $body Response body.
	 * @return array{0: int, 1: string}
	 */
	public static function json( int $status, array $body ): array {
		return array( $status, (string) json_encode( $body, JSON_PRESERVE_ZERO_FRACTION ) );
	}

	/** @return array{0: int, 1: string} */
	public static function edge_challenge(): array {
		return array( 403, '<!DOCTYPE html><html><head><title>Just a moment...</title></head><body>challenge</body></html>' );
	}

	public static function dead_network(): never {
		throw new TransportException( 'Network error' );
	}
}
