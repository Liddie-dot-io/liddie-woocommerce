<?php
/**
 * Settings stores and the webhook header normalisation.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Tests\Unit;

use Liddie\WooCommerce\Settings\CheckoutSettingsStore;
use Liddie\WooCommerce\Settings\GatewayOptions;
use Liddie\WooCommerce\Settings\OptionSettingsStore;
use Liddie\WooCommerce\Webhook\WebhookController;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain\Environment;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain\Settings;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Port\SettingsStore;
use PHPUnit\Framework\TestCase;

final class SettingsTest extends TestCase {

	private const KEY    = 'lid_test_0123456789abcdef0123456789abcdef';
	private const SECRET = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

	protected function setUp(): void {
		Wp::reset();
	}

	private static function configure( array $values = array() ): void {
		Wp::$options[ GatewayOptions::STORE_ID_OPTION ]    = 'st-0123456789abcdef01234567';
		Wp::$options[ GatewayOptions::CREDENTIALS_OPTION ] = array( 'api_key' => self::KEY, 'webhook_secret' => self::SECRET );
		Wp::$options[ GatewayOptions::OPTION ]             = $values + array( 'enabled' => 'yes', 'environment' => 'sandbox' );
	}

	public function test_uninstall_keeps_the_store_id_so_a_reinstall_recognises_its_payments(): void {
		self::configure();
		GatewayOptions::delete_all();
		self::assertSame( 'st-0123456789abcdef01234567', GatewayOptions::store_id() );
		self::assertArrayNotHasKey( GatewayOptions::CREDENTIALS_OPTION, Wp::$options, 'the credentials are removed' );
		self::assertArrayNotHasKey( GatewayOptions::OPTION, Wp::$options );
	}

	public function test_nothing_is_configured_before_the_first_save(): void {
		self::assertNull( ( new OptionSettingsStore() )->load() );
	}

	public function test_loads_a_complete_configuration(): void {
		self::configure( array( 'currencies' => array( 'USDT_TRC20' ), 'expires_in' => '3600' ) );
		$settings = ( new OptionSettingsStore() )->load();
		self::assertNotNull( $settings );
		self::assertTrue( $settings->isReady() );
		self::assertSame( Environment::Sandbox, $settings->environment );
		self::assertSame( 'USDT_TRC20', $settings->payCurrency );
		self::assertSame( 3600, $settings->expiresInSeconds );
		self::assertSame( self::KEY, $settings->apiKey() );
	}

	public function test_several_currencies_leave_the_choice_to_the_payer(): void {
		self::configure( array( 'currencies' => array( 'BTC', 'LTC' ) ) );
		self::assertNull( ( new OptionSettingsStore() )->load()?->payCurrency );
	}

	public function test_lying_option_values_fall_back_safely(): void {
		self::configure( array( 'environment' => 'staging', 'expires_in' => '5', 'enabled' => true ) );
		$settings = ( new OptionSettingsStore() )->load();
		self::assertNotNull( $settings );
		self::assertSame( Environment::Sandbox, $settings->environment, 'an unknown environment is never production' );
		self::assertNull( $settings->expiresInSeconds );
		self::assertFalse( $settings->enabled, 'only the string yes enables the gateway' );

		Wp::$options[ GatewayOptions::CREDENTIALS_OPTION ] = 'corrupted';
		self::assertFalse( ( new OptionSettingsStore() )->load()?->isReady() ?? false );

		Wp::$options[ GatewayOptions::STORE_ID_OPTION ] = 'NOT VALID';
		self::assertNull( ( new OptionSettingsStore() )->load() );
	}

	public function test_save_round_trips_and_keeps_secrets_out_of_the_autoloaded_option(): void {
		$store = new OptionSettingsStore();
		$store->save( new Settings( true, Environment::Production, 'lid_live_x', self::SECRET, 'st-abcdefgh', 'BTC', 600 ) );
		$gateway = Wp::$options[ GatewayOptions::OPTION ];
		self::assertIsArray( $gateway );
		self::assertSame( array( 'BTC' ), $gateway['currencies'] );
		self::assertStringNotContainsString( 'lid_live_x', (string) json_encode( $gateway ) );
		self::assertStringNotContainsString( self::SECRET, (string) json_encode( $gateway ) );
		$loaded = $store->load();
		self::assertNotNull( $loaded );
		self::assertSame( Environment::Production, $loaded->environment );
		self::assertSame( 600, $loaded->expiresInSeconds );
		self::assertSame( 'lid_live_x', $loaded->apiKey() );
	}

	public function test_checkout_store_overrides_only_the_pay_currency(): void {
		self::configure( array( 'currencies' => array( 'BTC', 'USDT_TRC20' ) ) );
		$settings = ( new CheckoutSettingsStore( new OptionSettingsStore(), 'USDT_TRC20' ) )->load();
		self::assertNotNull( $settings );
		self::assertSame( 'USDT_TRC20', $settings->payCurrency );
		self::assertSame( self::KEY, $settings->apiKey() );
		self::assertSame( self::SECRET, $settings->webhookSecret() );
		self::assertNull( ( new CheckoutSettingsStore( new OptionSettingsStore(), null ) )->load()?->payCurrency );
	}

	public function test_checkout_store_saves_through_the_inner_store(): void {
		$inner = new class() implements SettingsStore {
			public ?Settings $saved = null;
			public function load(): ?Settings {
				return null;
			}
			public function save( Settings $settings ): void {
				$this->saved = $settings;
			}
		};
		$settings = new Settings( true, Environment::Sandbox, self::KEY, self::SECRET, 'st-abcdefgh' );
		( new CheckoutSettingsStore( $inner, 'BTC' ) )->save( $settings );
		self::assertSame( $settings, $inner->saved );
		self::assertNull( ( new CheckoutSettingsStore( $inner, 'BTC' ) )->load() );
	}

	public function test_settings_never_dump_their_secrets(): void {
		$settings = new Settings( true, Environment::Sandbox, self::KEY, self::SECRET, 'st-abcdefgh' );
		self::assertStringNotContainsString( self::KEY, print_r( $settings, true ) );
		self::assertStringNotContainsString( self::SECRET, print_r( $settings, true ) );
	}

	public function test_webhook_headers_are_lower_case_with_dashes(): void {
		$request = new \WP_REST_Request(
			array(
				'X_LIDDIE_SIG'       => array( 'abc' ),
				'x_liddie_timestamp' => array( '1700000000', '1' ),
				'content_type'       => array( 'application/json' ),
				'x_weird'            => 'not a list',
				'x_empty'            => array(),
			)
		);
		self::assertSame(
			array( 'x-liddie-sig' => 'abc', 'x-liddie-timestamp' => '1700000000', 'content-type' => 'application/json' ),
			WebhookController::headers( $request )
		);
	}
}
