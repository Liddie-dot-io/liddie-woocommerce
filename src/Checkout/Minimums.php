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
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\MinimumCheck;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\PaymentCreationFailed;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Support\Decimal;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the minimum order of every currency with ONE public request (the list endpoint,
 * no API key) and caches each minimum. The scheduled reconcile refreshes the cache every
 * ten minutes, so a checkout render normally reads only the cache; when the cache is cold
 * the render makes that one request with a short timeout, never one per currency.
 *
 * The list is published in USD. A store priced in EUR is shown the minimum in EUR, from
 * what Liddie itself stated: a coded AMOUNT_BELOW_MINIMUM refusal carries the minimum in the
 * order currency AND in USD (learn()). The exact figure of that currency is kept for six
 * hours, and the EUR-per-USD rate implied by the two figures converts every other published
 * minimum for twelve hours. Without a learned figure a EUR store shows no amount at all
 * (never a USD figure) and disables only what the core's wide exchange-rate band proves.
 *
 * The minimums only drive what the checkout shows ("Minimum 4.60 EUR", a disabled choice);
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

	/** How long a minimum Liddie stated in the store currency is trusted (seconds). */
	private const STATED_TTL = 21600;

	/** How long a learned exchange rate is used to convert the USD list (seconds). */
	private const RATE_TTL = 43200;

	/** Rates are kept in millionths; anything outside 0.5 to 2 store units per USD is a lie. */
	private const RATE_SCALE = 1000000;
	private const RATE_MIN   = 500000;
	private const RATE_MAX   = 2000000;

	/** A converted (not stated) minimum disables a choice only 2 % below it, and hints up to 2 % above it. */
	private const ESTIMATE_MARGIN_PERCENT = 2;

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
	 * Remembers what a coded below-minimum refusal stated: the exact minimum of the ticker in
	 * the order currency, and the store-currency-per-USD rate implied by its two figures. Both
	 * figures come from the same Liddie answer, already validated by the core.
	 *
	 * @param PaymentCreationFailed $failure The core's failure.
	 * @param string|null           $ticker  The ticker the payment was requested in, when known.
	 */
	public static function learn( PaymentCreationFailed $failure, ?string $ticker ): void {
		if ( PaymentCreationFailed::BELOW_MINIMUM !== $failure->reason || null === $failure->minimumAmount || null === $failure->minimumCurrency ) {
			return;
		}
		$currency = strtoupper( $failure->minimumCurrency );
		$cents    = self::to_cents( $failure->minimumAmount, true );
		if ( null === $cents || $cents < 1 || 1 !== preg_match( '/^[A-Z]{3}$/D', $currency ) ) {
			return;
		}
		if ( null !== $ticker && Currencies::is_ticker( $ticker ) ) {
			set_transient( self::stated_key( $ticker, $currency ), (string) $cents, self::STATED_TTL );
		}
		$usd_cents = null === $failure->minimumUsd ? null : self::to_cents( $failure->minimumUsd, true );
		if ( 'USD' === $currency || null === $usd_cents || $usd_cents < 1 ) {
			return;
		}
		$rate = intdiv( $cents * self::RATE_SCALE, $usd_cents );
		if ( $rate >= self::RATE_MIN && $rate <= self::RATE_MAX ) {
			set_transient( self::rate_key( $currency ), (string) $rate, self::RATE_TTL );
		}
	}

	/**
	 * Forgets every learned figure of this store and environment (uninstall, tests).
	 */
	public static function forget_learned(): void {
		foreach ( array( 'USD', 'EUR' ) as $currency ) {
			delete_transient( self::rate_key( $currency ) );
			foreach ( Currencies::tickers() as $ticker ) {
				delete_transient( self::stated_key( $ticker, $currency ) );
			}
		}
	}

	/**
	 * Forgets every cached and learned minimum of this store and environment (uninstall). Works
	 * with a persistent object cache too, where transients never reach the options table.
	 */
	public static function forget_all(): void {
		self::forget_learned();
		foreach ( Currencies::tickers() as $ticker ) {
			delete_transient( self::cache_key( $ticker ) );
		}
	}

	/**
	 * The minimum of one choice in the store currency, as thresholds in cents that the classic
	 * picker and the blocks script compare the total with (the script does no other arithmetic):
	 *
	 * - amount: the figure to show (two decimals), null when none is known in that currency;
	 * - belowCents: a total under it is certainly below the minimum (the choice is disabled);
	 * - hintCents: a total under it shows the minimum (possibly below, still selectable).
	 *
	 * @param string      $currency    ISO currency of the store.
	 * @param string|null $minimum_usd Published minimum in USD.
	 * @param string|null $ticker      Ticker of the choice (null: the payer picks on Liddie).
	 * @return array{amount: string|null, currency: string, belowCents: int|null, hintCents: int|null}
	 */
	public static function threshold( string $currency, ?string $minimum_usd, ?string $ticker ): array {
		$currency = strtoupper( $currency );
		$none     = array(
			'amount'     => null,
			'currency'   => $currency,
			'belowCents' => null,
			'hintCents'  => null,
		);
		$usd      = null === $minimum_usd ? null : self::to_cents( $minimum_usd, true );
		if ( 'USD' === $currency ) {
			return null === $usd ? $none : self::exact( $usd, $currency );
		}
		if ( 1 !== preg_match( '/^[A-Z]{3}$/D', $currency ) ) {
			return $none;
		}
		$stated = null === $ticker ? false : get_transient( self::stated_key( $ticker, $currency ) );
		if ( is_numeric( $stated ) && (int) $stated > 0 ) {
			return self::exact( (int) $stated, $currency );
		}
		if ( null === $usd ) {
			return $none;
		}
		$rate = get_transient( self::rate_key( $currency ) );
		if ( is_numeric( $rate ) && (int) $rate >= self::RATE_MIN && (int) $rate <= self::RATE_MAX ) {
			$estimate = intdiv( $usd * (int) $rate + self::RATE_SCALE - 1, self::RATE_SCALE );
			return array(
				'amount'     => self::cents_text( $estimate ),
				'currency'   => $currency,
				'belowCents' => intdiv( $estimate * ( 100 - self::ESTIMATE_MARGIN_PERCENT ), 100 ),
				'hintCents'  => intdiv( $estimate * ( 100 + self::ESTIMATE_MARGIN_PERCENT ) + 99, 100 ),
			);
		}
		if ( 'EUR' !== $currency ) {
			return $none;
		}
		// No figure in EUR yet: disable only what the core's wide band proves (1 EUR >= 0.8 USD
		// at worst means a total under minimum / 1.6 is certainly below), and show no amount.
		return array(
			'amount'     => null,
			'currency'   => $currency,
			'belowCents' => intdiv( $usd * 10 + 15, 16 ),
			'hintCents'  => null,
		);
	}

	/**
	 * Where a total stands against a threshold: MinimumCheck::BELOW (disable the choice),
	 * UNCERTAIN (show the minimum, keep the choice), MET or UNKNOWN.
	 *
	 * @param array{amount: string|null, currency: string, belowCents: int|null, hintCents: int|null} $threshold From threshold().
	 * @param string                                                                                  $total     Plain decimal total.
	 * @param string                                                                                  $currency  ISO currency of the total.
	 */
	public static function status( array $threshold, string $total, string $currency ): string {
		$cents = self::to_cents( $total, false );
		if ( null === $cents || strtoupper( $currency ) !== $threshold['currency'] ) {
			return MinimumCheck::UNKNOWN;
		}
		if ( null !== $threshold['belowCents'] && $cents < $threshold['belowCents'] ) {
			return MinimumCheck::BELOW;
		}
		if ( null !== $threshold['hintCents'] && $cents < $threshold['hintCents'] ) {
			return MinimumCheck::UNCERTAIN;
		}
		return null === $threshold['belowCents'] && null === $threshold['hintCents'] ? MinimumCheck::UNKNOWN : MinimumCheck::MET;
	}

	/**
	 * Thresholds of a minimum known exactly in the store currency.
	 *
	 * @param int    $cents    Minimum in cents.
	 * @param string $currency ISO currency.
	 * @return array{amount: string, currency: string, belowCents: int, hintCents: int}
	 */
	private static function exact( int $cents, string $currency ): array {
		return array(
			'amount'     => self::cents_text( $cents ),
			'currency'   => $currency,
			'belowCents' => $cents,
			'hintCents'  => $cents,
		);
	}

	/**
	 * A plain decimal to whole cents (rounded up for a minimum, down for a total), or null.
	 *
	 * @param string $value Plain decimal.
	 * @param bool   $up    Round a fraction of a cent up.
	 */
	public static function to_cents( string $value, bool $up ): ?int {
		if ( 1 !== preg_match( '/^(\d{1,9})(?:\.(\d{1,8}))?$/D', $value, $parts ) ) {
			return null;
		}
		$fraction = $parts[2] ?? '';
		$cents    = (int) $parts[1] * 100 + (int) substr( str_pad( $fraction, 2, '0' ), 0, 2 );
		if ( $up && '' !== trim( substr( $fraction, 2 ), '0' ) ) {
			++$cents;
		}
		return $cents;
	}

	/**
	 * Cents as "4.60".
	 *
	 * @param int $cents Cents.
	 */
	public static function cents_text( int $cents ): string {
		return intdiv( $cents, 100 ) . '.' . str_pad( (string) ( $cents % 100 ), 2, '0', STR_PAD_LEFT );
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

	/**
	 * Transient name of a minimum Liddie stated for a ticker in a fiat currency.
	 *
	 * @param string $ticker   Ticker.
	 * @param string $currency ISO currency.
	 */
	private static function stated_key( string $ticker, string $currency ): string {
		return 'liddie_wc_min_' . md5( GatewayOptions::get( 'environment', 'sandbox' ) . '|' . GatewayOptions::store_id() . '|' . $ticker . '|' . $currency );
	}

	/**
	 * Transient name of the learned rate of a fiat currency per USD.
	 *
	 * @param string $currency ISO currency.
	 */
	private static function rate_key( string $currency ): string {
		return 'liddie_wc_rate_' . md5( GatewayOptions::get( 'environment', 'sandbox' ) . '|' . GatewayOptions::store_id() . '|' . $currency );
	}
}
