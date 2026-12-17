<?php
/**
 * The payer's choice of cryptocurrency at checkout.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Checkout;

use Liddie\WooCommerce\Plugin;
use Liddie\WooCommerce\Settings\GatewayOptions;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\MinimumCheck;

defined( 'ABSPATH' ) || exit;

/**
 * The merchant chooses which currencies are accepted:
 *
 * - none: the payer chooses on the Liddie payment page;
 * - one: every payment is created in it;
 * - several: the payer picks one at checkout (classic radio list or the blocks component),
 *   and the choice is checked here against the merchant's list before anything is created.
 *
 * A choice whose minimum order is certainly above the order total is disabled and names its
 * minimum in the store currency; a total that may be below it shows the minimum without
 * disabling (see Minimums). The payer is told before paying, not after. The server-side
 * refusal of a below-minimum payment stays the final word.
 */
final class CurrencyPicker {

	public const FIELD = 'liddie_currency';

	/**
	 * The validated choice: a ticker, null when the payer chooses on the Liddie page, or
	 * false when the merchant accepts several currencies and none of them was chosen.
	 *
	 * @return string|null|false
	 */
	public static function posted_choice(): string|null|false {
		$accepted = GatewayOptions::currencies();
		if ( array() === $accepted ) {
			return null;
		}
		if ( 1 === count( $accepted ) ) {
			return $accepted[0];
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verified the checkout nonce (classic) or the Store API nonce (blocks) before calling the gateway.
		$raw    = isset( $_POST[ self::FIELD ] ) && is_string( $_POST[ self::FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::FIELD ] ) ) : '';
		$ticker = strtoupper( trim( $raw ) );
		return in_array( $ticker, $accepted, true ) ? $ticker : false;
	}

	/**
	 * Whether the checkout posted no currency at all (every choice disabled, or none picked).
	 */
	public static function nothing_posted(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verified the checkout nonce (classic) or the Store API nonce (blocks) before calling the gateway.
		return ! isset( $_POST[ self::FIELD ] ) || ! is_string( $_POST[ self::FIELD ] ) || '' === trim( sanitize_text_field( wp_unslash( $_POST[ self::FIELD ] ) ) );
	}

	/**
	 * Data for the picker: one entry per accepted currency, with its minimum in the store
	 * currency as thresholds (see Minimums::threshold()). No USD figure is exposed to a store
	 * priced in another currency.
	 *
	 * @return list<array{ticker: string, label: string, coin: string, network: string|null, icon: string, minimum: array{amount: string|null, currency: string, belowCents: int|null, hintCents: int|null}}>
	 */
	public static function choices(): array {
		$accepted = GatewayOptions::currencies();
		$minimums = array() === $accepted ? array() : Minimums::for_tickers( $accepted );
		$currency = get_woocommerce_currency();
		$choices  = array();
		foreach ( $accepted as $ticker ) {
			$choices[] = array(
				'ticker'  => $ticker,
				'label'   => Currencies::label( $ticker ),
				'coin'    => Currencies::coin( $ticker ),
				'network' => Currencies::network( $ticker ),
				'icon'    => Plugin::asset_url( Currencies::icon_path( $ticker ) ),
				'minimum' => Minimums::threshold( $currency, $minimums[ $ticker ] ?? null, $ticker ),
			);
		}
		return $choices;
	}

	/**
	 * The message for a total that no accepted currency can take, or null when at least one
	 * can (or the minimums are unknown). Used by the picker and by the checkout validation, so
	 * the payer reads the reason instead of "choose a cryptocurrency" when nothing is selectable.
	 */
	public static function nothing_payable_message(): ?string {
		$choices = self::choices();
		if ( array() === $choices ) {
			return null;
		}
		[ $total, $currency ] = self::current_total();
		foreach ( $choices as $choice ) {
			if ( MinimumCheck::BELOW !== Minimums::status( $choice['minimum'], $total, $currency ) ) {
				return null;
			}
		}
		if ( 1 === count( $choices ) ) {
			return self::below_text( $choices[0]['minimum'] );
		}
		return self::all_below_text( $choices );
	}

