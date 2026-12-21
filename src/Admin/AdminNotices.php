<?php
/**
 * Admin notices for configuration problems found at checkout.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Admin;

use Liddie\WooCommerce\I18n\Messages;
use Liddie\WooCommerce\Plugin;
use Liddie\WooCommerce\Settings\OptionSettingsStore;
use Liddie\WooCommerce\Store\OrderRepository;

defined( 'ABSPATH' ) || exit;

/**
 * When Liddie refuses payments because the account's display currency is not the store
 * currency, every checkout fails the same way and the payer only sees "not available".
 * The merchant gets one clear notice on the WooCommerce screens for a day (or until the
 * next successful payment start).
 */
final class AdminNotices {

	public const CURRENCY_CONFLICT = 'liddie_wc_display_currency_conflict';

	/** Cached count of Liddie orders carrying the review flag. */
	public const REVIEW_COUNT = 'liddie_wc_review_count';

	/**
	 * Registers the hook.
	 */
	public static function register(): void {
		add_action( 'admin_notices', array( self::class, 'render' ) );
		add_filter( 'woocommerce_order_list_table_prepare_items_query_args', array( self::class, 'filter_review_orders_hpos' ) );
		add_action( 'pre_get_posts', array( self::class, 'filter_review_orders_posts' ) );
	}

	/** Query argument of the order list filtered to Liddie orders needing review. */
	public const REVIEW_FILTER = 'liddie_review';

	/**
	 * The order list (HPOS or posts storage) filtered to Liddie orders needing review.
	 */
	public static function review_list_url(): string {
		$hpos = class_exists( \Automattic\WooCommerce\Utilities\OrderUtil::class ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		$base = $hpos ? admin_url( 'admin.php?page=wc-orders' ) : admin_url( 'edit.php?post_type=shop_order' );
		return add_query_arg( self::REVIEW_FILTER, '1', $base );
	}

	/**
	 * Whether the current admin request asks for the review filter.
	 */
	private static function review_filter_requested(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A read-only list filter; it changes nothing.
		return is_admin() && isset( $_GET[ self::REVIEW_FILTER ] ) && '1' === $_GET[ self::REVIEW_FILTER ] && current_user_can( 'edit_shop_orders' );
	}

	/**
	 * HPOS order list: only orders carrying the review flag when the filter is asked for.
	 *
	 * @param mixed $args Query arguments.
	 * @return mixed
	 */
	public static function filter_review_orders_hpos( $args ) {
		if ( ! is_array( $args ) || ! self::review_filter_requested() ) {
			return $args;
		}
		$meta_query         = is_array( $args['meta_query'] ?? null ) ? $args['meta_query'] : array();
		$meta_query[]       = array(
			'key'   => OrderRepository::META_NEEDS_REVIEW,
			'value' => 'yes',
		);
		$args['meta_query'] = $meta_query; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Only when the merchant opens the review list.
		return $args;
	}

	/**
	 * Posts-storage order list: the same filter.
	 *
	 * @param mixed $query The main query.
	 */
	public static function filter_review_orders_posts( $query ): void {
		if ( ! $query instanceof \WP_Query || ! $query->is_main_query() || 'shop_order' !== $query->get( 'post_type' ) || ! self::review_filter_requested() ) {
			return;
		}
		$meta_query   = $query->get( 'meta_query' );
		$meta_query   = is_array( $meta_query ) ? $meta_query : array();
		$meta_query[] = array(
			'key'   => OrderRepository::META_NEEDS_REVIEW,
			'value' => 'yes',
		);
		$query->set( 'meta_query', $meta_query );
	}

	/**
	 * Whether the standing review alert belongs on this admin screen: the dashboard and the
	 * WooCommerce screens, where a shop manager acts on orders (not every admin page).
	 *
	 * @param string $screen_id Current screen id.
	 */
	public static function is_review_screen( string $screen_id ): bool {
		return 'dashboard' === $screen_id
			|| str_starts_with( $screen_id, 'woocommerce_page_' )
			|| in_array( $screen_id, array( 'shop_order', 'edit-shop_order', 'woocommerce_page_wc-orders' ), true );
	}

	/**
	 * Records the conflict.
	 *
	 * @param string $store_currency Currency of the refused order.
	 */
	public static function flag_display_currency_conflict( string $store_currency ): void {
		if ( 1 === preg_match( '/^[A-Z]{3}$/D', $store_currency ) ) {
			set_transient( self::CURRENCY_CONFLICT, $store_currency, DAY_IN_SECONDS );
		}
	}

	/**
	 * Forgets the cached review count (after a flag is set or cleared).
	 */
	public static function forget_review_count(): void {
		delete_transient( self::REVIEW_COUNT );
	}

	/**
	 * The standing alert: Liddie orders flagged for review (underpaid, mismatched, money
	 * settled on a cancelled order, a payment under an old store id) stay listed on the
	 * dashboard and the WooCommerce screens until a person clears the flag on each order. It
	 * cannot be dismissed on purpose: the flag on the order is what clears it.
	 */
	private static function render_review_notice(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( null !== $screen && ! self::is_review_screen( (string) $screen->id ) ) {
			return;
		}
		$cached = get_transient( self::REVIEW_COUNT );
		if ( is_numeric( $cached ) ) {
			$count = (int) $cached;
		} else {
			$found = wc_get_orders(
				array(
					'payment_method' => Plugin::GATEWAY_ID,
					'limit'          => 1,
					'paginate'       => true,
					'return'         => 'ids',
					'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Exact match on one key, one row, the total is counted; cached for five minutes.
						array(
							'key'   => OrderRepository::META_NEEDS_REVIEW,
							'value' => 'yes',
						),
					),
				)
			);
			$count = is_object( $found ) && isset( $found->total ) && is_numeric( $found->total ) ? (int) $found->total : 0;
			set_transient( self::REVIEW_COUNT, (string) $count, 5 * MINUTE_IN_SECONDS );
		}
		if ( $count < 1 ) {
			return;
		}
		echo '<div class="notice notice-warning"><p><strong>' . esc_html( Messages::review_notice() ) . '</strong> '
			. esc_html(
				sprintf(
					/* translators: %d: number of orders */
					_n( '%d order has a Liddie payment that was not applied automatically. Open the order, read the Liddie notes, then use "Mark the Liddie review as done".', '%d orders have a Liddie payment that was not applied automatically. Open each order, read the Liddie notes, then use "Mark the Liddie review as done".', $count, 'liddie-for-woocommerce' ),
					$count
				)
			)
			. ' <a href="' . esc_url( self::review_list_url() ) . '">' . esc_html( _n( 'Show the order', 'Show these orders', $count, 'liddie-for-woocommerce' ) ) . '</a></p></div>';
	}

