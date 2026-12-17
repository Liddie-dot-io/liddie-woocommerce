<?php
/**
 * WP-CLI commands.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Cli;

use Liddie\WooCommerce\CoreFactory;
use Liddie\WooCommerce\I18n\Messages;
use Liddie\WooCommerce\Reconcile\Scheduler;
use Liddie\WooCommerce\Settings\GatewayOptions;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain\Environment;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\ReconcileReport;

defined( 'ABSPATH' ) || exit;

/**
 * Operate the Liddie payment method from the command line.
 */
final class Command {

	/**
	 * Read back the payments of Liddie orders still awaiting payment, once (the scheduled job).
	 * Exits with status 1 when a payment could not be read or the run stopped early, so a cron
	 * or monitoring wrapper notices.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : text or json.
	 * ---
	 * default: text
	 * options:
	 *   - text
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp liddie reconcile
	 *     wp liddie reconcile --format=json
	 *
	 * @param list<string>          $args       Positional arguments.
	 * @param array<string, string> $assoc_args Named arguments.
	 */
	public function reconcile( array $args, array $assoc_args ): void {
		unset( $args );
		$report   = Scheduler::run();
		$settling = CoreFactory::orders()->count_settling();
		if ( 'json' === ( $assoc_args['format'] ?? 'text' ) ) {
			\WP_CLI::line(
				(string) wp_json_encode(
					array(
						'checked'  => $report->ordersChecked,
						'paid'     => $report->ordersMarkedPaid,
						'held'     => $report->ordersHeld,
						'failures' => $report->failures,
						'stopped'  => $report->stoppedReason,
						'settling' => $settling,
					)
				)
			);
			self::exit_on_trouble( $report );
			return;
		}
		\WP_CLI::log(
			sprintf(
				'Checked %d order(s): %d marked as paid, %d held for review, %d failure(s)%s.',
				$report->ordersChecked,
				$report->ordersMarkedPaid,
				$report->ordersHeld,
				$report->failures,
				null === $report->stoppedReason ? '' : '; stopped early: ' . $report->stoppedReason
			)
		);
		if ( $settling > 0 ) {
			\WP_CLI::log( sprintf( '%d order(s) have a payment still settling at Liddie; the next run checks them again.', $settling ) );
		}
		if ( 'edge_challenge' === $report->stoppedReason ) {
			\WP_CLI::warning( 'The network protection in front of Liddie challenged the request; try again in a few minutes.' );
		}
		self::exit_on_trouble( $report );
	}

	/**
	 * Whether a reconcile run needs attention: a payment could not be read, or the run stopped
	 * before checking every order.
	 *
	 * @param ReconcileReport $report Outcome of one run.
	 */
	public static function failed( ReconcileReport $report ): bool {
		return $report->failures > 0 || null !== $report->stoppedReason;
	}

	/**
	 * Ends the command with status 1 when the run needs attention.
	 *
	 * @param ReconcileReport $report Outcome of one run.
	 */
	private static function exit_on_trouble( ReconcileReport $report ): void {
		if ( self::failed( $report ) ) {
			\WP_CLI::halt( 1 );
		}
	}

	/**
	 * Check the stored API key against Liddie. Prints no key or secret.
	 *
	 * ## EXAMPLES
	 *
	 *     wp liddie test-connection
	 *
	 * @subcommand test-connection
	 *
	 * @param list<string>          $args       Positional arguments.
	 * @param array<string, string> $assoc_args Named arguments.
	 */
	public function test_connection( array $args, array $assoc_args ): void {
		unset( $args, $assoc_args );
		$environment = Environment::tryFrom( GatewayOptions::get( 'environment', 'sandbox' ) ) ?? Environment::Sandbox;
		$credentials = GatewayOptions::credentials();
		$report      = CoreFactory::core()->connectionTester()->test( $environment, $credentials['api_key'], $credentials['webhook_secret'] );
		$line        = $report->status->value . ': ' . Messages::for_connection( $report->status, $environment );
		if ( $report->ok() ) {
			\WP_CLI::success( $line );
			\WP_CLI::log( Messages::for_secret_state( $report->webhookSecret ) );
			return;
		}
		\WP_CLI::error( $line );
	}
}
