<?php
/**
 * Unit test bootstrap: the plugin's classes with hand-written WordPress fakes, no WordPress.
 *
 * Every fake keeps its state in Liddie\WooCommerce\Tests\Unit\Wp so a test can set it up,
 * make it lie (a WP_Error, a wrong type) and inspect what the plugin did.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'LIDDIE_WC_VERSION', '0.3.2' );
define( 'LIDDIE_WC_FILE', dirname( __DIR__, 2 ) . '/liddie-for-woocommerce.php' );

require dirname( __DIR__, 2 ) . '/vendor/autoload.php';
require dirname( __DIR__, 2 ) . '/lib/liddie-core/autoload.php';

spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix = 'Liddie\\WooCommerce\\';
		if ( ! str_starts_with( $class_name, $prefix ) || str_starts_with( $class_name, $prefix . 'Tests\\' ) ) {
			return;
		}
		$file = dirname( __DIR__, 2 ) . '/src/' . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';
		if ( is_file( $file ) ) {
			require $file;
		}
	}
);

require __DIR__ . '/Wp.php';
require __DIR__ . '/wp-functions.php';
