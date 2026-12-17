<?php
/**
 * The core's logger port over the WooCommerce logger.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Log;

use Liddie\WooCommerce\Settings\GatewayOptions;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Port\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Writes to WooCommerce > Status > Logs under the source "liddie-for-woocommerce". The core
 * always wraps it in its RedactingLogger (keys, secrets, signatures and line breaks are
 * removed before a line gets here). Debug lines are written only when the merchant enables
 * the debug log.
 */
final class WcLogger implements Logger {

	public const SOURCE = 'liddie-for-woocommerce';

	/**
	 * Writes one line.
	 *
	 * @param string                     $level   debug, info, warning, error or critical.
	 * @param string                     $message Message.
	 * @param array<string, scalar|null> $context Structured context.
	 */
	public function log( string $level, string $message, array $context = array() ): void {
		if ( 'debug' === $level && ! GatewayOptions::debug() ) {
			return;
		}
		if ( ! function_exists( 'wc_get_logger' ) ) {
			return;
		}
		wc_get_logger()->log( $level, $message, array( 'source' => self::SOURCE ) + $context );
	}
}
