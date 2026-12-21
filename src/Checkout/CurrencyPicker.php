<?php
/**
 * The payer's choice of coin at checkout.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Checkout;

use Liddie\WooCommerce\I18n\Messages;
use Liddie\WooCommerce\Plugin;
use Liddie\WooCommerce\Settings\GatewayOptions;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\MinimumCheck;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\MinimumHint;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Support\Decimal;

defined( 'ABSPATH' ) || exit;

/**
 * The merchant chooses which coins are accepted:
 *
 * - none: the payer chooses on the Liddie payment page;
 * - one: every payment is created in it;
 * - several: the payer picks one at checkout (classic radio list or the blocks component),
 *   and the choice is checked here against the merchant's list before anything is created.
 *
 * A coin whose minimum order is certainly above the order total is disabled before the click
 * and names its minimum in the order currency ("Minimum 23.00 EUR"); a total that may be below
 * it shows the minimum without disabling (the core's PublishedMinimums, see Minimums). The
 * server-side refusal of a below-minimum payment stays the final word.
 */
final class CurrencyPicker {

	public const FIELD = 'liddie_currency';

	/**
	 * The validated choice: a ticker, null when the payer chooses on the Liddie page, or
	 * false when the merchant accepts several coins and none of them was chosen.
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
	 * Whether the checkout posted no coin at all (every choice disabled, or none picked).
	 */
	public static function nothing_posted(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verified the checkout nonce (classic) or the Store API nonce (blocks) before calling the gateway.
		return ! isset( $_POST[ self::FIELD ] ) || ! is_string( $_POST[ self::FIELD ] ) || '' === trim( sanitize_text_field( wp_unslash( $_POST[ self::FIELD ] ) ) );
	}

	/**
	 * One entry per accepted coin, with where the current total stands against its minimum
	 * (the core's assessAll(), one read of the published list for all of them). The total and
	 * every minimum are in ONE currency: the order's on the pay-for-order page, the store's
	 * otherwise (current_total()). No USD figure is exposed to an order in another currency:
	 * the core only gives a figure it can state in that currency.
	 *
	 * @return list<array{ticker: string, label: string, icon: string, currency: string, hint: MinimumHint}>
	 */
	public static function choices(): array {
		$accepted = GatewayOptions::currencies();
		if ( array() === $accepted ) {
			return array();
		}
		[ $total, $currency ] = self::current_total();
		$hints                = Minimums::service()->assessAll( $accepted, $currency, $total );
		$choices              = array();
		foreach ( $accepted as $ticker ) {
			if ( ! isset( $hints[ $ticker ] ) ) {
				continue;
			}
			$hint      = $hints[ $ticker ];
			$icon      = Currencies::icon_path( $ticker );
			$choices[] = array(
				'ticker'   => $ticker,
				'label'    => Currencies::label( $ticker ),
				'icon'     => null === $icon ? '' : Plugin::asset_url( $icon ),
				'currency' => $currency,
				'hint'     => $hint,
			);
		}
		return $choices;
	}

	/**
	 * The choices for the blocks script: plain data, the thresholds (the core's threshold(), in
	 * the currency of choices()) in minor units, so the script only compares integers with the
	 * cart total it reads itself (it does no other arithmetic), and the core's assessment of the
	 * total of this render ('assessed'). The thresholds alone do not know a total Liddie
	 * refused (the core's refusal record), so the script applies the assessment to that same
	 * total, and its "below" to any smaller one: a coin Liddie refused is disabled exactly as
	 * in the classic checkout. Liddie's answer to the payment request stays the final word.
	 *
	 * @return list<array{ticker: string, label: string, icon: string, minimum: array{amount: string|null, currency: string, decimals: int, belowUnits: int|null, hintUnits: int|null}, assessed: array{totalUnits: int|null, status: string, disabled: bool, amount: string|null}}>
	 */
	public static function script_choices(): array {
		$choices = self::choices();
		if ( array() === $choices ) {
			return array();
		}
		$total   = self::current_total()[0];
		$service = Minimums::service();
		$out     = array();
		foreach ( $choices as $choice ) {
			$threshold = $service->threshold( $choice['ticker'], $choice['currency'] );
			$hint      = $choice['hint'];
			$out[]     = array(
				'ticker'   => $choice['ticker'],
				'label'    => $choice['label'],
				'icon'     => $choice['icon'],
				'minimum'  => array(
					'amount'     => $threshold->amount,
					'currency'   => $threshold->currency,
					'decimals'   => $threshold->decimals,
					'belowUnits' => $threshold->belowUnits,
					'hintUnits'  => $threshold->hintUnits,
				),
				'assessed' => array(
					// Rounded down like the script's own cart total, in the threshold's decimals.
					'totalUnits' => Minimums::UNKNOWN_TOTAL === $total ? null : Decimal::toUnits( $total, $threshold->decimals, false ),
					'status'     => $hint->status,
					'disabled'   => $hint->isDisabled(),
					'amount'     => $hint->amount,
				),
			);
		}
		return $out;
	}

