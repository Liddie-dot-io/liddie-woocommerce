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

use Liddie\WooCommerce\Admin\AdminNotices;
use Liddie\WooCommerce\Plugin;
use Liddie\WooCommerce\Settings\GatewayOptions;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain\Order;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain\OrderState;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain\PaymentSnapshot;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Port\OrderStore;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Port\StoresPaymentSnapshots;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\ReadBackDecision;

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
 * - Once payment_complete() went through, the order carries META_PAID_BY (and WooCommerce's
 *   own paid date). An order with either is paid for good: a stalled-claim takeover, a lost
 *   claim table (reinstall) or a merchant moving it back to on-hold never fulfils it again.
 * - The last confirmed state of the order's latest payment (the core's PaymentSnapshot, display
 *   only) is one order meta value, written through the WooCommerce order API on both storages.
 */
final class OrderRepository implements OrderStore, StoresPaymentSnapshots {

	public const META_PAYMENT_ID   = '_liddie_payment_id';
	public const META_REFERENCE    = '_liddie_reference';
	public const META_NEEDS_REVIEW = '_liddie_needs_review';
	public const META_CHECKED_AT   = '_liddie_checked_at';
	public const META_STATUS       = '_liddie_status';
	public const META_AMOUNT       = '_liddie_amount';
	public const META_AMOUNT_PAID  = '_liddie_amount_paid';
	public const META_CURRENCY     = '_liddie_currency';
	/** What Liddie invoiced in the order currency (amount and ISO code), from the last read. */
	public const META_FIAT_AMOUNT   = '_liddie_fiat_amount';
	public const META_FIAT_CURRENCY = '_liddie_fiat_currency';
	/**
	 * The payment whose payment_complete() went through. Written on the order itself, so it
	 * survives an uninstall (which drops the paid-orders table) and a merchant moving the paid
	 * order back to on-hold, pending or failed: such an order is never fulfilled again.
	 */
	public const META_PAID_BY = '_liddie_paid_by';
	/**
	 * Payments of the order that a read once showed with money received (repeated rows): the
	 * order's copy of the core's durable received marker (ProcessedEventsTable), which survives
	 * the prune of old rows and an uninstall.
	 */
	public const META_RECEIVED = '_liddie_received';
	/**
	 * The last confirmed state of the order's latest payment (PaymentSnapshot::toJson(), about
	 * 200 bytes): display only, read when Liddie cannot be reached (return page, order panel).
	 */
	public const META_SNAPSHOT = '_liddie_last_confirmed';
	/**
	 * Unix time of the last payment read that failed (return page or "Check the Liddie payment
	 * now"); deleted by the next successful read of the order's latest payment. Display only.
	 */
	public const META_READ_FAILED_AT = '_liddie_read_failed_at';

	/** WooCommerce statuses from which a Liddie payment may move the order to paid. */
	public const PAYABLE_STATUSES = array( 'pending', 'failed', 'on-hold' );

	/** Liddie statuses in which money is arriving or settling. */
	public const SETTLING_STATUSES = array( 'CONFIRMING', 'CONFIRMED', 'SENDING', 'SWEEP_QUEUED', 'SWEEPING' );

	/** WooCommerce statuses that move to on-hold when a payment needs review. */
	private const HOLDABLE_STATUSES = array( 'pending', 'failed' );

	/** At most this many candidate orders are loaded per reconcile lane. */
	private const AWAITING_SCAN_LIMIT = 200;

	/** Liddie statuses after which the payment takes no more money in the normal flow. */
	public const CLOSED_STATUSES = array( 'EXPIRED', 'CANCELLED', 'FAILED' );

	/**
	 * A paid claim older than this whose order is still awaiting payment is a transition that
	 * died half-way (fatal error, timeout, lost connection after the INSERT): the next read
	 * takes it over and completes it.
	 */
	public const CLAIM_STALL_SECONDS = 300;

	/** WooCommerce may cancel an unpaid Liddie order only after this many days (the reconcile lookback). */
	private const CANCEL_UNPAID_AFTER_DAYS = 14;

