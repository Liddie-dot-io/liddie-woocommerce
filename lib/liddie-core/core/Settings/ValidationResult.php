<?php

declare(strict_types=1);

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped, WordPress.WP.AlternativeFunctions -- Platform-neutral Liddie library: exception texts are never rendered as HTML, and the WordPress plugin injects a wp_safe_remote_request() transport, so the cURL fallback is unused.

namespace LiddieWooCommerce\Vendor\Liddie\PluginCore\Settings;

use LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain\Settings;

final class ValidationResult
{
    /**
     * @param array<string, string> $errors field => merchant-facing English message (adapters may map the field to their own string)
     */
    public function __construct(
        public readonly ?Settings $settings,
        public readonly array $errors,
    ) {
    }

    public function isValid(): bool
    {
        return $this->settings !== null && $this->errors === [];
    }
}
