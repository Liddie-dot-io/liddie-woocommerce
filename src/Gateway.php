<?php
/**
 * The WooCommerce payment gateway.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce;

use Liddie\WooCommerce\Admin\AdminNotices;
use Liddie\WooCommerce\Checkout\CurrencyPicker;
use Liddie\WooCommerce\I18n\Messages;
use Liddie\WooCommerce\Settings\GatewayOptions;
use Liddie\WooCommerce\Settings\SettingsForm;
use Liddie\WooCommerce\Webhook\WebhookController;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Api\ApiFailure;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain\CheckoutUrls;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\PaymentCreationFailed;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\PaymentCreator;

defined( 'ABSPATH' ) || exit;

/**
 * Liddie crypto payments. A thin adapter: the payment is created, verified and applied by
 * the shared Liddie core; this class renders WooCommerce screens and maps the results.
 */
final class Gateway extends \WC_Payment_Gateway {

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->id                 = Plugin::GATEWAY_ID;
		$this->method_title       = __( 'Liddie crypto payments', 'liddie-for-woocommerce' );
		$this->method_description = __( 'Accept Bitcoin, USDT, USDC and other cryptocurrencies. Orders are marked as paid only after Liddie confirms the payment.', 'liddie-for-woocommerce' );
		$this->icon               = Plugin::asset_url( 'assets/images/liddie-mark.svg' );
		$this->supports           = array( 'products' );

		$this->form_fields = SettingsForm::fields();
		$this->init_settings();

		$this->title       = $this->get_option( 'title', __( 'Pay with crypto', 'liddie-for-woocommerce' ) );
		$this->description = $this->get_option( 'description' );
		$this->enabled     = $this->get_option( 'enabled', 'no' );
		$this->has_fields  = count( GatewayOptions::currencies() ) > 1;

