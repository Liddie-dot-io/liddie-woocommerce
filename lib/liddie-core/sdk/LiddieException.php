<?php

declare(strict_types=1);

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped, WordPress.WP.AlternativeFunctions -- Platform-neutral Liddie library: exception texts are never rendered as HTML, and the WordPress plugin injects a wp_safe_remote_request() transport, so the cURL fallback is unused.

namespace LiddieWooCommerce\Vendor\Liddie;

/**
 * An API, network or validation error.
 */
final class LiddieException extends \RuntimeException
{
    public function __construct(
        string $message,
        /** HTTP status, when the API answered. */
        public readonly ?int $status = null,
        /** Machine-readable error code, when the API sent one. */
        public readonly ?string $errorCode = null,
        /** Parsed response body, when there was one. */
        public readonly mixed $body = null,
    ) {
        parent::__construct($message, $status ?? 0);
    }
}
