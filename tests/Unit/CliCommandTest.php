<?php
/**
 * The exit status of wp liddie reconcile.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Tests\Unit;

use Liddie\WooCommerce\Cli\Command;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\ReconcileReport;
use PHPUnit\Framework\TestCase;

final class CliCommandTest extends TestCase {

	public function test_a_clean_run_succeeds(): void {
		self::assertFalse( Command::failed( new ReconcileReport( 3, 1, 0, 0 ) ) );
	}

	public function test_a_payment_that_could_not_be_read_fails_the_run(): void {
		self::assertTrue( Command::failed( new ReconcileReport( 3, 1, 0, 1 ) ) );
	}

	public function test_a_run_that_stopped_early_fails(): void {
		self::assertTrue( Command::failed( new ReconcileReport( 0, 0, 0, 0, 'rate_limited' ) ) );
		self::assertTrue( Command::failed( new ReconcileReport( 0, 0, 0, 0, 'not_configured' ) ) );
	}
}
