<?php

declare(strict_types=1);

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped, WordPress.WP.AlternativeFunctions -- Platform-neutral Liddie library: exception texts are never rendered as HTML, and the WordPress plugin injects a wp_safe_remote_request() transport, so the cURL fallback is unused.

namespace LiddieWooCommerce\Vendor\Liddie\PluginCore\Service;

use LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain\Decision;

final class ApplyResult
{
    public function __construct(
        public readonly Decision $decision,
        /** True when this call moved the order to Paid. */
        public readonly bool $markedPaid,
        /** True when this call moved the order to OnHold. */
        public readonly bool $heldForReview,
    ) {
    }
}
