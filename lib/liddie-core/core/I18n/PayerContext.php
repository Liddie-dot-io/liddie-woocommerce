<?php

declare(strict_types=1);

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped, WordPress.WP.AlternativeFunctions -- Platform-neutral Liddie library: exception texts are never rendered as HTML, and the WordPress plugin injects a wp_safe_remote_request() transport, so the cURL fallback is unused.

namespace LiddieWooCommerce\Vendor\Liddie\PluginCore\I18n;

/**
 * What the payer is paying, which decides the noun of every payer sentence: a store order
 * (WooCommerce, PrestaShop, OpenCart) or an invoice (FOSSBilling). An adapter picks its
 * context once and passes it to CustomerMessages; the nouns themselves are Terms::ORDER and
 * Terms::INVOICE.
 */
enum PayerContext: string
{
    case Order = 'order';
    case Invoice = 'invoice';

    /** The noun of this context, from the term table ("order", "invoice"). */
    public function noun(): string
    {
        return match ($this) {
            self::Order => Terms::ORDER,
            self::Invoice => Terms::INVOICE,
        };
    }
}
