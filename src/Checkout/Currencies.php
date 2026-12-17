<?php
/**
 * The Liddie currencies the plugin can offer.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Checkout;

use LiddieWooCommerce\Vendor\Liddie\PluginCore\I18n\Terms;

defined( 'ABSPATH' ) || exit;

/**
 * The Liddie currencies, read from the core's one term table (Terms::COINS): the same names
 * ("USDT (Tron)", "BTC (Bitcoin)") and the same icons as every other Liddie store plugin. Coin
 * and network names are proper nouns and are not translated. The minimum order of each
 * currency is never hard-coded here: it is read from Liddie (see Minimums).
 */
final class Currencies {

	/** Where the core bundle keeps its coin icons, relative to the plugin root. */
	public const ICON_DIR = 'lib/liddie-core/assets/coins/';

	/**
	 * Whether a value is a known Liddie ticker.
	 *
	 * @param string $ticker Candidate ticker.
	 */
	public static function is_ticker( string $ticker ): bool {
		return Terms::isTicker( $ticker );
	}

	/**
	 * Every known ticker, in the order of the Liddie currency registry.
	 *
	 * @return list<string>
	 */
	public static function tickers(): array {
		return Terms::tickers();
	}

	/**
	 * Display name, for example "USDT (Tron)" or "BTC (Bitcoin)".
	 *
	 * @param string $ticker Ticker.
	 */
	public static function label( string $ticker ): string {
		return Terms::displayName( $ticker );
	}

	/**
	 * Icon path relative to the plugin root, or null for an unknown ticker.
	 *
	 * @param string $ticker Ticker.
	 */
	public static function icon_path( string $ticker ): ?string {
		$file = Terms::iconFile( $ticker );
		return null === $file ? null : self::ICON_DIR . $file;
	}

	/**
	 * Options for an admin select: ticker => label.
	 *
	 * @return array<string, string>
	 */
	public static function options(): array {
		$options = array();
		foreach ( Terms::tickers() as $ticker ) {
			$options[ $ticker ] = Terms::displayName( $ticker );
		}
		return $options;
	}
}
