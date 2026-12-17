<?php

declare(strict_types=1);

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped, WordPress.WP.AlternativeFunctions -- Platform-neutral Liddie library: exception texts are never rendered as HTML, and the WordPress plugin injects a wp_safe_remote_request() transport, so the cURL fallback is unused.

namespace LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain;

enum Environment: string
{
    case Sandbox = 'sandbox';
    case Production = 'production';

    public function keyPrefix(): string
    {
        return match ($this) {
            self::Sandbox => 'lid_test_',
            self::Production => 'lid_live_',
        };
    }

    public function other(): self
    {
        return $this === self::Sandbox ? self::Production : self::Sandbox;
    }
}
