<?php
/**
 * The order-received page after the Liddie payment page.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Checkout;

use Liddie\WooCommerce\CoreFactory;
use Liddie\WooCommerce\I18n\Messages;
use Liddie\WooCommerce\Plugin;
use Liddie\WooCommerce\Store\OrderRepository;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain\CustomerStatus;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\I18n\Terms;

defined( 'ABSPATH' ) || exit;

/**
 * When the payer lands on the order-received page of a Liddie order, the order's payment
 * is read back from Liddie and applied through the same path as the webhook, so a lost
 * webhook never leaves a paid order pending. The visitor must present the order key
 * (WooCommerce's own proof of ownership); the query string is trusted for nothing else.
 */
final class ReturnPage {

	/** Seconds between two read-backs of the same unpaid order from this page. */
	private const THROTTLE_SECONDS = 10;

	/** While the payment is still being confirmed, the page reloads itself after this many seconds. */
	public const REFRESH_SECONDS = 15;

	/** At most this many automatic reloads (about ten minutes), so an abandoned tab stops reading Liddie. */
	public const MAX_REFRESHES = 40;

	/** How long the reload counter of an order is kept (seconds). */
	private const REFRESH_COUNTER_TTL = HOUR_IN_SECONDS;

	/** What an unpaid order is waiting for, from the last Liddie status read. */
	public const AWAITING   = 'awaiting';
	public const PARTIAL    = 'partial';
	public const CONFIRMING = 'confirming';
	public const CHECKING   = 'checking';

	/**
	 * Status computed for the current request, by order id.
	 *
	 * @var array<int, CustomerStatus>
	 */
	private static array $statuses = array();

	/**
	 * For a Processing status: AWAITING, PARTIAL, CONFIRMING or CHECKING, by order id.
	 *
	 * @var array<int, string>
	 */
	private static array $stages = array();

	/**
	 * Whether this response carries the reload tag, by order id (set in wp_head).
	 *
	 * @var array<int, bool>
	 */
	private static array $reloading = array();

	/**
	 * Link back to the payment page, by order id.
	 *
	 * @var array<int, string>
	 */
	private static array $pay_urls = array();

	/**
	 * For a partly paid order: what was received and what is still due, by order id.
	 *
	 * @var array<int, array{received: string, invoiced: string, due: string, unit: string}|null>
	 */
	private static array $remaining = array();

	/**
	 * Registers the hooks.
	 */
	public static function register(): void {
		add_action( 'template_redirect', array( self::class, 'on_template_redirect' ), 5 );
		add_filter( 'woocommerce_thankyou_order_received_text', array( self::class, 'order_received_text' ), 10, 2 );
		add_filter( 'woocommerce_endpoint_order-received_title', array( self::class, 'page_title' ), 10, 1 );
		// Block themes: the Order Confirmation template prints its own heading through this filter.
		add_filter( 'woocommerce_thankyou_order_received_title', array( self::class, 'block_title' ), 10, 2 );
		add_action( 'wp_head', array( self::class, 'refresh_while_processing' ), 1 );
	}

