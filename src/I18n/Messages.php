<?php
/**
 * Translated texts for payers and merchants.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\I18n;

use LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain\CustomerStatus;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain\Environment;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\ConnectionStatus;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\I18n\Terms;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\PaymentCreationFailed;

defined( 'ABSPATH' ) || exit;

/**
 * The core's canonical English strings (the term table I18n\Terms, I18n\CustomerMessages and
 * ConnectionTester), repeated literally inside WordPress translation calls so makepot can
 * extract them. A unit test asserts each one is identical to the core's constant, so the four
 * Liddie plugins always say the same thing. None of them carries a key, an HTTP status, a
 * provider name or raw API text.
 */
final class Messages {

	/**
	 * Keeps every amount next to its currency on screen: the plain space between a figure and
	 * the code that follows it ("23.00 EUR", "0.4 LTC", "0.2 USDT_POLYGON") becomes a
	 * non-breaking space, so a narrow coin tile or an order panel cell never shows "23.00" on
	 * one line and "EUR" on the next. The words of the term table stay exactly as the core
	 * says them; only the space inside a figure changes. Apply it before escaping.
	 *
	 * @param string $text Text that may hold figures.
	 */
	public static function keep_figures_together( string $text ): string {
		return (string) preg_replace( '/(?<=\d) (?=[A-Z][A-Z0-9_]{2,}\b)/', "\u{00A0}", $text );
	}

	/**
	 * Default payment method title at checkout (Terms::PAYMENT_METHOD_TITLE).
	 */
	public static function method_title(): string {
		return __( 'Pay with crypto', 'liddie-for-woocommerce' );
	}

	/**
	 * Default payment method description at checkout (Terms::PAYMENT_METHOD_DESCRIPTION).
	 */
	public static function method_description(): string {
		return __( 'Pay with Bitcoin, Ethereum, USDT, USDC and other crypto from your own wallet. You choose the coin and network before you pay.', 'liddie-for-woocommerce' );
	}

	/**
	 * The payment method's name in admin screens and order notes (Terms::PAYMENT_METHOD_NAME).
	 */
	public static function method_name(): string {
		return __( 'Liddie', 'liddie-for-woocommerce' );
	}

	/**
	 * Label of the coin selector (Terms::CHOOSE_COIN).
	 */
	public static function choose_coin(): string {
		return __( 'Choose a coin', 'liddie-for-woocommerce' );
	}

	/**
	 * A coin that cannot be chosen for this order (Terms::COIN_UNAVAILABLE).
	 */
	public static function coin_unavailable(): string {
		return __( 'Unavailable', 'liddie-for-woocommerce' );
	}

	/**
	 * "Minimum 23.00 EUR" (Terms::MINIMUM_LINE), or null when the figure is unusable.
	 *
	 * @param string $amount   Plain decimal minimum.
	 * @param string $currency ISO currency.
	 */
	public static function minimum_line( string $amount, string $currency ): ?string {
		$currency = strtoupper( $currency );
		$figure   = Terms::minimumAmount( $amount, $currency );
		if ( null === $figure || 1 !== preg_match( '/^[A-Z]{3}$/D', $currency ) ) {
			return null;
		}
		return sprintf(
			/* translators: 1: minimum amount, for example 23.00; 2: store currency, for example EUR */
			__( 'Minimum %1$s %2$s', 'liddie-for-woocommerce' ),
			$figure,
			$currency
		);
	}

