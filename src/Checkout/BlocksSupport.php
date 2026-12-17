<?php
/**
 * Cart and Checkout blocks support, and the checkout stylesheet.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Checkout;

use Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry;
use Liddie\WooCommerce\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the blocks payment method integration (only when WooCommerce Blocks is present)
 * and loads the checkout stylesheet on the checkout and pay-for-order pages.
 */
final class BlocksSupport {

	/**
	 * Registers the hooks.
	 */
	public static function register(): void {
		add_action( 'woocommerce_blocks_payment_method_type_registration', array( self::class, 'register_payment_method' ) );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue_checkout_style' ) );
	}

	/**
	 * Adds the payment method to the blocks registry.
	 *
	 * @param mixed $registry Blocks payment method registry.
	 */
	public static function register_payment_method( $registry ): void {
		if ( $registry instanceof PaymentMethodRegistry ) {
			$registry->register( new BlocksPaymentMethod() );
		}
	}

	/**
	 * Checkout stylesheet (classic and blocks).
	 */
	public static function enqueue_checkout_style(): void {
		if ( function_exists( 'is_checkout' ) && ( is_checkout() || is_checkout_pay_page() || is_order_received_page() ) ) {
			wp_enqueue_style( 'liddie-wc-checkout', Plugin::asset_url( 'assets/css/checkout.css' ), array(), LIDDIE_WC_VERSION );
		}
	}
}
