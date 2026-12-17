<?php
/**
 * Access to the WordPress database object for the plugin's own tables.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Every statement of the plugin is written inline as $wpdb->query( $wpdb->prepare( ... ) )
 * with placeholders (%i for the plugin's table names, %d and %s for values) and hits only the
 * plugin's own tables. There is no object cache in front: the compare-and-set rows must be read
 * and written in the database itself.
 */
final class Db {

	/**
	 * The WordPress database object.
	 *
	 * @throws \LogicException Before WordPress connected to the database.
	 */
	public static function wpdb(): \wpdb {
		global $wpdb;
		if ( ! $wpdb instanceof \wpdb ) {
			throw new \LogicException( 'The WordPress database is not available' );
		}
		return $wpdb;
	}

	/**
	 * The affected-row count of a write, or an exception when the write failed.
	 *
	 * @param mixed $result What $wpdb->query() returned.
	 * @throws \RuntimeException When the statement failed or could not be prepared.
	 */
	public static function affected( mixed $result ): int {
		if ( true === $result ) {
			return 0; // Schema statements (DROP) report success without a row count.
		}
		if ( ! is_int( $result ) ) {
			throw new \RuntimeException( 'A plugin table could not be written' );
		}
		return $result;
	}

	/**
	 * A scalar read as a string, or null.
	 *
	 * @param mixed $value What $wpdb->get_var() returned.
	 */
	public static function text( mixed $value ): ?string {
		return is_scalar( $value ) ? (string) $value : null;
	}
}
