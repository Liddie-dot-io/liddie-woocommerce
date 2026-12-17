<?php

declare(strict_types=1);

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped, WordPress.WP.AlternativeFunctions -- Platform-neutral Liddie library: exception texts are never rendered as HTML, and the WordPress plugin injects a wp_safe_remote_request() transport, so the cURL fallback is unused.

namespace LiddieWooCommerce\Vendor\Liddie\PluginCore\Port;

interface Clock
{
    public function now(): \DateTimeImmutable;

    /** Block for a bounded back-off. Tests use a fake that only records the call. */
    public function sleep(int $milliseconds): void;
}
