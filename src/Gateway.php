<?php
/**
 * The WooCommerce payment gateway.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce;

use Liddie\WooCommerce\Admin\AdminNotices;
use Liddie\WooCommerce\Checkout\Currencies;
use Liddie\WooCommerce\Checkout\CurrencyPicker;
use Liddie\WooCommerce\Checkout\Minimums;
use Liddie\WooCommerce\I18n\Messages;
use Liddie\WooCommerce\Settings\GatewayOptions;
use Liddie\WooCommerce\Settings\SettingsForm;
use Liddie\WooCommerce\Store\OrderRepository;
use Liddie\WooCommerce\Store\RefusalRecord;
use Liddie\WooCommerce\Webhook\WebhookController;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Api\ApiFailure;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Api\ApiFailureKind;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain\CheckoutUrls;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain\CustomerStatus;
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
		$this->method_title       = Messages::method_name();
		$this->method_description = __( 'Accept Bitcoin, Ethereum, USDT, USDC and other crypto. Orders are marked as paid only after Liddie confirms the payment.', 'liddie-for-woocommerce' );
		$this->icon               = Plugin::asset_url( 'assets/images/liddie-mark.svg' );
		$this->supports           = array( 'products' );

		$this->form_fields = SettingsForm::fields();
		$this->init_settings();

		// The 0.2.0 default description is shown (and saved) as the term table's default.
		$this->settings['description'] = GatewayOptions::description();
		$this->title                   = GatewayOptions::title();
		$this->description             = GatewayOptions::description();
		$this->enabled                 = $this->get_option( 'enabled', 'no' );
		$this->has_fields              = count( GatewayOptions::currencies() ) > 1;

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
		$icon     = '<img class="liddie-gateway-icon" src="' . esc_url( Plugin::asset_url( 'assets/images/liddie-mark.svg' ) ) . '" alt="' . esc_attr( Messages::method_name() ) . '" width="24" height="20" />';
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
	 * Checks the payer's coin choice before the order is processed. When no accepted coin
	 * can take the total, the payer reads that reason (with the lowest minimum), not "choose
	 * a coin" for a list where nothing can be chosen.
	 */
	public function validate_fields(): bool {
		$message = self::choice_error();
		if ( null !== $message ) {
			wc_add_notice( $message, 'error' );
			return false;
		}
		return true;
	}

	/**
	 * Why the posted choice cannot be used, or null when it can.
	 */
	private static function choice_error(): ?string {
		if ( false !== CurrencyPicker::posted_choice() ) {
			return null;
		}
		$nothing_payable = CurrencyPicker::nothing_posted() ? CurrencyPicker::nothing_payable_message() : null;
		return $nothing_payable ?? Messages::choose_coin_error();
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
			wc_add_notice( self::choice_error() ?? Messages::choose_coin_error(), 'error' );
			return array( 'result' => 'failure' );
		}

		try {
			$urls   = new CheckoutUrls( $this->get_return_url( $order ), $order->get_checkout_payment_url() );
			$result = CoreFactory::core( $choice )->paymentCreator()->start( (string) $order->get_id(), $urls );
		} catch ( PaymentCreationFailed $e ) {
			if ( self::refused_after_money( $e, $order ) ) {
				// The core refused a new attempt because an earlier one received money: the payer
				// reads Underpaid, never "pay again", and the merchant reviews the order.
				$order->add_order_note( __( 'The Liddie payment was not started: money was already received for this order, so the payer was not asked to pay the full total again. Review the order notes, then refund the payer or ask for the remaining amount.', 'liddie-for-woocommerce' ) );
				wc_add_notice( Messages::for_status( CustomerStatus::Underpaid ), 'error' );
				return array( 'result' => 'failure' );
			}
			$total = Minimums::exact_total( $order->get_total( 'edit' ), $order->get_currency() );
			Minimums::remember_refusal( $e, $choice, $order->get_currency(), $total );
			$quote = self::refusal_quote( $e, $choice, $order->get_currency(), $total );
			RefusalRecord::record( $order, $e, $choice, $quote );
			$order->add_order_note( self::failure_note( $e, $choice, $order->get_currency(), $quote ) );
			if ( self::is_display_currency_conflict( $e ) ) {
				AdminNotices::flag_display_currency_conflict( $order->get_currency() );
			}
			wc_add_notice( Messages::for_creation_failure( $e, $choice, $order->get_currency(), $quote ), 'error' );
			return array( 'result' => 'failure' );
		} catch ( \InvalidArgumentException $e ) {
			CoreFactory::logger()->log( 'error', 'The store return URL is not a valid absolute URL', array( 'orderId' => (string) $order->get_id() ) );
			wc_add_notice( __( 'The payment could not be started. Please try again or choose another payment method.', 'liddie-for-woocommerce' ), 'error' );
			return array( 'result' => 'failure' );
		}

		AdminNotices::clear_display_currency_conflict();
		RefusalRecord::clear( $order );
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
	 * Whether the core refused a new attempt because money was already received for the order
	 * (an ended attempt with money, read now or remembered): ORDER_NOT_PAYABLE on an order whose
	 * stored state shows it, or whose markers cannot be read (fail closed).
	 *
	 * @param PaymentCreationFailed $failure The core's failure.
	 * @param \WC_Order             $order   Order.
	 */
	private static function refused_after_money( PaymentCreationFailed $failure, \WC_Order $order ): bool {
		if ( PaymentCreationFailed::ORDER_NOT_PAYABLE !== $failure->reason ) {
			return false;
		}
		$fresh = wc_get_order( $order->get_id() );
		return OrderRepository::ended_with_money_or_unknown( $fresh instanceof \WC_Order ? $fresh : $order );
	}

	/**
	 * Settings screen with the Liddie header.
	 */
	public function admin_options(): void {
		SettingsForm::render_header();
		$this->form_fields = SettingsForm::mark_invalid( $this->form_fields );
		// The lifetime is stored in seconds (what the API takes) and typed in minutes.
		$this->settings['expires_in'] = SettingsForm::lifetime_minutes( $this->settings['expires_in'] ?? '' );
		// After a refused save, show what the merchant typed (with the error), not the stored value.
		$this->settings = array_merge( $this->settings, SettingsForm::rejected_input() );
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
	 * The core's quote for a coin Liddie just refused below its minimum (MinimumHint::quote()
	 * after the refusal was remembered): the minimum in the order currency, else Liddie's own
	 * USD figure, never a converted one. Null for any other failure, an uncertain refusal, or
	 * no coin chosen (the payer picks it on Liddie).
	 *
	 * @param PaymentCreationFailed $failure  The core's failure.
	 * @param string|null           $ticker   The coin the payment was requested in.
	 * @param string                $currency ISO currency of the order.
	 * @param string                $total    Exact order total (Minimums::exact_total()).
	 * @return array{amount: string, currency: string}|null
	 */
	private static function refusal_quote( PaymentCreationFailed $failure, ?string $ticker, string $currency, string $total ): ?array {
		if ( PaymentCreationFailed::BELOW_MINIMUM !== $failure->reason || ! $failure->minimumCertain || null === $ticker ) {
			return null;
		}
		return Minimums::service()->assess( $ticker, $currency, $total )->quote();
	}

	/**
	 * Private order note explaining, in plain words, why the payment did not start and what
	 * the payer was told.
	 *
	 * @param PaymentCreationFailed                        $failure  The core's failure.
	 * @param string|null                                  $ticker   Currency the payer picked.
	 * @param string                                       $currency ISO currency of the order.
	 * @param array{amount: string, currency: string}|null $quote    The core's quote for the refused coin, if any.
	 */
	public static function failure_note( PaymentCreationFailed $failure, ?string $ticker, string $currency, ?array $quote = null ): string {
		if ( self::is_display_currency_conflict( $failure ) ) {
			return sprintf(
				/* translators: %s: store currency, for example USD */
				__( 'The Liddie payment was not started: the display currency of the Liddie account is not %s, the currency of this order. Set the display currency in the Liddie dashboard (Settings) to the store currency. The order was left unpaid.', 'liddie-for-woocommerce' ),
				$currency
			);
		}
		$coin = null === $ticker ? __( 'the payment method', 'liddie-for-woocommerce' ) : Currencies::label( $ticker );
		if ( PaymentCreationFailed::BELOW_MINIMUM === $failure->reason ) {
			$figure = Messages::refusal_figure( $failure, $currency, $quote );
			if ( null === $figure ) {
				return sprintf(
					/* translators: %s: coin, for example LTC (Litecoin), or "the payment method" */
					__( 'The Liddie payment was not started: the order total is below the Liddie minimum for %s. The payer was asked to choose another payment method or add items. The order was left unpaid.', 'liddie-for-woocommerce' ),
					$coin
				);
			}
			return sprintf(
				/* translators: 1: coin, for example LTC (Litecoin), or "the payment method"; 2: minimum amount, for example 4.60; 3: its currency, for example EUR */
				__( 'The Liddie payment was not started: the order total is below the Liddie minimum for %1$s (minimum %2$s %3$s). The payer was asked to choose another payment method or add items. The order was left unpaid.', 'liddie-for-woocommerce' ),
				$coin,
				$figure[0],
				$figure[1]
			);
		}
		$previous = $failure->getPrevious();
		$kind     = $previous instanceof ApiFailure ? $previous->kind : null;
		$cause    = match ( true ) {
			ApiFailureKind::RateLimited === $kind => __( 'Liddie was busy (rate limit) and asked the store to slow down.', 'liddie-for-woocommerce' ),
			ApiFailureKind::Network === $kind => __( 'Liddie could not be reached from this server (network or timeout).', 'liddie-for-woocommerce' ),
			ApiFailureKind::ServiceUnavailable === $kind => __( 'Liddie was temporarily unavailable.', 'liddie-for-woocommerce' ),
			ApiFailureKind::EdgeChallenge === $kind => __( 'The network protection in front of Liddie held the request back.', 'liddie-for-woocommerce' ),
			PaymentCreationFailed::TEMPORARY === $failure->reason => __( 'Liddie did not accept the request for a temporary reason.', 'liddie-for-woocommerce' ),
			PaymentCreationFailed::CONFIGURATION === $failure->reason, PaymentCreationFailed::NOT_CONFIGURED === $failure->reason => __( 'The Liddie connection settings were refused or are incomplete (API key, its permissions or the account settings). Check the Liddie settings and use Test connection.', 'liddie-for-woocommerce' ),
			PaymentCreationFailed::ORDER_NOT_PAYABLE === $failure->reason, PaymentCreationFailed::ORDER_NOT_FOUND === $failure->reason => __( 'The order is no longer awaiting payment.', 'liddie-for-woocommerce' ),
			PaymentCreationFailed::UNSUPPORTED_CURRENCY === $failure->reason => __( 'Liddie accepts orders priced in USD or EUR only.', 'liddie-for-woocommerce' ),
			PaymentCreationFailed::INVALID_AMOUNT === $failure->reason => __( 'The order total cannot be charged (zero, negative or too many decimals).', 'liddie-for-woocommerce' ),
			PaymentCreationFailed::ORDER_CHANGED === $failure->reason => __( 'The order changed after its payment started receiving money; it was put on hold for review.', 'liddie-for-woocommerce' ),
			default => __( 'Liddie refused the payment request.', 'liddie-for-woocommerce' ),
		};
		$told = PaymentCreationFailed::TEMPORARY === $failure->reason
			? __( 'The payer was asked to try again in a few minutes.', 'liddie-for-woocommerce' )
			: __( 'The payer was asked to choose another payment method.', 'liddie-for-woocommerce' );
		return sprintf(
			/* translators: 1: cause, a full sentence; 2: what the payer was told, a full sentence */
			__( 'The Liddie payment was not started. %1$s %2$s Details are in WooCommerce > Status > Logs, source liddie-for-woocommerce.', 'liddie-for-woocommerce' ),
			$cause,
			$told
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
