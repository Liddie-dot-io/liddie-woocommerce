<?php
/**
 * SDK transport over the WordPress HTTP API.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Http;

use LiddieWooCommerce\Vendor\Liddie\Http\Transport;
use LiddieWooCommerce\Vendor\Liddie\Http\TransportException;

defined( 'ABSPATH' ) || exit;

/**
 * Sends the SDK's requests through wp_safe_remote_request(), so the store's proxy, CA
 * bundle and HTTP settings apply. Same guarantees as the SDK's cURL transport: HTTPS
 * only, TLS verified, redirects never followed, hard timeout. The request headers (which
 * carry the API key) are never logged or passed to the observer.
 */
final class WpTransport implements Transport {

	/**
	 * Called after every answer with the method, URL, HTTP status and body.
	 *
	 * @var (\Closure(string, string, int, string): void)|null
	 */
	private readonly ?\Closure $observer;

	/**
	 * Constructor.
	 *
	 * @param (\Closure(string, string, int, string): void)|null $observer Optional read-only observer of answers.
	 */
	public function __construct( ?\Closure $observer = null ) {
		$this->observer = $observer;
	}

	/**
	 * Sends one request.
	 *
	 * @param string                $method          HTTP method.
	 * @param string                $url             Absolute HTTPS URL.
	 * @param array<string, string> $headers         Request headers.
	 * @param string|null           $body            Request body.
	 * @param float                 $timeout_seconds Timeout.
	 * @return array{0: int, 1: string}
	 * @throws TransportException On a network failure, a timeout or a non-HTTPS URL.
	 */
	public function send( string $method, string $url, #[\SensitiveParameter] array $headers, ?string $body, float $timeout_seconds ): array {
		if ( '' === $method || 0 !== stripos( $url, 'https://' ) ) {
			throw new TransportException( 'Only HTTPS requests are allowed' );
		}
		$args = array(
			'method'              => strtoupper( $method ),
			'headers'             => $headers,
			'timeout'             => max( 1.0, $timeout_seconds ),
			'redirection'         => 0,
			'sslverify'           => true,
			'reject_unsafe_urls'  => true,
			'limit_response_size' => 2 * 1024 * 1024,
			'user-agent'          => $headers['User-Agent'] ?? 'liddie-for-woocommerce/' . LIDDIE_WC_VERSION,
		);
		if ( null !== $body ) {
			$args['body'] = $body;
		}
		$response = wp_safe_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			$timed_out = str_contains( strtolower( $response->get_error_message() ), 'timed out' );
			// The WordPress error text can carry the URL but never the headers; keep it generic anyway.
			throw new TransportException( $timed_out ? 'Request timed out' : 'Network error' );
		}
		$status        = (int) wp_remote_retrieve_response_code( $response );
		$response_body = (string) wp_remote_retrieve_body( $response );
		if ( null !== $this->observer ) {
			( $this->observer )( strtoupper( $method ), $url, $status, $response_body );
		}
		return array( $status, $response_body );
	}
}
