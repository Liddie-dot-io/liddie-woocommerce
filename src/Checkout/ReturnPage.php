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
use Liddie\WooCommerce\Store\RefusalRecord;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain\CustomerStatus;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain\PaymentSnapshot;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\I18n\Terms;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\ReturnView;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Support\Decimal;

defined( 'ABSPATH' ) || exit;

/**
 * When the payer lands on the order-received page of a Liddie order, the order's payment
 * is read back from Liddie and applied through the same path as the webhook, so a lost
 * webhook never leaves a paid order pending. The visitor must present the order key
 * (WooCommerce's own proof of ownership); the query string is trusted for nothing else.
 *
 * When Liddie cannot be read, the page shows the last STORED state the core returns
 * (ReturnHandler::view(): an ended or held payment as such, an open order as Confirming),
 * says so (CustomerMessages::STATUS_LAST_CONFIRMED) with the last confirmed figures, and
 * offers no payment step: every payment link is gated on ReturnView::mayOfferPayment().
 */
final class ReturnPage {

	/** Seconds between two read-backs of the same unpaid order from this page. */
	private const THROTTLE_SECONDS = 10;

	/** While the payment is awaited, confirming or being read, the page reloads itself after this many seconds. */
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
	 * For an order Liddie refused as below the minimum (no payment exists): the payer's
	 * below-minimum sentence, by order id.
	 *
	 * @var array<int, string>
	 */
	private static array $refusals = array();

	/**
	 * For a partly paid order: the figures to show (what was received and what is still due), by order id.
	 *
	 * @var array<int, list<array{0: string, 1: string}>>
	 */
	private static array $remaining = array();

	/**
	 * For an order whose payment ended after money arrived: the Received figure, by order id.
	 *
	 * @var array<int, list<array{0: string, 1: string}>>
	 */
	private static array $received = array();

	/**
	 * Orders whose status this request comes from the last stored state (Liddie could not be
	 * read), with the last confirmed figures to show, by order id.
	 *
	 * @var array<int, list<array{0: string, 1: string}>>
	 */
	private static array $stored = array();

