<?php
/**
 * Admin notices for configuration problems found at checkout.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Admin;

use Liddie\WooCommerce\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * When Liddie refuses payments because the account's display currency is not the store
 * currency, every checkout fails the same way and the payer only sees "not available".
 * The merchant gets one clear notice on the WooCommerce screens for a day (or until the
 * next successful payment start).
 */
final class AdminNotices {

	private const CURRENCY_CONFLICT = 'liddie_wc_display_currency_conflict';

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
