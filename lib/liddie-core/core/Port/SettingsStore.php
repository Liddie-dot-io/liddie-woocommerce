<?php

declare(strict_types=1);

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped, WordPress.WP.AlternativeFunctions -- Platform-neutral Liddie library: exception texts are never rendered as HTML, and the WordPress plugin injects a wp_safe_remote_request() transport, so the cURL fallback is unused.

namespace LiddieWooCommerce\Vendor\Liddie\PluginCore\Port;

use LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain\Settings;

/**
 * Server-side settings storage. The API key and webhook secret are read here and
 * nowhere else; they are never rendered into a page or sent to the browser.
 */
interface SettingsStore
{
    /** Current settings, or null while the plugin is not configured. */
    public function load(): ?Settings;

    /** Persist validated settings (the output of SettingsValidator). */
    public function save(Settings $settings): void;
}