	/**
	 * Reads the payment back before the page renders.
	 */
	public static function on_template_redirect(): void {
		if ( ! function_exists( 'is_order_received_page' ) || ! is_order_received_page() ) {
			return;
		}
		$query    = get_query_var( 'order-received' );
		$order_id = is_scalar( $query ) ? absint( $query ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The order key is the proof of ownership, compared in constant time below.
		$key   = isset( $_GET['key'] ) && is_string( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
		$order = $order_id > 0 ? wc_get_order( $order_id ) : null;
		if ( ! $order instanceof \WC_Order || Plugin::GATEWAY_ID !== $order->get_payment_method() || '' === $key || ! hash_equals( $order->get_order_key(), $key ) ) {
			return;
		}
		$status = self::status_for( $order );
		$fresh  = wc_get_order( $order_id );
		$fresh  = $fresh instanceof \WC_Order ? $fresh : $order;
		// The core tells "nothing received" and "part received" apart; this page words every
		// open state through its stages, so they are kept as Processing with that stage.
		$stage = match ( $status ) {
			CustomerStatus::AwaitingPayment => self::AWAITING,
			CustomerStatus::PartiallyPaid => self::PARTIAL,
			CustomerStatus::Processing => self::stage_of( OrderRepository::meta_string( $fresh, OrderRepository::META_STATUS ) ),
			default => null,
		};
		$status                      = null === $stage ? $status : CustomerStatus::Processing;
		self::$statuses[ $order_id ] = $status;
		if ( null !== $stage ) {
			self::$stages[ $order_id ]    = $stage;
			self::$pay_urls[ $order_id ]  = $fresh->get_checkout_payment_url();
			self::$remaining[ $order_id ] = self::remaining_text( $fresh );
		} elseif ( in_array( $status, array( CustomerStatus::Expired, CustomerStatus::Cancelled ), true ) && $fresh->needs_payment() ) {
			self::$pay_urls[ $order_id ] = $fresh->get_checkout_payment_url();
		}
	}

	/**
	 * What an unpaid order is waiting for, from the last Liddie status read for it.
	 *
	 * @param string $liddie_status Last status read ('' when never read).
	 */
	public static function stage_of( string $liddie_status ): string {
		if ( in_array( $liddie_status, array( 'AWAITING_CURRENCY', 'WAITING' ), true ) ) {
			return self::AWAITING;
		}
		if ( 'PARTIALLY_PAID' === $liddie_status ) {
			return self::PARTIAL;
		}
		if ( in_array( $liddie_status, OrderRepository::SETTLING_STATUSES, true ) ) {
			return self::CONFIRMING;
		}
		return self::CHECKING;
	}

	/**
	 * Automatic reloads already served for an order (kept for an hour, capped).
	 *
	 * @param int $order_id Order id.
	 */
	public static function refreshes_done( int $order_id ): int {
		$value = get_transient( 'liddie_wc_refreshes_' . $order_id );
		return is_numeric( $value ) ? min( (int) $value, self::MAX_REFRESHES ) : 0;
	}

	/**
	 * Whether the page should reload itself: while nothing has arrived yet (the payer may have
	 * just sent it), while money is confirming, or while the status is still being read; at
	 * most MAX_REFRESHES times. Not for a partly paid order: the payer has to act first.
	 *
	 * @param string $stage     Stage of the order.
	 * @param int    $refreshes Reloads already done.
	 */
	public static function should_refresh( string $stage, int $refreshes ): bool {
		return in_array( $stage, array( self::AWAITING, self::CONFIRMING, self::CHECKING ), true ) && $refreshes < self::MAX_REFRESHES;
	}

	/**
	 * The status for an owned order, reading Liddie at most every few seconds while unpaid;
	 * a visit inside that window repeats the last answer.
	 *
	 * @param \WC_Order $order Order whose key was verified.
	 */
	public static function status_for( \WC_Order $order ): CustomerStatus {
		$throttle_key = 'liddie_wc_return_' . $order->get_id();
		$last         = $order->is_paid() ? false : get_transient( $throttle_key );
		if ( false !== $last ) {
			// A reload within seconds repeats the last answer (an expired payment stays
			// "Expired"); a read still in flight or an unreadable value stays cautious.
			return is_string( $last ) ? ( CustomerStatus::tryFrom( $last ) ?? CustomerStatus::Processing ) : CustomerStatus::Processing;
		}
		set_transient( $throttle_key, 'pending', self::THROTTLE_SECONDS );
		$status = CoreFactory::core()->returnHandler()->handle( (string) $order->get_id() );
		set_transient( $throttle_key, $status->value, self::THROTTLE_SECONDS );
		return $status;
	}

	/**
	 * Replaces the generic "order received" line with the Liddie status, with a link back to
	 * the payment page whenever the payer can still pay (not paid yet, partly paid, expired or
	 * cancelled payment on an order that still needs payment).
	 *
	 * @param string             $text  Default text.
	 * @param \WC_Order|int|null $order Order.
	 */
	public static function order_received_text( $text, $order ): string {
		$order_id = $order instanceof \WC_Order ? $order->get_id() : ( is_int( $order ) ? $order : 0 );
		$status   = self::$statuses[ $order_id ] ?? null;
		if ( null === $status ) {
			return (string) $text;
		}
		$pay_url = self::$pay_urls[ $order_id ] ?? '';
		if ( CustomerStatus::Processing !== $status ) {
			$link = '' === $pay_url ? '' : ' <a class="liddie-return__pay" href="' . esc_url( $pay_url ) . '">' . esc_html__( 'Pay for this order', 'liddie-for-woocommerce' ) . '</a>';
			return esc_html( Messages::for_status( $status ) ) . $link;
		}
		$stage = self::$stages[ $order_id ] ?? self::CHECKING;
		$link  = '';
		if ( in_array( $stage, array( self::AWAITING, self::PARTIAL ), true ) && '' !== $pay_url ) {
			$link = ' <a class="liddie-return__pay" href="' . esc_url( $pay_url ) . '">' . esc_html__( 'Return to the payment page', 'liddie-for-woocommerce' ) . '</a>';
		}
		$remaining = self::$remaining[ $order_id ] ?? null;
		if ( self::PARTIAL === $stage && null !== $remaining ) {
			return esc_html( self::partial_text( $remaining ) ) . $link;
		}
		return esc_html( self::processing_text( $stage, self::$reloading[ $order_id ] ?? self::should_refresh( $stage, self::refreshes_done( $order_id ) ) ) ) . $link;
	}

	/**
	 * The page heading: says what happened to the payment instead of a plain "Order received"
	 * while the order is not paid.
	 *
	 * @param mixed $title Default title.
	 */
	public static function page_title( $title ): string {
		$title = is_string( $title ) ? $title : '';
		if ( 1 !== count( self::$statuses ) ) {
			return $title;
		}
		$order_id = (int) array_key_first( self::$statuses );
		return self::title_for( self::$statuses[ $order_id ], self::$stages[ $order_id ] ?? self::CHECKING ) ?? $title;
	}

	/**
	 * The heading of the Order Confirmation template of a block theme (its status block prints
	 * "Order received" for every open order, whatever happened to the payment).
	 *
	 * @param mixed $title Default title.
	 * @param mixed $order Order.
	 */
	public static function block_title( $title, $order = null ): string {
		$title    = is_string( $title ) ? $title : '';
		$order_id = $order instanceof \WC_Order ? $order->get_id() : 0;
		$status   = self::$statuses[ $order_id ] ?? null;
		if ( null === $status ) {
			return $title;
		}
		return self::title_for( $status, self::$stages[ $order_id ] ?? self::CHECKING ) ?? $title;
	}

	/**
	 * Heading for a status (the status word of the term table), or null to keep WooCommerce's
	 * "Order received" for a paid order.
	 *
	 * @param CustomerStatus $status Status.
	 * @param string         $stage  Stage of a Processing status.
	 */
	public static function title_for( CustomerStatus $status, string $stage ): ?string {
		if ( CustomerStatus::Paid === $status ) {
			return null;
		}
		if ( CustomerStatus::Processing === $status ) {
			$status = match ( $stage ) {
				self::AWAITING => CustomerStatus::AwaitingPayment,
				self::PARTIAL => CustomerStatus::PartiallyPaid,
				default => CustomerStatus::Processing,
			};
		}
		return Messages::status_label( $status );
	}

	/**
	 * Received, invoiced and still-due crypto amounts of a partly paid order, from the last
	 * Liddie read (display only), or null when they are not usable.
	 *
	 * @param \WC_Order $order Order.
	 * @return array{received: string, invoiced: string, due: string, unit: string}|null
	 */
	public static function remaining_text( \WC_Order $order ): ?array {
		$invoiced = OrderRepository::meta_string( $order, OrderRepository::META_AMOUNT );
		$received = OrderRepository::meta_string( $order, OrderRepository::META_AMOUNT_PAID );
		$unit     = OrderRepository::meta_string( $order, OrderRepository::META_CURRENCY );
		$due      = self::subtract( $invoiced, $received );
		if ( null === $due || 1 !== preg_match( '/^[A-Z0-9_]{2,20}$/D', $unit ) ) {
			return null;
		}
		return array(
			'received' => $received,
			'invoiced' => $invoiced,
			'due'      => $due,
			'unit'     => $unit,
		);
	}

	/**
	 * What the payer reads for a partly paid order: the one partly-paid sentence, then the
	 * figures of the last Liddie read.
	 *
	 * @param array{received: string, invoiced: string, due: string, unit: string} $remaining Amounts.
	 */
	public static function partial_text( array $remaining ): string {
		return Messages::for_status( CustomerStatus::PartiallyPaid ) . ' ' . sprintf(
			/* translators: 1: amount received; 2: amount invoiced; 3: still due; 4: coin ticker, for example LTC */
			__( 'Received: %1$s of %2$s %4$s. Remaining: %3$s %4$s.', 'liddie-for-woocommerce' ),
			$remaining['received'],
			$remaining['invoiced'],
			$remaining['due'],
			Terms::symbol( $remaining['unit'] )
		);
	}

	/**
	 * Exact a - b for plain decimals with at most 8 decimals; null when b >= a or a value is unusable.
	 *
	 * @param string $a Minuend.
	 * @param string $b Subtrahend.
	 */
	public static function subtract( string $a, string $b ): ?string {
		$pattern = '/^(\d{1,10})(?:\.(\d{1,8}))?$/D';
		if ( 1 !== preg_match( $pattern, $a, $x ) || 1 !== preg_match( $pattern, $b, $y ) ) {
			return null;
		}
		$scaled = static fn ( string $whole, string $fraction ): int => (int) $whole * 100000000 + (int) str_pad( $fraction, 8, '0' );
		$diff   = $scaled( $x[1], $x[2] ?? '' ) - $scaled( $y[1], $y[2] ?? '' );
		if ( $diff <= 0 ) {
			return null;
		}
		$text = intdiv( $diff, 100000000 ) . '.' . str_pad( (string) ( $diff % 100000000 ), 8, '0', STR_PAD_LEFT );
		return rtrim( rtrim( $text, '0' ), '.' );
	}

	/**
	 * What the payer reads while the order is not paid yet.
	 *
	 * @param string $stage      AWAITING, PARTIAL, CONFIRMING or CHECKING.
	 * @param bool   $refreshing Whether the page will reload itself.
	 */
	public static function processing_text( string $stage, bool $refreshing ): string {
		return match ( $stage ) {
			self::AWAITING => Messages::for_status( CustomerStatus::AwaitingPayment ),
			self::PARTIAL => Messages::for_status( CustomerStatus::PartiallyPaid ),
			self::CONFIRMING => $refreshing
				? Messages::for_status( CustomerStatus::Processing )
				: __( 'Your payment is being confirmed on the network. This can take a while; you will receive an email when your order is confirmed.', 'liddie-for-woocommerce' ),
			default => $refreshing
				? __( 'We are checking your payment. This page will update in a moment.', 'liddie-for-woocommerce' )
				: __( 'We could not confirm your payment yet. You will receive an email when your order is confirmed.', 'liddie-for-woocommerce' ),
		};
	}

	/**
	 * Reloads the page while the payment is being confirmed, without JavaScript, at most
	 * MAX_REFRESHES times. Each reload goes through the same throttled read-back. A partly paid
	 * order is not reloaded: the payer has to send the rest first.
	 */
	public static function refresh_while_processing(): void {
		foreach ( self::$statuses as $order_id => $status ) {
			$refreshes = self::refreshes_done( $order_id );
			if ( CustomerStatus::Processing === $status && self::should_refresh( self::$stages[ $order_id ] ?? self::CHECKING, $refreshes ) ) {
				set_transient( 'liddie_wc_refreshes_' . $order_id, (string) ( $refreshes + 1 ), self::REFRESH_COUNTER_TTL );
				self::$reloading[ $order_id ] = true;
				echo '<meta http-equiv="refresh" content="' . esc_attr( (string) self::REFRESH_SECONDS ) . '" />' . "\n";
				return;
			}
		}
	}

	/**
	 * Status computed in this request, if any (used by tests and the blocks template).
	 *
	 * @param int $order_id Order id.
	 */
	public static function status_of( int $order_id ): ?CustomerStatus {
		return self::$statuses[ $order_id ] ?? null;
	}
}
