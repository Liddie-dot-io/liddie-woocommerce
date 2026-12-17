<?php
/**
 * The Liddie payment method for the Cart and Checkout blocks.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Checkout;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;
use Liddie\WooCommerce\CoreFactory;
use Liddie\WooCommerce\Plugin;
use Liddie\WooCommerce\Settings\GatewayOptions;

defined( 'ABSPATH' ) || exit;

/**
 * Exposes the gateway to the blocks checkout. The payment itself goes through the same
 * Gateway::process_payment() as the classic checkout; the script only renders the option
 * and passes the payer's currency choice as payment data.
 */
final class BlocksPaymentMethod extends AbstractPaymentMethodType {

	/**
	 * Payment method name (the gateway id).
	 *
	 * @var string
	 */
	protected $name = Plugin::GATEWAY_ID;

	/**
	 * Loads the settings.
	 */
	public function initialize(): void {
		$this->settings = GatewayOptions::all();
	}

	/**
	 * Whether the method can be offered.
	 */
	public function is_active(): bool {
		$settings = CoreFactory::settings()->load();
		return GatewayOptions::enabled() && null !== $settings && $settings->isReady();
	}

	/**
	 * Script handles for the checkout.
	 *
	 * @return list<string>
	 */
	public function get_payment_method_script_handles(): array {
		$handle = 'liddie-wc-blocks';
		wp_register_script(
			$handle,
			Plugin::asset_url( 'assets/js/blocks.js' ),
			array( 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities', 'wp-i18n' ),
			LIDDIE_WC_VERSION,
			true
		);
		wp_set_script_translations( $handle, 'liddie-for-woocommerce', plugin_dir_path( LIDDIE_WC_FILE ) . 'languages' );
		return array( $handle );
	}

	/**
	 * Data handed to the script (no secret, nothing per-payer).
	 *
	 * @return array<string, mixed>
	 */
	public function get_payment_method_data(): array {
		return array(
			'title'         => GatewayOptions::get( 'title', __( 'Pay with crypto', 'liddie-for-woocommerce' ) ),
			'description'   => GatewayOptions::get( 'description' ),
			'logo'          => Plugin::asset_url( 'assets/images/liddie-mark.svg' ),
			'currencies'    => CurrencyPicker::choices(),
			'storeCurrency' => get_woocommerce_currency(),
			'field'         => CurrencyPicker::FIELD,
			'supports'      => array( 'products' ),
		);
	}
}
