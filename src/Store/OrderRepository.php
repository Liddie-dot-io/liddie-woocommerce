<?php
/**
 * The core's order port over WooCommerce orders (HPOS and posts storage).
 *
 * The method names of the OrderStore port are camelCase because they implement the core's
 * interface; everything else follows the WordPress naming rules.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Store;

use Liddie\WooCommerce\Plugin;
use Liddie\WooCommerce\Settings\GatewayOptions;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain\Order;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain\OrderState;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Port\OrderStore;

defined( 'ABSPATH' ) || exit;

/**
 * Orders as the core sees them.
 *
 * - Payment ids are stored as repeated order meta rows (oldest first), so a payment can be
 *   looked up with an exact meta query on both storages.
 * - "Paid" is decided by the `liddie_wc_paid_orders` table: markPaid() is ONE
 *   `INSERT IGNORE` keyed by the order id, and only the request whose insert changed a row
 *   runs WooCommerce's payment_complete() (status, stock, emails). Replayed or concurrent
 *   deliveries lose the insert and change nothing.
 */
final class OrderRepository implements OrderStore {

	public const META_PAYMENT_ID   = '_liddie_payment_id';
	public const META_REFERENCE    = '_liddie_reference';
	public const META_NEEDS_REVIEW = '_liddie_needs_review';
	public const META_CHECKED_AT   = '_liddie_checked_at';
	public const META_STATUS       = '_liddie_status';
	public const META_AMOUNT       = '_liddie_amount';
	public const META_AMOUNT_PAID  = '_liddie_amount_paid';
	public const META_CURRENCY     = '_liddie_currency';

	/** WooCommerce statuses from which a Liddie payment may move the order to paid. */
	public const PAYABLE_STATUSES = array( 'pending', 'failed', 'on-hold' );

	/** Liddie statuses in which money is arriving or settling. */
	public const SETTLING_STATUSES = array( 'CONFIRMING', 'CONFIRMED', 'SENDING', 'SWEEP_QUEUED', 'SWEEPING' );

	/** WooCommerce statuses that move to on-hold when a payment needs review. */
	private const HOLDABLE_STATUSES = array( 'pending', 'failed' );

	/** At most this many candidate orders are loaded per reconcile pass. */
	private const AWAITING_SCAN_LIMIT = 200;

	/**
	 * The core's view of the order.
	 *
	 * @param string $order_id Internal order id.
	 */
	public function find( string $order_id ): ?Order {
		$order = $this->load( $order_id );
		if ( null === $order ) {
			return null;
		}
		$paid_by = $this->paid_claim( $order->get_id() );
		return new Order(
			(string) $order->get_id(),
			self::reference_for( $order ),
			self::plain_total( $order ),
			$order->get_currency(),
			self::map_state( $order->get_status(), null !== $paid_by ),
			$this->payment_ids( $order ),
			$paid_by
		);
	}

	/**
	 * Attaches a payment id (append, idempotent, durable before the redirect).
	 *
	 * @param string $order_id   Internal order id.
	 * @param string $payment_id Liddie payment id.
	 * @throws \RuntimeException When the order does not exist.
	 * @throws \InvalidArgumentException When the payment id is malformed.
	 */
	public function attachPayment( string $order_id, string $payment_id ): void { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Implements the core's OrderStore interface.
		$order = $this->load( $order_id );
		if ( null === $order ) {
			throw new \RuntimeException( 'Order not found' );
		}
		if ( 1 !== preg_match( '/^[0-9a-fA-F]{24}$/D', $payment_id ) ) {
			throw new \InvalidArgumentException( 'Invalid payment id' );
		}
		if ( in_array( $payment_id, $this->payment_ids( $order ), true ) ) {
			return;
		}
		if ( '' === self::meta_string( $order, self::META_REFERENCE ) ) {
			$order->update_meta_data( self::META_REFERENCE, self::reference_for( $order ) );
		}
		$order->add_meta_data( self::META_PAYMENT_ID, $payment_id, false );
		$order->save();
	}

