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
use Liddie\WooCommerce\Plugin;
use Liddie\WooCommerce\Store\OrderRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Shows the payment id(s), the last Liddie status read, the amounts and the review flag,
 * and adds two order actions: "Check the Liddie payment now" (the same read-back as the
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

		echo '<div class="liddie-order-panel">';
		if ( OrderRepository::needs_review( $order ) ) {
			echo '<p class="liddie-order-panel__review">' . esc_html__( 'Needs review: read the order notes, then use the order action "Mark the Liddie review as done".', 'liddie-for-woocommerce' ) . '</p>';
		}
		if ( array() === $ids ) {
			echo '<p>' . esc_html__( 'No Liddie payment was created for this order yet.', 'liddie-for-woocommerce' ) . '</p></div>';
			return;
		}
		echo '<dl class="liddie-order-panel__list">';
		self::row( __( 'Status', 'liddie-for-woocommerce' ), '' === $status ? __( 'Not read yet', 'liddie-for-woocommerce' ) : self::status_label( $status ) );
		if ( '' !== $currency ) {
			self::row( __( 'Currency', 'liddie-for-woocommerce' ), Currencies::label( $currency ) );
		}
		if ( '' !== $amount ) {
			self::row( __( 'Invoiced', 'liddie-for-woocommerce' ), $amount . ' ' . Currencies::coin( $currency ) );
		}
		if ( '' !== $received ) {
			self::row( __( 'Received', 'liddie-for-woocommerce' ), $received . ' ' . Currencies::coin( $currency ) );
		}
		self::row( __( 'Payment id', 'liddie-for-woocommerce' ), (string) end( $ids ) );
		if ( null !== $paid_by ) {
			self::row( __( 'Paid by', 'liddie-for-woocommerce' ), $paid_by );
		}
		if ( count( $ids ) > 1 ) {
			self::row( __( 'Earlier payments', 'liddie-for-woocommerce' ), implode( ', ', array_slice( $ids, 0, -1 ) ) );
		}
		echo '</dl></div>';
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
		$status = CoreFactory::core()->returnHandler()->handle( (string) $order->get_id() );
		$order->add_order_note(
			sprintf(
				/* translators: 1: name of the shop manager; 2: result code, for example paid or processing */
				__( 'Liddie payment checked by %1$s: %2$s.', 'liddie-for-woocommerce' ),
				wp_get_current_user()->display_name,
				$status->value
			)
		);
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
		echo '<dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $value ) . '</dd>';
	}

	/**
	 * Readable Liddie status.
	 *
	 * @param string $status Liddie status code.
	 */
	private static function status_label( string $status ): string {
		return match ( $status ) {
			'AWAITING_CURRENCY' => __( 'Waiting for the payer to choose a currency', 'liddie-for-woocommerce' ),
			'WAITING' => __( 'Waiting for the payment', 'liddie-for-woocommerce' ),
			'CONFIRMING', 'CONFIRMED' => __( 'Confirming on the network', 'liddie-for-woocommerce' ),
			'PARTIALLY_PAID' => __( 'Partially paid', 'liddie-for-woocommerce' ),
			'SENDING', 'SWEEP_QUEUED', 'SWEEPING' => __( 'Received, settling', 'liddie-for-woocommerce' ),
			'SWEPT', 'FINISHED' => __( 'Settled', 'liddie-for-woocommerce' ),
			'EXPIRED' => __( 'Expired', 'liddie-for-woocommerce' ),
			'CANCELLED' => __( 'Cancelled', 'liddie-for-woocommerce' ),
			'FAILED' => __( 'Failed', 'liddie-for-woocommerce' ),
			default => $status,
		};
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
