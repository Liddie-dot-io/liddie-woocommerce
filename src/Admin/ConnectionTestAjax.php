<?php
/**
 * The admin "Test connection" action.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Admin;

use Liddie\WooCommerce\CoreFactory;
use Liddie\WooCommerce\I18n\Messages;
use Liddie\WooCommerce\Plugin;
use Liddie\WooCommerce\Settings\GatewayOptions;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain\Environment;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\ConnectionStatus;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Settings\SecretMask;

defined( 'ABSPATH' ) || exit;

/**
 * One authenticated read with the key being configured, through the core's connection
 * tester. Nonce and capability checked; the answer carries a status code and translated,
 * safe text only (never the key, the secret or a raw API response).
 */
final class ConnectionTestAjax {

	public const ACTION = 'liddie_wc_test_connection';

	/**
	 * Registers the AJAX action and the settings screen assets.
	 */
	public static function register(): void {
		add_action( 'wp_ajax_' . self::ACTION, array( self::class, 'handle' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/**
	 * Settings screen CSS and JS, only on the Liddie section.
	 *
	 * @param string $hook_suffix Current admin page.
	 */
	public static function enqueue( string $hook_suffix ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only decides which assets to load.
		$section = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : '';
		if ( 'woocommerce_page_wc-settings' !== $hook_suffix || Plugin::GATEWAY_ID !== $section ) {
			return;
		}
		wp_enqueue_style( 'liddie-wc-admin', Plugin::asset_url( 'assets/css/admin.css' ), array(), LIDDIE_WC_VERSION );
		wp_enqueue_script( 'liddie-wc-admin', Plugin::asset_url( 'assets/js/admin.js' ), array( 'wp-i18n' ), LIDDIE_WC_VERSION, true );
		wp_set_script_translations( 'liddie-wc-admin', 'liddie-for-woocommerce', plugin_dir_path( LIDDIE_WC_FILE ) . 'languages' );
		wp_localize_script(
			'liddie-wc-admin',
			'liddieWcAdmin',
			array(
				'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
				'action'      => self::ACTION,
				'nonce'       => wp_create_nonce( self::ACTION ),
				'fieldPrefix' => 'woocommerce_' . Plugin::GATEWAY_ID . '_',
			)
		);
	}

	/**
	 * AJAX handler.
	 */
	public static function handle(): void {
		check_ajax_referer( self::ACTION, 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to change payment settings.', 'liddie-for-woocommerce' ) ), 403 );
		}
		$environment = Environment::tryFrom( isset( $_POST['environment'] ) ? sanitize_key( wp_unslash( $_POST['environment'] ) ) : '' ) ?? Environment::Sandbox;
		// Keys and secrets are opaque tokens: only surrounding whitespace is removed, the core validates the shape.
		$posted_key    = isset( $_POST['api_key'] ) && is_string( $_POST['api_key'] ) ? trim( wp_unslash( $_POST['api_key'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated by the core (ApiFactory::assertKeyShape); never echoed or stored here.
		$posted_secret = isset( $_POST['webhook_secret'] ) && is_string( $_POST['webhook_secret'] ) ? trim( wp_unslash( $_POST['webhook_secret'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only its shape is checked; never echoed or stored here.

		$stored         = GatewayOptions::credentials();
		$same_env       = GatewayOptions::get( 'environment', 'sandbox' ) === $environment->value;
		$api_key        = SecretMask::isUnchanged( $posted_key ) ? ( $same_env ? $stored['api_key'] : '' ) : $posted_key;
		$webhook_secret = SecretMask::isUnchanged( $posted_secret ) ? ( $same_env ? $stored['webhook_secret'] : '' ) : $posted_secret;

		$report = CoreFactory::core()->connectionTester()->test( $environment, $api_key, $webhook_secret );
		wp_send_json_success(
			array(
				'ok'      => $report->ok(),
				'status'  => $report->status->value,
				'edge'    => ConnectionStatus::EdgeChallenge === $report->status,
				'message' => Messages::for_connection( $report->status, $environment ),
				'secret'  => Messages::for_secret_state( $report->webhookSecret ),
			)
		);
	}
}
