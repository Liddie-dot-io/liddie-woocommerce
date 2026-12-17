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
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Settings\PaymentLifetime;
use Liddie\WooCommerce\Log\WcLogger;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the core's Settings from GatewayOptions. Anything malformed yields null (the
 * gateway is then not offered), never a half-valid configuration. A refusal is never silent:
 * it is logged once per period and shown to shop managers until the settings are saved again.
 */
final class OptionSettingsStore implements SettingsStore {

	/**
	 * Transient that holds the name of the stored field the core refused.
	 */
	public const UNUSABLE = 'liddie_wc_settings_unusable';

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
		// Whole minutes, as the form shows it (a value saved in seconds by an earlier version).
		$expires_in   = PaymentLifetime::normalizeSeconds( $expires_in );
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
		} catch ( \InvalidArgumentException $e ) {
			self::report_unusable( $e );
			return null;
		}
	}

	/**
	 * Records that the stored settings were refused: one log line per 6 hours (the field name
	 * only, never a value) and an admin notice until the settings are saved again.
	 *
	 * @param \InvalidArgumentException $refusal The core's refusal.
	 */
	public static function report_unusable( \InvalidArgumentException $refusal ): void {
		$field = 1 === preg_match( '/^[A-Za-z]{1,40}/', $refusal->getMessage(), $match ) ? $match[0] : 'unknown';
		if ( false !== get_transient( self::UNUSABLE ) ) {
			return;
		}
		set_transient( self::UNUSABLE, $field, 6 * HOUR_IN_SECONDS );
		( new WcLogger() )->log(
			'error',
			'The stored Liddie settings were refused; the payment method is hidden until they are saved again.',
			array(
				'field' => $field,
				'error' => get_class( $refusal ),
			)
		);
	}

	/**
	 * The refused field name while the notice is due, else null.
	 */
	public static function unusable_field(): ?string {
		$field = get_transient( self::UNUSABLE );
		return is_string( $field ) && '' !== $field ? $field : null;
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
		delete_transient( self::UNUSABLE );
	}
}