	/**
	 * The message for a total that no accepted coin can take, or null when at least one can
	 * (or the minimums are unknown). Used by the picker and by the checkout validation, so the
	 * payer reads the reason instead of "choose a coin" when nothing is selectable.
	 */
	public static function nothing_payable_message(): ?string {
		$choices = self::choices();
		if ( array() === $choices ) {
			return null;
		}
		foreach ( $choices as $choice ) {
			if ( ! $choice['hint']->isDisabled() ) {
				return null;
			}
		}
		return self::all_below_text( $choices );
	}

	/**
	 * Total currently being paid, with its currency: the order's total in the ORDER currency on
	 * the pay-for-order page (it may differ from the store currency, for example with a
	 * multi-currency plugin), otherwise the cart total in the store currency. The total is the
	 * exact decimal WooCommerce holds (Minimums::exact_total()), or Minimums::UNKNOWN_TOTAL when
	 * it cannot be read, which never disables a coin.
	 *
	 * @return array{0: string, 1: string} [exact decimal total or UNKNOWN_TOTAL, ISO currency]
	 */
	public static function current_total(): array {
		$query    = get_query_var( 'order-pay' );
		$order_id = is_scalar( $query ) ? absint( $query ) : 0;
		if ( $order_id > 0 ) {
			$order = wc_get_order( $order_id );
			if ( $order instanceof \WC_Order ) {
				return array( Minimums::exact_total( $order->get_total( 'edit' ), $order->get_currency() ), $order->get_currency() );
			}
		}
		$cart     = function_exists( 'WC' ) ? WC()->cart : null;
		$currency = get_woocommerce_currency();
		return array( $cart instanceof \WC_Cart ? Minimums::exact_total( $cart->get_total( 'edit' ), $currency ) : Minimums::UNKNOWN_TOTAL, $currency );
	}

	/**
	 * Where another total stands for one choice, in the choice's currency (the core's assess()).
	 *
	 * @param array{ticker: string, label: string, icon: string, currency: string, hint: MinimumHint} $choice Choice.
	 * @param string                                                                                  $total  Exact decimal total in the choice's currency.
	 */
	public static function hint( array $choice, string $total ): MinimumHint {
		return Minimums::service()->assess( $choice['ticker'], $choice['currency'], $total );
	}

	/**
	 * Classic checkout markup.
	 *
	 * @param string $description Gateway description set by the merchant.
	 */
	public static function render_classic( string $description ): void {
		echo '<div class="liddie-checkout">';
		// Sandbox: the notice comes first, above the coins (as in the other Liddie plugins).
		if ( GatewayOptions::is_sandbox() ) {
			echo '<p class="liddie-checkout__test-mode">' . esc_html( Messages::test_mode_notice() ) . '</p>';
		}
		if ( '' !== trim( $description ) ) {
			echo '<div class="liddie-checkout__description">' . wp_kses_post( wpautop( wptexturize( $description ) ) ) . '</div>';
		}
		$choices = self::choices();

		if ( count( $choices ) > 1 ) {
			$first_enabled = null;
			foreach ( $choices as $choice ) {
				if ( null === $first_enabled && ! $choice['hint']->isDisabled() ) {
					$first_enabled = $choice['ticker'];
				}
			}
			echo '<fieldset class="liddie-currencies"><legend class="liddie-currencies__legend">' . esc_html( Messages::choose_coin() ) . '</legend>';
			foreach ( $choices as $choice ) {
				$hint = $choice['hint'];
				self::render_choice( $choice, $hint->isDisabled(), self::hint_text( $hint ), $choice['ticker'] === $first_enabled );
			}
			echo '</fieldset>';
			if ( null === $first_enabled ) {
				echo '<p class="liddie-checkout__notice" role="alert">' . esc_html( Messages::keep_figures_together( self::all_below_text( $choices ) ) ) . '</p>';
			}
		} elseif ( 1 === count( $choices ) ) {
			$choice = $choices[0];
			$hint   = $choice['hint'];
			echo '<p class="liddie-single">';
			if ( '' !== $choice['icon'] ) {
				echo '<img class="liddie-currency__icon" src="' . esc_url( $choice['icon'] ) . '" alt="" width="20" height="20" />';
			}
			echo '<span>' . esc_html(
				sprintf(
					/* translators: %s: coin name, for example USDT (Tron) */
					__( 'You pay in %s.', 'liddie-for-woocommerce' ),
					$choice['label']
				)
			) . '</span></p>';
			$text = self::hint_text( $hint );
			if ( $hint->isDisabled() ) {
				echo '<p class="liddie-checkout__notice" role="alert">' . esc_html( Messages::keep_figures_together( self::all_below_text( $choices ) ) ) . '</p>';
			} elseif ( null !== $text ) {
				echo '<p class="liddie-currency__minimum">' . esc_html( Messages::keep_figures_together( $text ) ) . '</p>';
			}
		}
		echo '<p class="liddie-checkout__note">' . esc_html__( 'You will complete the payment on a secure Liddie payment page. Your order is confirmed once the payment is received.', 'liddie-for-woocommerce' ) . '</p>';
		echo '</div>';
	}

