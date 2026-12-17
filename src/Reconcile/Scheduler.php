<?php
/**
 * The scheduled reconcile.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

namespace Liddie\WooCommerce\Reconcile;

use Liddie\WooCommerce\Checkout\Minimums;
use Liddie\WooCommerce\CoreFactory;
use Liddie\WooCommerce\Settings\GatewayOptions;
use Liddie\WooCommerce\Store\ProcessedEventsTable;
use LiddieWooCommerce\Vendor\Liddie\PluginCore\Service\ReconcileReport;

defined( 'ABSPATH' ) || exit;

/**
 * Every ten minutes (Action Scheduler, shipped with WooCommerce) the payments of Liddie
 * orders still awaiting payment are read back through the same path as the return page,
 * so a lost webhook never strands a paid order. Small batches; a run stops at the first
 * rate limit or edge challenge.
 */
final class Scheduler {

	public const HOOK     = 'liddie_wc_reconcile';
	public const GROUP    = 'liddie-for-woocommerce';
	public const INTERVAL = 600;

	/**
	 * Registers the action and makes sure it is scheduled.
	 */
	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'run_scheduled' ) );
		add_action( 'action_scheduler_init', array( self::class, 'schedule' ) );
	}

	/**
	 * Schedules the recurring action once.
	 */
	public static function schedule(): void {
		if ( ! function_exists( 'as_has_scheduled_action' ) || ! function_exists( 'as_schedule_recurring_action' ) ) {
			return;
		}
		if ( ! as_has_scheduled_action( self::HOOK, array(), self::GROUP ) ) {
			as_schedule_recurring_action( time() + self::INTERVAL, self::INTERVAL, self::HOOK, array(), self::GROUP, true );
		}
	}

	/**
	 * Removes the schedule (deactivation and uninstall).
	 */
	public static function unschedule(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK, array(), self::GROUP );
		}
	}

	/**
	 * Action Scheduler callback.
	 */
	public static function run_scheduled(): void {
		self::run();
		// Keeps the checkout's minimum cache warm, so a render never waits for Liddie.
		$accepted = GatewayOptions::currencies();
		if ( array() !== $accepted ) {
			Minimums::refresh( $accepted );
		}
		ProcessedEventsTable::prune();
	}

	/**
	 * One reconcile pass.
	 */
	public static function run(): ReconcileReport {
		$report = CoreFactory::core()->reconciler()->run();
		if ( null !== $report->stoppedReason && 'not_configured' !== $report->stoppedReason ) {
			CoreFactory::logger()->log(
				'warning',
				'Reconcile stopped early; it runs again at the next interval',
				array(
					'reason'  => $report->stoppedReason,
					'checked' => $report->ordersChecked,
				)
			);
		}
		return $report;
	}
}
