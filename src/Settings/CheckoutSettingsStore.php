<?php
/**
 * Settings for one checkout, with the currency the payer picked.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Settings;

use LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain\Settings;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Port\SettingsStore;

defined( 'ABSPATH' ) || exit;

/**
 * Decorates the stored settings for a single checkout: the payment is created in the
 * currency the payer picked at checkout (already checked against the merchant's list by
 * the gateway). Every other value, and saving, comes from the wrapped store.
 */
final class CheckoutSettingsStore implements SettingsStore {

	/**
	 * Constructor.
	 *
	 * @param SettingsStore $inner        The stored settings.
	 * @param string|null   $pay_currency The ticker the payer picked, or null to keep the stored one.
	 */
	public function __construct(
		private readonly SettingsStore $inner,
		private readonly ?string $pay_currency,
	) {
	}

	/**
	 * Stored settings with the payer's currency.
	 */
	public function load(): ?Settings {
		$settings = $this->inner->load();
		if ( null === $settings || null === $this->pay_currency ) {
			return $settings;
		}
		return new Settings(
			$settings->enabled,
			$settings->environment,
			$settings->apiKey(),
			$settings->webhookSecret(),
			$settings->storeId,
			$this->pay_currency,
			$settings->expiresInSeconds
		);
	}

	/**
	 * Saving always goes to the stored settings.
	 *
	 * @param Settings $settings Settings to persist.
	 */
	public function save( Settings $settings ): void {
		$this->inner->save( $settings );
	}
}