	/**
	 * One radio choice.
	 *
	 * @param array{ticker: string, label: string, icon: string, currency: string, hint: MinimumHint} $choice   Choice.
	 * @param bool                                                                                    $disabled Whether the total is certainly below its minimum.
	 * @param string|null                                                                             $hint     Line under the name, if any.
	 * @param bool                                                                                    $checked  Whether it is preselected.
	 */
	private static function render_choice( array $choice, bool $disabled, ?string $hint, bool $checked ): void {
		$id = 'liddie-currency-' . strtolower( $choice['ticker'] );
		printf(
			'<label class="liddie-currency%1$s" for="%2$s"><input type="radio" id="%2$s" name="%3$s" value="%4$s"%5$s%6$s />%7$s<span class="liddie-currency__text"><span class="liddie-currency__name">%8$s</span>%9$s</span></label>',
			$disabled ? ' is-disabled' : '',
			esc_attr( $id ),
			esc_attr( self::FIELD ),
			esc_attr( $choice['ticker'] ),
			checked( $checked, true, false ),
			disabled( $disabled, true, false ),
			'' === $choice['icon'] ? '' : '<img class="liddie-currency__icon" src="' . esc_url( $choice['icon'] ) . '" alt="" width="24" height="24" />',
			esc_html( $choice['label'] ),
			null === $hint ? '' : '<span class="liddie-currency__minimum">' . esc_html( Messages::keep_figures_together( $hint ) ) . '</span>'
		);
	}

	/**
	 * The line under a coin: the core's quote (MinimumHint::quote()) when the total is below or
	 * possibly below a minimum: "Minimum 23.00 EUR" in the order currency when that figure is
	 * known, else Liddie's own USD figure for a disabled coin ("Minimum 25.00 USD", never a
	 * converted one); "Unavailable" when it is certainly below a minimum Liddie gave no figure
	 * for; otherwise nothing.
	 *
	 * @param MinimumHint $hint Where the total stands.
	 */
	public static function hint_text( MinimumHint $hint ): ?string {
		if ( ! in_array( $hint->status, array( MinimumCheck::BELOW, MinimumCheck::UNCERTAIN ), true ) ) {
			return null;
		}
		$quote = Messages::quote_figure( $hint->quote() );
		if ( null !== $quote ) {
			return Messages::minimum_line( $quote[0], $quote[1] );
		}
		return $hint->isDisabled() ? Messages::coin_unavailable() : null;
	}

	/**
	 * The notice when no accepted coin can take the total: names the lowest minimum when every
	 * coin has a figure in the choices' currency (the payer's one below-minimum sentence). With
	 * one accepted coin it is that coin's sentence ("for the selected payment method") with the
	 * core's quote (MinimumHint::quote(): the order-currency figure, else Liddie's own USD one);
	 * with several, none can be selected, so it is the "to pay with crypto" sentence, and the
	 * lowest figure is compared in the order currency only (two quotes can be in different
	 * currencies, so they are never compared).
	 *
	 * @param list<array{ticker: string, label: string, icon: string, currency: string, hint: MinimumHint}> $choices Choices.
	 */
	private static function all_below_text( array $choices ): string {
		if ( 1 === count( $choices ) ) {
			return Messages::below_minimum( $choices[0]['ticker'], true, Messages::quote_figure( $choices[0]['hint']->quote() ) );
		}
		$ticker = null;
		$lowest = null;
		foreach ( $choices as $choice ) {
			$hint = $choice['hint'];
			if ( null === $hint->amount || ! Decimal::isPlainDecimal( $hint->amount ) ) {
				return Messages::below_minimum( $ticker );
			}
			if ( null === $lowest || Decimal::compare( $hint->amount, $lowest[0] ) < 0 ) {
				$lowest = array( $hint->amount, $hint->currency );
			}
		}
		return Messages::below_minimum( $ticker, true, $lowest );
	}
}