	/** Prefix of a throttled answer that came from the stored state (a failed read). */
	private const STORED_PREFIX = 'stored:';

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
		$view   = self::view_for( $order );
		$status = $view->status;
		$fresh  = wc_get_order( $order_id );
		$fresh  = $fresh instanceof \WC_Order ? $fresh : $order;
		// A payment that ended after money arrived is never a clean end, whatever this read
		// said (a throttled repeat, a later clean payment, a stale "0"): the payer reads
		// Underpaid and is never offered a new payment for the full total. Null: the markers
		// could not be read, so no payment link is offered either. Only ever towards Underpaid:
		// a stored Underpaid is never turned into a generic Under review here.
		$ended = self::ended_with_money( $fresh );
		if ( true === $ended && ! in_array( $status, array( CustomerStatus::Paid, CustomerStatus::UnderReview ), true ) ) {
			$status = CustomerStatus::Underpaid;
		}
		// Only a live read of a status the payer can act on may offer a payment step.
		$may_pay = $view->mayOfferPayment() && $status === $view->status;
		if ( $view->readFailed ) {
			self::$statuses[ $order_id ] = $status;
			self::$stored[ $order_id ]   = self::view_figures( $view, $status );
			if ( CustomerStatus::Processing === $status ) {
				// An open order: the page keeps reloading (each reload tries to read Liddie again).
				self::$stages[ $order_id ] = self::CHECKING;
			}
			return;
		}
		if ( CustomerStatus::Underpaid === $status ) {
			self::$statuses[ $order_id ] = $status;
			self::$received[ $order_id ] = null === $view->lastConfirmed ? self::received_figure( $fresh ) : self::view_figures( $view, $status );
			return;
		}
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
			self::$stages[ $order_id ] = $stage;
			// The figures of the read just merged into the last confirmed state (the core's
			// ReturnView::figures()): Received never goes down, so a stale lower read can never
			// show a larger Remaining and make the payer send too much. The raw last read is
			// used only when no snapshot was stored.
			self::$remaining[ $order_id ] = null === $view->lastConfirmed
				? self::partial_figures_or_empty( self::remaining_text( $fresh ) )
				: self::view_figures( $view, CustomerStatus::PartiallyPaid );
			if ( false === $ended && $may_pay ) {
				self::$pay_urls[ $order_id ] = $fresh->get_checkout_payment_url();
			}
		} elseif ( false === $ended && $may_pay && in_array( $status, array( CustomerStatus::Expired, CustomerStatus::Cancelled ), true ) && $fresh->needs_payment() ) {
			self::$pay_urls[ $order_id ] = $fresh->get_checkout_payment_url();
		} elseif ( CustomerStatus::Unknown === $status && $fresh->needs_payment() ) {
			// No payment exists because Liddie refused the total as below the minimum: say so
			// (with the minimum when it was stated) instead of "Payment not found".
			$refusal = RefusalRecord::message( $fresh );
			if ( null !== $refusal ) {
				self::$refusals[ $order_id ] = $refusal;
			}
		}
	}

	/**
	 * The figures of the order's latest payment to show with a status, from the core's
	 * ReturnView::figures(): the last confirmed state the read has just been merged into, on a
	 * live view as after a failed read. Received never goes down (a stale lower read keeps the
	 * larger confirmed figure), Remaining is derived from it, and a Received of zero for a
	 * payment that took money is unknown and left out, never "0". Each figure keeps its coin
	 * symbol; which rows are shown is last_confirmed_figures()'s rule.
	 *
	 * @param ReturnView     $view   The core's view of the return.
	 * @param CustomerStatus $status Status the page shows.
	 * @return list<array{0: string, 1: string}>
	 */
	public static function view_figures( ReturnView $view, CustomerStatus $status ): array {
		$coin    = $view->lastConfirmed?->coin;
		$figures = $view->figures();
		$bare    = static function ( ?string $figure ) use ( $coin ): ?string {
			if ( null === $figure || null === $coin ) {
				return $figure;
			}
			return str_ends_with( $figure, ' ' . $coin ) ? substr( $figure, 0, - strlen( ' ' . $coin ) ) : null;
		};
		return self::figure_rows( $bare( $figures['requested'] ), $bare( $figures['received'] ), $bare( $figures['remaining'] ), $coin, $status );
	}

	/**
	 * The last confirmed figures to show with a status, each with its coin symbol: Requested and
	 * Received when known (an unknown figure is left out, never guessed), and Remaining only
	 * while the payment is still open (Processing, or a stored Partially paid). A payment that ended or is held (Underpaid, Under review,
	 * Expired, Cancelled) shows no Remaining: the payer must not send more to it.
	 *
	 * @param PaymentSnapshot|null $snapshot Last confirmed state, null when none was stored.
	 * @param CustomerStatus       $status   Status the page shows.
	 * @return list<array{0: string, 1: string}>
	 */
	public static function last_confirmed_figures( ?PaymentSnapshot $snapshot, CustomerStatus $status ): array {
		if ( null === $snapshot ) {
			return array();
		}
		return self::figure_rows( $snapshot->requested, $snapshot->received, $snapshot->remaining(), $snapshot->coin, $status );
	}

	/**
	 * Label and value rows for bare figures (see last_confirmed_figures()).
	 *
	 * @param string|null    $requested Requested, null when unknown.
	 * @param string|null    $received  Received, null when unknown.
	 * @param string|null    $remaining Remaining, null when unknown.
	 * @param string|null    $coin      Coin ticker, null when unknown.
	 * @param CustomerStatus $status    Status the page shows.
	 * @return list<array{0: string, 1: string}>
	 */
	private static function figure_rows( ?string $requested, ?string $received, ?string $remaining, ?string $coin, CustomerStatus $status ): array {
		$symbol  = null === $coin ? '' : ' ' . Terms::symbol( $coin );
		$figures = array();
		if ( null !== $requested ) {
			$figures[] = array( Messages::requested_label(), $requested . $symbol );
		}
		if ( null !== $received ) {
			$figures[] = array( Messages::received_label(), $received . $symbol );
		}
		if ( in_array( $status, array( CustomerStatus::Processing, CustomerStatus::PartiallyPaid ), true ) && null !== $remaining && Decimal::isPositive( $remaining ) && null !== $received && Decimal::isPositive( $received ) ) {
			$figures[] = array( Messages::remaining_label(), $remaining . $symbol );
		}
		return $figures;
	}

	/**
	 * Whether a payment of the order ended after money arrived (stored state), or null when
	 * that cannot be read.
	 *
	 * @param \WC_Order $order Order.
	 */
	private static function ended_with_money( \WC_Order $order ): ?bool {
		try {
			return OrderRepository::ended_with_money( $order );
		} catch ( \Throwable $e ) {
			CoreFactory::logger()->log(
				'error',
				'Return page: could not read whether the payment received money; no payment link is offered',
				array(
					'orderId'   => (string) $order->get_id(),
					'exception' => $e::class,
				)
			);
			return null;
		}
	}

	/**
	 * The Received figure of an order whose payment ended after money arrived, from the last
	 * Liddie read ([] when that read lost the amount). Never a Remaining: the payment is closed,
	 * so the payer must not send more to it.
	 *
	 * @param \WC_Order $order Order.
	 * @return list<array{0: string, 1: string}>
	 */
	public static function received_figure( \WC_Order $order ): array {
		$received = OrderRepository::meta_string( $order, OrderRepository::META_AMOUNT_PAID );
		$unit     = OrderRepository::meta_string( $order, OrderRepository::META_CURRENCY );
		if ( ! Decimal::isPlainDecimal( $received ) || ! Decimal::isPositive( $received ) || 1 !== preg_match( '/^[A-Z0-9_]{2,20}$/D', $unit ) ) {
			return array();
		}
		return array( array( Messages::received_label(), Decimal::normalize( $received ) . ' ' . Terms::symbol( $unit ) ) );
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
	 * The status for an owned order (view_for()->status).
	 *
	 * @param \WC_Order $order Order whose key was verified.
	 */
	public static function status_for( \WC_Order $order ): CustomerStatus {
		return self::view_for( $order )->status;
	}

	/**
	 * What the page shows for an owned order, reading Liddie at most every few seconds while
	 * unpaid; a visit inside that window repeats the last answer (also whether it came from the
	 * stored state). A failed read is remembered on the order for the admin panel.
	 *
	 * @param \WC_Order $order Order whose key was verified.
	 */
	public static function view_for( \WC_Order $order ): ReturnView {
		$throttle_key = 'liddie_wc_return_' . $order->get_id();
		$last         = $order->is_paid() ? false : get_transient( $throttle_key );
		if ( false !== $last ) {
			// A reload within seconds repeats the last answer (an expired payment stays
			// "Expired"); a read still in flight or an unreadable value stays cautious.
			$value  = is_string( $last ) ? $last : '';
			$stored = str_starts_with( $value, self::STORED_PREFIX );
			$status = CustomerStatus::tryFrom( $stored ? substr( $value, strlen( self::STORED_PREFIX ) ) : $value );
			if ( null === $status ) {
				return new ReturnView( CustomerStatus::Processing, false, null );
			}
			return new ReturnView( $status, $stored, self::last_confirmed( $order ) );
		}
		set_transient( $throttle_key, 'pending', self::THROTTLE_SECONDS );
		try {
			$view = CoreFactory::core()->returnHandler()->view( (string) $order->get_id() );
		} catch ( \Throwable $e ) {
			// A store error (the events table, the order) must not break the page: the payer is
			// told the status could not be checked, with no payment step; the webhook and the
			// reconcile apply it later.
			CoreFactory::logger()->log(
				'error',
				'Return page: applying the payment read-back failed',
				array(
					'orderId'   => (string) $order->get_id(),
					'exception' => $e::class,
				)
			);
			$view = new ReturnView( CustomerStatus::Processing, true, self::last_confirmed( $order ) );
		}
		if ( $view->readFailed ) {
			self::remember_read_failed( $order );
		}
		set_transient( $throttle_key, ( $view->readFailed ? self::STORED_PREFIX : '' ) . $view->status->value, self::THROTTLE_SECONDS );
		return $view;
	}

	/**
	 * The last confirmed state of the order's latest payment (display only), or null.
	 *
	 * @param \WC_Order $order Order.
	 */
	private static function last_confirmed( \WC_Order $order ): ?PaymentSnapshot {
		try {
			return CoreFactory::core()->lastConfirmedPayment( (string) $order->get_id() );
		} catch ( \Throwable $e ) {
			CoreFactory::logger()->log( 'warning', 'Return page: could not read the last confirmed payment state', array( 'exception' => $e::class ) );
			return null;
		}
	}

	/**
	 * Marks the order's last read as failed, for the admin panel (logged when it cannot).
	 *
	 * @param \WC_Order $order Order.
	 */
	private static function remember_read_failed( \WC_Order $order ): void {
		try {
			$fresh = wc_get_order( $order->get_id() );
			OrderRepository::remember_read_failed( $fresh instanceof \WC_Order ? $fresh : $order, time() );
		} catch ( \Throwable $e ) {
			CoreFactory::logger()->log( 'warning', 'Return page: could not remember the failed payment read', array( 'exception' => $e::class ) );
		}
	}

	/**
	 * Replaces the generic "order received" line with the Liddie status: the sentence, for a
	 * partly paid order the received and remaining amounts, and a button-styled link whenever
	 * the payer can act (pay, return to the payment page, or return to the checkout after a
	 * below-minimum refusal). Only spans and a link: WooCommerce prints it inside a paragraph
	 * (classic template and the Order Confirmation block alike).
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
		$refusal = self::$refusals[ $order_id ] ?? null;
		if ( isset( self::$stored[ $order_id ] ) ) {
			// Liddie could not be read: the last stored status, said to be such, with the last
			// confirmed figures and never a payment step.
			$message = CustomerStatus::Processing === $status
				? self::processing_text( self::CHECKING, self::$reloading[ $order_id ] ?? self::should_refresh( self::CHECKING, self::refreshes_done( $order_id ) ) )
				: Messages::for_status( $status, false );
			return self::render( $message, self::$stored[ $order_id ], '', '', Messages::last_confirmed_payer() );
		}
		if ( CustomerStatus::Unknown === $status && null !== $refusal ) {
			return self::render( $refusal, array(), wc_get_checkout_url(), __( 'Return to checkout', 'liddie-for-woocommerce' ) );
		}
		if ( CustomerStatus::Underpaid === $status ) {
			return self::render( Messages::for_status( $status ), self::$received[ $order_id ] ?? array(), '', '' );
		}
		if ( CustomerStatus::Processing !== $status ) {
			// The sentence promises a new payment only when the link is shown.
			return self::render( Messages::for_status( $status, '' !== $pay_url ), array(), $pay_url, __( 'Pay for this order', 'liddie-for-woocommerce' ) );
		}
		$stage  = self::$stages[ $order_id ] ?? self::CHECKING;
		$action = in_array( $stage, array( self::AWAITING, self::PARTIAL ), true ) ? $pay_url : '';
		$label  = __( 'Return to the payment page', 'liddie-for-woocommerce' );
		if ( self::PARTIAL === $stage ) {
			return self::render( Messages::for_status( CustomerStatus::PartiallyPaid, '' !== $action ), self::$remaining[ $order_id ] ?? array(), $action, $label );
		}
		return self::render( self::processing_text( $stage, self::$reloading[ $order_id ] ?? self::should_refresh( $stage, self::refreshes_done( $order_id ) ), '' !== $action ), array(), $action, $label );
	}

	/**
	 * The status markup: the sentence, the figures as label and value pairs, and the action as
	 * a button-styled link (none when the URL is empty). Escaped here; every amount keeps its
	 * coin next to it.
	 *
	 * @param string                            $message Sentence.
	 * @param list<array{0: string, 1: string}> $figures Label and value pairs.
	 * @param string                            $url     Action URL, '' for none.
	 * @param string                            $label   Action label.
	 * @param string                            $notice  Sentence shown above the message ('' for none).
	 */
	public static function render( string $message, array $figures, string $url, string $label, string $notice = '' ): string {
		$html = '<span class="liddie-return">';
		if ( '' !== $notice ) {
			$html .= '<span class="liddie-return__notice">' . esc_html( $notice ) . '</span>';
		}
		$html .= '<span class="liddie-return__message">' . esc_html( Messages::keep_figures_together( $message ) ) . '</span>';
		if ( array() !== $figures ) {
			$html .= '<span class="liddie-return__amounts">';
			foreach ( $figures as [ $name, $value ] ) {
				$html .= '<span class="liddie-return__label">' . esc_html( $name ) . '</span><span class="liddie-return__value">' . esc_html( Messages::keep_figures_together( $value ) ) . '</span>';
			}
			$html .= '</span>';
		}
		if ( '' !== $url ) {
			$html .= '<span class="liddie-return__actions"><a class="button wp-element-button liddie-return__pay" href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a></span>';
		}
		return $html . '</span>';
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
		return self::heading_of( $order_id ) ?? $title;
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
		return self::heading_of( $order_id ) ?? $title;
	}

	/**
	 * The heading of an order read in this request, or null to keep WooCommerce's. An order
	 * Liddie refused as below the minimum is headed "Amount below the minimum"
	 * (Terms::STATUS_BELOW_MINIMUM) above the below-minimum sentence: neither "Payment not
	 * found" nor "Awaiting payment", which would contradict it.
	 *
	 * @param int $order_id Order id.
	 */
	private static function heading_of( int $order_id ): ?string {
		$status = self::$statuses[ $order_id ] ?? null;
		if ( null === $status ) {
			return null;
		}
		if ( CustomerStatus::Unknown === $status && isset( self::$refusals[ $order_id ] ) ) {
			return Messages::below_minimum_heading();
		}
		return self::title_for( $status, self::$stages[ $order_id ] ?? self::CHECKING );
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
		$due      = Decimal::subtract( $invoiced, $received );
		if ( null === $due || ! Decimal::isPositive( $due ) || 1 !== preg_match( '/^[A-Z0-9_]{2,20}$/D', $unit ) ) {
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
	 * The partial_figures() of remaining_text(), or no figures when those are not usable.
	 *
	 * @param array{received: string, invoiced: string, due: string, unit: string}|null $remaining Amounts.
	 * @return list<array{0: string, 1: string}>
	 */
	private static function partial_figures_or_empty( ?array $remaining ): array {
		return null === $remaining ? array() : self::partial_figures( $remaining );
	}

	/**
	 * The figures of a partly paid order, from the last Liddie read: what was received and what
	 * remains to be sent, each with its coin symbol.
	 *
	 * @param array{received: string, invoiced: string, due: string, unit: string} $remaining Amounts.
	 * @return list<array{0: string, 1: string}>
	 */
	public static function partial_figures( array $remaining ): array {
		$symbol = Terms::symbol( $remaining['unit'] );
		return array(
			array( Messages::received_label(), $remaining['received'] . ' ' . $symbol ),
			array( Messages::remaining_label(), $remaining['due'] . ' ' . $symbol ),
		);
	}

	/**
	 * What the payer reads while the order is not paid yet.
	 *
	 * @param string $stage           AWAITING, PARTIAL, CONFIRMING or CHECKING.
	 * @param bool   $refreshing      Whether the page will reload itself.
	 * @param bool   $payment_offered Whether the page shows the link to the payment page (the
	 *                                awaiting and partial sentences promise it only then).
	 */
	public static function processing_text( string $stage, bool $refreshing, bool $payment_offered = true ): string {
		return match ( $stage ) {
			self::AWAITING => Messages::for_status( CustomerStatus::AwaitingPayment, $payment_offered ),
			self::PARTIAL => Messages::for_status( CustomerStatus::PartiallyPaid, $payment_offered ),
			self::CONFIRMING => $refreshing
				? Messages::for_status( CustomerStatus::Processing )
				: __( 'Your payment is being confirmed on the network. This can take a while; you will receive an email when your order is confirmed.', 'liddie-for-woocommerce' ),
			default => $refreshing
				? __( 'We are checking your payment. This page will update in a moment.', 'liddie-for-woocommerce' )
				: __( 'We could not confirm your payment yet. You will receive an email when your order is confirmed.', 'liddie-for-woocommerce' ),
		};
	}

	/**
	 * Reloads the page, without JavaScript, while the payment is awaited (nothing arrived yet:
	 * the payer may have just sent it), confirming or still being read, at most MAX_REFRESHES
	 * times (about ten minutes). Each reload goes through the same throttled read-back
	 * (THROTTLE_SECONDS), so an open tab costs at most MAX_REFRESHES reads of the merchant's API
	 * budget. Reloading while awaiting payment is deliberate: it reverses the 0.2.0 choice of
	 * sparing that budget, because the awaiting sentence promises the page updates when the
	 * payment arrives. A partly paid order is not reloaded: the payer has to send the rest first.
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
