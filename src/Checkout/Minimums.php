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
use LiddieWooCommerce\Vendor\Liddie\Http\TransportException;
use LiddieWooCommerce\Vendor\Liddie\LiddieClient;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\MinimumAmountChecker;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\MinimumCheck;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Support\Decimal;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the minimum order of every currency with ONE public request (the list endpoint,
 * no API key) and caches each minimum. The scheduled reconcile refreshes the cache every
 * ten minutes, so a checkout render normally reads only the cache; when the cache is cold
 * the render makes that one request with a short timeout, never one per currency.
 *
 * The minimums only drive what the checkout shows ("Minimum 25.00 USD", a disabled choice);
 * they never decide anything about money, and a minimum that cannot be read never hides or
 * disables a choice: the payment request itself is the final word.
 */
final class Minimums {

	/** Cache lifetime: longer than the reconcile interval that refreshes it. */
	private const TTL         = 900;
	private const UNKNOWN_TTL = 120;
	private const UNKNOWN     = 'unknown';

	/** Timeout of the one cold-cache read made while a checkout renders. */
	private const RENDER_TIMEOUT_SECONDS = 2.0;

	/** Timeout of the scheduled refresh. */
	private const REFRESH_TIMEOUT_SECONDS = 10.0;

	/**
	 * Minimum in USD per ticker; null when unknown.
	 *
	 * @param list<string> $tickers Accepted tickers.
	 * @return array<string, string|null>
	 */
	public static function for_tickers( array $tickers ): array {
		$minimums = array();
		$missing  = array();
		foreach ( $tickers as $ticker ) {
			$cached = get_transient( self::cache_key( $ticker ) );
			if ( is_string( $cached ) ) {
				$minimums[ $ticker ] = self::UNKNOWN === $cached ? null : $cached;
			} else {
				$missing[] = $ticker;
			}
		}
		if ( array() !== $missing ) {
			$minimums = array_merge( $minimums, self::refresh( $missing, self::RENDER_TIMEOUT_SECONDS ) );
		}
		$ordered = array();
		foreach ( $tickers as $ticker ) {
			$ordered[ $ticker ] = $minimums[ $ticker ] ?? null;
		}
		return $ordered;
	}

	/**
	 * Reads every minimum with one request and caches the ones asked for. A failed read caches
	 * "unknown" for two minutes, so an unreachable Liddie costs one short request per two
	 * minutes at most.
	 *
	 * @param list<string> $tickers         Tickers to cache.
	 * @param float        $timeout_seconds Request timeout.
	 * @return array<string, string|null>
	 */
	public static function refresh( array $tickers, float $timeout_seconds = self::REFRESH_TIMEOUT_SECONDS ): array {
		$all      = self::read_all( $timeout_seconds );
		$minimums = array();
		foreach ( $tickers as $ticker ) {
			$minimum             = null === $all ? null : ( $all[ $ticker ] ?? null );
			$minimums[ $ticker ] = $minimum;
			set_transient( self::cache_key( $ticker ), $minimum ?? self::UNKNOWN, null === $minimum ? self::UNKNOWN_TTL : self::TTL );
		}
		return $minimums;
	}

	/**
	 * Where a total stands against a currency's minimum: MinimumCheck::BELOW (certainly
	 * below: disable the choice), UNCERTAIN (a EUR total inside the exchange-rate band: show
	 * the minimum, keep the choice), MET or UNKNOWN.
	 *
	 * @param string      $currency    ISO currency of the total (USD or EUR).
	 * @param string      $total       Plain decimal total.
	 * @param string|null $minimum_usd Minimum in USD, or null when unknown.
	 */
	public static function status( string $currency, string $total, ?string $minimum_usd ): string {
		if ( null === $minimum_usd || ! Decimal::isPlainDecimal( $total ) || ! Decimal::isPlainDecimal( $minimum_usd ) ) {
			return MinimumCheck::UNKNOWN;
		}
		return MinimumAmountChecker::compare( strtoupper( $currency ), $total, $minimum_usd );
	}

	/**
	 * Whether a total is certainly below a known minimum (USD exactly, EUR through the core's
	 * deliberately wide exchange-rate band).
	 *
	 * @param string      $currency    ISO currency of the total.
	 * @param string      $total       Plain decimal total.
	 * @param string|null $minimum_usd Minimum in USD, or null when unknown.
	 */
	public static function is_below( string $currency, string $total, ?string $minimum_usd ): bool {
		return MinimumCheck::BELOW === self::status( $currency, $total, $minimum_usd );
	}

	/**
	 * Whether the minimum should be shown next to the choice (below or possibly below).
	 *
	 * @param string      $currency    ISO currency of the total.
	 * @param string      $total       Plain decimal total.
	 * @param string|null $minimum_usd Minimum in USD, or null when unknown.
	 */
	public static function shows_minimum( string $currency, string $total, ?string $minimum_usd ): bool {
		return in_array( self::status( $currency, $total, $minimum_usd ), array( MinimumCheck::BELOW, MinimumCheck::UNCERTAIN ), true );
	}

	/**
	 * Parses the public list answer: rows of {currency, minAmountUsd}. Anything malformed
	 * (wrong types, non-positive or non-finite figures, odd tickers) is dropped.
	 *
	 * @param string $raw Response body.
	 * @return array<string, string> Minimum in USD per ticker.
	 */
	public static function parse_list( string $raw ): array {
		$decoded = json_decode( $raw, true );
		$rows    = is_array( $decoded ) && is_array( $decoded['data'] ?? null ) ? $decoded['data'] : array();
		$result  = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || ! is_string( $row['currency'] ?? null ) || 1 !== preg_match( '/^[A-Z0-9_]{2,20}$/D', $row['currency'] ) ) {
				continue;
			}
			$minimum = Decimal::fromJsonNumber( $row['minAmountUsd'] ?? null );
			if ( null !== $minimum && Decimal::isPositive( $minimum ) ) {
				$result[ $row['currency'] ] = $minimum;
			}
		}
		return $result;
	}

	/**
	 * One public GET of the list endpoint; null when it failed.
	 *
	 * @param float $timeout_seconds Request timeout.
	 * @return array<string, string>|null
	 */
	private static function read_all( float $timeout_seconds ): ?array {
		$environment = 'production' === GatewayOptions::get( 'environment', 'sandbox' ) ? 'production' : 'sandbox';
		$url         = LiddieClient::ENVIRONMENTS[ $environment ]['apiBase'] . '/api/v1/min-orders';
		try {
			[ $status, $raw ] = CoreFactory::transport()->send(
				'GET',
				$url,
				array(
					'Accept'     => 'application/json',
					'User-Agent' => 'liddie-for-woocommerce/' . LIDDIE_WC_VERSION,
				),
				null,
				$timeout_seconds
			);
		} catch ( TransportException $e ) {
			CoreFactory::logger()->log( 'warning', 'Could not read the Liddie minimum orders (network)', array( 'exception' => $e::class ) );
			return null;
		}
		if ( $status < 200 || $status >= 300 ) {
			CoreFactory::logger()->log( 'warning', 'Could not read the Liddie minimum orders', array( 'httpStatus' => $status ) );
			return null;
		}
		return self::parse_list( $raw );
	}

	/**
	 * Transient name of one minimum, per environment and store (so the integration tests,
	 * which run with their own store id, never touch the lab's cache).
	 *
	 * @param string $ticker Ticker.
	 */
	private static function cache_key( string $ticker ): string {
		return 'liddie_wc_min_' . md5( GatewayOptions::get( 'environment', 'sandbox' ) . '|' . GatewayOptions::store_id() . '|' . $ticker );
	}
}
