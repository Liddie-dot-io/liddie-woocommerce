<?php
/**
 * The core's settings port over WordPress options.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Settings;

use LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain\Environment;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain\Settings;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain\StoreId;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Port\SettingsStore;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the core's Settings from GatewayOptions. Anything malformed yields null (the
 * gateway is then not offered), never a half-valid configuration.
 */
final class OptionSettingsStore implements SettingsStore {

	/**
	 * Current settings, or null while the plugin is not configured.
	 */
	public function load(): ?Settings {
		$store_id = GatewayOptions::store_id();
		if ( ! StoreId::isValid( $store_id ) ) {
			return null;
		}
		$environment = Environment::tryFrom( GatewayOptions::get( 'environment', Environment::Sandbox->value ) ) ?? Environment::Sandbox;
		$credentials = GatewayOptions::credentials();
		$currencies  = GatewayOptions::currencies();
		$expires     = GatewayOptions::get( 'expires_in' );
		$expires_in  = null;
		if ( 1 === preg_match( '/^\d{2,6}$/D', $expires ) ) {
			$expires_in = (int) $expires;
			if ( Settings::MIN_EXPIRES_IN > $expires_in || Settings::MAX_EXPIRES_IN < $expires_in ) {
				$expires_in = null;
			}
		}
		$pay_currency = 1 === count( $currencies ) ? $currencies[0] : null;
		try {
			return new Settings(
				GatewayOptions::enabled(),
				$environment,
				$credentials['api_key'],
				$credentials['webhook_secret'],
				$store_id,
				$pay_currency,
				$expires_in
			);
		} catch ( \InvalidArgumentException ) {
			return null;
		}
	}

	/**
	 * Persists validated settings.
	 *
	 * @param Settings $settings Output of the core's SettingsValidator.
	 */
	public function save( Settings $settings ): void {
		GatewayOptions::save_credentials( $settings->apiKey(), $settings->webhookSecret() );
		GatewayOptions::save_store_id( $settings->storeId );
		$values = array(
			'enabled'     => $settings->enabled ? 'yes' : 'no',
			'environment' => $settings->environment->value,
			'expires_in'  => null === $settings->expiresInSeconds ? '' : (string) $settings->expiresInSeconds,
		);
		if ( null !== $settings->payCurrency && ! in_array( $settings->payCurrency, GatewayOptions::currencies(), true ) ) {
			$values['currencies'] = array( $settings->payCurrency );
		}
		GatewayOptions::update( $values );
	}
}
