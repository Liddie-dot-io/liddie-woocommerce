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
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\MinimumThreshold;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\PublishedMinimums;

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
 * and names its minimum in the store currency ("Minimum 23.00 EUR"); a total that may be below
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
	 * One entry per accepted coin, with its minimum in the store currency (one read of the
	 * published list for all of them). No USD figure is exposed to a store priced in another
	 * currency: the core only gives a figure it can state in the store currency.
	 *
	 * @return list<array{ticker: string, label: string, icon: string, threshold: MinimumThreshold}>
	 */
	public static function choices(): array {
		$accepted   = GatewayOptions::currencies();
		$thresholds = array() === $accepted ? array() : Minimums::thresholds( $accepted, get_woocommerce_currency() );
		$choices    = array();
		foreach ( $accepted as $ticker ) {
			$threshold = $thresholds[ $ticker ] ?? null;
			if ( ! $threshold instanceof MinimumThreshold ) {
				continue;
			}
			$icon      = Currencies::icon_path( $ticker );
			$choices[] = array(
				'ticker'    => $ticker,
				'label'     => Currencies::label( $ticker ),
				'icon'      => null === $icon ? '' : Plugin::asset_url( $icon ),
				'threshold' => $threshold,
			);
		}
		return $choices;
	}

	/**
	 * The choices for the blocks script: plain data, the thresholds in minor units so the
	 * script only compares integers (it does no other arithmetic).
	 *
	 * @return list<array{ticker: string, label: string, icon: string, minimum: array{amount: string|null, currency: string, decimals: int, belowUnits: int|null, hintUnits: int|null}}>
	 */
	public static function script_choices(): array {
		$out = array();
		foreach ( self::choices() as $choice ) {
			$threshold = $choice['threshold'];
			$out[]     = array(
				'ticker'  => $choice['ticker'],
				'label'   => $choice['label'],
				'icon'    => $choice['icon'],
				'minimum' => array(
					'amount'     => $threshold->amount,
					'currency'   => $threshold->currency,
					'decimals'   => $threshold->decimals,
					'belowUnits' => $threshold->belowUnits,
					'hintUnits'  => $threshold->hintUnits,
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
		[ $total ] = self::current_total();
		foreach ( $choices as $choice ) {
			if ( ! self::hint( $choice, $total )->isDisabled() ) {
				return null;
			}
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
	 * Where the total stands for one choice.
	 *
	 * @param array{ticker: string, label: string, icon: string, threshold: MinimumThreshold} $choice Choice.
	 * @param string                                                                          $total  Plain decimal total.
	 */
	public static function hint( array $choice, string $total ): MinimumHint {
		return Minimums::hint( $choice['threshold'], $choice['ticker'], $total );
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
		$choices   = self::choices();
		[ $total ] = self::current_total();

		if ( count( $choices ) > 1 ) {
			$first_enabled = null;
			$hints         = array();
			foreach ( $choices as $choice ) {
				$hints[ $choice['ticker'] ] = self::hint( $choice, $total );
				if ( null === $first_enabled && ! $hints[ $choice['ticker'] ]->isDisabled() ) {
					$first_enabled = $choice['ticker'];
				}
			}
			echo '<fieldset class="liddie-currencies"><legend class="liddie-currencies__legend">' . esc_html( Messages::choose_coin() ) . '</legend>';
			foreach ( $choices as $choice ) {
				$hint = $hints[ $choice['ticker'] ];
				self::render_choice( $choice, $hint->isDisabled(), self::hint_text( $hint ), $choice['ticker'] === $first_enabled );
			}
			echo '</fieldset>';
			if ( null === $first_enabled ) {
				echo '<p class="liddie-checkout__notice" role="alert">' . esc_html( Messages::keep_figures_together( self::all_below_text( $choices ) ) ) . '</p>';
			}
		} elseif ( 1 === count( $choices ) ) {
			$choice = $choices[0];
			$hint   = self::hint( $choice, $total );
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
	 * @param array{ticker: string, label: string, icon: string, threshold: MinimumThreshold} $choice   Choice.
	 * @param bool                                                                            $disabled Whether the total is certainly below its minimum.
	 * @param string|null                                                                     $hint     Line under the name, if any.
	 * @param bool                                                                            $checked  Whether it is preselected.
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
	 * The line under a coin: "Minimum 23.00 EUR" when the total is below or possibly below a
	 * known figure, "Unavailable" when it is certainly below a minimum that is not known in the
	 * store currency, otherwise nothing.
	 *
	 * @param MinimumHint $hint Where the total stands.
	 */
	public static function hint_text( MinimumHint $hint ): ?string {
		if ( ! in_array( $hint->status, array( MinimumCheck::BELOW, MinimumCheck::UNCERTAIN ), true ) ) {
			return null;
		}
		if ( null !== $hint->amount ) {
			return Messages::minimum_line( $hint->amount, $hint->currency );
		}
		return $hint->isDisabled() ? Messages::coin_unavailable() : null;
	}

	/**
	 * The notice when no accepted coin can take the total: names the lowest minimum when every
	 * coin has a figure in the store currency (the payer's one below-minimum sentence).
	 *
	 * @param list<array{ticker: string, label: string, icon: string, threshold: MinimumThreshold}> $choices Choices.
	 */
	private static function all_below_text( array $choices ): string {
		$lowest = null;
		foreach ( $choices as $choice ) {
			$threshold = $choice['threshold'];
			$units     = null === $threshold->amount ? null : PublishedMinimums::toUnits( $threshold->amount, $threshold->decimals, true );
			if ( null === $units ) {
				$lowest = null;
				break;
			}
			if ( null === $lowest || $units < $lowest[0] ) {
				$lowest = array( $units, $threshold );
			}
		}
		if ( null === $lowest || null === $lowest[1]->amount ) {
			return Messages::below_minimum( null );
		}
		return Messages::below_minimum( array( $lowest[1]->amount, $lowest[1]->currency ) );
	}
}
