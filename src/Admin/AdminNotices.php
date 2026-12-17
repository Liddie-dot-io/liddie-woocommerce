<?php
/**
 * Admin notices for configuration problems found at checkout.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Admin;

use Liddie\WooCommerce\Plugin;
use Liddie\WooCommerce\Store\OrderRepository;

defined( 'ABSPATH' ) || exit;

/**
 * When Liddie refuses payments because the account's display currency is not the store
 * currency, every checkout fails the same way and the payer only sees "not available".
 * The merchant gets one clear notice on the WooCommerce screens for a day (or until the
 * next successful payment start).
 */
final class AdminNotices {

	private const CURRENCY_CONFLICT = 'liddie_wc_display_currency_conflict';

	/** Cached count of Liddie orders carrying the review flag. */
	public const REVIEW_COUNT = 'liddie_wc_review_count';

	/**
	 * Registers the hook.
	 */
	public static function register(): void {
		add_action( 'admin_notices', array( self::class, 'render' ) );
	}

	/**
	 * Records the conflict.
	 *
	 * @param string $store_currency Currency of the refused order.
	 */
	public static function flag_display_currency_conflict( string $store_currency ): void {
		if ( 1 === preg_match( '/^[A-Z]{3}$/D', $store_currency ) ) {
			set_transient( self::CURRENCY_CONFLICT, $store_currency, DAY_IN_SECONDS );
		}
	}

	/**
	 * Forgets the cached review count (after a flag is set or cleared).
	 */
	public static function forget_review_count(): void {
		delete_transient( self::REVIEW_COUNT );
	}

	/**
	 * The standing alert: Liddie orders flagged for review (underpaid, mismatched, money
	 * settled on a cancelled order, a payment under an old store id) stay listed on every
	 * WooCommerce admin screen until a person clears the flag on each order.
	 */
	private static function render_review_notice(): void {
		$cached = get_transient( self::REVIEW_COUNT );
		if ( is_numeric( $cached ) ) {
			$count = (int) $cached;
		} else {
			$ids   = wc_get_orders(
				array(
					'payment_method' => Plugin::GATEWAY_ID,
					'limit'          => 100,
					'return'         => 'ids',
					'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Exact match on one key, bounded, cached for five minutes.
						array(
							'key'   => OrderRepository::META_NEEDS_REVIEW,
							'value' => 'yes',
						),
					),
				)
			);
			$count = is_array( $ids ) ? count( $ids ) : 0;
			set_transient( self::REVIEW_COUNT, (string) $count, 5 * MINUTE_IN_SECONDS );
		}
		if ( $count < 1 ) {
			return;
		}
		echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'Liddie payments need review.', 'liddie-for-woocommerce' ) . '</strong> '
			. esc_html(
				sprintf(
					/* translators: %d: number of orders */
					_n( '%d order has a Liddie payment that was not applied automatically. Open the order, read the Liddie notes, then use "Mark the Liddie review as done".', '%d orders have a Liddie payment that was not applied automatically. Open each order, read the Liddie notes, then use "Mark the Liddie review as done".', $count, 'liddie-for-woocommerce' ),
					$count
				)
			)
			. '</p></div>';
	}

	/**
	 * Clears the conflict after a payment started successfully.
	 */
	public static function clear_display_currency_conflict(): void {
		delete_transient( self::CURRENCY_CONFLICT );
	}

	/**
	 * Shows the notice to shop managers.
	 */
	public static function render(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		self::render_review_notice();
		$currency = get_transient( self::CURRENCY_CONFLICT );
		if ( ! is_string( $currency ) || '' === $currency ) {
			return;
		}
		$url = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=' . Plugin::GATEWAY_ID );
		echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Liddie crypto payments are failing.', 'liddie-for-woocommerce' ) . '</strong> '
			. esc_html(
				sprintf(
					/* translators: %s: store currency, for example USD */
					__( 'Liddie refused new payments because the display currency of your Liddie account is not %s, the store currency. Change the display currency in the Liddie dashboard (Settings), then place a test order.', 'liddie-for-woocommerce' ),
					$currency
				)
			)
			. ' <a href="' . esc_url( $url ) . '">' . esc_html__( 'Liddie settings', 'liddie-for-woocommerce' ) . '</a></p></div>';
	}
}
