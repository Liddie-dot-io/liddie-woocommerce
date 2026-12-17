<?php
/**
 * Plugin Name:          Liddie Crypto Payments for WooCommerce
 * Plugin URI:           https://liddie.io
 * Description:          Accept crypto payments in WooCommerce with Liddie. Every payment is verified with Liddie before an order is marked as paid.
 * Version:              0.1.0
 * Requires at least:    6.6
 * Requires PHP:         8.2
 * Requires Plugins:     woocommerce
 * Author:               Liddie
 * Author URI:           https://liddie.io
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          liddie-for-woocommerce
 * Domain Path:          /languages
 * WC requires at least: 9.0
 * WC tested up to:      11.3
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

const LIDDIE_WC_VERSION = '0.1.0';
const LIDDIE_WC_FILE    = __FILE__;

// The shared Liddie core and SDK, scoped under LiddieWooCommerce\Vendor\ so they never
// collide with another plugin that ships its own copy.
require_once __DIR__ . '/lib/liddie-core/autoload.php';

spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix = 'Liddie\\WooCommerce\\';
		if ( ! str_starts_with( $class_name, $prefix ) ) {
			return;
		}
		$relative = substr( $class_name, strlen( $prefix ) );
		if ( 1 !== preg_match( '/^[A-Za-z0-9\\\\]+$/D', $relative ) ) {
			return;
		}
		$file = __DIR__ . '/src/' . str_replace( '\\', '/', $relative ) . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

register_activation_hook( __FILE__, array( \Liddie\WooCommerce\Plugin::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \Liddie\WooCommerce\Plugin::class, 'deactivate' ) );

add_action(
	'before_woocommerce_init',
	static function (): void {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', LIDDIE_WC_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', LIDDIE_WC_FILE, true );
		}
	}
);

add_action( 'plugins_loaded', array( \Liddie\WooCommerce\Plugin::class, 'boot' ), 11 );
