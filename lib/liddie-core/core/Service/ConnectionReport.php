<?php

declare(strict_types=1);

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped, WordPress.WP.AlternativeFunctions -- Platform-neutral Liddie library: exception texts are never rendered as HTML, and the WordPress plugin injects a wp_safe_remote_request() transport, so the cURL fallback is unused.

namespace LiddieWooCommerce\Vendor\Liddie\PluginCore\Service;

/**
 * Safe to show to the merchant in the admin: no key, no secret, no raw response.
 */
final class ConnectionReport
{
    public const SECRET_MISSING = 'missing';
    public const SECRET_MALFORMED = 'malformed';
    public const SECRET_PRESENT = 'present';

    public function __construct(
        public readonly ConnectionStatus $status,
        /** English, merchant-facing detail; adapters may show it or map the status code to their own string. */
        public readonly string $detail,
        public readonly ?int $httpStatus,
        /** The webhook signing secret cannot be checked remotely; this reports its local shape only. */
        public readonly string $webhookSecret,
    ) {
    }

    public function ok(): bool
    {
        return $this->status === ConnectionStatus::Ok;
    }
}