	/**
	 * Clears the conflict after a payment started successfully.
	 */
	public static function clear_display_currency_conflict(): void {
		delete_transient( self::CURRENCY_CONFLICT );
	}

	/**
	 * Tells shop managers that the stored settings were refused and the method is hidden.
	 */
	private static function render_unusable_notice(): void {
		$field = OptionSettingsStore::unusable_field();
		if ( null === $field ) {
			return;
		}
		$url = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=' . Plugin::GATEWAY_ID );
		echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Liddie crypto payments are hidden at checkout.', 'liddie-for-woocommerce' ) . '</strong> '
			. esc_html(
				sprintf(
					/* translators: %s: internal name of the refused setting, for example storeId */
					__( 'A stored Liddie setting (%s) is not valid. Open the Liddie settings, check the values and save them again.', 'liddie-for-woocommerce' ),
					$field
				)
			)
			. ' <a href="' . esc_url( $url ) . '">' . esc_html__( 'Liddie settings', 'liddie-for-woocommerce' ) . '</a></p></div>';
	}

	/**
	 * Shows the notice to shop managers.
	 */
	public static function render(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		self::render_review_notice();
		self::render_unusable_notice();
		$currency = get_transient( self::CURRENCY_CONFLICT );
		if ( ! is_string( $currency ) || '' === $currency ) {
			return;
		}
		$url = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=' . Plugin::GATEWAY_ID );
		echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Liddie crypto payments are failing.', 'liddie-for-woocommerce' ) . '</strong> '
			. esc_html(
				sprintf(
					/* translators: %s: store currency, for example USD */
					__( 'Liddie refused new payments because the display currency of your Liddie account is not %s, the store currency. Change the display currency in the Liddie dashboard (Settings), then place a test order.', 'liddie-for-woocommerce' ),
					$currency
				)
			)
			. ' <a href="' . esc_url( $url ) . '">' . esc_html__( 'Liddie settings', 'liddie-for-woocommerce' ) . '</a></p></div>';
	}
}
