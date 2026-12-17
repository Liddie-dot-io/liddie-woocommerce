<?php
/**
 * The webhook endpoint.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Webhook;

use Liddie\WooCommerce\CoreFactory;

defined( 'ABSPATH' ) || exit;

/**
 * POST /wp-json/liddie/v1/webhook
 *
 * The route is public on purpose: the request is authenticated by its HMAC signature over
 * the raw body (constant-time compare, 300-second timestamp window), checked by the core.
 * The webhook is only a notification: the core then reads the payment back from Liddie
 * with the merchant key and decides from that. Answers: 200 accepted or ignored, 401 for a
 * bad signature or timestamp (nothing changes), 503 for a temporary failure so Liddie
 * retries. The body never carries internal errors.
 */
final class WebhookController {

	/** REST namespace. Not named NAMESPACE: PHP 8.6 deprecates a class constant called namespace. */
	public const REST_NAMESPACE = 'liddie/v1';
	public const ROUTE          = '/webhook';

	/** Larger bodies are refused before any processing. */
	private const MAX_BODY_BYTES = 262144;

	/**
	 * Registers the REST route.
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'register_route' ) );
	}

	/**
	 * REST route definition.
	 */
	public static function register_route(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'handle' ),
				// Authenticated by the webhook signature in handle(), not by a WordPress user.
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * The public URL to configure in the Liddie dashboard.
	 */
	public static function url(): string {
		return rest_url( self::REST_NAMESPACE . self::ROUTE );
	}

	/**
	 * Handles one delivery.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 */
	public static function handle( \WP_REST_Request $request ): \WP_REST_Response {
		$body = (string) $request->get_body();
		if ( strlen( $body ) > self::MAX_BODY_BYTES ) {
			return self::respond( 413, false, 'rejected' );
		}
		$response = CoreFactory::core()->webhookHandler()->handle( $body, self::headers( $request ) );
		return self::respond( $response->httpStatus, $response->httpStatus >= 200 && $response->httpStatus < 300, $response->result );
	}

	/**
	 * Request headers as name => value, names with dashes (WordPress stores them with underscores).
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return array<string, string>
	 */
	public static function headers( \WP_REST_Request $request ): array {
		$headers = array();
		foreach ( $request->get_headers() as $name => $values ) {
			$value = is_array( $values ) ? ( $values[0] ?? null ) : null; // @phpstan-ignore function.alreadyNarrowedType (the stubs promise lists; a filter can hand over anything)
			if ( is_string( $value ) ) {
				$headers[ str_replace( '_', '-', strtolower( (string) $name ) ) ] = $value;
			}
		}
		return $headers;
	}

	/**
	 * A short JSON answer with no internal details.
	 *
	 * @param int    $status HTTP status.
	 * @param bool   $ok     Whether the delivery was handled.
	 * @param string $result accepted, ignored, rejected or retry.
	 */
	private static function respond( int $status, bool $ok, string $result ): \WP_REST_Response {
		$response = new \WP_REST_Response(
			array(
				'ok'     => $ok,
				'result' => $result,
			),
			max( 100, min( 599, $status ) )
		);
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}
}
