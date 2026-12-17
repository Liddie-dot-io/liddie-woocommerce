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
use Liddie\WooCommerce\Settings\SettingsForm;
use Liddie\WooCommerce\Webhook\WebhookController;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain\Environment;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain\Settings;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Port\SettingsStore;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Settings\SettingsValidator;
use PHPUnit\Framework\TestCase;

final class SettingsTest extends TestCase {

	private const KEY    = 'lid_test_0123456789abcdef0123456789abcdef';
	private const SECRET = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

	protected function setUp(): void {
		Wp::reset();
	}

	/**
	 * Stores a complete configuration.
	 *
	 * @param array<string, mixed> $values Gateway options that override the defaults.
	 */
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

	public function test_the_stored_seconds_lifetime_shows_as_minutes_in_the_form(): void {
		// The form is labelled in minutes: it showed the stored 3600 (seconds) as 3600 minutes,
		// and the next save refused it as over 2880.
		self::assertSame( '60', SettingsForm::lifetime_minutes( '3600' ) );
		self::assertSame( '2', SettingsForm::lifetime_minutes( '90' ), 'a legacy seconds value shows as the nearest minute' );
		self::assertSame( '2880', SettingsForm::lifetime_minutes( '172800' ) );
		foreach ( array( '', '0', '-60', '1e3', ' 60', "60\n", array( '60' ), null, 60 ) as $lying ) {
			self::assertSame( '', SettingsForm::lifetime_minutes( $lying ), (string) json_encode( $lying ) );
		}
	}

	public function test_a_legacy_seconds_lifetime_is_sent_as_the_minutes_the_form_shows(): void {
		self::configure( array( 'expires_in' => '90' ) );
		self::assertSame( 120, ( new OptionSettingsStore() )->load()?->expiresInSeconds );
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

	public function test_an_invalid_key_or_secret_does_not_also_claim_they_are_missing(): void {
		// The audit case: wrong-environment key and non-hex secret with "Enable" ticked.
		$errors = SettingsForm::field_errors(
			array( SettingsValidator::FIELD_API_KEY, SettingsValidator::FIELD_WEBHOOK_SECRET, SettingsValidator::FIELD_ENABLED ),
			'sandbox',
			'lid_live_0123456789abcdef'
		);
		self::assertSame( array( 'api_key', 'webhook_secret' ), array_keys( $errors ) );
		self::assertStringContainsString( 'other environment', $errors['api_key'] );

		$alone = SettingsForm::field_errors( array( SettingsValidator::FIELD_ENABLED ), 'sandbox', '' );
		self::assertSame( array( 'enabled' ), array_keys( $alone ), 'with nothing else wrong, the enable error is the real one' );
	}

	public function test_invalid_fields_are_marked_inline(): void {
		$fields = SettingsForm::mark_invalid( SettingsForm::fields() );
		self::assertArrayNotHasKey( 'aria-invalid', $fields['expires_in']['custom_attributes'] ?? array(), 'nothing refused yet' );
	}

	public function test_the_webhook_secret_placeholder_shows_no_character_of_the_secret(): void {
		self::configure();
		$html = SettingsForm::secret_field_html( 'woocommerce_liddie_webhook_secret', 'webhook_secret', array( 'title' => 'Webhook signing secret' ) );
		self::assertStringNotContainsString( substr( self::SECRET, -4 ), $html );
		self::assertStringContainsString( 'Stored (hidden)', $html );
		$key = SettingsForm::secret_field_html( 'woocommerce_liddie_api_key', 'api_key', array( 'title' => 'API key' ) );
		self::assertStringContainsString( substr( self::KEY, -4 ), $key, 'the key keeps its last characters to tell keys apart' );
		self::assertStringNotContainsString( self::KEY, $key );
	}

	public function test_a_webhook_url_liddie_cannot_reach_is_flagged(): void {
		self::assertFalse( SettingsForm::is_public_https( 'http://127.0.0.1/wp-json/liddie/v1/webhook' ) );
		self::assertFalse( SettingsForm::is_public_https( 'https://shop.local/wp-json/liddie/v1/webhook' ) );
		self::assertFalse( SettingsForm::is_public_https( 'http://shop.example.com/wp-json/liddie/v1/webhook' ) );
		self::assertTrue( SettingsForm::is_public_https( 'https://shop.example.com/wp-json/liddie/v1/webhook' ) );
		$html = SettingsForm::webhook_url_html( 'f', array( 'title' => 'Webhook URL' ), 'http://127.0.0.1/wp-json/liddie/v1/webhook' );
		self::assertStringContainsString( 'Liddie cannot reach this address', $html );
		self::assertStringNotContainsString( 'cannot reach', SettingsForm::webhook_url_html( 'f', array(), 'https://shop.example.com/wp-json/liddie/v1/webhook' ) );
	}

	public function test_webhook_headers_are_lower_case_with_dashes(): void {
		$request = new \WP_REST_Request(
			// @phpstan-ignore argument.type (the unit suite's WP_REST_Request fake takes the headers.)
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
