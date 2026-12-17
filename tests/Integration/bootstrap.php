<?php
/**
 * Integration bootstrap: loads the lab WordPress with the plugin active, then puts the
 * plugin into test mode (fake Liddie transport, fixture credentials held in memory only).
 * The lab's stored settings are never written, so the lab instance keeps working against
 * the sandbox while the suite runs and after it.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

const LIDDIE_WC_TESTING = true;

$wp_root = getenv( 'WP_ROOT' ) ?: '/var/www/html';
if ( ! is_file( $wp_root . '/wp-load.php' ) ) {
	fwrite( STDERR, "Run the integration tests inside the lab WordPress container.\n" );
	exit( 1 );
}

$_SERVER['HTTP_HOST']   = '127.0.0.1';
$_SERVER['SERVER_NAME'] = '127.0.0.1';
$_SERVER['REQUEST_URI'] = '/';
define( 'WP_USE_THEMES', false );
require $wp_root . '/wp-load.php';

require dirname( __DIR__, 2 ) . '/vendor/autoload.php';
require __DIR__ . '/RoutedTransport.php';
require __DIR__ . '/IntegrationCase.php';

if ( ! class_exists( \Liddie\WooCommerce\Plugin::class ) || ! function_exists( 'WC' ) ) {
	fwrite( STDERR, "WooCommerce and Liddie for WooCommerce must be active in the lab.\n" );
	exit( 1 );
}

// The plugin's options are served from memory for the whole run (filters, never the
// database), so a live checkout or webhook of the lab running at the same time keeps
// seeing the real settings, and a killed run cannot leave fixture values behind.
\Liddie\WooCommerce\Tests\Integration\IntegrationCase::isolate_plugin_options();
