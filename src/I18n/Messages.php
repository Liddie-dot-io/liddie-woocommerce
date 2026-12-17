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
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\PaymentCreationFailed;

defined( 'ABSPATH' ) || exit;

/**
 * The core's canonical English strings (I18n\CustomerMessages and ConnectionTester), repeated
 * literally inside WordPress translation calls so makepot can extract them. A unit test
 * asserts each one is identical to the core's constant, so the four Liddie plugins always say
 * the same thing. None of them carries a key, an HTTP status, a provider name or raw API text.
 */
final class Messages {

	/**
	 * What the payer sees when the payment could not be started.
	 *
	 * @param PaymentCreationFailed $failure The core's failure.
	 */
	public static function for_creation_failure( PaymentCreationFailed $failure ): string {
		switch ( $failure->reason ) {
			case PaymentCreationFailed::NOT_CONFIGURED:
			case PaymentCreationFailed::CONFIGURATION:
				return __( 'This payment method is not available right now. Please choose another payment method.', 'liddie-for-woocommerce' );
			case PaymentCreationFailed::ORDER_NOT_FOUND:
			case PaymentCreationFailed::ORDER_NOT_PAYABLE:
				return __( 'This order cannot be paid. Please contact the store.', 'liddie-for-woocommerce' );
			case PaymentCreationFailed::UNSUPPORTED_CURRENCY:
				return __( 'This payment method does not support the currency of this order.', 'liddie-for-woocommerce' );
			case PaymentCreationFailed::INVALID_AMOUNT:
				return __( 'This order total cannot be paid with this payment method.', 'liddie-for-woocommerce' );
			case PaymentCreationFailed::BELOW_MINIMUM:
				// Liddie publishes minimums in USD; the figure is named in USD whatever the store
				// currency. A code-less refusal of a total that is only possibly below (a EUR total
				// inside the exchange-rate band) says "may be below".
				$minimum = self::format_usd( $failure->minimumUsd );
				if ( ! $failure->minimumCertain ) {
					return null !== $minimum
						? sprintf(
							/* translators: %s: the minimum amount in US dollars, for example 25.00 */
							__( 'This amount may be below the minimum for the selected payment method (%s USD). Choose another payment method or add items to your order.', 'liddie-for-woocommerce' ),
							$minimum
						)
						: __( 'This amount may be below the minimum for the selected payment method. Choose another payment method or add items to your order.', 'liddie-for-woocommerce' );
				}
				if ( null !== $minimum ) {
					return sprintf(
						/* translators: %s: the minimum amount in US dollars, for example 25.00 */
						__( 'This amount is below the minimum for the selected payment method (%s USD). Choose another payment method or add items to your order.', 'liddie-for-woocommerce' ),
						$minimum
					);
				}
				return __( 'This amount is below the minimum for the selected payment method. Choose another payment method or add items to your order.', 'liddie-for-woocommerce' );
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
	 * @param CustomerStatus $status Status from the core's return handler.
	 */
	public static function for_status( CustomerStatus $status ): string {
		return match ( $status ) {
			CustomerStatus::Paid => __( 'Thank you. Your payment was received and your order is confirmed.', 'liddie-for-woocommerce' ),
			CustomerStatus::Processing => __( 'Your payment is being confirmed on the network. This page will update when it is complete.', 'liddie-for-woocommerce' ),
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
	 * A USD minimum with two decimals, or null when unusable.
	 *
	 * @param string|null $minimum_usd Plain decimal string.
	 */
	public static function format_usd( ?string $minimum_usd ): ?string {
		if ( null === $minimum_usd || 1 !== preg_match( '/^\d{1,9}(\.\d{1,8})?$/D', $minimum_usd ) ) {
			return null;
		}
		$parts    = explode( '.', $minimum_usd, 2 );
		$fraction = substr( str_pad( $parts[1] ?? '', 2, '0' ), 0, 2 );
		$rest     = substr( $parts[1] ?? '', 2 );
		if ( '' !== $rest && '' !== trim( $rest, '0' ) ) {
			// Never round a minimum down: 24.999 is shown as 25.00.
			$cents    = (int) $parts[0] * 100 + (int) $fraction + 1;
			$parts[0] = (string) intdiv( $cents, 100 );
			$fraction = str_pad( (string) ( $cents % 100 ), 2, '0', STR_PAD_LEFT );
		}
		return $parts[0] . '.' . $fraction;
	}
}
