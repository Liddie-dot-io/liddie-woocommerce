<?php
/**
 * Where the plugin's settings live.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Settings;

use Liddie\WooCommerce\Checkout\Currencies;
use Liddie\WooCommerce\I18n\Messages;

defined( 'ABSPATH' ) || exit;

/**
 * Three options:
 *
 * - `woocommerce_liddie_settings` (the standard WooCommerce gateway option): enabled,
 *   title, description, environment, accepted currencies, payment lifetime, order prefix,
 *   debug log. Nothing secret.
 * - `liddie_wc_credentials` (not autoloaded): the API key and the webhook signing secret.
 *   They are read on the server only and never rendered into a page.
 * - `liddie_wc_store_id` (not autoloaded): a random id generated once and written into every
 *   payment's metadata, so a payment of another store on the same Liddie account is never
 *   matched to an order of this one.
 */
final class GatewayOptions {

	public const OPTION             = 'woocommerce_liddie_settings';
	public const CREDENTIALS_OPTION = 'liddie_wc_credentials';
	public const STORE_ID_OPTION    = 'liddie_wc_store_id';
	public const DEFAULT_PREFIX     = 'woo-';

	/**
	 * The default description of 0.2.0 and earlier. A store that never edited it shows the
	 * current default from the term table instead (one wording in every Liddie plugin).
	 */
	public const LEGACY_DEFAULT_DESCRIPTION = 'Pay with Bitcoin, USDT, USDC or another cryptocurrency.';

	/**
	 * The WooCommerce gateway option.
	 *
	 * @return array<string, mixed>
	 */
	public static function all(): array {
		$value = get_option( self::OPTION, array() );
		if ( ! is_array( $value ) ) {
			return array();
		}
		$clean = array();
		foreach ( $value as $key => $item ) {
			if ( is_string( $key ) ) {
				$clean[ $key ] = $item;
			}
		}
		return $clean;
	}

	/**
	 * One scalar setting as a string.
	 *
	 * @param string $key           Setting key.
	 * @param string $default_value Value when unset or not a scalar.
	 */
	public static function get( string $key, string $default_value = '' ): string {
		$value = self::all()[ $key ] ?? null;
		return is_string( $value ) || is_int( $value ) ? (string) $value : $default_value;
	}

	/**
	 * The payment method title at checkout (the term table's default when empty).
	 */
	public static function title(): string {
		$title = trim( self::get( 'title' ) );
		return '' === $title ? Messages::method_title() : $title;
	}

	/**
	 * The payment method description at checkout: the merchant's own text, or the term
	 * table's default when it was never set or is still the 0.2.0 default.
	 */
	public static function description(): string {
		$all = self::all();
		if ( ! array_key_exists( 'description', $all ) ) {
			return Messages::method_description();
		}
		$description = is_string( $all['description'] ) ? $all['description'] : '';
		return self::LEGACY_DEFAULT_DESCRIPTION === trim( $description ) ? Messages::method_description() : $description;
	}

	/**
	 * Whether the merchant enabled the gateway in WooCommerce.
	 */
	public static function enabled(): bool {
		return 'yes' === self::get( 'enabled', 'no' );
	}

	/**
	 * Whether the sandbox environment is active (test payments). Anything but the stored
	 * value "production" is the sandbox: an unknown value is never production.
	 */
	public static function is_sandbox(): bool {
		return 'production' !== self::get( 'environment', 'sandbox' );
	}

	/**
	 * The Liddie coins the payer may use, in the merchant's order. Empty means the
	 * payer chooses on the Liddie payment page.
	 *
	 * @return list<string>
	 */
	public static function currencies(): array {
		$value = self::all()['currencies'] ?? array();
		if ( ! is_array( $value ) ) {
			return array();
		}
		$tickers = array();
		foreach ( $value as $ticker ) {
			if ( is_string( $ticker ) && Currencies::is_ticker( $ticker ) && ! in_array( $ticker, $tickers, true ) ) {
				$tickers[] = $ticker;
			}
		}
		return $tickers;
	}

	/**
	 * The merchantOrderId prefix (letters, digits, dash and underscore, at most 16).
	 */
	public static function order_prefix(): string {
		$prefix = self::get( 'order_prefix', self::DEFAULT_PREFIX );
		return 1 === preg_match( '/^[A-Za-z0-9_-]{0,16}$/D', $prefix ) ? $prefix : self::DEFAULT_PREFIX;
	}

	/**
	 * Whether debug lines are written to the WooCommerce log.
	 */
	public static function debug(): bool {
		return 'yes' === self::get( 'debug', 'no' );
	}

	/**
	 * The stored API key and webhook signing secret.
	 *
	 * @return array{api_key: string, webhook_secret: string}
	 */
	public static function credentials(): array {
		$value = get_option( self::CREDENTIALS_OPTION, array() );
		$value = is_array( $value ) ? $value : array();
		return array(
			'api_key'        => is_string( $value['api_key'] ?? null ) ? $value['api_key'] : '',
			'webhook_secret' => is_string( $value['webhook_secret'] ?? null ) ? $value['webhook_secret'] : '',
		);
	}

	/**
	 * Stores the API key and webhook signing secret (never autoloaded).
	 *
	 * @param string $api_key        API key.
	 * @param string $webhook_secret Webhook signing secret.
	 */
	public static function save_credentials( #[\SensitiveParameter] string $api_key, #[\SensitiveParameter] string $webhook_secret ): void {
		update_option(
			self::CREDENTIALS_OPTION,
			array(
				'api_key'        => $api_key,
				'webhook_secret' => $webhook_secret,
			),
			false
		);
	}

	/**
	 * The per-install store id, or an empty string before the first save.
	 */
	public static function store_id(): string {
		$value = get_option( self::STORE_ID_OPTION, '' );
		return is_string( $value ) ? $value : '';
	}

	/**
	 * Stores the store id.
	 *
	 * @param string $store_id Store id generated by the core.
	 */
	public static function save_store_id( string $store_id ): void {
		update_option( self::STORE_ID_OPTION, $store_id, false );
	}

	/**
	 * Merges values into the WooCommerce gateway option.
	 *
	 * @param array<string, mixed> $values Values to set.
	 */
	public static function update( array $values ): void {
		update_option( self::OPTION, array_merge( self::all(), $values ) );
	}

	/**
	 * Removes the settings and the credentials (uninstall only).
	 *
	 * The store id is kept on purpose: it is not a secret, and every Liddie payment created by
	 * this store carries it in its metadata. The orders it binds stay in the database after an
	 * uninstall, so a reinstall must recognise their payments (a new id would leave every paid
	 * in-flight order to manual review).
	 */
	public static function delete_all(): void {
		delete_option( self::OPTION );
		delete_option( self::CREDENTIALS_OPTION );
	}
}
