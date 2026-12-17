<?php
/**
 * The gateway settings screen.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Settings;

use Liddie\WooCommerce\Checkout\Currencies;
use Liddie\WooCommerce\CoreFactory;
use Liddie\WooCommerce\I18n\Messages;
use Liddie\WooCommerce\Plugin;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Api\ApiFactory;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Api\ApiFailure;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain\Environment;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\ConnectionTester;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\ReturnUrlPolicy;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Settings\PaymentLifetime;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Settings\SecretMask;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Settings\SettingsValidator;

defined( 'ABSPATH' ) || exit;

/**
 * Field definitions, the custom field types and the save path. Built on the WooCommerce
 * settings API, so the screen looks like every other payment method. WooCommerce checks
 * the settings nonce and the manage_woocommerce capability before saving; the gateway
 * checks the capability again.
 */
final class SettingsForm {


	/**
	 * Errors of the save refused in this request, by form field (rendered inline).
	 *
	 * @var array<string, string>
	 */
	private static array $invalid = array();

	/**
	 * What the merchant typed in the save refused in this request, by setting key, so the form
	 * shows it again next to the error instead of the stored value. Never the API key or the
	 * webhook signing secret: a secret is never written back into a page.
	 *
	 * @var array<string, string|list<string>>
	 */
	private static array $rejected_input = array();