		add_action(
			'woocommerce_update_options_payment_gateways_' . $this->id,
			function (): void {
				$this->process_admin_options();
			}
		);
	}

	/**
	 * Offered only when configured and the order can be charged in USD or EUR.
	 */
	public function is_available(): bool {
		if ( ! parent::is_available() ) {
			return false;
		}
		$settings = CoreFactory::settings()->load();
		if ( null === $settings || ! $settings->isReady() ) {
			return false;
		}
		return in_array( strtoupper( get_woocommerce_currency() ), PaymentCreator::SUPPORTED_FIAT, true );
	}

	/**
	 * Gateway icon on the classic checkout.
	 */
	public function get_icon(): string {
		$icon     = '<img class="liddie-gateway-icon" src="' . esc_url( Plugin::asset_url( 'assets/images/liddie-mark.svg' ) ) . '" alt="' . esc_attr__( 'Liddie', 'liddie-for-woocommerce' ) . '" width="24" height="20" />';
		$filtered = apply_filters( 'woocommerce_gateway_icon', $icon, $this->id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own gateway icon filter.
		return is_string( $filtered ) ? $filtered : $icon;
	}

	/**
	 * Classic checkout: description and, when several currencies are accepted, the picker.
	 */
	public function payment_fields(): void {
		CurrencyPicker::render_classic( (string) $this->description );
	}

	/**
	 * Checks the payer's currency choice before the order is processed.
	 */
	public function validate_fields(): bool {
		$choice = CurrencyPicker::posted_choice();
		if ( false === $choice ) {
			wc_add_notice( __( 'Choose the cryptocurrency you want to pay with.', 'liddie-for-woocommerce' ), 'error' );
			return false;
		}
		return true;
	}

	/**
	 * Creates (or reuses) the Liddie payment and sends the payer to the payment page.
	 *
	 * @param int $order_id Order id.
	 * @return array{result: string, redirect?: string}
	 */
	public function process_payment( $order_id ): array {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			wc_add_notice( __( 'This order cannot be paid. Please contact the store.', 'liddie-for-woocommerce' ), 'error' );
			return array( 'result' => 'failure' );
		}
		$choice = CurrencyPicker::posted_choice();
		if ( false === $choice ) {
			wc_add_notice( __( 'Choose the cryptocurrency you want to pay with.', 'liddie-for-woocommerce' ), 'error' );
			return array( 'result' => 'failure' );
		}

		try {
			$urls   = new CheckoutUrls( $this->get_return_url( $order ), $order->get_checkout_payment_url() );
			$result = CoreFactory::core( $choice )->paymentCreator()->start( (string) $order->get_id(), $urls );
		} catch ( PaymentCreationFailed $e ) {
			$order->add_order_note( self::failure_note( $e, $choice, $order->get_currency() ) );
			if ( self::is_display_currency_conflict( $e ) ) {
				AdminNotices::flag_display_currency_conflict( $order->get_currency() );
			}
			wc_add_notice( Messages::for_creation_failure( $e, $order->get_currency() ), 'error' );
			return array( 'result' => 'failure' );
		} catch ( \InvalidArgumentException $e ) {
			CoreFactory::logger()->log( 'error', 'The store return URL is not a valid absolute URL', array( 'orderId' => (string) $order->get_id() ) );
			wc_add_notice( __( 'The payment could not be started. Please try again or choose another payment method.', 'liddie-for-woocommerce' ), 'error' );
			return array( 'result' => 'failure' );
		}

		AdminNotices::clear_display_currency_conflict();
		if ( $result->isRedirect() && null !== $result->checkoutUrl ) {
			return array(
				'result'   => 'success',
				'redirect' => $result->checkoutUrl,
			);
		}
		// The order's payment already settled: show the order page instead of charging again.
		return array(
			'result'   => 'success',
			'redirect' => $this->get_return_url( $order ),
		);
	}

	/**
	 * Settings screen with the Liddie header.
	 */
	public function admin_options(): void {
		SettingsForm::render_header();
		parent::admin_options();
	}

	/**
	 * Saves the settings through the core's validator. Nothing is saved when a value is invalid.
	 */
	public function process_admin_options(): bool {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return false;
		}
		$saved = SettingsForm::save( $this->get_post_data(), fn ( string $key ): string => $this->get_field_key( $key ) );
		$this->init_settings();
		return $saved;
	}

	/**
	 * Secret field (API key, webhook signing secret): never rendered with its value.
	 *
	 * @param string               $key  Field key.
	 * @param array<string, mixed> $data Field definition.
	 */
	public function generate_liddie_secret_html( $key, $data ): string {
		return SettingsForm::secret_field_html( $this->get_field_key( (string) $key ), (string) $key, $data );
	}

	/**
	 * Read-only webhook URL with a copy button.
	 *
	 * @param string               $key  Field key.
	 * @param array<string, mixed> $data Field definition.
	 */
	public function generate_liddie_webhook_url_html( $key, $data ): string {
		return SettingsForm::webhook_url_html( $this->get_field_key( (string) $key ), $data, WebhookController::url() );
	}

	/**
	 * Test connection button.
	 *
	 * @param string               $key  Field key.
	 * @param array<string, mixed> $data Field definition.
	 */
	public function generate_liddie_connection_html( $key, $data ): string {
		return SettingsForm::connection_html( $this->get_field_key( (string) $key ), $data );
	}

	/**
	 * Private order note explaining why the payment did not start.
	 *
	 * @param PaymentCreationFailed $failure The core's failure.
	 * @param string|null           $ticker   Currency the payer picked.
	 * @param string                $currency ISO currency of the order.
	 */
	private static function failure_note( PaymentCreationFailed $failure, ?string $ticker, string $currency ): string {
		if ( self::is_display_currency_conflict( $failure ) ) {
			return sprintf(
				/* translators: %s: store currency, for example USD */
				__( 'The Liddie payment was not started: the display currency of the Liddie account is not %s, the currency of this order. Set the display currency in the Liddie dashboard (Settings) to the store currency. The order was left unpaid.', 'liddie-for-woocommerce' ),
				$currency
			);
		}
		if ( PaymentCreationFailed::BELOW_MINIMUM === $failure->reason ) {
			return sprintf(
				/* translators: 1: payment currency, for example USDT_TRC20, or "the payment method"; 2: minimum in USD or "unknown" */
				__( 'The Liddie payment was not started: the order total is below the Liddie minimum for %1$s (minimum %2$s USD). The order was left unpaid.', 'liddie-for-woocommerce' ),
				$ticker ?? __( 'the payment method', 'liddie-for-woocommerce' ),
				Messages::format_usd( $failure->minimumUsd ) ?? __( 'unknown', 'liddie-for-woocommerce' )
			);
		}
		return sprintf(
			/* translators: %s: a short reason code, for example temporary or configuration */
			__( 'The Liddie payment was not started (reason: %s). Details are in WooCommerce > Status > Logs, source liddie-for-woocommerce.', 'liddie-for-woocommerce' ),
			$failure->reason
		);
	}

	/**
	 * Whether Liddie refused because the account's display currency is not the order currency.
	 *
	 * @param PaymentCreationFailed $failure The core's failure.
	 */
	private static function is_display_currency_conflict( PaymentCreationFailed $failure ): bool {
		$previous = $failure->getPrevious();
		return PaymentCreationFailed::CONFIGURATION === $failure->reason && $previous instanceof ApiFailure && 'DISPLAY_CURRENCY_CHANGED' === $previous->errorCode;
	}
}
