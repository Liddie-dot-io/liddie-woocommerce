<?php
/**
 * The payer's choice of cryptocurrency at checkout.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Checkout;

use Liddie\WooCommerce\I18n\Messages;
use Liddie\WooCommerce\Plugin;
use Liddie\WooCommerce\Settings\GatewayOptions;

defined( 'ABSPATH' ) || exit;

/**
 * The merchant chooses which currencies are accepted:
 *
 * - none: the payer chooses on the Liddie payment page;
 * - one: every payment is created in it;
 * - several: the payer picks one at checkout (classic radio list or the blocks component),
 *   and the choice is checked here against the merchant's list before anything is created.
 *
 * A choice whose minimum order (read from Liddie, in USD) is certainly above the order total
 * is disabled with that minimum; a EUR total that may be below it (inside the core's
 * exchange-rate band) shows the minimum without disabling. The payer is told before paying,
 * not after. The server-side refusal of a below-minimum payment stays the final word.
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
	 * Data for the picker: one entry per accepted currency.
	 *
	 * @return list<array{ticker: string, label: string, coin: string, network: string|null, icon: string, minimumUsd: string|null}>
	 */
	public static function choices(): array {
		$accepted = GatewayOptions::currencies();
		$minimums = array() === $accepted ? array() : Minimums::for_tickers( $accepted );
		$choices  = array();
		foreach ( $accepted as $ticker ) {
			$choices[] = array(
				'ticker'     => $ticker,
				'label'      => Currencies::label( $ticker ),
				'coin'       => Currencies::coin( $ticker ),
				'network'    => Currencies::network( $ticker ),
				'icon'       => Plugin::asset_url( Currencies::icon_path( $ticker ) ),
				'minimumUsd' => Messages::format_usd( $minimums[ $ticker ] ?? null ),
			);
		}
		return $choices;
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
			foreach ( $choices as $choice ) {
				if ( ! Minimums::is_below( $currency, $total, $choice['minimumUsd'] ) ) {
					$first_enabled = $choice['ticker'];
					break;
				}
			}
			echo '<fieldset class="liddie-currencies"><legend class="liddie-currencies__legend">' . esc_html__( 'Choose a cryptocurrency', 'liddie-for-woocommerce' ) . '</legend>';
			foreach ( $choices as $choice ) {
				$below = Minimums::is_below( $currency, $total, $choice['minimumUsd'] );
				self::render_choice( $choice, $below, Minimums::shows_minimum( $currency, $total, $choice['minimumUsd'] ), $choice['ticker'] === $first_enabled );
			}
			echo '</fieldset>';
			if ( null === $first_enabled ) {
				echo '<p class="liddie-checkout__notice" role="alert">' . esc_html( self::all_below_text() ) . '</p>';
			}
		} elseif ( 1 === count( $choices ) ) {
			$choice = $choices[0];
			echo '<p class="liddie-single">';
			echo '<img class="liddie-currency__icon" src="' . esc_url( $choice['icon'] ) . '" alt="" width="20" height="20" />';
			echo '<span>' . esc_html(
				sprintf(
					/* translators: %s: currency name, for example USDT (TRON) */
					__( 'You pay in %s.', 'liddie-for-woocommerce' ),
					$choice['label']
				)
			) . '</span></p>';
			if ( Minimums::is_below( $currency, $total, $choice['minimumUsd'] ) ) {
				echo '<p class="liddie-checkout__notice" role="alert">' . esc_html( self::below_text( (string) $choice['minimumUsd'] ) ) . '</p>';
			} elseif ( Minimums::shows_minimum( $currency, $total, $choice['minimumUsd'] ) ) {
				echo '<p class="liddie-currency__minimum">' . esc_html( self::minimum_text( (string) $choice['minimumUsd'] ) ) . '</p>';
			}
		}
		echo '<p class="liddie-checkout__note">' . esc_html__( 'You will complete the payment on a secure Liddie payment page. Your order is confirmed once the payment is received.', 'liddie-for-woocommerce' ) . '</p>';
		echo '</div>';
	}

	/**
	 * One radio choice.
	 *
	 * @param array{ticker: string, label: string, coin: string, network: string|null, icon: string, minimumUsd: string|null} $choice  Choice.
	 * @param bool                                                                                                            $below   Whether the total is certainly below its minimum (disabled).
	 * @param bool                                                                                                            $hint    Whether to show the minimum (below, or possibly below in another currency).
	 * @param bool                                                                                                            $checked Whether it is preselected.
	 */
	private static function render_choice( array $choice, bool $below, bool $hint, bool $checked ): void {
		$id = 'liddie-currency-' . strtolower( $choice['ticker'] );
		printf(
			'<label class="liddie-currency%1$s" for="%2$s"><input type="radio" id="%2$s" name="%3$s" value="%4$s"%5$s%6$s /><img class="liddie-currency__icon" src="%7$s" alt="" width="24" height="24" /><span class="liddie-currency__text"><span class="liddie-currency__name">%8$s</span>%9$s</span>%10$s</label>',
			$below ? ' is-disabled' : '',
			esc_attr( $id ),
			esc_attr( self::FIELD ),
			esc_attr( $choice['ticker'] ),
			checked( $checked, true, false ),
			disabled( $below, true, false ),
			esc_url( $choice['icon'] ),
			esc_html( $choice['coin'] ),
			null === $choice['network'] ? '' : '<span class="liddie-currency__network">' . esc_html( $choice['network'] ) . '</span>',
			$hint && null !== $choice['minimumUsd']
				? '<span class="liddie-currency__minimum">' . esc_html( self::minimum_text( $choice['minimumUsd'] ) ) . '</span>'
				: ''
		);
	}

	/**
	 * "Minimum 25.00 USD".
	 *
	 * @param string $minimum_usd Minimum, formatted.
	 */
	private static function minimum_text( string $minimum_usd ): string {
		return sprintf(
			/* translators: %s: minimum amount in US dollars, for example 25.00 */
			__( 'Minimum %s USD', 'liddie-for-woocommerce' ),
			$minimum_usd
		);
	}

	/**
	 * Notice when one currency is accepted and the total is below its minimum.
	 *
	 * @param string $minimum_usd Minimum, formatted.
	 */
	private static function below_text( string $minimum_usd ): string {
		return sprintf(
			/* translators: %s: the minimum amount in US dollars, for example 25.00 */
			__( 'This amount is below the minimum for the selected payment method (%s USD). Choose another payment method or add items to your order.', 'liddie-for-woocommerce' ),
			$minimum_usd
		);
	}

	/**
	 * Notice when every accepted currency is below its minimum.
	 */
	private static function all_below_text(): string {
		return __( 'This amount is below the minimum for the selected payment method. Choose another payment method or add items to your order.', 'liddie-for-woocommerce' );
	}
}
