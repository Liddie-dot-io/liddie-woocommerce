<?php
/**
 * Lets the status recorder observe a test transport the same way it observes WpTransport.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce;

use LiddieWooCommerce\Vendor\Liddie\Http\Transport;

defined( 'ABSPATH' ) || exit;

/**
 * Passes every request to the wrapped transport unchanged and shows the answer to the
 * observer. Used only around the integration tests' fake transport.
 */
final class ObservedTransport implements Transport {

	/**
	 * Constructor.
	 *
	 * @param Transport                                   $inner    Wrapped transport.
	 * @param \Closure(string, string, int, string): void $observer Observer of answers.
	 */
	public function __construct(
		private readonly Transport $inner,
		private readonly \Closure $observer,
	) {
	}

	/**
	 * Sends one request through the wrapped transport.
	 *
	 * @param string                $method          HTTP method.
	 * @param string                $url             URL.
	 * @param array<string, string> $headers         Headers.
	 * @param string|null           $body            Body.
	 * @param float                 $timeout_seconds Timeout.
	 * @return array{0: int, 1: string}
	 */
	public function send( string $method, string $url, #[\SensitiveParameter] array $headers, ?string $body, float $timeout_seconds ): array {
		$response = $this->inner->send( $method, $url, $headers, $body, $timeout_seconds );
		( $this->observer )( strtoupper( $method ), $url, $response[0], $response[1] );
		return $response;
	}
}
