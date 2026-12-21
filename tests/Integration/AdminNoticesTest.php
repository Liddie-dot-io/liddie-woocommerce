<?php
/**
 * The standing review alert.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Tests\Integration;

use Liddie\WooCommerce\Admin\AdminNotices;
use Liddie\WooCommerce\Store\OrderRepository;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\I18n\Terms;

final class AdminNoticesTest extends IntegrationCase {

	protected function tearDown(): void {
		try {
			unset( $_GET['liddie_review'] );
			wp_set_current_user( 0 );
			delete_transient( 'liddie_wc_review_count' );
		} finally {
			parent::tearDown(); // Always deletes the test's orders.
		}
	}

	private static function rendered(): string {
		AdminNotices::forget_review_count();
		ob_start();
		AdminNotices::render();
		return (string) ob_get_clean();
	}

	private static function count_in( string $html ): int {
		return 1 === preg_match( '/(\d+) orders? (?:has|have) a Liddie payment/', $html, $m ) ? (int) $m[1] : 0;
	}

	public function test_the_alert_counts_every_flagged_order_and_links_to_them(): void {
		wp_set_current_user( 1 );
		$before = self::count_in( self::rendered() );
		foreach ( array( 1, 2, 3 ) as $unused ) {
			( new OrderRepository() )->holdForReview( (string) $this->order()->get_id() );
		}

		$html = self::rendered();

		self::assertSame( $before + 3, self::count_in( $html ) );
		self::assertStringContainsString( AdminNotices::REVIEW_FILTER . '=1', $html );
		self::assertStringContainsString( '<strong>' . esc_html( Terms::REVIEW_NOTICE ) . '</strong>', $html, 'the banner says the term table sentence' );
		self::assertStringNotContainsString( 'need review', $html );
	}

	public function test_the_review_link_filters_the_order_list_for_shop_managers_only(): void {
		$_GET[ AdminNotices::REVIEW_FILTER ] = '1';
		self::assertSame( array( 'status' => 'any' ), AdminNotices::filter_review_orders_hpos( array( 'status' => 'any' ) ), 'no capability, no filter' );

		wp_set_current_user( 1 );
		require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
		require_once ABSPATH . 'wp-admin/includes/screen.php';
		$GLOBALS['current_screen'] = \WP_Screen::get( 'woocommerce_page_wc-orders' ); // An admin request.
		$args                      = AdminNotices::filter_review_orders_hpos( array( 'status' => 'any' ) );
		unset( $GLOBALS['current_screen'] );

		self::assertStringContainsString( '"meta_query":[{"key":"' . OrderRepository::META_NEEDS_REVIEW . '","value":"yes"}]', (string) wp_json_encode( $args ) );
	}

	public function test_the_alert_count_is_not_capped_at_one_hundred(): void {
		wp_set_current_user( 1 );
		$before = self::count_in( self::rendered() );
		$needed = max( 1, 101 - $before );
		for ( $i = 0; $i < $needed; $i++ ) {
			$order = $this->order();
			$order->update_meta_data( OrderRepository::META_NEEDS_REVIEW, 'yes' );
			$order->save_meta_data();
		}

		self::assertSame( $before + $needed, self::count_in( self::rendered() ) );
	}

	public function test_the_alert_is_limited_to_the_dashboard_and_woocommerce_screens(): void {
		self::assertTrue( AdminNotices::is_review_screen( 'dashboard' ) );
		self::assertTrue( AdminNotices::is_review_screen( 'woocommerce_page_wc-orders' ) );
		self::assertTrue( AdminNotices::is_review_screen( 'woocommerce_page_wc-settings' ) );
		self::assertFalse( AdminNotices::is_review_screen( 'plugins' ) );
		self::assertFalse( AdminNotices::is_review_screen( 'edit-post' ) );
	}
}