	/**
	 * Pending, failed or on-hold to paid, exactly once.
	 *
	 * @param string $order_id   Internal order id.
	 * @param string $payment_id The payment that paid it.
	 * @return bool True only when this call moved the order to paid.
	 * @throws \Throwable When the paid-orders table cannot be written, or what payment_complete() throws (after the claim was released).
	 */
	public function markPaid( string $order_id, string $payment_id ): bool { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Implements the core's OrderStore interface.
		$order = $this->load( $order_id );
		if ( null === $order || ! in_array( $order->get_status(), self::PAYABLE_STATUSES, true ) ) {
			return false;
		}
		// The compare-and-set: one statement, decided by the primary key of the plugin's table.
		$wpdb     = Db::wpdb();
		$inserted = Db::affected(
			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table, prepared inline; the compare-and-set must not be cached.
				(string) $wpdb->prepare(
					'INSERT IGNORE INTO %i (order_id, payment_id, paid_at) VALUES (%d, %s, %s)',
					Schema::paid_orders_table(),
					$order->get_id(),
					$payment_id,
					gmdate( 'Y-m-d H:i:s' )
				)
			)
		);
		if ( 1 !== $inserted ) {
			return false; // Another request already marked this order as paid.
		}
		try {
			$completed = $order->payment_complete( $payment_id );
		} catch ( \Throwable $e ) {
			$this->release_claim( $order->get_id() );
			throw $e;
		}
		if ( ! $completed ) {
			// WooCommerce refused (the order left the payable states in the meantime).
			$this->release_claim( $order->get_id() );
			return false;
		}
		return true;
	}

	/**
	 * Flags the order for review (any state) and moves pending or failed to on-hold.
	 *
	 * @param string $order_id Internal order id.
	 * @return bool True only when this call changed the status.
	 */
	public function holdForReview( string $order_id ): bool { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Implements the core's OrderStore interface.
		$order = $this->load( $order_id );
		if ( null === $order ) {
			return false;
		}
		if ( 'yes' !== $order->get_meta( self::META_NEEDS_REVIEW ) ) {
			$order->update_meta_data( self::META_NEEDS_REVIEW, 'yes' );
			$order->save();
		}
		if ( ! in_array( $order->get_status(), self::HOLDABLE_STATUSES, true ) ) {
			return false;
		}
		return $order->update_status( 'on-hold', __( 'The Liddie payment needs review before this order can be fulfilled.', 'liddie-for-woocommerce' ) );
	}

	/**
	 * Adds a private note for the merchant.
	 *
	 * @param string $order_id Internal order id.
	 * @param string $note    Note text.
	 * @throws \RuntimeException When the order does not exist.
	 */
	public function addNote( string $order_id, string $note ): void { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Implements the core's OrderStore interface.
		$order = $this->load( $order_id );
		if ( null === $order ) {
			throw new \RuntimeException( 'Order not found' );
		}
		$order->add_order_note( $note, 0, false );
	}

	/**
	 * Liddie orders still awaiting payment, least recently checked first.
	 *
	 * @param \DateTimeImmutable $created_after Oldest creation time.
	 * @param int                $limit        Maximum number of orders.
	 * @return list<Order>
	 */
	public function findAwaitingPayment( \DateTimeImmutable $created_after, int $limit ): array { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Implements the core's OrderStore interface.
		$ids        = wc_get_orders(
			array(
				'status'         => self::PAYABLE_STATUSES,
				'payment_method' => Plugin::GATEWAY_ID,
				'date_created'   => '>=' . $created_after->getTimestamp(),
				'limit'          => self::AWAITING_SCAN_LIMIT,
				'orderby'        => 'date',
				'order'          => 'DESC',
				'return'         => 'ids',
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Bounded by status, gateway, date and limit.
					array(
						'key'     => self::META_PAYMENT_ID,
						'compare' => 'EXISTS',
					),
				),
			)
		);
		$candidates = array();
		foreach ( is_array( $ids ) ? $ids : array() as $id ) {
			$order = wc_get_order( $id );
			if ( $order instanceof \WC_Order ) {
				$candidates[] = array( (int) self::meta_string( $order, self::META_CHECKED_AT ), $order );
			}
		}
		usort(
			$candidates,
			static fn ( array $a, array $b ): int => $a[0] <=> $b[0]
		);
		$orders = array();
		foreach ( array_slice( $candidates, 0, max( 0, $limit ) ) as $candidate ) {
			$found = $this->find( (string) $candidate[1]->get_id() );
			if ( null !== $found ) {
				$orders[] = $found;
			}
		}
		return $orders;
	}

	/**
	 * Remembers when the reconcile last read the order.
	 *
	 * @param string             $order_id   Internal order id.
	 * @param \DateTimeImmutable $checked_at Time of the read.
	 */
	public function markChecked( string $order_id, \DateTimeImmutable $checked_at ): void { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Implements the core's OrderStore interface.
		$order = $this->load( $order_id );
		if ( null === $order ) {
			return;
		}
		$order->update_meta_data( self::META_CHECKED_AT, (string) $checked_at->getTimestamp() );
		$order->save_meta_data();
	}

	/**
	 * Stores the Liddie status and amounts read back for an order's latest payment (display only).
	 *
	 * @param string                                                                         $payment_id Payment id read.
	 * @param array{status: string, amount: ?string, amountPaid: ?string, currency: ?string} $fields Values read.
	 */
	public function record_liddie_status( string $payment_id, array $fields ): void {
		$ids   = wc_get_orders(
			array(
				'limit'      => 1,
				'return'     => 'ids',
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Exact match on one key, limit 1.
					array(
						'key'   => self::META_PAYMENT_ID,
						'value' => $payment_id,
					),
				),
			)
		);
		$id    = is_array( $ids ) ? ( $ids[0] ?? null ) : null;
		$order = null === $id ? null : wc_get_order( $id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$ids_of_order = $this->payment_ids( $order );
		if ( end( $ids_of_order ) !== $payment_id ) {
			return; // Only the latest attached payment describes the order.
		}
		$values  = array(
			self::META_STATUS      => $fields['status'],
			self::META_AMOUNT      => $fields['amount'] ?? '',
			self::META_AMOUNT_PAID => $fields['amountPaid'] ?? '',
			self::META_CURRENCY    => $fields['currency'] ?? '',
		);
		$changed = false;
		foreach ( $values as $key => $value ) {
			if ( self::meta_string( $order, $key ) !== $value ) {
				$order->update_meta_data( $key, $value );
				$changed = true;
			}
		}
		if ( $changed ) {
			$order->save_meta_data();
		}
	}

	/**
	 * Liddie orders awaiting payment whose last read showed money arriving or settling
	 * (the next reconcile pass will apply them).
	 */
	public function count_settling(): int {
		$ids = wc_get_orders(
			array(
				'status'         => self::PAYABLE_STATUSES,
				'payment_method' => Plugin::GATEWAY_ID,
				'limit'          => self::AWAITING_SCAN_LIMIT,
				'return'         => 'ids',
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Bounded by status, gateway and limit.
					array(
						'key'     => self::META_STATUS,
						'value'   => self::SETTLING_STATUSES,
						'compare' => 'IN',
					),
				),
			)
		);
		return is_array( $ids ) ? count( $ids ) : 0;
	}

	/**
	 * The payment id that marked the order as paid, from the paid-orders table.
	 *
	 * @param int $order_id Order id.
	 */
	public function paid_claim( int $order_id ): ?string {
		$wpdb  = Db::wpdb();
		$value = Db::text(
			$wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table, prepared inline; the compare-and-set must not be cached.
				(string) $wpdb->prepare( 'SELECT payment_id FROM %i WHERE order_id = %d', Schema::paid_orders_table(), $order_id )
			)
		);
		return null !== $value && 1 === preg_match( '/^[0-9a-fA-F]{24}$/D', $value ) ? $value : null;
	}

	/**
	 * Liddie payment ids attached to the order, oldest first.
	 *
	 * @param \WC_Order $order Order.
	 * @return list<string>
	 */
	public function payment_ids( \WC_Order $order ): array {
		$ids  = array();
		$rows = $order->get_meta( self::META_PAYMENT_ID, false );
		foreach ( is_array( $rows ) ? $rows : array() as $meta ) {
			$value = $meta instanceof \WC_Meta_Data ? $meta->value : null;
			if ( is_string( $value ) && 1 === preg_match( '/^[0-9a-fA-F]{24}$/D', $value ) && ! in_array( $value, $ids, true ) ) {
				$ids[] = $value;
			}
		}
		return $ids;
	}

	/**
	 * One order meta value as a string ('' when missing or not scalar).
	 *
	 * @param \WC_Order $order Order.
	 * @param string    $key   Meta key.
	 */
	public static function meta_string( \WC_Order $order, string $key ): string {
		$value = $order->get_meta( $key );
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * Whether the order carries the review flag.
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function needs_review( \WC_Order $order ): bool {
		return 'yes' === $order->get_meta( self::META_NEEDS_REVIEW );
	}

	/**
	 * Clears the review flag after a person looked at the order.
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function clear_review( \WC_Order $order ): void {
		$order->delete_meta_data( self::META_NEEDS_REVIEW );
		$order->save();
	}

	/**
	 * WooCommerce status to the core's state.
	 *
	 * @param string $wc_status WooCommerce status without the wc- prefix.
	 * @param bool   $claimed   Whether the paid-orders table has a row for the order.
	 */
	public static function map_state( string $wc_status, bool $claimed ): OrderState {
		if ( $claimed ) {
			return OrderState::Paid;
		}
		return match ( $wc_status ) {
			'pending', 'failed' => OrderState::Pending,
			'on-hold' => OrderState::OnHold,
			'processing', 'completed' => OrderState::Paid,
			default => OrderState::Other,
		};
	}

	/**
	 * The merchantOrderId of an order: the stored one, or prefix + order number.
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function reference_for( \WC_Order $order ): string {
		$stored = self::meta_string( $order, self::META_REFERENCE );
		if ( '' !== $stored ) {
			return $stored;
		}
		return self::build_reference( GatewayOptions::order_prefix(), (string) $order->get_order_number(), $order->get_id() );
	}

	/**
	 * Prefix + order number, falling back to the order id when the number is unusable.
	 *
	 * @param string $prefix       Order reference prefix.
	 * @param string $order_number Order number shown to the merchant.
	 * @param int    $order_id     Order id.
	 */
	public static function build_reference( string $prefix, string $order_number, int $order_id ): string {
		$number = trim( $order_number );
		if ( '' === $number || strlen( $number ) > 200 || 1 === preg_match( '/[\x00-\x1f\x7f]/', $number ) ) {
			$number = (string) $order_id;
		}
		return $prefix . $number;
	}

	/**
	 * The order total as a plain decimal string in the store's precision.
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function plain_total( \WC_Order $order ): string {
		$decimals = max( 0, min( 8, wc_get_price_decimals() ) );
		return number_format( (float) $order->get_total( 'edit' ), $decimals, '.', '' );
	}

	/**
	 * Loads an order by its numeric id.
	 *
	 * @param string $order_id Order id.
	 */
	private function load( string $order_id ): ?\WC_Order {
		if ( 1 !== preg_match( '/^[1-9]\d{0,18}$/D', $order_id ) ) {
			return null;
		}
		$order = wc_get_order( (int) $order_id );
		return $order instanceof \WC_Order ? $order : null;
	}

	/**
	 * Removes a claim whose payment_complete() did not go through, so a retry can apply it.
	 *
	 * @param int $order_id Order id.
	 */
	private function release_claim( int $order_id ): void {
		$wpdb = Db::wpdb();
		Db::affected(
			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table, prepared inline; the compare-and-set must not be cached.
				(string) $wpdb->prepare( 'DELETE FROM %i WHERE order_id = %d', Schema::paid_orders_table(), $order_id )
			)
		);
	}
}