	/**
	 * The short status word of a payment state (Terms::statusLabel()).
	 *
	 * @param CustomerStatus $status Status.
	 */
	public static function status_label( CustomerStatus $status ): string {
		return match ( $status ) {
			CustomerStatus::Paid => __( 'Paid', 'liddie-for-woocommerce' ),
			CustomerStatus::Processing => __( 'Confirming', 'liddie-for-woocommerce' ),
			CustomerStatus::AwaitingPayment => __( 'Awaiting payment', 'liddie-for-woocommerce' ),
			CustomerStatus::PartiallyPaid => __( 'Partially paid', 'liddie-for-woocommerce' ),
			CustomerStatus::Underpaid => __( 'Underpaid', 'liddie-for-woocommerce' ),
			CustomerStatus::UnderReview => __( 'Under review', 'liddie-for-woocommerce' ),
			CustomerStatus::Expired => __( 'Expired', 'liddie-for-woocommerce' ),
			CustomerStatus::Cancelled => __( 'Cancelled', 'liddie-for-woocommerce' ),
			CustomerStatus::Unknown => __( 'Payment not found', 'liddie-for-woocommerce' ),
		};
	}

	/**
	 * The heading of an order whose payment Liddie refused below the minimum
	 * (Terms::STATUS_BELOW_MINIMUM), above the below-minimum sentence on the return page.
	 */
	public static function below_minimum_heading(): string {
		return __( 'Amount below the minimum', 'liddie-for-woocommerce' );
	}

	/**
	 * The payer's message for a total below the minimum (CustomerMessages::belowMinimum() in the
	 * order context): "for the selected payment method" when a coin was chosen, "to pay with
	 * crypto" when the payer picks the coin on Liddie (null ticker); "may be below" when Liddie
	 * did not say so for certain, which never quotes a figure; otherwise the minimum in the
	 * order currency when it is known.
	 *
	 * @param string|null                      $ticker  The coin chosen, null when none was.
	 * @param bool                             $certain Whether Liddie said so for certain.
	 * @param array{0: string, 1: string}|null $figure  Minimum amount and ISO currency.
	 */
	public static function below_minimum( ?string $ticker, bool $certain = true, ?array $figure = null ): string {
		if ( ! $certain ) {
			return null === $ticker
				? __( 'This amount may be below the minimum to pay with crypto. Please choose another payment method or add items to your order.', 'liddie-for-woocommerce' )
				: __( 'This amount may be below the minimum for the selected payment method. Please choose another payment method or add items to your order.', 'liddie-for-woocommerce' );
		}
		if ( null !== $figure ) {
			return null === $ticker
				? sprintf(
					/* translators: 1: the minimum amount, for example 4.60; 2: its currency, for example EUR */
					__( 'This amount is below the minimum to pay with crypto (minimum %1$s %2$s). Please choose another payment method or add items to your order.', 'liddie-for-woocommerce' ),
					$figure[0],
					$figure[1]
				)
				: sprintf(
					/* translators: 1: the minimum amount, for example 4.60; 2: its currency, for example EUR */
					__( 'This amount is below the minimum for the selected payment method (minimum %1$s %2$s). Please choose another payment method or add items to your order.', 'liddie-for-woocommerce' ),
					$figure[0],
					$figure[1]
				);
		}
		return null === $ticker
			? __( 'This amount is below the minimum to pay with crypto. Please choose another payment method or add items to your order.', 'liddie-for-woocommerce' )
			: __( 'This amount is below the minimum for the selected payment method. Please choose another payment method or add items to your order.', 'liddie-for-woocommerce' );
	}

	/**
	 * The notice shown at checkout while the sandbox environment is active
	 * (Terms::TEST_MODE_NOTICE).
	 */
	public static function test_mode_notice(): string {
		return __( 'Test mode: no real money is moved.', 'liddie-for-woocommerce' );
	}

	/**
	 * The amount the payment asked for (Terms::REQUESTED), the first of the three payment rows
	 * of the admin order panel; never "Invoiced".
	 */
	public static function requested_label(): string {
		return __( 'Requested', 'liddie-for-woocommerce' );
	}

	/**
	 * What Liddie received so far on a partially paid payment (Terms::RECEIVED): the payer's
	 * return page and the admin order panel use the same word.
	 */
	public static function received_label(): string {
		return __( 'Received', 'liddie-for-woocommerce' );
	}