	/**
	 * Total currently being paid: the order on the pay-for-order page, otherwise the cart.
	 *
	 * @return array{0: string, 1: string} [plain decimal total, ISO currency]
	 */
	public static function current_total(): array {
		$currency = get_woocommerce_currency();
		$query    = get_query_var( 'order-pay' );
		$order_id = is_scalar( $query ) ? absint( $query ) : 0;
		if ( $order_id > 0 ) {
			$order = wc_get_order( $order_id );
			if ( $order instanceof \WC_Order ) {
				return array( number_format( (float) $order->get_total( 'edit' ), 2, '.', '' ), $order->get_currency() );
			}
		}
		$cart  = function_exists( 'WC' ) ? WC()->cart : null;
		$total = $cart instanceof \WC_Cart ? (float) $cart->get_total( 'edit' ) : 0.0;
		return array( number_format( $total, 2, '.', '' ), $currency );
	}

	/**
	 * Classic checkout markup.
	 *
	 * @param string $description Gateway description set by the merchant.
	 */
	public static function render_classic( string $description ): void {
		echo '<div class="liddie-checkout">';
		if ( '' !== trim( $description ) ) {
			echo '<div class="liddie-checkout__description">' . wp_kses_post( wpautop( wptexturize( $description ) ) ) . '</div>';
		}
		$choices              = self::choices();
		[ $total, $currency ] = self::current_total();

		if ( count( $choices ) > 1 ) {
			$first_enabled = null;
			$statuses      = array();
			foreach ( $choices as $choice ) {
				$statuses[ $choice['ticker'] ] = Minimums::status( $choice['minimum'], $total, $currency );
				if ( null === $first_enabled && MinimumCheck::BELOW !== $statuses[ $choice['ticker'] ] ) {
					$first_enabled = $choice['ticker'];
				}
			}
			echo '<fieldset class="liddie-currencies"><legend class="liddie-currencies__legend">' . esc_html__( 'Choose a cryptocurrency', 'liddie-for-woocommerce' ) . '</legend>';
			foreach ( $choices as $choice ) {
				$status = $statuses[ $choice['ticker'] ];
				self::render_choice( $choice, MinimumCheck::BELOW === $status, self::hint_text( $choice['minimum'], $status ), $choice['ticker'] === $first_enabled );
			}
			echo '</fieldset>';
			if ( null === $first_enabled ) {
				echo '<p class="liddie-checkout__notice" role="alert">' . esc_html( self::all_below_text( $choices ) ) . '</p>';
			}
		} elseif ( 1 === count( $choices ) ) {
			$choice = $choices[0];
			$status = Minimums::status( $choice['minimum'], $total, $currency );
			echo '<p class="liddie-single">';
			echo '<img class="liddie-currency__icon" src="' . esc_url( $choice['icon'] ) . '" alt="" width="20" height="20" />';
			echo '<span>' . esc_html(
				sprintf(
					/* translators: %s: currency name, for example USDT (TRON) */
					__( 'You pay in %s.', 'liddie-for-woocommerce' ),
					$choice['label']
				)
			) . '</span></p>';
			$hint = self::hint_text( $choice['minimum'], $status );
			if ( MinimumCheck::BELOW === $status ) {
				echo '<p class="liddie-checkout__notice" role="alert">' . esc_html( self::below_text( $choice['minimum'] ) ) . '</p>';
			} elseif ( null !== $hint ) {
				echo '<p class="liddie-currency__minimum">' . esc_html( $hint ) . '</p>';
			}
		}
		echo '<p class="liddie-checkout__note">' . esc_html__( 'You will complete the payment on a secure Liddie payment page. Your order is confirmed once the payment is received.', 'liddie-for-woocommerce' ) . '</p>';
		echo '</div>';
	}

