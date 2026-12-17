<?php
/**
 * A refused stored configuration is reported, never swallowed.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Tests\Integration;

use Liddie\WooCommerce\Admin\AdminNotices;
use Liddie\WooCommerce\Settings\OptionSettingsStore;

final class SettingsRefusalTest extends IntegrationCase {

	/**
	 * Log lines captured from the WooCommerce logger.
	 *
	 * @var list<array{level: string, message: string, context: array<string, mixed>}>
	 */
	private array $lines = array();

	protected function setUp(): void {
		parent::setUp();
		delete_transient( OptionSettingsStore::UNUSABLE );
		add_filter( 'woocommerce_logger_log_message', array( $this, 'capture' ), 10, 3 );
	}

	protected function tearDown(): void {
		try {
			remove_filter( 'woocommerce_logger_log_message', array( $this, 'capture' ), 10 );
			delete_transient( OptionSettingsStore::UNUSABLE );
			wp_set_current_user( 0 );
		} finally {
			parent::tearDown();
		}
	}

	/**
	 * Records one log line.
	 *
	 * @param string               $message Message.
	 * @param string               $level   Level.
	 * @param array<string, mixed> $context Context.
	 */
	public function capture( string $message, string $level, array $context ): string {
		if ( str_contains( $message, 'stored Liddie settings were refused' ) ) {
			$this->lines[] = array(
				'level'   => $level,
				'message' => $message,
				'context' => $context,
			);
		}
		return $message;
	}

	public function test_a_refusal_is_logged_once_with_the_field_name_only(): void {
		$refusal = new \InvalidArgumentException( 'storeId must be 8-64 characters of a-z, 0-9 and -' );

		OptionSettingsStore::report_unusable( $refusal );
		$after_first = count( $this->lines ); // One entry per active log handler.
		OptionSettingsStore::report_unusable( $refusal );

		self::assertGreaterThan( 0, $after_first );
		self::assertCount( $after_first, $this->lines, 'the second refusal inside the period is not logged again' );
		self::assertSame( 'error', $this->lines[0]['level'] );
		self::assertSame( 'storeId', $this->lines[0]['context']['field'] );
		self::assertSame( 'storeId', OptionSettingsStore::unusable_field() );
	}

	public function test_shop_managers_see_the_refusal_until_the_settings_are_saved(): void {
		wp_set_current_user( 1 );
		OptionSettingsStore::report_unusable( new \InvalidArgumentException( 'payCurrency must be an upper-case Liddie ticker' ) );

		ob_start();
		AdminNotices::render();
		$html = (string) ob_get_clean();
		self::assertStringContainsString( 'Liddie crypto payments are hidden at checkout.', $html );
		self::assertStringContainsString( '(payCurrency)', $html );

		$settings = ( new OptionSettingsStore() )->load();
		self::assertNotNull( $settings, 'the lab store is configured' );
		( new OptionSettingsStore() )->save( $settings );

		self::assertNull( OptionSettingsStore::unusable_field() );
	}
}
