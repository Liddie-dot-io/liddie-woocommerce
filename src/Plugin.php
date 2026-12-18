<?php
/**
 * Plugin bootstrap: wires every hook in one place.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce;

use Liddie\WooCommerce\Admin\AdminNotices;
use Liddie\WooCommerce\Admin\ConnectionTestAjax;
use Liddie\WooCommerce\Admin\OrderPanel;
use Liddie\WooCommerce\Checkout\BlocksSupport;
use Liddie\WooCommerce\Checkout\PayAgainGuard;
use Liddie\WooCommerce\Checkout\ReturnPage;
use Liddie\WooCommerce\Cli\Command;
use Liddie\WooCommerce\Reconcile\Scheduler;
use Liddie\WooCommerce\Store\OrderCancellation;
use Liddie\WooCommerce\Store\OrderRepository;
use Liddie\WooCommerce\Store\Schema;
use Liddie\WooCommerce\Webhook\WebhookController;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the gateway, the webhook route, the return page, the reconcile schedule,
 * the admin screens and the WP-CLI command.
 */
final class Plugin {

	/** WooCommerce payment gateway id. */
	public const GATEWAY_ID = 'liddie';

	/** Text domain. */
	public const TEXT_DOMAIN = 'liddie-for-woocommerce';

	/**
	 * Runs on plugins_loaded.
	 */
	public static function boot(): void {
		if ( ! class_exists( \WC_Payment_Gateway::class ) ) {
			add_action( 'admin_notices', array( self::class, 'missing_woocommerce_notice' ) );
			return;
		}

		Schema::maybe_upgrade();

		add_filter( 'woocommerce_payment_gateways', array( self::class, 'register_gateway' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( LIDDIE_WC_FILE ), array( self::class, 'action_links' ) );
		// WooCommerce's held-stock job must not cancel an order whose Liddie payment can still settle.
		add_filter( 'woocommerce_cancel_unpaid_order', array( OrderRepository::class, 'keep_open_liddie_order' ), 10, 2 );
		OrderCancellation::register();
		PayAgainGuard::register();

		WebhookController::register();
		ReturnPage::register();
		Scheduler::register();
		BlocksSupport::register();

		if ( is_admin() ) {
			AdminNotices::register();
			ConnectionTestAjax::register();
			OrderPanel::register();
		}

		if ( defined( 'WP_CLI' ) && true === constant( 'WP_CLI' ) && class_exists( \WP_CLI::class ) ) {
			\WP_CLI::add_command( 'liddie', Command::class );
		}
	}

	/**
	 * Adds the gateway to WooCommerce.
	 *
	 * @param array<int|string, mixed> $gateways Registered gateway classes or instances.
	 * @return array<int|string, mixed>
	 */
	public static function register_gateway( array $gateways ): array {
		$gateways[] = Gateway::class;
		return $gateways;
	}

	/**
	 * Adds a Settings link on the Plugins screen.
	 *
	 * @param array<int|string, string> $links Existing links.
	 * @return array<int|string, string>
	 */
	public static function action_links( array $links ): array {
		$url = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=' . self::GATEWAY_ID );
		array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'liddie-for-woocommerce' ) . '</a>' );
		return $links;
	}

	/**
	 * Shown when WooCommerce is not active.
	 */
	public static function missing_woocommerce_notice(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		echo '<div class="notice notice-error"><p>' . esc_html__( 'Liddie Crypto Payments needs WooCommerce. Install and activate WooCommerce to accept crypto payments.', 'liddie-for-woocommerce' ) . '</p></div>';
	}

	/**
	 * Activation: tables and the reconcile schedule.
	 */
	public static function activate(): void {
		Schema::install();
		Scheduler::schedule();
	}

	/**
	 * Deactivation: stop the reconcile schedule. Data and settings stay until uninstall.
	 */
	public static function deactivate(): void {
		Scheduler::unschedule();
	}

	/**
	 * URL of a file shipped with the plugin.
	 *
	 * @param string $path Path relative to the plugin root.
	 * @return non-empty-string
	 */
	public static function asset_url( string $path ): string {
		$url = plugins_url( $path, LIDDIE_WC_FILE );
		return '' === $url ? '/' : $url;
	}
}