	/**
	 * What is still due on a partially paid payment (Terms::REMAINING), payer and admin alike;
	 * the term tests ban the local variants this panel and other stores used before.
	 */
	public static function remaining_label(): string {
		return __( 'Remaining', 'liddie-for-woocommerce' );
	}

	/**
	 * The admin badge of an order whose Liddie payment waits for a person (Terms::REVIEW_LABEL,
	 * the same word as the Under review status).
	 */
	public static function review_label(): string {
		return __( 'Under review', 'liddie-for-woocommerce' );
	}

	/**
	 * The admin banner over orders held for review (Terms::REVIEW_NOTICE).
	 */
	public static function review_notice(): string {
		return __( 'Liddie payments under review.', 'liddie-for-woocommerce' );
	}

	/**
	 * Label of the time the shown figures were last confirmed (Terms::LAST_CONFIRMED).
	 */
	public static function last_confirmed(): string {
		return __( 'Last confirmed', 'liddie-for-woocommerce' );
	}

	/**
	 * The admin sentence when Liddie could not be read and the panel shows the last confirmed
	 * status and figures (Terms::LAST_CONFIRMED_NOTICE).
	 */
	public static function last_confirmed_notice(): string {
		return __( 'Liddie could not be reached just now. The status and figures shown are the last confirmed ones.', 'liddie-for-woocommerce' );
	}

	/**
	 * Written in place of a figure no read confirmed (core Terms::FIGURE_NOT_CONFIRMED), never "?".
	 */
	public static function figure_not_confirmed(): string {
		return __( 'not confirmed', 'liddie-for-woocommerce' );
	}

	/**
	 * The payer's notice above a status that comes from the stored state (core
	 * CustomerMessages::STATUS_LAST_CONFIRMED).
	 */
	public static function last_confirmed_payer(): string {
		return __( 'We could not check your payment just now. This is its last confirmed status.', 'liddie-for-woocommerce' );
	}

	/**
	 * The crypto asset a payment is made in, as a label (Terms::COIN).
	 */
	public static function coin(): string {
		return __( 'Coin', 'liddie-for-woocommerce' );
	}

	/**
	 * Label of the environment setting (Terms::ENVIRONMENT).
	 */
	public static function environment(): string {
		return __( 'Environment', 'liddie-for-woocommerce' );
	}

	/**
	 * The payment lifetime setting: label, placeholder, help and error
	 * (Terms::PAYMENT_LIFETIME_LABEL, _DEFAULT, _HELP and _ERROR).
	 *
	 * @return array{label: string, default: string, help: string, error: string}
	 */
	public static function payment_lifetime(): array {
		return array(
			'label'   => __( 'Payment lifetime (minutes)', 'liddie-for-woocommerce' ),
			'default' => __( 'Liddie default', 'liddie-for-woocommerce' ),
			'help'    => __( 'How long the payer has to send the payment, from 1 to 2880 minutes. Leave empty for the Liddie default.', 'liddie-for-woocommerce' ),
			'error'   => __( 'The payment lifetime must be between 1 and 2880 minutes, or empty for the Liddie default.', 'liddie-for-woocommerce' ),
		);
	}

	/**
	 * Label of the setting that lists the coins the payer may choose from (Terms::ACCEPTED_COINS).
	 */
	public static function accepted_coins(): string {
		return __( 'Accepted coins', 'liddie-for-woocommerce' );
	}

	/**
	 * The two environments as the term table names them (Terms::ENVIRONMENT_SANDBOX and
	 * Terms::ENVIRONMENT_PRODUCTION).
	 *
	 * @return array{sandbox: string, production: string}
	 */
	public static function environment_labels(): array {
		return array(
			'sandbox'    => __( 'Sandbox (test payments)', 'liddie-for-woocommerce' ),
			'production' => __( 'Production (real payments)', 'liddie-for-woocommerce' ),
		);
	}

	/**
	 * Checkout error when the store accepts several coins and the payer picked none.
	 */
	public static function choose_coin_error(): string {
		return __( 'Choose the coin you want to pay with.', 'liddie-for-woocommerce' );
	}

