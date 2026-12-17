<?php
/**
 * Capability and nonce guards of the admin entry points.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Tests\Integration;

use Liddie\WooCommerce\Admin\ConnectionTestAjax;
use Liddie\WooCommerce\Admin\OrderPanel;
use Liddie\WooCommerce\Gateway;
use Liddie\WooCommerce\Settings\GatewayOptions;
use Liddie\WooCommerce\Store\OrderRepository;

/** Thrown by the test wp_die handler so a request ends where WordPress would end it. */
final class AjaxDied extends \RuntimeException {}

final class AdminGuardsTest extends IntegrationCase {

	private int $subscriber = 0;

	/** @var list<string> URLs WordPress was asked to fetch. */
	private array $outbound = array();

	protected function setUp(): void {
		parent::setUp();
		$this->subscriber = (int) wp_insert_user(
			array(
				'user_login' => 'liddie-itest-sub-' . wp_generate_password( 8, false ),
				'user_pass'  => wp_generate_password( 24 ),
				'role'       => 'subscriber',
			)
		);
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', array( self::class, 'die_handler' ) );
		add_filter( 'pre_http_request', array( $this, 'record_outbound' ), 10, 3 );
	}

	protected function tearDown(): void {
		try {
			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_filter( 'wp_die_ajax_handler', array( self::class, 'die_handler' ) );
			remove_filter( 'pre_http_request', array( $this, 'record_outbound' ), 10 );
			$_POST    = array();
			$_REQUEST = array();
			wp_set_current_user( 0 );
			require_once ABSPATH . 'wp-admin/includes/user.php';
			if ( $this->subscriber > 0 ) {
				wp_delete_user( $this->subscriber );
			}
		} finally {
			parent::tearDown();
		}
	}

	public static function die_handler(): callable {
		return static function ( mixed $message = '' ): never {
			throw new AjaxDied( is_scalar( $message ) ? (string) $message : '' );
		};
	}

	/**
	 * Records and blocks any real HTTP request.
	 *
	 * @param mixed  $pre  Short-circuit value.
	 * @param mixed  $args Request arguments.
	 * @param string $url  URL.
	 */
	public function record_outbound( mixed $pre, mixed $args, string $url ): \WP_Error {
		$this->outbound[] = $url;
		return new \WP_Error( 'blocked', 'blocked by the test' );
	}

	/**
	 * Runs the connection test handler and returns what it printed.
	 *
	 * @param array<string, string> $post Posted fields.
	 */
	private function ajax( array $post ): string {
		$_POST    = $post;
		$_REQUEST = $post;
		ob_start();
		try {
			ConnectionTestAjax::handle();
		} catch ( AjaxDied $died ) {
			return (string) ob_get_clean() . $died->getMessage();
		}
		return (string) ob_get_clean();
	}

	public function test_the_connection_test_refuses_a_missing_or_wrong_nonce_without_calling_out(): void {
		wp_set_current_user( 1 );
		self::assertSame( '-1', $this->ajax( array( 'environment' => 'sandbox' ) ) );
		self::assertSame( '-1', $this->ajax( array( 'nonce' => 'forged', 'environment' => 'sandbox' ) ) );
		self::assertSame( array(), $this->api->requests );
		self::assertSame( array(), $this->outbound );
	}

	public function test_the_connection_test_refuses_a_subscriber_with_a_valid_nonce(): void {
		wp_set_current_user( $this->subscriber );
		$out = $this->ajax( array( 'nonce' => wp_create_nonce( ConnectionTestAjax::ACTION ), 'environment' => 'sandbox' ) );

		self::assertStringContainsString( '"success":false', $out );
		self::assertStringContainsString( 'You are not allowed to change payment settings.', $out );
		self::assertSame( array(), $this->api->requests, 'no request reaches Liddie' );
		self::assertSame( array(), $this->outbound );
	}

	public function test_a_shop_manager_with_a_valid_nonce_reaches_the_connection_test(): void {
		wp_set_current_user( 1 );
		$out = $this->ajax( array( 'nonce' => wp_create_nonce( ConnectionTestAjax::ACTION ), 'environment' => 'sandbox' ) );

		self::assertStringContainsString( '"success":true', $out, 'the guards above are not refusing everyone' );
		self::assertNotSame( array(), $this->api->requests );
		self::assertSame( array(), $this->outbound );
	}

	public function test_a_subscriber_cannot_save_the_payment_settings(): void {
		wp_set_current_user( $this->subscriber );
		$before = GatewayOptions::all();
		$_POST  = array(
			'woocommerce_liddie_enabled'     => '',
			'woocommerce_liddie_environment' => 'production',
		);

		self::assertFalse( ( new Gateway() )->process_admin_options() );
		self::assertSame( $before, GatewayOptions::all() );
	}

	public function test_a_subscriber_cannot_clear_a_review_flag(): void {
		$order = $this->order();
		( new OrderRepository() )->holdForReview( (string) $order->get_id() );
		wp_set_current_user( $this->subscriber );

		OrderPanel::clear_review( self::fresh( $order ) );

		self::assertTrue( OrderRepository::needs_review( self::fresh( $order ) ) );
	}
}
