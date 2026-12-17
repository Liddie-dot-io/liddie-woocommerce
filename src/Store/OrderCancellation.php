<?php
/**
 * Retires the open Liddie payment of an order the store cancelled or refunded.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Store;

use Liddie\WooCommerce\CoreFactory;
use Liddie\WooCommerce\Plugin;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Api\ApiFailure;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\PaymentBinding;

defined( 'ABSPATH' ) || exit;

/**
 * When a Liddie order is cancelled or refunded in WooCommerce, its latest payment is read
 * back and cancelled at Liddie only while nothing has been received (AWAITING_CURRENCY or
 * WAITING), so the payer can no longer pay a cancelled order. A payment that is already
 * receiving money is never cancelled: it is left open and the merchant is told, and money
 * that arrives anyway keeps raising the review flag (SettlementApplier). The read-back, not
 * the stored status, decides; a failed read changes nothing at Liddie and leaves a note.
 */
final class OrderCancellation {

	/** Liddie statuses in which nothing has been received yet. */
	private const UNFUNDED_STATUSES = array( 'AWAITING_CURRENCY', 'WAITING' );

	/**
	 * Registers the hooks.
	 */
	public static function register(): void {
		add_action( 'woocommerce_order_status_cancelled', array( self::class, 'on_status_change' ), 10, 1 );
		add_action( 'woocommerce_order_status_refunded', array( self::class, 'on_status_change' ), 10, 1 );
	}

	/**
	 * Hook callback.
	 *
	 * @param mixed $order_id Order id passed by WooCommerce.
	 */
	public static function on_status_change( $order_id ): void {
		$order = is_numeric( $order_id ) ? wc_get_order( (int) $order_id ) : null;
		if ( $order instanceof \WC_Order ) {
			self::cancel_open_payment( $order );
		}
	}

	/**
	 * Cancels the order's latest payment at Liddie when it is unfunded.
	 *
	 * @param \WC_Order $order Order.
	 * @return bool True when a payment was cancelled.
	 */
	public static function cancel_open_payment( \WC_Order $order ): bool {
		if ( Plugin::GATEWAY_ID !== $order->get_payment_method() ) {
			return false;
		}
		$ids        = CoreFactory::orders()->payment_ids( $order );
		$payment_id = end( $ids );
		$settings   = CoreFactory::settings()->load();
		if ( false === $payment_id || null === $settings || ! $settings->isReady() ) {
			return false;
		}
		try {
			$api     = CoreFactory::api( $settings );
			$payment = $api->getPayment( $payment_id );
			$status  = is_string( $payment['status'] ?? null ) ? $payment['status'] : '';
			$meta    = is_array( $payment['metadata'] ?? null ) ? $payment['metadata'] : array();
			if ( ( $payment['_id'] ?? null ) !== $payment_id || ( $meta[ PaymentBinding::META_STORE ] ?? null ) !== $settings->storeId || ( $meta[ PaymentBinding::META_ORDER ] ?? null ) !== (string) $order->get_id() ) {
				return false; // Not a payment this store created for this order: never touch it.
			}
			if ( ! in_array( $status, self::UNFUNDED_STATUSES, true ) ) {
				if ( in_array( $status, OrderRepository::SETTLING_STATUSES, true ) || 'PARTIALLY_PAID' === $status ) {
					$order->add_order_note(
						sprintf(
							/* translators: %s: Liddie payment id */
							__( 'Liddie payment %s is already receiving money, so it was left open. If it settles, the order is flagged for review: ship the order or refund the payer.', 'liddie-for-woocommerce' ),
							$payment_id
						)
					);
				}
				return false;
			}
			$api->cancelPayment( $payment_id );
		} catch ( ApiFailure $e ) {
			CoreFactory::logger()->log(
				'warning',
				'Could not cancel the open Liddie payment of a cancelled order: ' . $e->getMessage(),
				array(
					'orderId'   => (string) $order->get_id(),
					'paymentId' => $payment_id,
					'kind'      => $e->kind->value,
				)
			);
			$order->add_order_note(
				sprintf(
					/* translators: %s: Liddie payment id */
					__( 'The Liddie payment %s could not be cancelled right now (Liddie could not be reached or refused). If the payer still pays it, the order is flagged for review.', 'liddie-for-woocommerce' ),
					$payment_id
				)
			);
			return false;
		}
		CoreFactory::logger()->log(
			'info',
			'Cancelled the unfunded Liddie payment of a cancelled order',
			array(
				'orderId'   => (string) $order->get_id(),
				'paymentId' => $payment_id,
			)
		);
		$order->add_order_note(
			sprintf(
				/* translators: 1: Liddie payment id; 2: WooCommerce order status, for example cancelled */
				__( 'The unpaid Liddie payment %1$s was cancelled because the order was %2$s. The payer can no longer pay it.', 'liddie-for-woocommerce' ),
				$payment_id,
				wc_get_order_status_name( $order->get_status() )
			)
		);
		return true;
	}
}