	/**
	 * What the payer sees when the payment could not be started
	 * (CustomerMessages::forRefusal() in the order context), with the minimum in the order
	 * currency for a certain below-minimum refusal when it is known.
	 *
	 * @param PaymentCreationFailed                        $failure        The core's failure.
	 * @param string|null                                  $ticker         The coin the payment was requested in; null when
	 *                                                                     the payer picks it on Liddie.
	 * @param string|null                                  $order_currency ISO currency of the order; a minimum the refusal
	 *                                                                     stated in another currency is not shown.
	 * @param array{amount: string, currency: string}|null $quote The core's quote for the refused coin
	 *                                              (MinimumHint::quote()), used when the refusal stated no
	 *                                              figure in the order currency: Liddie's own USD figure,
	 *                                              never a converted one.
	 */
	public static function for_creation_failure( PaymentCreationFailed $failure, ?string $ticker, ?string $order_currency = null, ?array $quote = null ): string {
		switch ( $failure->reason ) {
			case PaymentCreationFailed::NOT_CONFIGURED:
			case PaymentCreationFailed::CONFIGURATION:
				return __( 'This payment method is not available right now. Please choose another payment method.', 'liddie-for-woocommerce' );
			case PaymentCreationFailed::ORDER_NOT_FOUND:
			case PaymentCreationFailed::ORDER_NOT_PAYABLE:
				return __( 'This order cannot be paid. Please contact the store.', 'liddie-for-woocommerce' );
			case PaymentCreationFailed::UNSUPPORTED_CURRENCY:
				return __( 'This payment method does not support the currency of this order. Please choose another payment method.', 'liddie-for-woocommerce' );
			case PaymentCreationFailed::INVALID_AMOUNT:
				return __( 'This order total cannot be paid with this payment method. Please choose another payment method.', 'liddie-for-woocommerce' );
			case PaymentCreationFailed::BELOW_MINIMUM:
				// The minimum Liddie stated in the order currency (coded refusal), else the core's
				// quote for the coin (Liddie's own USD figure in a EUR store); a code-less refusal of a
				// total that is only possibly below (a EUR total inside the exchange-rate band) says
				// "may be below", without a figure.
				return self::below_minimum( $ticker, $failure->minimumCertain, self::refusal_figure( $failure, $order_currency, $quote ) );
			case PaymentCreationFailed::ORDER_CHANGED:
				return __( 'Your order changed after the payment started. Please contact the store.', 'liddie-for-woocommerce' );
			case PaymentCreationFailed::TEMPORARY:
				return __( 'The payment could not be started right now. Please try again in a few minutes.', 'liddie-for-woocommerce' );
			default:
				return __( 'The payment could not be started. Please try again or choose another payment method.', 'liddie-for-woocommerce' );
		}
	}

