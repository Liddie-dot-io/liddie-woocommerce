<?php
/**
 * Builds the shared Liddie core with this plugin's adapters.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce;

use Liddie\WooCommerce\Http\PaymentStatusRecorder;
use Liddie\WooCommerce\Http\WpTransport;
use Liddie\WooCommerce\Log\WcLogger;
use Liddie\WooCommerce\Settings\CheckoutSettingsStore;
use Liddie\WooCommerce\Settings\OptionSettingsStore;
use Liddie\WooCommerce\Store\OrderRepository;
use Liddie\WooCommerce\Store\ProcessedEventsTable;
use LiddieWooCommerce\Vendor\Liddie\Http\Transport;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Api\ApiFactory;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Api\ApiFailure;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Api\LiddieApi;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain\Settings;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Log\RedactingLogger;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\PluginCore;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Port\Clock;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Port\Logger;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Support\SystemClock;

defined( 'ABSPATH' ) || exit;

/**
 * The composition root of the adapter. Every entry point (checkout, webhook, return page,
 * reconcile, admin) gets its PluginCore here, so all of them share the same ports.
 */
final class CoreFactory {

	/** Platform name written into every payment's metadata. */
	public const PLATFORM = 'woocommerce';

	/**
	 * Transport factory installed by the integration tests (never in production).
	 *
	 * @var (\Closure(): Transport)|null
	 */
	private static ?\Closure $test_transport = null;

	/**
	 * Clock installed by the integration tests (never in production).
	 *
	 * @var Clock|null
	 */
	private static ?Clock $test_clock = null;

	/**
	 * Orders the integration tests own (never set in production).
	 *
	 * @var (\Closure(): list<int>)|null
	 */
	private static ?\Closure $test_order_scope = null;

	/**
	 * The core, optionally for a checkout in a currency the payer picked.
	 *
	 * @param string|null $pay_currency Ticker the payer picked at checkout, already validated.
	 */
	public static function core( ?string $pay_currency = null ): PluginCore {
		$settings = new OptionSettingsStore();
		$clock    = self::$test_clock ?? new SystemClock();
		return PluginCore::create(
			null === $pay_currency ? $settings : new CheckoutSettingsStore( $settings, $pay_currency ),
			self::orders(),
			new ProcessedEventsTable(),
			new WcLogger(),
			self::PLATFORM,
			$clock,
			new ApiFactory( $clock, self::transport_factory() )
		);
	}

	/**
	 * A Liddie API client for the stored settings (same transport and clock as the core).
	 *
	 * @param Settings $settings Stored settings.
	 * @throws ApiFailure When the stored key is missing or malformed.
	 */
	public static function api( Settings $settings ): LiddieApi {
		return ( new ApiFactory( self::$test_clock ?? new SystemClock(), self::transport_factory() ) )->create( $settings );
	}

	/**
	 * The settings port.
	 */
	public static function settings(): OptionSettingsStore {
		return new OptionSettingsStore();
	}

	/**
	 * The order port.
	 */
	public static function orders(): OrderRepository {
		return new OrderRepository( self::$test_order_scope );
	}

	/**
	 * The HTTP transport every Liddie request goes through (the test double in the tests).
	 */
	public static function transport(): Transport {
		return ( self::transport_factory() )();
	}

	/**
	 * The clock every Liddie service uses (the fake one in the integration tests).
	 */
	public static function clock(): Clock {
		return self::$test_clock ?? new SystemClock();
	}

	/**
	 * The plugin logger, always redacting.
	 */
	public static function logger(): Logger {
		return RedactingLogger::wrap( new WcLogger() );
	}

	/**
	 * Replaces the HTTP transport and the clock in integration tests. Refused unless the
	 * test bootstrap defined LIDDIE_WC_TESTING, so production can never be redirected.
	 *
	 * @param (\Closure(): Transport)|null $transport_factory Factory of fake transports, null to restore.
	 * @param Clock|null                   $clock             Fake clock, null to restore.
	 * @param (\Closure(): list<int>)|null $order_scope       Orders the reconcile may see, null to restore.
	 * @throws \LogicException Outside the test suite.
	 */
	public static function use_test_doubles( ?\Closure $transport_factory, ?Clock $clock = null, ?\Closure $order_scope = null ): void {
		if ( ! defined( 'LIDDIE_WC_TESTING' ) || true !== LIDDIE_WC_TESTING ) {
			throw new \LogicException( 'Test doubles are only available in the test suite' );
		}
		self::$test_transport   = $transport_factory;
		self::$test_clock       = $clock;
		self::$test_order_scope = $order_scope;
	}

	/**
	 * Production transport: the WordPress HTTP API, observed by the status recorder.
	 *
	 * @return \Closure(): Transport
	 */
	private static function transport_factory(): \Closure {
		$recorder = new PaymentStatusRecorder( self::orders(), self::logger() );
		$observer = \Closure::fromCallable( array( $recorder, 'observe' ) );
		$test     = self::$test_transport;
		if ( null !== $test ) {
			return static fn (): Transport => new ObservedTransport( $test(), $observer );
		}
		return static fn (): Transport => new WpTransport( $observer );
	}
}
