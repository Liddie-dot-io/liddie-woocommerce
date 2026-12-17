<?php
/**
 * The settings save path against the real WooCommerce settings screen classes.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Tests\Integration;

use Liddie\WooCommerce\Settings\GatewayOptions;
use Liddie\WooCommerce\Settings\SettingsForm;

final class SettingsSaveTest extends IntegrationCase {

	public function test_invalid_input_gives_one_notice_and_inline_errors_without_the_cascade_error(): void {
		// The audit input: a production key in sandbox mode, a non-hex secret, lifetime 99999
		// and the prefix "bad prefix!", with the gateway enabled.
		$before = GatewayOptions::all();
		$post   = array(
			'woocommerce_liddie_enabled'        => '1',
			'woocommerce_liddie_environment'    => 'sandbox',
			'woocommerce_liddie_api_key'        => 'lid_live_0123456789abcdef0123456789abcdef',
			'woocommerce_liddie_webhook_secret' => 'not-hex',
			'woocommerce_liddie_expires_in'     => '99999',
			'woocommerce_liddie_order_prefix'   => 'bad prefix!',
		);

		ob_start();
		$saved = SettingsForm::save( $post, static fn ( string $key ): string => 'woocommerce_liddie_' . $key );
		\WC_Admin_Settings::show_messages();
		$html = (string) ob_get_clean();

		self::assertFalse( $saved );
		self::assertSame( array( 'expires_in', 'order_prefix', 'api_key', 'webhook_secret' ), array_keys( SettingsForm::invalid_fields() ) );
		self::assertSame( 1, substr_count( $html, 'class="error' ), 'one notice, not five' );
		self::assertStringContainsString( 'Correct the highlighted fields (4)', $html );
		self::assertStringNotContainsString( 'before enabling the payment method', $html );
		$fields = SettingsForm::mark_invalid( SettingsForm::fields() );
		self::assertSame( 'true', $fields['expires_in']['custom_attributes']['aria-invalid'] ?? null );
		self::assertSame( 'true', $fields['api_key']['custom_attributes']['aria-invalid'] ?? null );
		self::assertSame( $before, GatewayOptions::all(), 'nothing was saved' );
	}
}
