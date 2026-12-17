<?php
/**
 * uninstall.php against fakes: what it removes and what it keeps.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Tests\Unit;

use Liddie\WooCommerce\Settings\GatewayOptions;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class UninstallTest extends TestCase {

	/**
	 * A transient of the core's minimums cache, as TransientCache names it.
	 */
	private static function core_key( string $what ): string {
		return 'liddie_wc_liddie_min_' . substr( hash( 'sha256', 'sandbox|' . self::STORE_ID . '|' . $what ), 0, 32 );
	}

	private const STORE_ID = 'st-0123456789abcdef01234567';

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_uninstall_removes_every_named_transient_and_keeps_the_store_id(): void {
		require __DIR__ . '/uninstall-fakes.php';
		$GLOBALS['wpdb'] = new \wpdb(); // @phpstan-ignore arguments.count (the recording fake connects to nothing.)
		Wp::reset();
		Wp::$options[ GatewayOptions::STORE_ID_OPTION ]    = self::STORE_ID;
		Wp::$options[ GatewayOptions::CREDENTIALS_OPTION ] = array( 'api_key' => 'k', 'webhook_secret' => 's' );
		Wp::$options[ GatewayOptions::OPTION ]             = array( 'environment' => 'sandbox' );
		$scope = 'sandbox|' . self::STORE_ID . '|';
		$named = array(
			'liddie_wc_min_' . md5( $scope . 'LTC' ),
			'liddie_wc_min_' . md5( $scope . 'BTC|EUR' ),
			'liddie_wc_rate_' . md5( $scope . 'EUR' ),
			self::core_key( 'list' ),
			self::core_key( 'stated|BTC|EUR' ),
			self::core_key( 'rate|EUR' ),
			'liddie_wc_review_count',
			'liddie_wc_display_currency_conflict',
			'liddie_wc_settings_unusable',
		);
		foreach ( $named as $name ) {
			Wp::$transients[ $name ] = '1';
		}
		Wp::$transients['unrelated'] = '1';

		define( 'WP_UNINSTALL_PLUGIN', 'liddie-for-woocommerce/liddie-for-woocommerce.php' );
		require dirname( __DIR__, 2 ) . '/uninstall.php';

		self::assertSame( array( 'unrelated' => '1' ), Wp::$transients, 'named transients go through the API (object cache too)' );
		self::assertSame( self::STORE_ID, GatewayOptions::store_id() );
		self::assertArrayNotHasKey( GatewayOptions::CREDENTIALS_OPTION, Wp::$options );
		self::assertSame( array( 'liddie_wc_reconcile@liddie-for-woocommerce' ), $GLOBALS['liddie_unscheduled'] );
		$queries = implode( "\n", $GLOBALS['wpdb']->queries );
		self::assertStringContainsString( 'DROP TABLE IF EXISTS `wp_liddie_wc_paid_orders`, `wp_liddie_wc_events`', $queries );
		self::assertStringContainsString( "LIKE '\\_transient\\_liddie\\_wc\\_%'", $queries );
	}
}
