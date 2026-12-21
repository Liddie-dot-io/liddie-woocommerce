<?php
/**
 * The below-minimum refusal of an order, kept on the order.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Store;

use Liddie\WooCommerce\Checkout\Currencies;
use Liddie\WooCommerce\I18n\Messages;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\PaymentCreationFailed;

defined( 'ABSPATH' ) || exit;

/**
 * When Liddie refuses an order total as below the minimum, no payment exists for the order,
 * so its return page could only say "Payment not found". The refusal is kept on the order
 * (META_REFUSAL: the coin, whether Liddie was certain, and the minimum in the order currency
 * when it was stated) so that page can say why instead. Any other outcome of the next payment
 * attempt removes it. Display only: nothing is paid, refused or credited from it, and a
 * value that does not read back cleanly is ignored.
 */
final class RefusalRecord {

	public const META_REFUSAL = '_liddie_refusal';

	/**
	 * Keeps a below-minimum refusal on the order, or removes an older one for any other
	 * failure. Saves the order.
	 *
	 * @param \WC_Order                                    $order   Order.
	 * @param PaymentCreationFailed                        $failure The core's failure.
	 * @param string|null                                  $ticker  The coin the payment was requested in; null when the payer picks it on Liddie.
	 * @param array{amount: string, currency: string}|null $quote The core's quote for the refused coin (MinimumHint::quote()), if any.
	 */
	public static function record( \WC_Order $order, PaymentCreationFailed $failure, ?string $ticker, ?array $quote = null ): void {
		if ( PaymentCreationFailed::BELOW_MINIMUM !== $failure->reason ) {
			self::clear( $order );
			return;
		}
		$order  = self::fresh( $order );
		$figure = Messages::refusal_figure( $failure, $order->get_currency(), $quote );
		$order->update_meta_data(
			self::META_REFUSAL,
			array(
				'ticker'   => $ticker ?? '',
				'certain'  => $failure->minimumCertain ? 'yes' : 'no',
				'amount'   => $figure[0] ?? '',
				'currency' => $figure[1] ?? '',
			)
		);
		$order->save();
	}

	/**
	 * Removes the refusal (a payment was started, or another failure replaced it). Saves the
	 * order only when there was one.
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function clear( \WC_Order $order ): void {
		$order = self::fresh( $order );
		if ( '' === $order->get_meta( self::META_REFUSAL ) ) {
			return;
		}
		$order->delete_meta_data( self::META_REFUSAL );
		$order->save();
	}

	/**
	 * The order as stored now: the core may have written to it through another instance while
	 * the payment was being started, and saving a stale instance must not undo that.
	 *
	 * @param \WC_Order $order Order.
	 */
	private static function fresh( \WC_Order $order ): \WC_Order {
		$fresh = wc_get_order( $order->get_id() );
		return $fresh instanceof \WC_Order ? $fresh : $order;
	}

	/**
	 * The refusal kept on the order, or null when there is none or it does not read back
	 * cleanly. A figure is returned only in the order currency, or in USD (Liddie's own figure,
	 * the core's quote when no order-currency figure was known; never a converted one).
	 *
	 * @param \WC_Order $order Order.
	 * @return array{ticker: string|null, certain: bool, figure: array{0: string, 1: string}|null}|null
	 */
	public static function read( \WC_Order $order ): ?array {
		$raw = $order->get_meta( self::META_REFUSAL );
		if ( ! is_array( $raw ) || ! isset( $raw['ticker'], $raw['certain'] ) || ! is_string( $raw['ticker'] ) || ! in_array( $raw['certain'], array( 'yes', 'no' ), true ) ) {
			return null;
		}
		$ticker = '' === $raw['ticker'] ? null : $raw['ticker'];
		if ( null !== $ticker && ! Currencies::is_ticker( $ticker ) ) {
			return null;
		}
		$certain  = 'yes' === $raw['certain'];
		$amount   = isset( $raw['amount'] ) && is_string( $raw['amount'] ) ? $raw['amount'] : '';
		$currency = isset( $raw['currency'] ) && is_string( $raw['currency'] ) ? $raw['currency'] : '';
		$figure   = null;
		if ( $certain && 1 === preg_match( '/^\d{1,9}(\.\d{1,6})?$/D', $amount ) && in_array( $currency, array( strtoupper( $order->get_currency() ), 'USD' ), true ) ) {
			$figure = array( $amount, $currency );
		}
		return array(
			'ticker'  => $ticker,
			'certain' => $certain,
			'figure'  => $figure,
		);
	}

	/**
	 * The payer's below-minimum sentence for the refusal kept on the order, or null.
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function message( \WC_Order $order ): ?string {
		$refusal = self::read( $order );
		return null === $refusal ? null : Messages::below_minimum( $refusal['ticker'], $refusal['certain'], $refusal['figure'] );
	}
}