	/**
	 * WooCommerce form fields.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function fields(): array {
		return array(
			'enabled'          => array(
				'title'   => __( 'Enable', 'liddie-for-woocommerce' ),
				'type'    => 'checkbox',
				'label'   => __( 'Offer Liddie crypto payments at checkout', 'liddie-for-woocommerce' ),
				'default' => 'no',
			),
			'title'            => array(
				'title'       => __( 'Title', 'liddie-for-woocommerce' ),
				'type'        => 'safe_text',
				'description' => __( 'The name of the payment method at checkout.', 'liddie-for-woocommerce' ),
				'default'     => Messages::method_title(),
				'desc_tip'    => true,
			),
			'description'      => array(
				'title'       => __( 'Description', 'liddie-for-woocommerce' ),
				'type'        => 'textarea',
				'css'         => 'width: 400px; max-width: 100%;',
				'description' => __( 'Shown under the title at checkout.', 'liddie-for-woocommerce' ),
				'default'     => Messages::method_description(),
				'desc_tip'    => true,
			),
			'connection_title' => array(
				'title'       => __( 'Connection', 'liddie-for-woocommerce' ),
				'type'        => 'title',
				'description' => __( 'Create an API key and a webhook in the Liddie dashboard (Developers). Use the sandbox to test without real money.', 'liddie-for-woocommerce' ),
			),
			'environment'      => array(
				'title'       => __( 'Environment', 'liddie-for-woocommerce' ),
				'type'        => 'select',
				'class'       => 'wc-enhanced-select',
				'default'     => 'sandbox',
				'options'     => Messages::environment_labels(),
				'description' => __( 'Sandbox keys start with lid_test_, production keys with lid_live_. Switching the environment clears the stored key and secret.', 'liddie-for-woocommerce' ),
			),
			'api_key'          => array(
				'title'       => __( 'API key', 'liddie-for-woocommerce' ),
				'type'        => 'liddie_secret',
				'description' => __( 'Needs the payments:read and payments:create permissions. Stored on this server only and never shown again.', 'liddie-for-woocommerce' ),
			),
			'webhook_secret'   => array(
				'title'       => __( 'Webhook signing secret', 'liddie-for-woocommerce' ),
				'type'        => 'liddie_secret',
				'description' => __( 'The 64-character value shown once when you create the webhook in the Liddie dashboard.', 'liddie-for-woocommerce' ),
			),
			'webhook_url'      => array(
				'title'       => __( 'Webhook URL', 'liddie-for-woocommerce' ),
				'type'        => 'liddie_webhook_url',
				'description' => __( 'Add this URL as a webhook endpoint in the Liddie dashboard.', 'liddie-for-woocommerce' ),
			),
			'connection'       => array(
				'title' => __( 'Check the connection', 'liddie-for-woocommerce' ),
				'type'  => 'liddie_connection',
			),
			'payments_title'   => array(
				'title' => __( 'Payments', 'liddie-for-woocommerce' ),
				'type'  => 'title',
			),
			'currencies'       => array(
				'title'             => Messages::accepted_coins(),
				'type'              => 'multiselect',
				'class'             => 'wc-enhanced-select',
				'css'               => 'width: 400px; max-width: 100%;',
				'options'           => Currencies::options(),
				'default'           => array(),
				'description'       => __( 'Leave empty to let the payer choose the coin on the Liddie payment page. With one coin every payment uses it; with several the payer picks one at checkout. Each coin has a minimum order set by Liddie.', 'liddie-for-woocommerce' ),
				'custom_attributes' => array(
					'data-placeholder' => __( 'The payer chooses the coin on the Liddie payment page', 'liddie-for-woocommerce' ),
				),
			),
			'expires_in'       => array(
				'title'             => __( 'Payment lifetime (minutes)', 'liddie-for-woocommerce' ),
				'type'              => 'number',
				'default'           => '',
				'placeholder'       => __( 'Liddie default', 'liddie-for-woocommerce' ),
				'description'       => __( 'How long the payer has to send the payment, from 1 to 2880 minutes. Leave empty for the Liddie default.', 'liddie-for-woocommerce' ),
				'desc_tip'          => true,
				'custom_attributes' => array(
					'min'  => (string) PaymentLifetime::MIN_MINUTES,
					'max'  => (string) PaymentLifetime::MAX_MINUTES,
					'step' => '1',
				),
			),
			'order_prefix'     => array(
				'title'       => __( 'Order reference prefix', 'liddie-for-woocommerce' ),
				'type'        => 'text',
				'default'     => GatewayOptions::DEFAULT_PREFIX,
				'description' => __( 'Added before the order number in the Liddie dashboard, for example woo-1042. Letters, digits, dashes and underscores, at most 16.', 'liddie-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'advanced_title'   => array(
				'title' => __( 'Troubleshooting', 'liddie-for-woocommerce' ),
				'type'  => 'title',
			),
			'debug'            => array(
				'title'       => __( 'Debug log', 'liddie-for-woocommerce' ),
				'type'        => 'checkbox',
				'label'       => __( 'Write debug lines to the WooCommerce log', 'liddie-for-woocommerce' ),
				'default'     => 'no',
				'description' => __( 'Warnings and errors are always logged (WooCommerce > Status > Logs, source liddie-for-woocommerce). Keys and secrets are never written to the log.', 'liddie-for-woocommerce' ),
			),
		);
	}

	/**
	 * The header above the settings table.
	 */
	public static function render_header(): void {
		$environments = Messages::environment_labels();
		echo '<div class="liddie-admin-header">';
		echo '<img class="liddie-admin-header__logo" src="' . esc_url( Plugin::asset_url( 'assets/images/liddie-logo.svg' ) ) . '" alt="' . esc_attr__( 'Liddie', 'liddie-for-woocommerce' ) . '" width="132" height="31" />';
		echo '<div class="liddie-admin-header__text"><p>' . esc_html__( 'Accept crypto payments. Every payment is read back from Liddie with your API key before an order is marked as paid; webhooks only tell the store when to look.', 'liddie-for-woocommerce' ) . '</p>';
		echo '<p class="liddie-admin-header__links"><a href="' . esc_url( 'https://docs.liddie.io' ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Documentation', 'liddie-for-woocommerce' ) . '</a>';
		echo '<a href="' . esc_url( admin_url( 'admin.php?page=wc-status&tab=logs&source=' . rawurlencode( 'liddie-for-woocommerce' ) ) ) . '">' . esc_html__( 'Logs', 'liddie-for-woocommerce' ) . '</a></p></div>';
		if ( GatewayOptions::is_sandbox() ) {
			echo '<span class="liddie-badge liddie-badge--test">' . esc_html( $environments['sandbox'] ) . '</span>';
		} else {
			echo '<span class="liddie-badge liddie-badge--live">' . esc_html( $environments['production'] ) . '</span>';
		}
		echo '</div>';
	}

	/**
	 * Validates and saves the posted form. Nothing is saved when any value is invalid.
	 *
	 * @param array<array-key, mixed>  $post      Raw POST data (slashed, as WooCommerce passes it).
	 * @param \Closure(string): string $field_key Maps a setting key to its form field name.
	 */
	public static function save( array $post, \Closure $field_key ): bool {
		$value = static function ( string $key ) use ( $post, $field_key ): string {
			$raw = $post[ $field_key( $key ) ] ?? '';
			return is_string( $raw ) ? (string) wp_unslash( $raw ) : '';
		};

		// Errors by form field, shown inline under each field; one summary notice on top.
		$errors = array();

		// Typed in whole minutes, stored and sent in seconds (core Settings\PaymentLifetime).
		$lifetime = trim( $value( 'expires_in' ) );
		$expires  = PaymentLifetime::formToSeconds( $lifetime );
		if ( null === $expires ) {
			$errors['expires_in'] = __( 'The payment lifetime must be between 1 and 2880 minutes, or empty for the Liddie default.', 'liddie-for-woocommerce' );
			$expires              = '';
		}

		$raw_currencies = $post[ $field_key( 'currencies' ) ] ?? array();
		$currencies     = array();
		foreach ( is_array( $raw_currencies ) ? $raw_currencies : array() as $ticker ) {
			$ticker = is_string( $ticker ) ? strtoupper( sanitize_text_field( wp_unslash( $ticker ) ) ) : '';
			if ( Currencies::is_ticker( $ticker ) && ! in_array( $ticker, $currencies, true ) ) {
				$currencies[] = $ticker;
			}
		}

		$prefix = trim( $value( 'order_prefix' ) );
		if ( 1 !== preg_match( '/^[A-Za-z0-9_-]{0,16}$/D', $prefix ) ) {
			$errors['order_prefix'] = __( 'The order reference prefix may contain letters, digits, dashes and underscores, at most 16.', 'liddie-for-woocommerce' );
		}

		$store  = CoreFactory::settings();
		$result = SettingsValidator::validate(
			array(
				SettingsValidator::FIELD_ENABLED        => '' !== $value( 'enabled' ) ? '1' : '',
				SettingsValidator::FIELD_ENVIRONMENT    => $value( 'environment' ),
				SettingsValidator::FIELD_API_KEY        => $value( 'api_key' ),
				SettingsValidator::FIELD_WEBHOOK_SECRET => $value( 'webhook_secret' ),
				SettingsValidator::FIELD_PAY_CURRENCY   => 1 === count( $currencies ) ? $currencies[0] : '',
				SettingsValidator::FIELD_EXPIRES_IN     => $expires,
			),
			self::current_settings_for_validation( $store )
		);
		foreach ( self::field_errors( array_keys( $result->errors ), $value( 'environment' ), $value( 'api_key' ) ) as $field => $message ) {
			$errors[ $field ] ??= $message;
		}

		if ( array() !== $errors || null === $result->settings ) {
			self::$invalid        = array() === $errors ? array( 'enabled' => __( 'A setting is not valid. Check the values and save again.', 'liddie-for-woocommerce' ) ) : $errors;
			self::$rejected_input = array(
				'enabled'      => '' !== $value( 'enabled' ) ? 'yes' : 'no',
				'title'        => sanitize_text_field( $value( 'title' ) ),
				'description'  => wp_kses_post( $value( 'description' ) ),
				'environment'  => in_array( $value( 'environment' ), array( 'sandbox', 'production' ), true ) ? $value( 'environment' ) : 'sandbox',
				'currencies'   => $currencies,
				'expires_in'   => sanitize_text_field( $lifetime ),
				'order_prefix' => sanitize_text_field( $prefix ),
				'debug'        => '' !== $value( 'debug' ) ? 'yes' : 'no',
			);
			\WC_Admin_Settings::add_error(
				sprintf(
					/* translators: %d: number of fields to correct */
					_n( 'Nothing was saved. Correct the highlighted field (%d) and save again.', 'Nothing was saved. Correct the highlighted fields (%d) and save again.', count( self::$invalid ), 'liddie-for-woocommerce' ),
					count( self::$invalid )
				)
			);
			return false;
		}

		$store->save( $result->settings );
		GatewayOptions::update(
			array(
				'title'        => sanitize_text_field( $value( 'title' ) ),
				'description'  => wp_kses_post( $value( 'description' ) ),
				'currencies'   => $currencies,
				'expires_in'   => $expires,
				'order_prefix' => $prefix,
				'debug'        => '' !== $value( 'debug' ) ? 'yes' : 'no',
			)
		);
		return true;
	}

	/**
	 * Secret input: empty, with the masked stored value as placeholder. Submitting it empty
	 * keeps the stored value; the stored value never reaches the page.
	 *
	 * @param string               $field_name Form field name.
	 * @param string               $key        Setting key (api_key or webhook_secret).
	 * @param array<string, mixed> $data       Field definition.
	 */
	public static function secret_field_html( string $field_name, string $key, array $data ): string {
		$credentials = GatewayOptions::credentials();
		$stored      = 'api_key' === $key ? $credentials['api_key'] : $credentials['webhook_secret'];
		// The key keeps its prefix and last characters (to tell keys apart); the HMAC signing
		// secret identifies nothing, so not one of its characters reaches the page.
		$mask        = 'api_key' === $key ? SecretMask::mask( $stored ) : '';
		$placeholder = '' === $stored
			? ( 'api_key' === $key ? 'lid_test_...' : __( '64 hexadecimal characters', 'liddie-for-woocommerce' ) )
			: ( '' === $mask ? __( 'Stored (hidden)', 'liddie-for-woocommerce' ) : $mask );
		$invalid     = 'true' === ( is_array( $data['custom_attributes'] ?? null ) ? ( $data['custom_attributes']['aria-invalid'] ?? '' ) : '' );
		$title       = is_string( $data['title'] ?? null ) ? $data['title'] : '';
		$description = is_string( $data['description'] ?? null ) ? $data['description'] : '';

		$state = '' === $stored
			? '<span class="liddie-secret-state liddie-secret-state--missing">' . esc_html__( 'Not set', 'liddie-for-woocommerce' ) . '</span>'
			: '<span class="liddie-secret-state liddie-secret-state--stored">' . esc_html__( 'Stored', 'liddie-for-woocommerce' ) . '</span>';

		return '<tr valign="top"><th scope="row" class="titledesc"><label for="' . esc_attr( $field_name ) . '">' . esc_html( $title ) . '</label></th>'
			. '<td class="forminp"><fieldset><legend class="screen-reader-text"><span>' . esc_html( $title ) . '</span></legend>'
			. '<div class="liddie-secret"><input class="input-text regular-input liddie-secret__input' . ( $invalid ? ' liddie-invalid' : '' ) . '" type="password" name="' . esc_attr( $field_name ) . '" id="' . esc_attr( $field_name ) . '" value="" placeholder="' . esc_attr( $placeholder ) . '" autocomplete="new-password" spellcheck="false"' . ( $invalid ? ' aria-invalid="true"' : '' ) . ' />' . $state . '</div>'
			. '<p class="description">' . esc_html( $description ) . ( '' === $stored ? '' : ' ' . esc_html__( 'Leave empty to keep the stored value.', 'liddie-for-woocommerce' ) ) . '</p>'
			. '</fieldset></td></tr>';
	}

	/**
	 * Read-only webhook URL with a copy button.
	 *
	 * @param string               $field_name Form field name.
	 * @param array<string, mixed> $data       Field definition.
	 * @param string               $url        Webhook URL.
	 */
	public static function webhook_url_html( string $field_name, array $data, string $url ): string {
		$title       = is_string( $data['title'] ?? null ) ? $data['title'] : '';
		$description = is_string( $data['description'] ?? null ) ? $data['description'] : '';
		$warning     = self::is_public_https( $url ) ? '' : '<div class="notice notice-warning inline liddie-inline-notice"><p>' . esc_html__( 'Liddie cannot reach this address: it is not a public HTTPS address. Webhooks and the redirect back to the store will not work, and payments are confirmed only by the scheduled check. Use the public HTTPS address of the store.', 'liddie-for-woocommerce' ) . '</p></div>';
		return '<tr valign="top"><th scope="row" class="titledesc"><label for="' . esc_attr( $field_name ) . '">' . esc_html( $title ) . '</label></th>'
			. '<td class="forminp">' . $warning . '<div class="liddie-copy"><input class="input-text regular-input liddie-copy__input" type="text" id="' . esc_attr( $field_name ) . '" value="' . esc_attr( $url ) . '" readonly="readonly" />'
			. '<button type="button" class="button liddie-copy__button" data-liddie-copy="#' . esc_attr( $field_name ) . '">' . esc_html__( 'Copy', 'liddie-for-woocommerce' ) . '</button></div>'
			. '<p class="description">' . esc_html( $description ) . '</p></td></tr>';
	}

	/**
	 * Whether Liddie can call a store URL: HTTPS on a public host (the production rule,
	 * which is also what webhooks need).
	 *
	 * @param string $url Store URL.
	 */
	public static function is_public_https( string $url ): bool {
		return ReturnUrlPolicy::isSendable( $url, Environment::Production );
	}

	/**
	 * Test connection button and result area.
	 *
	 * @param string               $field_name Form field name.
	 * @param array<string, mixed> $data       Field definition.
	 */
	public static function connection_html( string $field_name, array $data ): string {
		$title = is_string( $data['title'] ?? null ) ? $data['title'] : '';
		return '<tr valign="top"><th scope="row" class="titledesc">' . esc_html( $title ) . '</th>'
			. '<td class="forminp"><button type="button" class="button button-secondary liddie-test-connection" id="' . esc_attr( $field_name ) . '">' . esc_html__( 'Test connection', 'liddie-for-woocommerce' ) . '</button>'
			. '<p class="description">' . esc_html__( 'Uses the environment and key in this form (or the stored key when the field is empty). Nothing is saved.', 'liddie-for-woocommerce' ) . '</p>'
			. '<div class="liddie-connection-result" role="status" aria-live="polite" hidden></div></td></tr>';
	}

	/**
	 * Translated errors for the fields the core's validator refused, keyed by form field. The
	 * "enable" error is only a consequence when the key or the secret has its own error, so it
	 * is left out then (it would claim both are missing while they are only invalid).
	 *
	 * @param list<array-key> $fields      Validator field names.
	 * @param string          $environment Posted environment.
	 * @param string          $api_key     Posted API key.
	 * @return array<string, string>
	 */
	public static function field_errors( array $fields, string $environment, string $api_key ): array {
		$env    = Environment::tryFrom( $environment ) ?? Environment::Sandbox;
		$errors = array();
		foreach ( $fields as $field ) {
			switch ( $field ) {
				case SettingsValidator::FIELD_ENVIRONMENT:
					$errors['environment'] = __( 'Choose sandbox or production.', 'liddie-for-woocommerce' );
					break;
				case SettingsValidator::FIELD_API_KEY:
					$errors['api_key'] = __( 'The API key is not valid.', 'liddie-for-woocommerce' );
					try {
						ApiFactory::assertKeyShape( $env, trim( $api_key ) );
					} catch ( ApiFailure $e ) {
						$errors['api_key'] = Messages::for_connection( ConnectionTester::statusFor( $e->kind ), $env );
					}
					break;
				case SettingsValidator::FIELD_WEBHOOK_SECRET:
					$errors['webhook_secret'] = __( 'The webhook signing secret is the 64-character hexadecimal value shown once in the Liddie dashboard (Webhooks).', 'liddie-for-woocommerce' );
					break;
				case SettingsValidator::FIELD_ENABLED:
					$errors['enabled'] = __( 'Enter the API key and the webhook signing secret before enabling the payment method.', 'liddie-for-woocommerce' );
					break;
				case SettingsValidator::FIELD_EXPIRES_IN:
					$errors['expires_in'] = __( 'The payment lifetime must be between 1 and 2880 minutes, or empty for the Liddie default.', 'liddie-for-woocommerce' );
					break;
				default:
					$errors['enabled'] ??= __( 'A setting is not valid. Check the values and save again.', 'liddie-for-woocommerce' );
			}
		}
		if ( isset( $errors['enabled'] ) && ( isset( $errors['api_key'] ) || isset( $errors['webhook_secret'] ) ) && in_array( SettingsValidator::FIELD_ENABLED, $fields, true ) ) {
			unset( $errors['enabled'] );
		}
		return $errors;
	}

	/**
	 * What the merchant typed in the save refused in this request (no secret), by setting key.
	 *
	 * @return array<string, string|list<string>>
	 */
	public static function rejected_input(): array {
		return self::$rejected_input;
	}

	/**
	 * The stored lifetime (seconds) as the whole minutes the form shows; '' for the Liddie
	 * default or a value that is not a whole number of seconds. A value saved in seconds by an
	 * earlier version shows as the nearest whole minute, which is also what is sent
	 * (OptionSettingsStore reads it through PaymentLifetime::normalizeSeconds()).
	 *
	 * @param mixed $stored Stored option value.
	 */
	public static function lifetime_minutes( $stored ): string {
		if ( ! is_string( $stored ) || 1 !== preg_match( '/^\d{1,9}$/D', $stored ) ) {
			return '';
		}
		$minutes = PaymentLifetime::toMinutes( (int) $stored );
		return null === $minutes ? '' : (string) $minutes;
	}

	/**
	 * Errors of the save refused in this request, by form field.
	 *
	 * @return array<string, string>
	 */
	public static function invalid_fields(): array {
		return self::$invalid;
	}

	/**
	 * The form fields with the errors of the last refused save marked inline: aria-invalid on
	 * the input, the error as the visible description under it.
	 *
	 * @param array<array-key, mixed> $fields Form fields.
	 * @return array<array-key, mixed>
	 */
	public static function mark_invalid( array $fields ): array {
		foreach ( self::$invalid as $key => $message ) {
			if ( ! isset( $fields[ $key ] ) || ! is_array( $fields[ $key ] ) ) {
				continue;
			}
			$attributes                          = is_array( $fields[ $key ]['custom_attributes'] ?? null ) ? $fields[ $key ]['custom_attributes'] : array();
			$attributes['aria-invalid']          = 'true';
			$fields[ $key ]['custom_attributes'] = $attributes;
			$fields[ $key ]['class']             = trim( ( is_string( $fields[ $key ]['class'] ?? null ) ? $fields[ $key ]['class'] : '' ) . ' liddie-invalid' );
			$fields[ $key ]['description']       = $message;
			$fields[ $key ]['desc_tip']          = false;
		}
		return $fields;
	}

	/**
	 * The stored settings for the validator, even while the gateway is not enabled. Null on
	 * the first save, so the validator generates the store id.
	 *
	 * @param OptionSettingsStore $store Settings store.
	 */
	private static function current_settings_for_validation( OptionSettingsStore $store ): ?\LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain\Settings {
		return $store->load();
	}
}