	/**
	 * What the payer sees on the order-received page.
	 *
	 * @param CustomerStatus $status          Status from the core's return handler.
	 * @param bool           $payment_offered False when the page shows no payment step (after a
	 *                                        failed read, or no link for another reason): the
	 *                                        core's _CHECK_AGAIN sentences, which promise none
	 *                                        (CustomerMessages::forStatus() $paymentOffered).
	 */
	public static function for_status( CustomerStatus $status, bool $payment_offered = true ): string {
		if ( ! $payment_offered ) {
			switch ( $status ) {
				case CustomerStatus::AwaitingPayment:
					return __( 'We have not received your payment yet. If you already sent it, please check again in a moment.', 'liddie-for-woocommerce' );
				case CustomerStatus::PartiallyPaid:
					return __( 'Part of your payment was received, but the order total is not covered yet. Please check again in a moment before you send the remaining amount.', 'liddie-for-woocommerce' );
				case CustomerStatus::Expired:
					return __( 'The payment expired before it was completed. Please check again in a moment.', 'liddie-for-woocommerce' );
				case CustomerStatus::Cancelled:
					return __( 'The payment was cancelled. Please check again in a moment.', 'liddie-for-woocommerce' );
				default:
					break;
			}
		}
		return match ( $status ) {
			CustomerStatus::Paid => __( 'Thank you. Your payment was received and your order is confirmed.', 'liddie-for-woocommerce' ),
			CustomerStatus::Processing => __( 'Your payment is being confirmed on the network. This page will update when it is complete.', 'liddie-for-woocommerce' ),
			CustomerStatus::AwaitingPayment => __( 'We have not received your payment yet. If you already sent it, this page will update when it arrives; otherwise return to the payment page to complete it.', 'liddie-for-woocommerce' ),
			CustomerStatus::PartiallyPaid => __( 'Part of your payment was received, but the order total is not covered yet. Return to the payment page to send the remaining amount.', 'liddie-for-woocommerce' ),
			CustomerStatus::Underpaid => __( 'Your payment was received but it is less than the order total. The store will contact you.', 'liddie-for-woocommerce' ),
			CustomerStatus::UnderReview => __( 'Your payment was received and is being reviewed by the store.', 'liddie-for-woocommerce' ),
			CustomerStatus::Expired => __( 'The payment expired before it was completed. You can pay the order again.', 'liddie-for-woocommerce' ),
			CustomerStatus::Cancelled => __( 'The payment was cancelled. You can pay the order again.', 'liddie-for-woocommerce' ),
			CustomerStatus::Unknown => __( 'We could not find a payment for this order.', 'liddie-for-woocommerce' ),
		};
	}

	/**
	 * Merchant-facing result of "Test connection".
	 *
	 * @param ConnectionStatus $status      Result code.
	 * @param Environment      $environment Environment tested.
	 */
	public static function for_connection( ConnectionStatus $status, Environment $environment ): string {
		$env_name = Environment::Sandbox === $environment ? 'sandbox' : 'production';
		$prefix   = $environment->keyPrefix();
		return match ( $status ) {
			/* translators: %s: environment name, sandbox or production */
			ConnectionStatus::Ok => sprintf( __( 'Connected to Liddie (%s). The API key is valid and can read payments.', 'liddie-for-woocommerce' ), $env_name ),
			ConnectionStatus::MissingKey => __( 'Enter your Liddie API key.', 'liddie-for-woocommerce' ),
			/* translators: %s: the key prefix, lid_test_ or lid_live_ */
			ConnectionStatus::MalformedKey => sprintf( __( 'The API key is malformed. It must start with %s and contain no spaces or hidden characters.', 'liddie-for-woocommerce' ), $prefix ),
			/* translators: 1: environment name, sandbox or production; 2: the key prefix, lid_test_ or lid_live_ */
			ConnectionStatus::WrongEnvironment => sprintf( __( 'This key belongs to the other environment. In %1$s mode use a key that starts with %2$s.', 'liddie-for-woocommerce' ), $env_name, $prefix ),
			ConnectionStatus::BadKey => __( 'Liddie rejected the API key. It may be revoked, expired or from another account; create a new key in the Liddie dashboard.', 'liddie-for-woocommerce' ),
			ConnectionStatus::InsufficientPermissions => __( 'Liddie refused the request. Give the key the payments:read and payments:create permissions and check its IP allowlist.', 'liddie-for-woocommerce' ),
			ConnectionStatus::EdgeChallenge => __( 'The request was stopped by the network protection in front of Liddie, not by Liddie itself. Wait a few minutes and try again; if it persists, contact Liddie support with your server IP address.', 'liddie-for-woocommerce' ),
			ConnectionStatus::RateLimited => __( 'Too many requests to Liddie right now. Wait a minute and try again.', 'liddie-for-woocommerce' ),
			ConnectionStatus::Network => __( 'Liddie could not be reached from this server (network, DNS, TLS or timeout). Check outbound HTTPS access.', 'liddie-for-woocommerce' ),
			ConnectionStatus::ServiceUnavailable => __( 'Liddie is temporarily unavailable. Try again in a few minutes.', 'liddie-for-woocommerce' ),
			ConnectionStatus::Unexpected => __( 'Liddie answered in an unexpected way. Try again; if it persists, contact Liddie support.', 'liddie-for-woocommerce' ),
		};
	}

