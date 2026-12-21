<?php
/**
 * Liddie minimum order amounts for the checkout, through the core's prefetch.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Checkout;

use Liddie\WooCommerce\CoreFactory;
use Liddie\WooCommerce\Http\WpTransport;
use Liddie\WooCommerce\Settings\GatewayOptions;
use LiddieWooCommerce\Vendor\Liddie\Http\Transport;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain\Environment;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\I18n\Terms;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\PaymentCreationFailed;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\PublishedMinimums;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Support\Decimal;

defined( 'ABSPATH' ) || exit;

/**
 * The WooCommerce side of the core's PublishedMinimums: one public read of the minimum
 * orders list (no API key), cached in transients, so a coin whose minimum is certainly above
 * the order total is disabled BEFORE the payer clicks, with its "Minimum 23.00 EUR" line.
 *
 * The scheduled reconcile refreshes the list (refresh()), so a checkout render normally reads
 * only the cache; with a cold cache the render makes that one request with the core's short
 * timeout. The list is read in the store currency (min-orders?fiat=USD|EUR), whose exact
 * minimumAmount is the floor Liddie enforces; the currency rules (that figure when Liddie
 * states it, otherwise the USD list with the 0.8 to 1.6 band) are the core's, not this plugin's.
 *
 * The minimums only drive what the checkout shows. A minimum that cannot be read never hides
 * or disables a coin, and Liddie's answer to the payment request stays the final word.
 */
final class Minimums {

	/**
	 * The total passed to the core when the order or cart total cannot be read exactly: the core
	 * reads it as no total (status UNKNOWN, nothing disabled, no refusal mark written).
	 */
	public const UNKNOWN_TOTAL = '';

	/** Timeout of the scheduled refresh (the core caps any timeout at 5 seconds). */
	private const REFRESH_TIMEOUT_SECONDS = 5.0;

	/**
	 * The core prefetch for this store and environment.
	 *
	 * @param float          $timeout_seconds Request timeout.
	 * @param Transport|null $transport       Transport (the plugin's own by default).
	 */
	public static function service( float $timeout_seconds = PublishedMinimums::DEFAULT_TIMEOUT_SECONDS, ?Transport $transport = null ): PublishedMinimums {
		return new PublishedMinimums(
			$transport ?? CoreFactory::transport(),
			new TransientCache(),
			CoreFactory::clock(),
			CoreFactory::logger(),
			self::environment(),
			GatewayOptions::store_id(),
			$timeout_seconds
		);
	}

	/**
	 * An order or cart total as the exact decimal the core compares, never through a float
	 * format: a plain decimal string as it is (normalized, never rounded); a number rounded to
	 * the decimals the store keeps prices in (wc_get_price_decimals(), the same precision the
	 * total sent to Liddie has, OrderRepository::plain_total()), and at least the order
	 * currency's ISO 4217 minor units, then written as its shortest decimal (the core's
	 * Decimal::fromJsonNumber()). So a float sum such as 22.999999999999996 reads as 23, not as
	 * 22.99 one cent low. Anything else (negative, "1e3", "12,50", NaN, null, an array) is
	 * UNKNOWN_TOTAL, which never disables a coin.
	 *
	 * @param mixed  $raw      What WooCommerce returned (get_total( 'edit' ) is a string or a float).
	 * @param string $currency ISO currency of the total.
	 */
	public static function exact_total( mixed $raw, string $currency ): string {
		if ( is_string( $raw ) ) {
			$text = trim( $raw );
			return Decimal::isPlainDecimal( $text ) ? Decimal::normalize( $text ) : self::UNKNOWN_TOTAL;
		}
		if ( is_float( $raw ) && is_finite( $raw ) ) {
			$raw = round( $raw, self::total_decimals( $currency ) );
		}
		return Decimal::fromJsonNumber( $raw ) ?? self::UNKNOWN_TOTAL;
	}

	/**
	 * Decimals a float total is rounded to: the store's price decimals, at least the
	 * currency's minor units, at most 8.
	 *
	 * @param string $currency ISO currency of the total.
	 */
	public static function total_decimals( string $currency ): int {
		$store = function_exists( 'wc_get_price_decimals' ) ? (int) wc_get_price_decimals() : 0;
		return max( 0, min( 8, max( $store, Terms::fiatDecimals( $currency ) ) ) );
	}

	/**
	 * Reads the list in the store currency now and keeps it in the cache (scheduled task), so
	 * the checkout, which asks for that same currency's list, reads only the cache. Never throws.
	 *
	 * @param string|null $currency ISO store currency; the WooCommerce store currency by default.
	 */
	public static function refresh( ?string $currency = null ): void {
		$currency ??= function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : null;
		self::service( self::REFRESH_TIMEOUT_SECONDS )->refresh( $currency );
	}

	/**
	 * Remembers a below-minimum refusal of an order total (the core's rememberRefusal()): the
	 * figure Liddie stated when it can be kept, otherwise a short "refused without a figure"
	 * mark, so the next checkout of that coin, currency and total disables the coin before the
	 * click. The core validates every figure; anything else is ignored. Never throws.
	 *
	 * @param PaymentCreationFailed $failure  The core's failure.
	 * @param string|null           $ticker   The ticker the payment was requested in, when known.
	 * @param string                $currency ISO currency of the order.
	 * @param string                $total    Exact decimal order total, or UNKNOWN_TOTAL.
	 * @return bool Whether the next checkout of this total shows the coin as below its minimum.
	 */
	public static function remember_refusal( PaymentCreationFailed $failure, ?string $ticker, string $currency, string $total ): bool {
		return self::service()->rememberRefusal( $failure, $ticker, $currency, $total );
	}

	/**
	 * Forgets the cached list and every learned figure of this store and environment
	 * (uninstall, tests). Makes no request.
	 */
	public static function forget_all(): void {
		// forget() sends nothing: a plain transport without the status observer is enough.
		self::service( PublishedMinimums::DEFAULT_TIMEOUT_SECONDS, new WpTransport() )->forget();
		// The transients of 0.2.0 and earlier (the plugin's own cache before the core had one).
		$scope = GatewayOptions::get( 'environment', 'sandbox' ) . '|' . GatewayOptions::store_id() . '|';
		foreach ( array( 'USD', 'EUR' ) as $currency ) {
			delete_transient( 'liddie_wc_rate_' . md5( $scope . $currency ) );
		}
		foreach ( Currencies::tickers() as $ticker ) {
			delete_transient( 'liddie_wc_min_' . md5( $scope . $ticker ) );
			foreach ( array( 'USD', 'EUR' ) as $currency ) {
				delete_transient( 'liddie_wc_min_' . md5( $scope . $ticker . '|' . $currency ) );
			}
		}
	}

	/**
	 * The configured environment.
	 */
	private static function environment(): Environment {
		return GatewayOptions::is_sandbox() ? Environment::Sandbox : Environment::Production;
	}
}
