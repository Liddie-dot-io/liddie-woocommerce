<?php

declare(strict_types=1);

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped, WordPress.WP.AlternativeFunctions -- Platform-neutral Liddie library: exception texts are never rendered as HTML, and the WordPress plugin injects a wp_safe_remote_request() transport, so the cURL fallback is unused.

namespace LiddieWooCommerce\Vendor\Liddie\PluginCore\Port;

/**
 * A small key-value cache of the platform (WordPress transients, PrestaShop/OpenCart
 * cache, FOSSBilling cache). Values are short strings the core wrote itself.
 *
 * The core treats the cache as untrusted: it stores its own timestamp with every value
 * and re-validates what it reads, so a backend that ignores the TTL, returns a stale or
 * foreign value or loses everything only costs one more request.
 */
interface Cache
{
    public function get(string $key): ?string;

    /** @param int $ttlSeconds Positive lifetime; a backend may keep the value longer or drop it earlier. */
    public function set(string $key, string $value, int $ttlSeconds): void;

    public function delete(string $key): void;
}
