<?php

declare(strict_types=1);

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped, WordPress.WP.AlternativeFunctions -- Platform-neutral Liddie library: exception texts are never rendered as HTML, and the WordPress plugin injects a wp_safe_remote_request() transport, so the cURL fallback is unused.

namespace LiddieWooCommerce\Vendor\Liddie\PluginCore\Service;

final class ReconcileReport
{
    public function __construct(
        public readonly int $ordersChecked,
        public readonly int $ordersMarkedPaid,
        public readonly int $ordersHeld,
        public readonly int $failures,
        /** Set when the run stopped early (rate limited, edge challenge, not configured). */
        public readonly ?string $stoppedReason = null,
    ) {
    }
}
