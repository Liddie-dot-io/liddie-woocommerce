<?php

declare(strict_types=1);

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped, WordPress.WP.AlternativeFunctions -- Platform-neutral Liddie library: exception texts are never rendered as HTML, and the WordPress plugin injects a wp_safe_remote_request() transport, so the cURL fallback is unused.

namespace LiddieWooCommerce\Vendor\Liddie\PluginCore\Service;

use LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain\Outcome;

/**
 * Either a hosted checkout link to send the payer to, or the order's payment already
 * reached a final state (the adapter then shows its thank-you or status page).
 */
final class CheckoutResult
{
    private function __construct(
        public readonly ?string $checkoutUrl,
        public readonly string $paymentId,
        public readonly ?Outcome $settledOutcome,
        /** True when an existing open payment was reused instead of creating one. */
        public readonly bool $reused,
        /** The coin of the payment the payer is sent to, when known (null: chosen on the hosted checkout). */
        public readonly ?string $payCurrency = null,
    ) {
    }

    public static function redirect(string $checkoutUrl, string $paymentId, bool $reused, ?string $payCurrency = null): self
    {
        return new self($checkoutUrl, $paymentId, null, $reused, $payCurrency);
    }

    public static function alreadySettled(string $paymentId, Outcome $outcome): self
    {
        return new self(null, $paymentId, $outcome, true);
    }

    public function isRedirect(): bool
    {
        return $this->checkoutUrl !== null;
    }
}
