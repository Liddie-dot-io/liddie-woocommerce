<?php

declare(strict_types=1);

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped, WordPress.WP.AlternativeFunctions -- Platform-neutral Liddie library: exception texts are never rendered as HTML, and the WordPress plugin injects a wp_safe_remote_request() transport, so the cURL fallback is unused.

namespace LiddieWooCommerce\Vendor\Liddie\PluginCore\Port;

/**
 * The platform log sink (WooCommerce WC_Logger, PrestaShop PrestaShopLogger, ...).
 *
 * The core always hands the adapter's logger to RedactingLogger first, so an adapter
 * implementation only has to write the line; it must not add request bodies or headers.
 */
interface Logger
{
    /**
     * @param 'debug'|'info'|'warning'|'error'|'critical' $level
     * @param array<string, scalar|null> $context
     */
    public function log(string $level, string $message, array $context = []): void;
}
