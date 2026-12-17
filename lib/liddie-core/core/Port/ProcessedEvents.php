<?php

declare(strict_types=1);

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped, WordPress.WP.AlternativeFunctions -- Platform-neutral Liddie library: exception texts are never rendered as HTML, and the WordPress plugin injects a wp_safe_remote_request() transport, so the cURL fallback is unused.

namespace LiddieWooCommerce\Vendor\Liddie\PluginCore\Port;

/**
 * A small durable set of keys, used to write each merchant note once even when a
 * webhook is retried or the reconcile sees the same state again. It guards notes only:
 * money state is guarded by OrderStore's compare-and-set, never by this set.
 *
 * Implementations: a table with a UNIQUE key (INSERT IGNORE) or the order's own meta.
 * Keys are at most 200 printable ASCII characters.
 */
interface ProcessedEvents
{
    /**
     * Record the key.
     *
     * @return bool true if the key was new, false if it was already recorded.
     */
    public function remember(string $key): bool;

    /** Remove a key recorded by remember() whose note could not be written, so a retry writes it. */
    public function forget(string $key): void;
}
