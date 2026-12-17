<?php
/**
 * The order-received page after the Liddie payment page.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Checkout;

use Liddie\WooCommerce\CoreFactory;
use Liddie\WooCommerce\I18n\Messages;
use Liddie\WooCommerce\Plugin;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain\CustomerStatus;

defined( 'ABSPATH' ) || exit;

/**
 * When the payer lands on the order-received page of a Liddie order, the order's payment
 * is read back from Liddie and applied through the same path as the webhook, so a lost
 * webhook never leaves a paid order pending. The visitor must present the order key
 * (WooCommerce's own proof of ownership); the query string is trusted for nothing else.
 */
final class ReturnPage {

	/** Seconds between two read-backs of the same unpaid order from this page. */
	private const THROTTLE_SECONDS = 10;

	/** While the payment is still being confirmed, the page reloads itself after this many seconds. */
	public const REFRESH_SECONDS = 15;

	/**
	 * Status computed for the current request, by order id.
	 *
	 * @var array<int, CustomerStatus>
	 */
	private static array $statuses = array();

	/**
	 * Registers the hooks.
	 */
	public static function register(): void {
		add_action( 'template_redirect', array( self::class, 'on_template_redirect' ), 5 );
		add_filter( 'woocommerce_thankyou_order_received_text', array( self::class, 'order_received_text' ), 10, 2 );
		add_action( 'wp_head', array( self::class, 'refresh_while_processing' ), 1 );
	}

	/**
	 * Reads the payment back before the page renders.
	 */
	public static function on_template_redirect(): void {
		if ( ! function_exists( 'is_order_received_page' ) || ! is_order_received_page() ) {
			return;
		}
		$query    = get_query_var( 'order-received' );
		$order_id = is_scalar( $query ) ? absint( $query ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The order key is the proof of ownership, compared in constant time below.
		$key   = isset( $_GET['key'] ) && is_string( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
		$order = $order_id > 0 ? wc_get_order( $order_id ) : null;
		if ( ! $order instanceof \WC_Order || Plugin::GATEWAY_ID !== $order->get_payment_method() || '' === $key || ! hash_equals( $order->get_order_key(), $key ) ) {
			return;
		}
		self::$statuses[ $order_id ] = self::status_for( $order );
	}

	/**
	 * The status for an owned order, reading Liddie at most every few seconds while unpaid.
	 *
	 * @param \WC_Order $order Order whose key was verified.
	 */
	public static function status_for( \WC_Order $order ): CustomerStatus {
		$throttle_key = 'liddie_wc_return_' . $order->get_id();
		if ( ! $order->is_paid() && false !== get_transient( $throttle_key ) ) {
			return CustomerStatus::Processing;
		}
		set_transient( $throttle_key, '1', self::THROTTLE_SECONDS );
		return CoreFactory::core()->returnHandler()->handle( (string) $order->get_id() );
	}

	/**
	 * Replaces the generic "order received" line with the Liddie status.
	 *
	 * @param string             $text  Default text.
	 * @param \WC_Order|int|null $order Order.
	 */
	public static function order_received_text( $text, $order ): string {
		$order_id = $order instanceof \WC_Order ? $order->get_id() : ( is_int( $order ) ? $order : 0 );
		$status   = self::$statuses[ $order_id ] ?? null;
		if ( null === $status ) {
			return (string) $text;
		}
		return esc_html( Messages::for_status( $status ) );
	}

	/**
	 * Reloads the page while the payment is still being confirmed ("This page will update when it
	 * is complete"), without JavaScript. Each reload goes through the same throttled read-back.
	 */
	public static function refresh_while_processing(): void {
		foreach ( self::$statuses as $status ) {
			if ( CustomerStatus::Processing === $status ) {
				echo '<meta http-equiv="refresh" content="' . esc_attr( (string) self::REFRESH_SECONDS ) . '" />' . "\n";
				return;
			}
		}
	}

	/**
	 * Status computed in this request, if any (used by tests and the blocks template).
	 *
	 * @param int $order_id Order id.
	 */
	public static function status_of( int $order_id ): ?CustomerStatus {
		return self::$statuses[ $order_id ] ?? null;
	}
}
