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
	 * Registers the hooks.
	 */
	public static function register(): void {
		add_action( 'template_redirect', array( self::class, 'on_template_redirect' ), 5 );
		add_filter( 'woocommerce_thankyou_order_received_text', array( self::class, 'order_received_text' ), 10, 2 );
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
		$status                      = self::status_for( $order );
		self::$statuses[ $order_id ] = $status;
		if ( CustomerStatus::Processing === $status ) {
			$fresh                       = wc_get_order( $order_id );
			$fresh                       = $fresh instanceof \WC_Order ? $fresh : $order;
			self::$stages[ $order_id ]   = self::stage_of( OrderRepository::meta_string( $fresh, OrderRepository::META_STATUS ) );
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
	 * Whether the page should reload itself: only while money is confirming (or the status is
	 * still being read), and at most MAX_REFRESHES times.
	 *
	 * @param string $stage     Stage of the order.
	 * @param int    $refreshes Reloads already done.
	 */
	public static function should_refresh( string $stage, int $refreshes ): bool {
		return in_array( $stage, array( self::CONFIRMING, self::CHECKING ), true ) && $refreshes < self::MAX_REFRESHES;
	}

	/**
	 * The status for an owned order, reading Liddie at most every few seconds while unpaid.
	 *
	 * @param \WC_Order $order Order whose key was verified.
	 */
	public static function status_for( \WC_Order $order ): CustomerStatus {
		$throttle_key = 'liddie_wc_return_' . $order->get_id();
		if ( ! $order->is_paid() && false !== get_transient( $throttle_key ) ) {
			return CustomerStatus::Processing;
		}
		set_transient( $throttle_key, '1', self::THROTTLE_SECONDS );
		return CoreFactory::core()->returnHandler()->handle( (string) $order->get_id() );
	}

	/**
	 * Replaces the generic "order received" line with the Liddie status.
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
		if ( CustomerStatus::Processing !== $status ) {
			return esc_html( Messages::for_status( $status ) );
		}
		$stage = self::$stages[ $order_id ] ?? self::CHECKING;
		$link  = '';
		if ( in_array( $stage, array( self::AWAITING, self::PARTIAL ), true ) && '' !== ( self::$pay_urls[ $order_id ] ?? '' ) ) {
			$link = ' <a href="' . esc_url( self::$pay_urls[ $order_id ] ) . '">' . esc_html__( 'Return to the payment page', 'liddie-for-woocommerce' ) . '</a>';
		}
		return esc_html( self::processing_text( $stage, self::$reloading[ $order_id ] ?? self::should_refresh( $stage, self::refreshes_done( $order_id ) ) ) ) . $link;
	}

	/**
	 * What the payer reads while the order is not paid yet.
	 *
	 * @param string $stage      AWAITING, PARTIAL, CONFIRMING or CHECKING.
	 * @param bool   $refreshing Whether the page will reload itself.
	 */
	public static function processing_text( string $stage, bool $refreshing ): string {
		return match ( $stage ) {
			self::AWAITING => __( 'We have not received your payment yet. If you have not paid, return to the payment page to complete it.', 'liddie-for-woocommerce' ),
			self::PARTIAL => __( 'We received part of your payment. Send the rest from the payment page to complete your order.', 'liddie-for-woocommerce' ),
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
	 * MAX_REFRESHES times. Each reload goes through the same throttled read-back. Nothing is
	 * reloaded while the payer still has to pay (that would only spend the merchant's API budget).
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
