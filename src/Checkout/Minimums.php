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
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\MinimumHint;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\MinimumThreshold;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\PaymentCreationFailed;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\PublishedMinimums;

defined( 'ABSPATH' ) || exit;

/**
 * The WooCommerce side of the core's PublishedMinimums: one public read of the minimum
 * orders list (no API key), cached in transients, so a coin whose minimum is certainly above
 * the order total is disabled BEFORE the payer clicks, with its "Minimum 23.00 EUR" line.
 *
 * The scheduled reconcile refreshes the list (refresh()), so a checkout render normally reads
 * only the cache; with a cold cache the render makes that one request with the core's short
 * timeout. The currency rules (USD list, EUR figures only from what Liddie stated in a coded
 * refusal, the 0.8 to 1.6 band otherwise) are the core's, not this plugin's.
 *
 * The minimums only drive what the checkout shows. A minimum that cannot be read never hides
 * or disables a coin, and Liddie's answer to the payment request stays the final word.
 */
final class Minimums {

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
	 * The minimum of every accepted coin in the store currency, with ONE read of the list.
	 *
	 * @param list<string> $tickers  Accepted tickers.
	 * @param string       $currency ISO currency of the store.
	 * @return array<string, MinimumThreshold>
	 */
	public static function thresholds( array $tickers, string $currency ): array {
		$service    = self::service();
		$thresholds = array();
		foreach ( $tickers as $ticker ) {
			$thresholds[ $ticker ] = $service->threshold( $ticker, $currency );
		}
		return $thresholds;
	}

	/**
	 * Where a total stands for one coin, with the line to show (see MinimumHint).
	 *
	 * @param MinimumThreshold $threshold From thresholds().
	 * @param string|null      $ticker    Ticker.
	 * @param string           $total     Plain decimal total in the threshold currency.
	 */
	public static function hint( MinimumThreshold $threshold, ?string $ticker, string $total ): MinimumHint {
		$status = PublishedMinimums::status( $threshold, $total );
		$line   = null === $threshold->amount ? null : Terms::minimumLine( $threshold->amount, $threshold->currency );
		return new MinimumHint( $ticker, $status, $threshold->amount, $threshold->currency, $line );
	}

	/**
	 * Reads the list now and keeps it in the cache (scheduled task). Never throws.
	 */
	public static function refresh(): void {
		self::service( self::REFRESH_TIMEOUT_SECONDS )->refresh();
	}

	/**
	 * Remembers what a coded below-minimum refusal stated (the core validates both figures).
	 *
	 * @param PaymentCreationFailed $failure The core's failure.
	 * @param string|null           $ticker  The ticker the payment was requested in, when known.
	 */
	public static function learn( PaymentCreationFailed $failure, ?string $ticker ): void {
		self::service()->learn( $failure, $ticker );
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
		return 'production' === GatewayOptions::get( 'environment', 'sandbox' ) ? Environment::Production : Environment::Sandbox;
	}
}
