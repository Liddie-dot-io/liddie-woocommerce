<?php

declare(strict_types=1);

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped, WordPress.WP.AlternativeFunctions -- Platform-neutral Liddie library: exception texts are never rendered as HTML, and the WordPress plugin injects a wp_safe_remote_request() transport, so the cURL fallback is unused.

namespace LiddieWooCommerce\Vendor\Liddie\PluginCore\Service;

use LiddieWooCommerce\Vendor\Liddie\PluginCore\Domain\Decision;

final class ApplyResult
{
    public function __construct(
        public readonly Decision $decision,
        /** True when this call moved the order to Paid. */
        public readonly bool $markedPaid,
        /** True when this call moved the order to OnHold. */
        public readonly bool $heldForReview,
        /**
         * The read-back payment status the decision was made from (an upper-case word), or
         * null when it was absent or odd. Display only: it picks the payer's wording for an
         * open payment and never decides anything about money.
         */
        public readonly ?string $paymentStatus = null,
    ) {
    }

    public function withPaymentStatus(mixed $status): self
    {
        $status = \is_string($status) && preg_match('/^[A-Z_]{2,32}$/D', $status) === 1 ? $status : null;

        return new self($this->decision, $this->markedPaid, $this->heldForReview, $status);
    }
}
