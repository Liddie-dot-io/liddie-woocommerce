<?php

declare(strict_types=1);

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped, WordPress.WP.AlternativeFunctions -- Platform-neutral Liddie library: exception texts are never rendered as HTML, and the WordPress plugin injects a wp_safe_remote_request() transport, so the cURL fallback is unused.

namespace LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain;

/**
 * Where the hosted checkout sends the payer back. The return URL must carry the
 * adapter's own proof that the visitor owns the order (an order key or a signed token);
 * the core never trusts it for anything but showing a status after a read-back.
 */
final class CheckoutUrls
{
    public function __construct(
        public readonly string $returnUrl,
        public readonly string $cancelUrl,
    ) {
        foreach ([$returnUrl, $cancelUrl] as $url) {
            if (\strlen($url) > 2048 || filter_var($url, FILTER_VALIDATE_URL) === false || preg_match('#^https?://#i', $url) !== 1) {
                throw new \InvalidArgumentException('Return and cancel URLs must be absolute http(s) URLs of at most 2048 characters');
            }
        }
    }
}
