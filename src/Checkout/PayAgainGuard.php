<?php
/**
 * No new full-total payment for an order whose payment ended after money arrived.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Checkout;

use Liddie\WooCommerce\Plugin;
use Liddie\WooCommerce\Store\OrderRepository;

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce offers "Pay" / "Pay for this order" (My account > Orders, the order-received
 * page of a failed order, the order-pay endpoint, the invoice email) for every order whose
 * status needs payment (pending or failed). The core holds an order whose payment ended
 * (expired, cancelled or failed) after part of the amount was received, which moves it to
 * on-hold; this filter is the second guard, from stored state, for the time before that hold
 * lands (the reconcile has not read the payment yet) and for an order the hold could not move:
 * such an order never needs payment, so the payer is never asked to pay the full total again.
 */
final class PayAgainGuard {

	/**
	 * Registers the filter.
	 */
	public static function register(): void {
		add_filter( 'woocommerce_order_needs_payment', array( self::class, 'needs_payment' ), 20, 2 );
	}

	/**
	 * Filter 'woocommerce_order_needs_payment'.
	 *
	 * @param mixed $needs Whether WooCommerce thinks the order needs payment.
	 * @param mixed $order The order.
	 */
	public static function needs_payment( $needs, $order = null ): bool {
		if ( true !== (bool) $needs || ! $order instanceof \WC_Order ) {
			return (bool) $needs;
		}
		return ! self::blocks( $order );
	}

	/**
	 * Whether a new payment must not be offered for the order: a Liddie order with a payment
	 * that ended after money arrived, or whose markers cannot be read (fail closed).
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function blocks( \WC_Order $order ): bool {
		if ( Plugin::GATEWAY_ID !== $order->get_payment_method() || array() === ( new OrderRepository() )->payment_ids( $order ) ) {
			return false;
		}
		return OrderRepository::ended_with_money_or_unknown( $order );
	}
}
