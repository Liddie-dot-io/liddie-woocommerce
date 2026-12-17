<?php
/**
 * WordPress transients as the core's cache port.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Checkout;

use LiddieWooCommerce\Vendor\Liddie\PluginCore\Port\Cache;

defined( 'ABSPATH' ) || exit;

/**
 * The core's Cache port over the transient API, so a persistent object cache is used when
 * the store has one. Every key gets the plugin's "liddie_wc_" prefix, which the uninstall
 * sweep removes. The core stamps and re-validates every value it reads back, so a transient
 * that outlives its lifetime or was tampered with only costs one more request.
 */
final class TransientCache implements Cache {

	public const PREFIX = 'liddie_wc_';

	/**
	 * The stored value, or null.
	 *
	 * @param string $key Core key.
	 */
	public function get( string $key ): ?string {
		$value = get_transient( self::PREFIX . $key );
		return is_string( $value ) ? $value : null;
	}

	/**
	 * Stores a value.
	 *
	 * @param string $key         Core key.
	 * @param string $value       Value written by the core.
	 * @param int    $ttl_seconds Lifetime.
	 */
	public function set( string $key, string $value, int $ttl_seconds ): void {
		set_transient( self::PREFIX . $key, $value, max( 1, $ttl_seconds ) );
	}

	/**
	 * Removes a value.
	 *
	 * @param string $key Core key.
	 */
	public function delete( string $key ): void {
		delete_transient( self::PREFIX . $key );
	}
}