	/**
	 * Orders the integration tests own; every other order is invisible to the reconcile scan.
	 * Always null in production (see CoreFactory::use_test_doubles()).
	 *
	 * @var (\Closure(): list<int>)|null
	 */
	private readonly ?\Closure $scope;

	/**
	 * Candidates one reconcile lane loads at most (AWAITING_SCAN_LIMIT; smaller only in tests).
	 *
	 * @var int
	 */
	private readonly int $scan_limit;

	/**
	 * The order port.
	 *
	 * @param (\Closure(): list<int>)|null $scope      Test-only order scope for the reconcile scan.
	 * @param int                          $scan_limit Test-only: candidates one reconcile lane loads at most.
	 */
	public function __construct( ?\Closure $scope = null, int $scan_limit = self::AWAITING_SCAN_LIMIT ) {
		$this->scope      = $scope;
		$this->scan_limit = max( 1, $scan_limit );
	}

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
		$paid_by = $this->paid_by( $order );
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
	 * The payment that paid the order: the durable marker, else the claim (unless the claim is
	 * a transition that died half-way and the order never completed).
	 *
	 * @param \WC_Order $order Order.
	 */
	private function paid_by( \WC_Order $order ): ?string {
		$marker = self::completed_payment( $order );
		if ( null !== $marker ) {
			return $marker;
		}
		$claim = $this->claim_row( $order->get_id() );
		if ( null === $claim ) {
			return null;
		}
		if ( self::claim_stalled( $order->get_status(), $claim['paid_at'], time() ) && ! self::was_completed( $order ) ) {
			return null;
		}
		return $claim['payment_id'];
	}

	/**
	 * The payment id of the durable paid marker, or null.
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function completed_payment( \WC_Order $order ): ?string {
		$value = self::meta_string( $order, self::META_PAID_BY );
		return 1 === preg_match( '/^[0-9a-fA-F]{24}$/D', $value ) ? $value : null;
	}

	/**
	 * Whether the order was ever completed as paid (the plugin's marker or WooCommerce's paid
	 * date, which payment_complete() sets). Such an order is never fulfilled again.
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function was_completed( \WC_Order $order ): bool {
		return null !== self::completed_payment( $order ) || null !== $order->get_date_paid();
	}

	/**
	 * Whether a paid claim is a transition that died half-way: the order is still awaiting
	 * payment long after the claim was written.
	 *
	 * @param string $wc_status WooCommerce status without the wc- prefix.
	 * @param int    $paid_at   Claim time (Unix seconds).
	 * @param int    $now       Current time (Unix seconds).
	 */
	public static function claim_stalled( string $wc_status, int $paid_at, int $now ): bool {
		return in_array( $wc_status, self::PAYABLE_STATUSES, true ) && $now - $paid_at >= self::CLAIM_STALL_SECONDS;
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
		if ( self::was_completed( $order ) ) {
			// Paid once already (the merchant moved it back, or the claim table was lost).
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
		if ( 1 !== $inserted && ! $this->take_over_stalled_claim( $order->get_id(), $payment_id ) ) {
			return false; // Another request already marked this order as paid (or is doing it now).
		}
		try {
			$completed = $order->payment_complete( $payment_id );
		} catch ( \Throwable $e ) {
			if ( $this->is_now_paid( $order->get_id() ) ) {
				$this->mark_completed( $order->get_id(), $payment_id );
				return true; // The status change was saved; only a listener after it failed.
			}
			$this->release_claim( $order->get_id() );
			throw $e;
		}
		if ( ! $completed && ! $this->is_now_paid( $order->get_id() ) ) {
			// WooCommerce refused (the order left the payable states in the meantime).
			$this->release_claim( $order->get_id() );
			return false;
		}
		// payment_complete() also answers false when a 'woocommerce_payment_complete' listener
		// threw AFTER the paid status was saved: the order is paid, so the claim stays.
		$this->mark_completed( $order->get_id(), $payment_id );
		return true;
	}

	/**
	 * Writes the durable paid marker on the order (read fresh: payment_complete() saved it).
	 *
	 * @param int    $order_id   Order id.
	 * @param string $payment_id The payment that paid it.
	 */
	private function mark_completed( int $order_id, string $payment_id ): void {
		$fresh = wc_get_order( $order_id );
		if ( $fresh instanceof \WC_Order && null === self::completed_payment( $fresh ) ) {
			$fresh->update_meta_data( self::META_PAID_BY, $payment_id );
			$fresh->save_meta_data();
		}
	}

	/**
	 * Takes over a stalled claim (see CLAIM_STALL_SECONDS) in ONE conditional UPDATE, so only
	 * one of several concurrent recoveries wins it.
	 *
	 * @param int    $order_id   Order id (its status was checked as payable by the caller).
	 * @param string $payment_id The payment that now pays the order.
	 * @return bool True when this call took the claim over.
	 */
	private function take_over_stalled_claim( int $order_id, string $payment_id ): bool {
		$wpdb = Db::wpdb();
		$now  = time();
		return 1 === Db::affected(
			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table, prepared inline; the compare-and-set must not be cached.
				(string) $wpdb->prepare(
					'UPDATE %i SET payment_id = %s, paid_at = %s WHERE order_id = %d AND paid_at <= %s',
					Schema::paid_orders_table(),
					$payment_id,
					gmdate( 'Y-m-d H:i:s', $now ),
					$order_id,
					gmdate( 'Y-m-d H:i:s', $now - self::CLAIM_STALL_SECONDS )
				)
			)
		);
	}

