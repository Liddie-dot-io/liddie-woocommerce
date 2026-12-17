<?php
/**
 * Uninstall: removes the plugin's settings, credentials, tables, cached minimums and schedule.
 * Order data (notes, Liddie payment ids on orders) stays: it is the merchant's record. The
 * store id stays too, so the payments of those orders are still recognised after a reinstall.
 * Per-order transients (the return-page throttle and refresh counter) are not enumerated: they
 * expire on their own within minutes.
 *
 * @package LiddieForWooCommerce
 */

declare(strict_types=1);

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/lib/liddie-core/autoload.php';
require_once __DIR__ . '/src/Checkout/Currencies.php';
require_once __DIR__ . '/src/Checkout/TransientCache.php';
require_once __DIR__ . '/src/Checkout/Minimums.php';
require_once __DIR__ . '/src/I18n/Messages.php';
require_once __DIR__ . '/src/Log/WcLogger.php';
require_once __DIR__ . '/src/CoreFactory.php';
require_once __DIR__ . '/src/Http/WpTransport.php';
require_once __DIR__ . '/src/Settings/GatewayOptions.php';
require_once __DIR__ . '/src/Settings/OptionSettingsStore.php';
require_once __DIR__ . '/src/Admin/AdminNotices.php';
require_once __DIR__ . '/src/Store/Db.php';
require_once __DIR__ . '/src/Store/Schema.php';

// Named transients first, through the transient API, so a persistent object cache is cleared
// too. The minimum keys are derived from the environment and store id, so before delete_all().
\Liddie\WooCommerce\Checkout\Minimums::forget_all();
delete_transient( \Liddie\WooCommerce\Admin\AdminNotices::REVIEW_COUNT );
delete_transient( \Liddie\WooCommerce\Admin\AdminNotices::CURRENCY_CONFLICT );
delete_transient( \Liddie\WooCommerce\Settings\OptionSettingsStore::UNUSABLE );

\Liddie\WooCommerce\Settings\GatewayOptions::delete_all();
\Liddie\WooCommerce\Store\Schema::drop();

if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( 'liddie_wc_reconcile', array(), 'liddie-for-woocommerce' );
}

// One-time cleanup of the plugin's own cached minimums and notices.
$liddie_wc_db = \Liddie\WooCommerce\Store\Db::wpdb();
\Liddie\WooCommerce\Store\Db::affected(
	$liddie_wc_db->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time cleanup at uninstall.
		(string) $liddie_wc_db->prepare(
			'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s',
			$liddie_wc_db->options,
			$liddie_wc_db->esc_like( '_transient_liddie_wc_' ) . '%',
			$liddie_wc_db->esc_like( '_transient_timeout_liddie_wc_' ) . '%'
		)
	)
);
