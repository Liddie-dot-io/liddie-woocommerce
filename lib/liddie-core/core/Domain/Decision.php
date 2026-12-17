<?php

declare(strict_types=1);

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped, WordPress.WP.AlternativeFunctions -- Platform-neutral Liddie library: exception texts are never rendered as HTML, and the WordPress plugin injects a wp_safe_remote_request() transport, so the cURL fallback is unused.

namespace LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain;

/**
 * An outcome plus the merchant-facing reason (no secrets, no internal errors).
 */
final class Decision
{
    public function __construct(
        public readonly Outcome $outcome,
        public readonly string $reason = '',
    ) {
    }
}