	/**
	 * Whether the order, read again from storage, is in one of WooCommerce's paid statuses.
	 *
	 * @param int $order_id Order id.
	 */
	private function is_now_paid( int $order_id ): bool {
		$fresh = wc_get_order( $order_id );
		return $fresh instanceof \WC_Order && in_array( $fresh->get_status(), wc_get_is_paid_statuses(), true );
	}

	/**
	 * Filter 'woocommerce_cancel_unpaid_order': WooCommerce's held-stock job cancels pending
	 * orders after "Hold stock (minutes)", but a Liddie payment can settle long after that
	 * (slow confirmations, a late deposit). A Liddie order with a payment that is not known to be
	 * closed is therefore kept, until the reconcile lookback has passed.
	 *
	 * @param mixed $cancel Whether WooCommerce wants to cancel the order.
	 * @param mixed $order  The order.
	 */
	public static function keep_open_liddie_order( $cancel, $order ): bool {
		if ( true !== (bool) $cancel || ! $order instanceof \WC_Order || Plugin::GATEWAY_ID !== $order->get_payment_method() ) {
			return (bool) $cancel;
		}
		if ( array() === ( new self() )->payment_ids( $order ) ) {
			return true; // No payment was ever started: nothing can settle.
		}
		if ( in_array( self::meta_string( $order, self::META_STATUS ), self::CLOSED_STATUSES, true ) ) {
			// A payment that ended after part of the amount arrived is held, never closed.
			return ! self::ended_with_money_or_unknown( $order );
		}
		$created = $order->get_date_created();
		return null !== $created && $created->getTimestamp() < time() - self::CANCEL_UNPAID_AFTER_DAYS * DAY_IN_SECONDS;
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
			AdminNotices::forget_review_count();
		}
		if ( ! in_array( $order->get_status(), self::HOLDABLE_STATUSES, true ) ) {
			return false;
		}
		return $order->update_status( 'on-hold', __( 'The Liddie payment needs review before this order can be fulfilled.', 'liddie-for-woocommerce' ) );
	}

	/**
	 * Adds a private note for the merchant, unless the order already carries the same note.
	 * The core writes each note once through the events table; this second guard keeps a
	 * note single when that memory is gone (an uninstall drops the table, old rows are pruned).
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
		foreach ( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ) as $existing ) {
			if ( ( $existing->content ?? null ) === $note ) {
				return;
			}
		}
		$order->add_order_note( $note, 0, false );
	}

	/**
	 * Liddie orders still awaiting payment, in two lanes so no order is starved (the core's
	 * OrderStore contract since 0.3.1). Orders a webhook settled are never marked checked, so a
	 * backlog of never-checked orders, or one scan of the newest orders only, could keep an
	 * order whose webhook was lost out of every run:
	 * - the newest never-checked orders get the first half of the batch, so a new order is read
	 *   on the next run;
	 * - the rest goes to the least recently checked (never checked counting as oldest, lowest id
	 *   first), so every order inside the lookback is read within a bounded number of runs.
	 * A scanned order the reconcile does not need to read (worth_reading() false) is marked
	 * checked now, so it moves to the back and can never fill a lane's scan window for good.
	 *
	 * @param \DateTimeImmutable $created_after Oldest creation time.
	 * @param int                $limit        Maximum number of orders.
	 * @return list<Order>
	 */
	public function findAwaitingPayment( \DateTimeImmutable $created_after, int $limit ): array { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Implements the core's OrderStore interface.
		if ( $limit < 1 ) {
			return array();
		}
		$scope = null === $this->scope ? null : ( $this->scope )();
		$fresh = $this->awaiting_lane( $created_after, $scope, intdiv( $limit + 1, 2 ), false, 'DESC', array() );
		$taken = array_keys( $fresh );
		$older = $this->awaiting_lane( $created_after, $scope, $limit - count( $fresh ), false, 'ASC', $taken );
		$taken = array_merge( $taken, array_keys( $older ) );
		$rest  = $this->awaiting_lane( $created_after, $scope, $limit - count( $fresh ) - count( $older ), true, 'ASC', $taken );
		return array_merge( array_values( $fresh ), array_values( $older ), array_values( $rest ) );
	}

	/**
	 * One lane of findAwaitingPayment(): up to $limit orders worth reading, from one scan of at
	 * most AWAITING_SCAN_LIMIT candidates ($this->scan_limit).
	 *
	 * @param \DateTimeImmutable $created_after Oldest creation time.
	 * @param list<int>|null     $scope         Test-only order scope, null in production.
	 * @param int                $limit         Maximum number of orders.
	 * @param bool               $checked       False: never-checked orders by id ($direction); true: checked orders, least recently checked first.
	 * @param 'ASC'|'DESC'       $direction     Id order of the never-checked lane.
	 * @param list<int>          $exclude       Orders an earlier lane already took.
	 * @return array<int, Order> Keyed by order id, in lane order.
	 */
	private function awaiting_lane( \DateTimeImmutable $created_after, ?array $scope, int $limit, bool $checked, string $direction, array $exclude ): array {
		if ( $limit < 1 ) {
			return array();
		}
		// Cancelled orders are scanned too: a payment that settles on an order cancelled by hand
		// (or by another plugin) must raise the review flag, even when its webhook is lost.
		$query = array(
			'status'         => array_merge( self::PAYABLE_STATUSES, array( 'cancelled' ) ),
			'payment_method' => Plugin::GATEWAY_ID,
			'date_created'   => '>=' . $created_after->getTimestamp(),
			'limit'          => $this->scan_limit,
			'return'         => 'ids',
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Bounded by status, gateway, date and limit.
				'relation'       => 'AND',
				array(
					'key'     => self::META_PAYMENT_ID,
					'compare' => 'EXISTS',
				),
				'liddie_checked' => $checked
					? array(
						'key'     => self::META_CHECKED_AT,
						'compare' => 'EXISTS',
						'type'    => 'NUMERIC',
					)
					: array(
						'key'     => self::META_CHECKED_AT,
						'compare' => 'NOT EXISTS',
					),
			),
			'orderby'        => $checked ? array(
				'liddie_checked' => 'ASC',
				'ID'             => 'ASC',
			) : array( 'ID' => $direction ),
		);
		if ( array() !== $exclude ) {
			$query['exclude'] = $exclude;
		}
		if ( null !== $scope ) {
			// An empty list would mean "no restriction" to the order query: 0 is no order.
			$query['post__in'] = array() === $scope ? array( 0 ) : $scope;
		}
		$ids    = wc_get_orders( $query );
		$orders = array();
		foreach ( is_array( $ids ) ? $ids : array() as $id ) {
			if ( count( $orders ) >= $limit ) {
				break;
			}
			$order = wc_get_order( $id );
			if ( ! $order instanceof \WC_Order || ( null !== $scope && ! in_array( $order->get_id(), $scope, true ) ) || isset( $orders[ $order->get_id() ] ) ) {
				continue;
			}
			if ( ! self::worth_reading( $order ) ) {
				$order->update_meta_data( self::META_CHECKED_AT, (string) time() );
				$order->save_meta_data();
				continue;
			}
			$found = $this->find( (string) $order->get_id() );
			if ( null !== $found ) {
				$orders[ $order->get_id() ] = $found;
			}
		}
		return $orders;
	}

	/**
	 * Whether the reconcile should read the order: always when it awaits payment; a cancelled
	 * order only while its last read payment could still settle and nobody was alerted yet.
	 *
	 * @param \WC_Order $order Candidate order.
	 */
	private static function worth_reading( \WC_Order $order ): bool {
		if ( 'cancelled' !== $order->get_status() ) {
			return true;
		}
		if ( self::needs_review( $order ) ) {
			return false;
		}
		// A cancelled order whose payment ended after money arrived is read once more, so the
		// core raises the review flag (orders WooCommerce cancelled before this check existed).
		return ! in_array( self::meta_string( $order, self::META_STATUS ), self::CLOSED_STATUSES, true ) || self::ended_with_money_or_unknown( $order );
	}

	/**
	 * Whether a payment of this unpaid order ended (expired, cancelled or failed) after money
	 * was received, from STORED state only (no Liddie read): the last read of the latest
	 * payment through the core's ReadBackDecision::endedWithMoney(), with the durable received
	 * marker standing in for a stale "0" or a missing amount; or an earlier payment of the
	 * order that ever showed money. Such an order must never be offered a new payment for the
	 * full total (WooCommerce's "Pay" buttons, the order-pay endpoint, the return page).
	 *
	 * @param \WC_Order $order Order.
	 * @throws \RuntimeException When the received markers cannot be read.
	 */
	public static function ended_with_money( \WC_Order $order ): bool {
		if ( self::was_completed( $order ) ) {
			return false;
		}
		$ids = ( new self() )->payment_ids( $order );
		if ( array() === $ids ) {
			return false;
		}
		$latest      = (string) array_pop( $ids );
		$received    = self::received_payments( $order );
		$events      = new ProcessedEventsTable();
		$snapshot    = array(
			'status'          => self::meta_string( $order, self::META_STATUS ),
			'amountExact'     => self::meta_string( $order, self::META_AMOUNT ),
			'amountPaidExact' => self::meta_string( $order, self::META_AMOUNT_PAID ),
			'currency'        => self::meta_string( $order, self::META_CURRENCY ),
		);
		$latest_seen = in_array( $latest, $received, true ) || $events->has( ProcessedEventsTable::received_key_for( $order->get_id(), $latest ) );
		if ( null !== ReadBackDecision::endedWithMoney( $snapshot, $latest_seen ) ) {
			return true;
		}
		// An earlier payment of this unpaid order received money: a new full-total payment
		// would let the payer pay twice, whatever the latest payment says.
		if ( array() !== array_intersect( $ids, $received ) ) {
			return true;
		}
		return $events->any( array_map( static fn ( string $id ): string => ProcessedEventsTable::received_key_for( $order->get_id(), $id ), $ids ) );
	}

	/**
	 * The answer of ended_with_money(), true when the markers cannot be read (fail closed: an order
	 * whose answer is unknown is neither offered a new payment nor closed).
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function ended_with_money_or_unknown( \WC_Order $order ): bool {
		try {
			return self::ended_with_money( $order );
		} catch ( \Throwable $e ) {
			\Liddie\WooCommerce\CoreFactory::logger()->log(
				'error',
				'Could not read whether a Liddie payment of the order received money; treating it as received',
				array(
					'orderId'   => (string) $order->get_id(),
					'exception' => $e::class,
				)
			);
			return true;
		}
	}

	/**
	 * Payments of the order a read once showed with money received (the order's copy of the marker).
	 *
	 * @param \WC_Order $order Order.
	 * @return list<string>
	 */
	public static function received_payments( \WC_Order $order ): array {
		$ids  = array();
		$rows = $order->get_meta( self::META_RECEIVED, false );
		foreach ( is_array( $rows ) ? $rows : array() as $meta ) {
			$value = $meta instanceof \WC_Meta_Data ? $meta->value : null;
			if ( is_string( $value ) && 1 === preg_match( '/^[0-9a-fA-F]{24}$/D', $value ) && ! in_array( $value, $ids, true ) ) {
				$ids[] = $value;
			}
		}
		return $ids;
	}

	/**
	 * Writes the order's copy of the received marker (idempotent).
	 *
	 * @param int    $order_id   Order id.
	 * @param string $payment_id Payment id.
	 */
	public static function remember_received( int $order_id, string $payment_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || 1 !== preg_match( '/^[0-9a-fA-F]{24}$/D', $payment_id ) || in_array( $payment_id, self::received_payments( $order ), true ) ) {
			return;
		}
		$order->add_meta_data( self::META_RECEIVED, $payment_id, false );
		$order->save_meta_data();
	}

	/**
	 * Whether the order carries the received marker of a payment.
	 *
	 * @param int    $order_id   Order id.
	 * @param string $payment_id Payment id.
	 */
	public static function was_received( int $order_id, string $payment_id ): bool {
		$order = wc_get_order( $order_id );
		return $order instanceof \WC_Order && in_array( $payment_id, self::received_payments( $order ), true );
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
	 * @param string                                                                                                                       $payment_id Payment id read.
	 * @param array{status: string, amount: ?string, amountPaid: ?string, currency: ?string, fiatAmount?: ?string, fiatCurrency?: ?string} $fields     Values read.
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
			self::META_STATUS        => $fields['status'],
			self::META_AMOUNT        => $fields['amount'] ?? '',
			self::META_AMOUNT_PAID   => $fields['amountPaid'] ?? '',
			self::META_CURRENCY      => $fields['currency'] ?? '',
			self::META_FIAT_AMOUNT   => $fields['fiatAmount'] ?? '',
			self::META_FIAT_CURRENCY => $fields['fiatCurrency'] ?? '',
		);
		$changed = false;
		foreach ( $values as $key => $value ) {
			if ( self::meta_string( $order, $key ) !== $value ) {
				$order->update_meta_data( $key, $value );
				$changed = true;
			}
		}
		if ( '' !== self::meta_string( $order, self::META_READ_FAILED_AT ) ) {
			// This read succeeded: the panel shows live figures again.
			$order->delete_meta_data( self::META_READ_FAILED_AT );
			$changed = true;
		}
		if ( $changed ) {
			$order->save_meta_data();
		}
	}

	/**
	 * Stores the last confirmed state of the order's latest payment (the core's text, checked
	 * for size; the core treats what it reads back as untrusted anyway).
	 *
	 * @param string $order_id Internal order id.
	 * @param string $snapshot PaymentSnapshot::toJson().
	 * @throws \RuntimeException When the order does not exist or the text is oversized (the core logs it).
	 */
	public function saveLiddieSnapshot( string $order_id, string $snapshot ): void { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Implements the core's StoresPaymentSnapshots interface.
		if ( '' === $snapshot || strlen( $snapshot ) > PaymentSnapshot::MAX_JSON_BYTES ) {
			throw new \RuntimeException( 'Snapshot text refused' );
		}
		$order = $this->load( $order_id );
		if ( null === $order ) {
			throw new \RuntimeException( 'Order not found' );
		}
		if ( self::meta_string( $order, self::META_SNAPSHOT ) === $snapshot ) {
			return;
		}
		$order->update_meta_data( self::META_SNAPSHOT, $snapshot );
		$order->save_meta_data();
	}

	/**
	 * The stored last confirmed state text of the order, or null.
	 *
	 * @param string $order_id Internal order id.
	 */
	public function loadLiddieSnapshot( string $order_id ): ?string { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Implements the core's StoresPaymentSnapshots interface.
		$order = $this->load( $order_id );
		if ( null === $order ) {
			return null;
		}
		$value = self::meta_string( $order, self::META_SNAPSHOT );
		return '' === $value ? null : $value;
	}

	/**
	 * Remembers that a read of the order's payment failed just now (display only: the order
	 * panel then says its figures are the last confirmed ones).
	 *
	 * @param \WC_Order $order Order.
	 * @param int       $now   Unix time.
	 */
	public static function remember_read_failed( \WC_Order $order, int $now ): void {
		$order->update_meta_data( self::META_READ_FAILED_AT, (string) $now );
		$order->save_meta_data();
	}

	/**
	 * Unix time of the last failed read not followed by a successful one, or null.
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function read_failed_at( \WC_Order $order ): ?int {
		$value = self::meta_string( $order, self::META_READ_FAILED_AT );
		return 1 === preg_match( '/^[1-9]\d{0,11}$/D', $value ) ? (int) $value : null;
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
		$order  = wc_get_order( $order_id );
		$marker = $order instanceof \WC_Order ? self::completed_payment( $order ) : null;
		return $marker ?? $this->claim_row( $order_id )['payment_id'] ?? null;
	}

	/**
	 * The paid-orders row of an order: the payment id and the claim time.
	 *
	 * @param int $order_id Order id.
	 * @return array{payment_id: string, paid_at: int}|null
	 */
	private function claim_row( int $order_id ): ?array {
		$wpdb = Db::wpdb();
		$row  = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table, prepared inline; the compare-and-set must not be cached.
			(string) $wpdb->prepare( 'SELECT payment_id, paid_at FROM %i WHERE order_id = %d', Schema::paid_orders_table(), $order_id ),
			ARRAY_A
		);
		if ( ! is_array( $row ) ) {
			return null;
		}
		$payment_id = Db::text( $row['payment_id'] ?? null );
		$paid_at    = strtotime( ( Db::text( $row['paid_at'] ?? null ) ?? '' ) . ' UTC' );
		if ( null === $payment_id || 1 !== preg_match( '/^[0-9a-fA-F]{24}$/D', $payment_id ) ) {
			return null;
		}
		return array(
			'payment_id' => $payment_id,
			'paid_at'    => false === $paid_at ? 0 : $paid_at,
		);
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
		$rows = is_array( $rows ) ? array_values( $rows ) : array();
		// Storage order is not guaranteed (HPOS returns meta rows in any order): attach order is
		// the meta row id, ascending. Rows not saved yet (no id) come last, as the newest.
		usort(
			$rows,
			static fn ( mixed $a, mixed $b ): int => self::meta_row_id( $a ) <=> self::meta_row_id( $b )
		);
		foreach ( $rows as $meta ) {
			$value = $meta instanceof \WC_Meta_Data ? $meta->value : null;
			if ( is_string( $value ) && 1 === preg_match( '/^[0-9a-fA-F]{24}$/D', $value ) && ! in_array( $value, $ids, true ) ) {
				$ids[] = $value;
			}
		}
		return $ids;
	}

	/**
	 * Database id of a meta row, PHP_INT_MAX for one not saved yet.
	 *
	 * @param mixed $meta A WC_Meta_Data row.
	 */
	private static function meta_row_id( mixed $meta ): int {
		$id = $meta instanceof \WC_Meta_Data ? ( $meta->get_data()['id'] ?? null ) : null;
		return is_numeric( $id ) && (int) $id > 0 ? (int) $id : PHP_INT_MAX;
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
		AdminNotices::forget_review_count();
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
