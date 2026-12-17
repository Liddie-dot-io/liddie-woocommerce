<?php
/**
 * The Liddie currencies the plugin can offer.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Checkout;

defined( 'ABSPATH' ) || exit;

/**
 * Catalog of Liddie currency tickers with their display names and icons. Coin and network
 * names are proper nouns and are not translated. The minimum order of each currency is
 * never hard-coded here: it is read from Liddie (see Minimums).
 */
final class Currencies {

	/**
	 * Ticker => [coin, network or null, icon file in assets/images/coins].
	 *
	 * @var array<string, array{0: string, 1: string|null, 2: string}>
	 */
	private const CATALOG = array(
		'BTC'          => array( 'Bitcoin', null, 'btc' ),
		'ETH'          => array( 'Ether', 'Ethereum', 'eth' ),
		'ETH_BASE'     => array( 'Ether', 'Base', 'base' ),
		'LTC'          => array( 'Litecoin', null, 'ltc' ),
		'BCH'          => array( 'Bitcoin Cash', null, 'bch' ),
		'DOGE'         => array( 'Dogecoin', null, 'doge' ),
		'DASH'         => array( 'Dash', null, 'dash' ),
		'XRP'          => array( 'XRP', null, 'xrp' ),
		'SOL'          => array( 'Solana', null, 'sol' ),
		'TRX'          => array( 'TRON', null, 'trx' ),
		'BNB'          => array( 'BNB', 'BNB Chain', 'bnb' ),
		'AVAX'         => array( 'Avalanche', null, 'avax' ),
		'MATIC'        => array( 'POL', 'Polygon', 'matic' ),
		'USDT_TRC20'   => array( 'USDT', 'TRON', 'usdt' ),
		'USDT_ERC20'   => array( 'USDT', 'Ethereum', 'usdt' ),
		'USDT_POLYGON' => array( 'USDT', 'Polygon', 'usdt' ),
		'USDT_BSC'     => array( 'USDT', 'BNB Chain', 'usdt' ),
		'USDT_AVAX'    => array( 'USDT', 'Avalanche', 'usdt' ),
		'USDT_BASE'    => array( 'USDT', 'Base', 'usdt' ),
		'USDC_ERC20'   => array( 'USDC', 'Ethereum', 'usdc' ),
		'USDC_POLYGON' => array( 'USDC', 'Polygon', 'usdc' ),
		'USDC_AVAX'    => array( 'USDC', 'Avalanche', 'usdc' ),
		'USDC_SOL'     => array( 'USDC', 'Solana', 'usdc' ),
	);

	/**
	 * Whether a value is a known Liddie ticker.
	 *
	 * @param string $ticker Candidate ticker.
	 */
	public static function is_ticker( string $ticker ): bool {
		return array_key_exists( $ticker, self::CATALOG );
	}

	/**
	 * Every known ticker, in catalog order.
	 *
	 * @return list<string>
	 */
	public static function tickers(): array {
		return array_keys( self::CATALOG );
	}

	/**
	 * Display name, for example "USDT (TRON)" or "Bitcoin".
	 *
	 * @param string $ticker Ticker.
	 */
	public static function label( string $ticker ): string {
		$entry = self::CATALOG[ $ticker ] ?? null;
		if ( null === $entry ) {
			return $ticker;
		}
		return null === $entry[1] ? $entry[0] : $entry[0] . ' (' . $entry[1] . ')';
	}

	/**
	 * Coin name without the network, for example "USDT".
	 *
	 * @param string $ticker Ticker.
	 */
	public static function coin( string $ticker ): string {
		return self::CATALOG[ $ticker ][0] ?? $ticker;
	}

	/**
	 * Network name, or null for a coin on its own chain.
	 *
	 * @param string $ticker Ticker.
	 */
	public static function network( string $ticker ): ?string {
		return self::CATALOG[ $ticker ][1] ?? null;
	}

	/**
	 * Icon path relative to the plugin root.
	 *
	 * @param string $ticker Ticker.
	 */
	public static function icon_path( string $ticker ): string {
		return 'assets/images/coins/' . ( self::CATALOG[ $ticker ][2] ?? 'generic' ) . '.svg';
	}

	/**
	 * Options for an admin select: ticker => label.
	 *
	 * @return array<string, string>
	 */
	public static function options(): array {
		$options = array();
		foreach ( array_keys( self::CATALOG ) as $ticker ) {
			$options[ $ticker ] = self::label( $ticker );
		}
		return $options;
	}
}
