<?php
/**
 * Liddie minimum order amounts, cached for the checkout.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Checkout;

use Liddie\WooCommerce\CoreFactory;
use Liddie\WooCommerce\Settings\GatewayOptions;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Support\Decimal;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the minimum order of each accepted currency through the core (one public request
 * per currency) and caches it for ten minutes. The minimums only drive what the checkout
 * shows ("Minimum 25.00 USD", a disabled choice); they never decide anything about money,
 * and a minimum that cannot be read never hides or disables a choice: the payment request
 * itself is the final word.
 */
final class Minimums {

	private const TTL         = 600;
	private const UNKNOWN_TTL = 120;
	private const UNKNOWN     = 'unknown';

	/**
	 * Minimum in USD per ticker; null when unknown.
	 *
	 * @param list<string> $tickers Accepted tickers.
	 * @return array<string, string|null>
	 */
	public static function for_tickers( array $tickers ): array {
		$environment = GatewayOptions::get( 'environment', 'sandbox' );
		$minimums    = array();
		foreach ( $tickers as $ticker ) {
			$key    = 'liddie_wc_min_' . md5( $environment . '|' . $ticker );
			$cached = get_transient( $key );
			if ( is_string( $cached ) ) {
				$minimums[ $ticker ] = self::UNKNOWN === $cached ? null : $cached;
				continue;
			}
			$check   = CoreFactory::core( $ticker )->minimumChecker()->check( 'USD', '0.01' );
			$minimum = $check->minimumUsd;
			if ( null !== $minimum && ! Decimal::isPlainDecimal( $minimum ) ) {
				$minimum = null;
			}
			set_transient( $key, $minimum ?? self::UNKNOWN, null === $minimum ? self::UNKNOWN_TTL : self::TTL );
			$minimums[ $ticker ] = $minimum;
		}
		return $minimums;
	}

	/**
	 * Whether a USD total is certainly below a known minimum.
	 *
	 * @param string      $currency    ISO currency of the total.
	 * @param string      $total       Plain decimal total.
	 * @param string|null $minimum_usd Minimum in USD, or null when unknown.
	 */
	public static function is_below( string $currency, string $total, ?string $minimum_usd ): bool {
		if ( null === $minimum_usd || 'USD' !== strtoupper( $currency ) || ! Decimal::isPlainDecimal( $total ) ) {
			return false;
		}
		return Decimal::compare( $total, $minimum_usd ) < 0;
	}
}
