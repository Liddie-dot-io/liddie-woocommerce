<?php
/**
 * A refused settings save shows what the merchant typed, next to the error.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Tests\Integration;

use Liddie\WooCommerce\Gateway;
use Liddie\WooCommerce\Settings\GatewayOptions;

final class SettingsRefusedInputTest extends IntegrationCase {

	protected function tearDown(): void {
		try {
			wp_set_current_user( 0 );
			$_POST = array();
			// The refused save queued a settings notice; later tests count notices.
			( new \ReflectionProperty( \WC_Admin_Settings::class, 'errors' ) )->setValue( null, array() );
		} finally {
			parent::tearDown();
		}
	}

	public function test_a_saved_lifetime_shows_in_the_minutes_it_was_typed_in(): void {
		wp_set_current_user( 1 );
		$_POST = array(
			'woocommerce_liddie_enabled'        => '1',
			'woocommerce_liddie_environment'    => 'sandbox',
			'woocommerce_liddie_api_key'        => '',
			'woocommerce_liddie_webhook_secret' => '',
			'woocommerce_liddie_expires_in'     => '45',
			'woocommerce_liddie_order_prefix'   => 'woo-',
		);
		$gateway = new Gateway();
		self::assertTrue( $gateway->process_admin_options() );
		self::assertSame( '2700', GatewayOptions::get( 'expires_in' ), 'stored in seconds' );

		ob_start();
		( new Gateway() )->admin_options();
		$html = (string) ob_get_clean();

		self::assertMatchesRegularExpression( '/name="woocommerce_liddie_expires_in"[^>]*value="45"/', $html, 'shown in minutes, as typed' );
	}

	public function test_a_refused_save_shows_what_the_merchant_typed_with_the_error(): void {
		wp_set_current_user( 1 );
		$before = GatewayOptions::all();
		$_POST  = array(
			'woocommerce_liddie_enabled'        => '1',
			'woocommerce_liddie_title'          => 'Crypto at checkout',
			'woocommerce_liddie_environment'    => 'sandbox',
			'woocommerce_liddie_api_key'        => 'lid_live_0123456789abcdef0123456789abcdef',
			'woocommerce_liddie_webhook_secret' => '',
			'woocommerce_liddie_expires_in'     => '99999',
			'woocommerce_liddie_order_prefix'   => 'bad prefix!',
		);
		$gateway = new Gateway();

		self::assertFalse( $gateway->process_admin_options() );
		ob_start();
		$gateway->admin_options();
		$html = (string) ob_get_clean();

		self::assertSame( $before, GatewayOptions::all(), 'nothing was saved' );
		self::assertMatchesRegularExpression( '/name="woocommerce_liddie_order_prefix"[^>]*value="bad prefix!"/', $html );
		self::assertMatchesRegularExpression( '/name="woocommerce_liddie_expires_in"[^>]*value="99999"/', $html );
		self::assertMatchesRegularExpression( '/name="woocommerce_liddie_title"[^>]*value="Crypto at checkout"/', $html );
		self::assertStringContainsString( 'The order reference prefix may contain letters', $html );
		self::assertStringNotContainsString( 'lid_live_0123456789abcdef', $html, 'a typed key is never written back into the page' );
	}
}
