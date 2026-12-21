<?php
/**
 * The Liddie box on the order screen and its order actions.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Admin;

use Liddie\WooCommerce\Checkout\Currencies;
use Liddie\WooCommerce\CoreFactory;
use Liddie\WooCommerce\I18n\Messages;
use Liddie\WooCommerce\Plugin;
use Liddie\WooCommerce\Settings\GatewayOptions;
use Liddie\WooCommerce\Store\OrderRepository;
use LiddieWooCommerce\Vendor\Liddie\LiddieClient;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain\CustomerStatus;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain\PaymentSnapshot;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Support\Decimal;

defined( 'ABSPATH' ) || exit;

/**
 * Shows the payment id(s), the last Liddie status read, the amounts and the review flag
 * (after a failed read: the last confirmed status and figures the core stored, said to be
 * such), and adds two order actions: "Check the Liddie payment now" (the same read-back as the
 * return page) and "Mark the Liddie review as done". Works with HPOS and posts storage.
 */
final class OrderPanel {

	public const ACTION_CHECK        = 'liddie_check_payment';
	public const ACTION_CLEAR_REVIEW = 'liddie_clear_review';

	/**
	 * Registers the hooks.
	 */
	public static function register(): void {
		add_action( 'add_meta_boxes', array( self::class, 'add_meta_box' ), 10, 2 );
		add_filter( 'woocommerce_order_actions', array( self::class, 'order_actions' ), 10, 2 );
		add_action( 'woocommerce_order_action_' . self::ACTION_CHECK, array( self::class, 'check_payment' ) );
		add_action( 'woocommerce_order_action_' . self::ACTION_CLEAR_REVIEW, array( self::class, 'clear_review' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/**
	 * Adds the box on Liddie orders.
	 *
	 * @param string $screen_id    Screen id.
	 * @param mixed  $post_or_order Post or order being edited.
	 */
	public static function add_meta_box( $screen_id, $post_or_order = null ): void {
		$order = self::order_from( $post_or_order );
		if ( null === $order || Plugin::GATEWAY_ID !== $order->get_payment_method() ) {
			return;
		}
		add_meta_box( 'liddie-payment', __( 'Liddie payment', 'liddie-for-woocommerce' ), array( self::class, 'render' ), (string) $screen_id, 'side', 'high' );
	}

	/**
	 * The box.
	 *
	 * @param mixed $post_or_order Post or order.
	 */
	public static function render( $post_or_order ): void {
		$order = self::order_from( $post_or_order );
		if ( null === $order ) {
			return;
		}
		$repository = CoreFactory::orders();
		$ids        = $repository->payment_ids( $order );
		$paid_by    = $repository->paid_claim( $order->get_id() );
		$status     = OrderRepository::meta_string( $order, OrderRepository::META_STATUS );
		$amount     = OrderRepository::meta_string( $order, OrderRepository::META_AMOUNT );
		$received   = OrderRepository::meta_string( $order, OrderRepository::META_AMOUNT_PAID );
		$currency   = OrderRepository::meta_string( $order, OrderRepository::META_CURRENCY );
		$ended      = self::ended_with_money( $order );
		$failed_at  = OrderRepository::read_failed_at( $order );
		// The last read failed (or left no figures): show the last CONFIRMED status and figures
		// the core stored, said to be such, instead of figures that may be older or missing.
		$snapshot = array() !== $ids && ( null !== $failed_at || '' === $amount ) ? self::last_confirmed( $order ) : null;
		if ( null !== $snapshot ) {
			$amount   = $snapshot->requested ?? '';
			$received = $snapshot->received ?? '?';
			$currency = $snapshot->coin ?? '';
		} elseif ( $ended && ( ! Decimal::isPlainDecimal( $received ) || ! Decimal::isPositive( $received ) ) ) {
			// An earlier read showed money; this one lost it (stale "0" or missing): unknown.
			$received = '?';
		}

		echo '<div class="liddie-order-panel">';
		if ( OrderRepository::needs_review( $order ) ) {
			echo '<p class="liddie-order-panel__review">' . esc_html( Messages::review_label() . ': ' . __( 'read the order notes, then use the order action "Mark the Liddie review as done".', 'liddie-for-woocommerce' ) ) . '</p>';
		}
		if ( array() === $ids ) {
			echo '<p>' . esc_html__( 'No Liddie payment was created for this order yet.', 'liddie-for-woocommerce' ) . '</p></div>';
			return;
		}
		if ( null !== $snapshot && null !== $failed_at ) {
			echo '<p class="liddie-order-panel__stale">' . esc_html( Messages::last_confirmed_notice() ) . '</p>';
		}
		echo '<dl class="liddie-order-panel__list">';
		// An unpaid order held for review (a payment that did not match the order) reads Under
		// review, never a bare "Paid" next to the review banner.
		$held = OrderRepository::needs_review( $order ) && ! $order->is_paid();
		self::row( __( 'Status', 'liddie-for-woocommerce' ), null === $snapshot ? self::status_text( $status, $ended, $held ) : Messages::status_label( $snapshot->status ) );
		if ( null !== $snapshot ) {
			$date = get_option( 'date_format' );
			$time = get_option( 'time_format' );
			self::row( Messages::last_confirmed(), (string) wp_date( ( is_string( $date ) && '' !== $date ? $date : 'Y-m-d' ) . ' ' . ( is_string( $time ) && '' !== $time ? $time : 'H:i' ), $snapshot->recordedAt ) );
		}
		if ( '' !== $currency ) {
			self::row( Messages::coin(), Currencies::label( $currency ) );
		}
		$order_total = OrderRepository::plain_total( $order );
		$invoiced    = self::invoiced_fiat( $order );
		// The crypto shares are valued against what Liddie invoiced, else the order total.
		$basis    = null === $invoiced ? $order_total : $invoiced[0];
		$unit     = null === $invoiced ? $order->get_currency() : $invoiced[1];
		$mismatch = null !== $invoiced && ! self::same_amount( $invoiced, $order_total, $order->get_currency() );
		echo '<dt>' . esc_html__( 'Order total', 'liddie-for-woocommerce' ) . '</dt><dd' . ( $mismatch ? ' class="liddie-order-panel__mismatch"' : '' ) . '>' . esc_html( Messages::keep_figures_together( $order_total . ' ' . $order->get_currency() ) );
		if ( $mismatch ) {
			echo '<span class="liddie-order-panel__mismatch-note">' . esc_html__( 'Does not match the amount Liddie requested.', 'liddie-for-woocommerce' ) . '</span>';
		}
		echo '</dd>';
		// The payment figures, in the order and with the words of every Liddie plugin:
		// Requested / Received / Remaining (Terms::REQUESTED, RECEIVED, REMAINING).
		if ( '' !== $amount ) {
			self::row( Messages::requested_label(), $amount . ' ' . $currency . ( null === $invoiced ? '' : ' (' . $invoiced[0] . ' ' . $invoiced[1] . ')' ) );
			if ( '' === $received ) {
				// Nothing reported yet: 0, never a guessed Remaining.
				self::row( Messages::received_label(), '0 ' . $currency );
			}
		}
		if ( '?' === $received ) {
			// Unknown (an earlier read showed money, this one lost it): said so, never "?".
			self::row( Messages::received_label(), Messages::figure_not_confirmed() );
		} elseif ( '' !== $received ) {
			$share = self::fiat_share( $received, $amount, $basis );
			self::row( Messages::received_label(), $received . ' ' . $currency . ( null === $share ? '' : ' (' . self::about( $share, $unit ) . ')' ) );
			$due = Decimal::subtract( $amount, $received );
			if ( null !== $due && Decimal::isPositive( $due ) ) {
				$due_share = self::fiat_share( $due, $amount, $basis );
				self::row( Messages::remaining_label(), $due . ' ' . $currency . ( null === $due_share ? '' : ' (' . self::about( $due_share, $unit ) . ')' ) );
			}
		}
		$latest = (string) end( $ids );
		echo '<dt>' . esc_html__( 'Payment id', 'liddie-for-woocommerce' ) . '</dt><dd><a href="' . esc_url( self::dashboard_url( $latest ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $latest ) . '</a></dd>';
		if ( null !== $paid_by && strtolower( $paid_by ) !== strtolower( $latest ) ) {
			// Only when another payment than the one above paid the order: never the same id twice.
			self::row( __( 'Paid by', 'liddie-for-woocommerce' ), $paid_by );
		}
		if ( count( $ids ) > 1 ) {
			self::row( __( 'Earlier payments', 'liddie-for-woocommerce' ), implode( ', ', array_slice( $ids, 0, -1 ) ) );
		}
		echo '</dl></div>';
	}

	/**
	 * The Status row: the status word of the last read, or "Underpaid (Expired)" when the
	 * payment ended after money arrived (the core holds such an order as Underpaid), or
	 * "Under review (Paid)" for an unpaid order held for review (Terms::REVIEW_LABEL with
	 * Liddie's word for the payment, which may have settled without matching the order).
	 *
	 * @param string $status Last Liddie status read ('' when never read).
	 * @param bool   $ended  Whether a payment of the order ended after money arrived.
	 * @param bool   $held   Whether the unpaid order is held for review.
	 */
	public static function status_text( string $status, bool $ended, bool $held = false ): string {
		$word = '' === $status ? __( 'Not read yet', 'liddie-for-woocommerce' ) : self::status_label( $status );
		if ( ! $ended ) {
			if ( ! $held ) {
				return $word;
			}
			$review = Messages::review_label();
			return '' === $status || $word === $review ? $review : $review . ' (' . $word . ')';
		}
		return '' === $status ? Messages::status_label( CustomerStatus::Underpaid ) : Messages::status_label( CustomerStatus::Underpaid ) . ' (' . $word . ')';
	}

	/**
	 * Whether a payment of the order ended after money arrived (false, logged, when the markers
	 * cannot be read: the panel only shows; the money guards fail closed on their own).
	 *
	 * @param \WC_Order $order Order.
	 */
	private static function ended_with_money( \WC_Order $order ): bool {
		try {
			return OrderRepository::ended_with_money( $order );
		} catch ( \Throwable $e ) {
			CoreFactory::logger()->log( 'error', 'Order panel: could not read whether the payment received money', array( 'exception' => $e::class ) );
			return false;
		}
	}

	/**
	 * The last confirmed state of the order's latest payment, from the core (display only), or
	 * null when none is stored or it cannot be read (logged).
	 *
	 * @param \WC_Order $order Order.
	 */
	private static function last_confirmed( \WC_Order $order ): ?PaymentSnapshot {
		try {
			return CoreFactory::core()->lastConfirmedPayment( (string) $order->get_id() );
		} catch ( \Throwable $e ) {
			CoreFactory::logger()->log( 'warning', 'Order panel: could not read the last confirmed Liddie payment state', array( 'exception' => $e::class ) );
			return null;
		}
	}

	/**
	 * The payment's page in the Liddie dashboard of the configured environment.
	 *
	 * @param string $payment_id Payment id (24 hexadecimal characters).
	 */
	public static function dashboard_url( string $payment_id ): string {
		$environment = 'production' === GatewayOptions::get( 'environment', 'sandbox' ) ? 'production' : 'sandbox';
		$base        = LiddieClient::ENVIRONMENTS[ $environment ]['checkoutBase'];
		return 1 === preg_match( '/^[0-9a-fA-F]{24}$/D', $payment_id ) ? $base . '/merchant/payments/' . $payment_id : $base . '/merchant/payments';
	}

	/**
	 * What Liddie invoiced in fiat for the order's latest payment, from the last read-back, as
	 * [plain decimal, ISO code]; null when it was not read yet or is unusable.
	 *
	 * @param \WC_Order $order Order.
	 * @return array{0: string, 1: string}|null
	 */
	public static function invoiced_fiat( \WC_Order $order ): ?array {
		$amount   = OrderRepository::meta_string( $order, OrderRepository::META_FIAT_AMOUNT );
		$currency = OrderRepository::meta_string( $order, OrderRepository::META_FIAT_CURRENCY );
		if ( ! Decimal::isPlainDecimal( $amount ) || ! Decimal::isPositive( $amount ) || 1 !== preg_match( '/^[A-Z]{3}$/D', $currency ) ) {
			return null;
		}
		[ $whole, $fraction ] = array_pad( explode( '.', Decimal::normalize( $amount ), 2 ), 2, '' );
		return array( $whole . '.' . str_pad( $fraction, 2, '0' ), $currency );
	}

	/**
	 * Whether Liddie invoiced exactly the order total, in the order currency.
	 *
	 * @param array{0: string, 1: string} $invoiced    From invoiced_fiat().
	 * @param string                      $order_total Plain decimal order total.
	 * @param string                      $currency    ISO currency of the order.
	 */
	public static function same_amount( array $invoiced, string $order_total, string $currency ): bool {
		return strtoupper( $currency ) === $invoiced[1] && Decimal::isPlainDecimal( $order_total ) && Decimal::equals( $invoiced[0], $order_total );
	}

	/**
	 * The order-currency value of a crypto part of the invoice (part / whole x total), in
	 * cents rounded down, as "21.00"; display only. Null when a figure is unusable.
	 *
	 * @param string $part  Crypto amount (plain decimal).
	 * @param string $whole Invoiced crypto amount (plain decimal).
	 * @param string $total Order total (plain decimal).
	 */
	public static function fiat_share( string $part, string $whole, string $total ): ?string {
		$scale = static function ( string $value ): ?int {
			if ( 1 !== preg_match( '/^(\d{1,10})(?:\.(\d{1,8}))?$/D', $value, $m ) ) {
				return null;
			}
			return (int) $m[1] * 100000000 + (int) str_pad( $m[2] ?? '', 8, '0' );
		};
		$p     = $scale( $part );
		$w     = $scale( $whole );
		$cents = Decimal::toUnits( $total, 2, false );
		if ( null === $p || null === $w || null === $cents || $w <= 0 || $p > $w ) {
			return null;
		}
		return Decimal::fromUnits( (int) floor( $p / $w * $cents ), 2 );
	}

	/**
	 * "about 21.00 EUR".
	 *
	 * @param string $amount   Amount.
	 * @param string $currency ISO currency.
	 */
	private static function about( string $amount, string $currency ): string {
		return sprintf(
			/* translators: 1: amount, for example 21.00; 2: currency, for example EUR */
			__( 'about %1$s %2$s', 'liddie-for-woocommerce' ),
			$amount,
			$currency
		);
	}

	/**
	 * Order actions for Liddie orders.
	 *
	 * @param mixed          $actions Existing actions (other plugins' entries are kept as they are).
	 * @param \WC_Order|null $order   Order (WooCommerce 8.0+ passes it).
	 * @return array<array-key, mixed>
	 */
	public static function order_actions( $actions, $order = null ): array {
		$actions = is_array( $actions ) ? $actions : array();
		if ( ! $order instanceof \WC_Order || Plugin::GATEWAY_ID !== $order->get_payment_method() ) {
			return $actions;
		}
		$actions[ self::ACTION_CHECK ] = __( 'Check the Liddie payment now', 'liddie-for-woocommerce' );
		if ( OrderRepository::needs_review( $order ) ) {
			$actions[ self::ACTION_CLEAR_REVIEW ] = __( 'Mark the Liddie review as done', 'liddie-for-woocommerce' );
		}
		return $actions;
	}

	/**
	 * Reads the order's payments back now (WooCommerce checked the nonce and capability).
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function check_payment( \WC_Order $order ): void {
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}
		$view = CoreFactory::core()->returnHandler()->view( (string) $order->get_id() );
		if ( $view->readFailed ) {
			$fresh = wc_get_order( $order->get_id() );
			OrderRepository::remember_read_failed( $fresh instanceof \WC_Order ? $fresh : $order, time() );
		}
		$note = sprintf(
			/* translators: 1: name of the shop manager; 2: status word, for example Paid or Confirming */
			__( 'Liddie payment checked by %1$s: %2$s.', 'liddie-for-woocommerce' ),
			wp_get_current_user()->display_name,
			Messages::status_label( $view->status )
		);
		$order->add_order_note( $view->readFailed ? $note . ' ' . Messages::last_confirmed_notice() : $note );
	}

	/**
	 * Clears the review flag.
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function clear_review( \WC_Order $order ): void {
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}
		OrderRepository::clear_review( $order );
		$order->add_order_note(
			sprintf(
				/* translators: %s: name of the shop manager */
				__( 'Liddie review marked as done by %s.', 'liddie-for-woocommerce' ),
				wp_get_current_user()->display_name
			)
		);
	}

	/**
	 * Admin CSS on order screens.
	 *
	 * @param string $hook_suffix Current admin page.
	 */
	public static function enqueue( string $hook_suffix ): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$id     = null === $screen ? '' : (string) $screen->id;
		if ( in_array( $id, array( 'shop_order', 'woocommerce_page_wc-orders' ), true ) || 'post.php' === $hook_suffix ) {
			wp_enqueue_style( 'liddie-wc-admin', Plugin::asset_url( 'assets/css/admin.css' ), array(), LIDDIE_WC_VERSION );
		}
	}

	/**
	 * One definition-list row.
	 *
	 * @param string $label Label.
	 * @param string $value Value.
	 */
	private static function row( string $label, string $value ): void {
		echo '<dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( Messages::keep_figures_together( $value ) ) . '</dd>';
	}

	/**
	 * The status word of the term table for a Liddie payment status: the same mapping as the
	 * core's (CustomerStatus::fromOutcome() for the open states), so the order screen, the
	 * order notes and the return page use one word per state. A status the plugin does not
	 * know is shown as Liddie sent it.
	 *
	 * @param string $status Liddie status code.
	 */
	public static function status_label( string $status ): string {
		$state = match ( $status ) {
			'AWAITING_CURRENCY', 'WAITING' => CustomerStatus::AwaitingPayment,
			'PARTIALLY_PAID' => CustomerStatus::PartiallyPaid,
			'CONFIRMING', 'CONFIRMED', 'SENDING', 'SWEEP_QUEUED', 'SWEEPING' => CustomerStatus::Processing,
			'SWEPT', 'FINISHED' => CustomerStatus::Paid,
			'EXPIRED' => CustomerStatus::Expired,
			'CANCELLED' => CustomerStatus::Cancelled,
			default => null,
		};
		if ( null !== $state ) {
			return Messages::status_label( $state );
		}
		return 'FAILED' === $status ? __( 'Failed', 'liddie-for-woocommerce' ) : $status;
	}

	/**
	 * The order behind a post or an order object.
	 *
	 * @param mixed $post_or_order Post, order or null.
	 */
	private static function order_from( $post_or_order ): ?\WC_Order {
		if ( $post_or_order instanceof \WC_Order ) {
			return $post_or_order;
		}
		if ( $post_or_order instanceof \WP_Post ) {
			$order = wc_get_order( $post_or_order->ID );
			return $order instanceof \WC_Order ? $order : null;
		}
		return null;
	}
}