	/**
	 * Merchant-facing state of the webhook signing secret after a connection test.
	 *
	 * @param string $state ConnectionReport::SECRET_* value.
	 */
	public static function for_secret_state( string $state ): string {
		return match ( $state ) {
			'present' => __( 'The webhook signing secret is stored. Liddie cannot check it remotely: send a test webhook from the Liddie dashboard to confirm it.', 'liddie-for-woocommerce' ),
			'malformed' => __( 'The webhook signing secret is malformed. Paste the 64-character hexadecimal value from the Liddie dashboard (Webhooks).', 'liddie-for-woocommerce' ),
			default => __( 'No webhook signing secret is stored. Without it, payments are confirmed only by the return page and the scheduled check.', 'liddie-for-woocommerce' ),
		};
	}

	/**
	 * The minimum of a below-minimum refusal to name, formatted, with its currency: only when
	 * it is in the order currency (or the order currency is not known). Null otherwise.
	 *
	 * @param PaymentCreationFailed $failure        The core's failure.
	 * @param string|null           $order_currency ISO currency of the order.
	 * @return array{0: string, 1: string}|null
	 */
	public static function minimum_figure( PaymentCreationFailed $failure, ?string $order_currency ): ?array {
		$figure = $failure->minimumFigure();
		// At most nine whole digits: an absurd figure is not named to the payer.
		if ( null === $figure || 1 !== preg_match( '/^[A-Z]{3}$/D', $figure[1] ) || 1 !== preg_match( '/^\d{1,9}(\.\d{1,18})?$/D', $figure[0] ) ) {
			return null;
		}
		if ( null !== $order_currency && strtoupper( $order_currency ) !== $figure[1] ) {
			return null;
		}
		$amount = Terms::minimumAmount( $figure[0], $figure[1] );
		return null === $amount ? null : array( $amount, $figure[1] );
	}

	/**
	 * A core quote (MinimumHint::quote(): the minimum in the order currency, else Liddie's own
	 * USD figure, never a converted one) as a figure to show: [amount, ISO currency] with the
	 * currency's decimals, or null when there is none or it is not a sane figure (at most nine
	 * whole digits, a three-letter code).
	 *
	 * @param array{amount: string, currency: string}|null $quote The core's quote.
	 * @return array{0: string, 1: string}|null
	 */
	public static function quote_figure( ?array $quote ): ?array {
		if ( null === $quote || 1 !== preg_match( '/^[A-Z]{3}$/D', $quote['currency'] ) || 1 !== preg_match( '/^\d{1,9}(\.\d{1,18})?$/D', $quote['amount'] ) ) {
			return null;
		}
		$amount = Terms::minimumAmount( $quote['amount'], $quote['currency'] );
		return null === $amount ? null : array( $amount, $quote['currency'] );
	}

	/**
	 * The figure to quote with a below-minimum refusal of a payment request: the minimum Liddie
	 * stated in the order currency, else the core's quote for the refused coin (after the
	 * refusal was remembered: Liddie's own USD figure when no order-currency figure is known),
	 * else none. An uncertain refusal never quotes a figure.
	 *
	 * @param PaymentCreationFailed                        $failure        The core's failure.
	 * @param string|null                                  $order_currency ISO currency of the order.
	 * @param array{amount: string, currency: string}|null $quote          The core's quote for the refused coin, if any.
	 * @return array{0: string, 1: string}|null
	 */
	public static function refusal_figure( PaymentCreationFailed $failure, ?string $order_currency, ?array $quote ): ?array {
		if ( PaymentCreationFailed::BELOW_MINIMUM !== $failure->reason || ! $failure->minimumCertain ) {
			return null;
		}
		return self::minimum_figure( $failure, $order_currency ) ?? self::quote_figure( $quote );
	}
}