	/**
	 * One radio choice.
	 *
	 * @param array{ticker: string, label: string, coin: string, network: string|null, icon: string, minimum: array{amount: string|null, currency: string, belowCents: int|null, hintCents: int|null}} $choice  Choice.
	 * @param bool                                                                                                                                                                                     $below   Whether the total is certainly below its minimum (disabled).
	 * @param string|null                                                                                                                                                                              $hint    Minimum line to show, if any.
	 * @param bool                                                                                                                                                                                     $checked Whether it is preselected.
	 */
	private static function render_choice( array $choice, bool $below, ?string $hint, bool $checked ): void {
		$id = 'liddie-currency-' . strtolower( $choice['ticker'] );
		printf(
			'<label class="liddie-currency%1$s" for="%2$s"><input type="radio" id="%2$s" name="%3$s" value="%4$s"%5$s%6$s /><img class="liddie-currency__icon" src="%7$s" alt="" width="24" height="24" /><span class="liddie-currency__text"><span class="liddie-currency__name">%8$s</span>%9$s%10$s</span></label>',
			$below ? ' is-disabled' : '',
			esc_attr( $id ),
			esc_attr( self::FIELD ),
			esc_attr( $choice['ticker'] ),
			checked( $checked, true, false ),
			disabled( $below, true, false ),
			esc_url( $choice['icon'] ),
			esc_html( $choice['coin'] ),
			null === $choice['network'] ? '' : '<span class="liddie-currency__network">' . esc_html( $choice['network'] ) . '</span>',
			null === $hint ? '' : '<span class="liddie-currency__minimum">' . esc_html( $hint ) . '</span>'
		);
	}

	/**
	 * The minimum line of a choice: "Minimum 4.60 EUR" when the total is below or possibly
	 * below a known figure, "Below the minimum" when it is certainly below an amount that is
	 * not known in the store currency, otherwise nothing.
	 *
	 * @param array{amount: string|null, currency: string, belowCents: int|null, hintCents: int|null} $minimum Threshold.
	 * @param string                                                                                  $status  MinimumCheck status.
	 */
	public static function hint_text( array $minimum, string $status ): ?string {
		if ( ! in_array( $status, array( MinimumCheck::BELOW, MinimumCheck::UNCERTAIN ), true ) ) {
			return null;
		}
		if ( null !== $minimum['amount'] ) {
			return sprintf(
				/* translators: 1: minimum amount, for example 4.60; 2: store currency, for example EUR */
				__( 'Minimum %1$s %2$s', 'liddie-for-woocommerce' ),
				$minimum['amount'],
				$minimum['currency']
			);
		}
		return MinimumCheck::BELOW === $status ? __( 'Below the minimum', 'liddie-for-woocommerce' ) : null;
	}

	/**
	 * Notice when one currency is accepted and the total is below its minimum.
	 *
	 * @param array{amount: string|null, currency: string, belowCents: int|null, hintCents: int|null} $minimum Threshold.
	 */
	private static function below_text( array $minimum ): string {
		if ( null === $minimum['amount'] ) {
			return __( 'This amount is below the minimum for the selected payment method. Choose another payment method or add items to your order.', 'liddie-for-woocommerce' );
		}
		return sprintf(
			/* translators: 1: the minimum amount, for example 4.60; 2: its currency, for example EUR */
			__( 'This amount is below the minimum for the selected payment method (minimum %1$s %2$s). Choose another payment method or add items to your order.', 'liddie-for-woocommerce' ),
			$minimum['amount'],
			$minimum['currency']
		);
	}

	/**
	 * Notice when every accepted currency is below its minimum: names the lowest minimum when
	 * every choice has a figure in the store currency.
	 *
	 * @param list<array{ticker: string, label: string, coin: string, network: string|null, icon: string, minimum: array{amount: string|null, currency: string, belowCents: int|null, hintCents: int|null}}> $choices Choices.
	 */
	private static function all_below_text( array $choices ): string {
		$lowest = null;
		foreach ( $choices as $choice ) {
			$cents = null === $choice['minimum']['amount'] ? null : Minimums::to_cents( $choice['minimum']['amount'], true );
			if ( null === $cents ) {
				$lowest = null;
				break;
			}
			if ( null === $lowest || $cents < $lowest[0] ) {
				$lowest = array( $cents, $choice['minimum'] );
			}
		}
		if ( null === $lowest ) {
			return __( 'This order is below the minimum for crypto payments. Choose another payment method or add items to your order.', 'liddie-for-woocommerce' );
		}
		return sprintf(
			/* translators: 1: the lowest minimum amount, for example 4.60; 2: its currency, for example EUR */
			__( 'This order is below the minimum for crypto payments (lowest minimum %1$s %2$s). Choose another payment method or add items to your order.', 'liddie-for-woocommerce' ),
			(string) $lowest[1]['amount'],
			$lowest[1]['currency']
		);
	}
}
