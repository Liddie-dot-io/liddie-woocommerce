<p align="center">
  <img src="https://raw.githubusercontent.com/Liddie-dot-io/liddie-woocommerce/main/assets/social-preview.png" alt="Liddie x WooCommerce: accept crypto payments in your WooCommerce store" width="640">
</p>

# Liddie Crypto Payments for WooCommerce

Accept Bitcoin, stablecoins and other cryptocurrencies in WooCommerce with
[Liddie](https://liddie.io). The plugin is a thin WooCommerce adapter over the shared Liddie
plugin core; every payment is read back from the Liddie API before an order is marked as paid.

- WordPress 6.6+ (tested with 7.2), WooCommerce 9.0+ (tested with 11.4), PHP 8.2+
- Classic checkout and Cart/Checkout blocks, HPOS compatible
- License: GPL-2.0-or-later (the bundled Liddie core and SDK are MIT, which is GPL-compatible)

## Install

1. Download `liddie-for-woocommerce.zip` (or build it, see [Development](#development)).
2. WordPress admin > Plugins > Add New > Upload Plugin, choose the zip, then Activate.
   WooCommerce must be active first.

## Configure

WooCommerce > Settings > Payments > Liddie:

| Setting | What to enter |
| --- | --- |
| Environment | Sandbox (test payments), keys `lid_test_...`; Production (real payments), keys `lid_live_...`. Switching clears the stored key and secret. While the sandbox is active the checkout (classic and blocks) shows "Test mode: no real money is moved." at the top of the payment method, above the coins (as the other Liddie plugins do). |
| API key | A key with the `payments:read` and `payments:create` permissions. Stored server-side in a non-autoloaded option, shown only masked, never logged. |
| Webhook signing secret | The 64-character hexadecimal secret shown once when you create the webhook in the Liddie dashboard. |
| Webhook URL | Read-only. Add it as the webhook endpoint in the Liddie dashboard. |
| Accepted coins | Empty: the payer chooses the coin on the Liddie page. One: every payment uses it. Several: the payer picks one at checkout. |
| Payment lifetime (minutes) | Whole minutes before an unpaid payment expires (1 to 2880); empty uses the Liddie default. Stored and sent in seconds; the form always shows minutes. |
| Order reference prefix | Prefix of the `merchantOrderId` sent to Liddie (default `woo-`). |
| Debug log | Detailed lines in WooCommerce > Status > Logs (source `liddie-for-woocommerce`). Secrets are always redacted. |

Click **Test connection** before saving. The store currency must match the display currency of
your Liddie account (USD or EUR); otherwise Liddie refuses new payments and the settings page
shows a notice.

## How payments are verified

- **The webhook is a notification, never proof.** The route checks the HMAC-SHA256 signature
  over the raw body (`<timestamp>.<body>`) in constant time with a 300-second window, drops
  replays, then reads the payment back from Liddie with the API key.
- **Bound both ways.** The payment must carry this store's random id and the order id in its
  metadata, the order's reference, currency and total, and be one of the payments the order
  created. Anything else holds the order for review (on-hold) instead of fulfilling it.
- **Money received is never asked for again.** A payment that expired, was cancelled or failed
  after part of the amount arrived is held as Underpaid (on-hold, "Under review", an order note
  with Requested / Received / Remaining), never treated as a clean expiry. A read that later
  shows "0" or no amount counts as unknown: the first read that showed money leaves a durable
  marker (in the plugin's events table and on the order, `_liddie_received`). From then on
  WooCommerce does not offer "Pay" / "Pay for this order" for the order (`needs_payment()` is
  false, also before the scheduled check has held it and when the marker cannot be read), the
  order-received page shows "Underpaid" with the Received figure and no payment link, a new
  checkout attempt starts no payment, and the held-stock job never cancels the order. The
  merchant refunds the payer or asks for the remaining amount, then marks the review as done.
- **Exactly once.** The paid transition is a single `INSERT IGNORE` claim on the plugin's
  `liddie_wc_paid_orders` table, followed by `payment_complete()`; the claim is released if
  WooCommerce fails, so a retry can apply it. Webhook, return page and scheduled check can race
  safely.
- **Same read-back everywhere.** The return page and the Action Scheduler check
  (`liddie_wc_reconcile`, every 10 minutes) use the same read-back, so a lost webhook never
  strands a payment. Each run reads 10 orders in two lanes, so no order is starved: half go
  to the newest orders never checked yet (a new order is read on the next run), the rest to
  the least recently checked (never checked counting as oldest, lowest id first), so every
  awaiting order of the last 14 days is read within a bounded number of runs, also beyond the
  newest 200. A cancelled order the check has no reason to read counts as checked and moves to
  the back.
- **Return page polling.** While the payment is awaited, confirming or still being read, the
  order-received page reloads itself every 15 seconds, at most 40 times (about ten minutes), and
  reads Liddie at most once every 10 seconds per order. An open tab therefore costs at most 40
  reads of the merchant's API budget. Polling while the payment is still awaited is deliberate
  (since 0.3.0): it reverses the earlier choice of sparing that budget, because the page tells
  the payer it updates when the payment arrives. A partly paid order is not reloaded; its
  page shows the sentence, the requested, received and remaining amounts as a short list, and a
  "Return to the payment page" button. The amounts are the core's monotonic figures
  (`ReturnView::figures()`): Received never goes down when a later read is stale, so Remaining
  is never overstated, and a payment that took money never shows "Received 0".
- **Idempotent creation.** The idempotency key is derived from the store id, the order, the
  attempt, the total and the currency, so a double submit never creates a second payment.
- **Minimums.** Each coin has a minimum order. The checkout reads the published list once
  (`GET /api/v1/min-orders`, no API key, through the core's `PublishedMinimums`, cached in
  WordPress transients and refreshed by the scheduled check) and disables a coin whose minimum
  is certainly above the order total before the payer clicks, with the line "Minimum 23.00 EUR":
  - in a USD store the published minimum is exact, and a minimum Liddie stated in a refusal
    counts too (a list read before the refusal no longer re-enables the refused total);
  - in a EUR store the plugin uses the EUR minimum Liddie stated in an earlier refusal (kept only
    with the refusal's own USD minimum), or an estimate from the EUR/USD rate that refusal
    implied (with a 2% margin). Before Liddie has stated one, a coin is disabled only when the
    total is certainly below the minimum at any plausible rate, and is then quoted with
    Liddie's own USD figure ("Minimum 25.00 USD", the core's `MinimumHint::quote()`), never a
    EUR figure converted at a guessed rate; "Unavailable" only when Liddie gave no figure. The
    below-minimum refusal names the same figure. The "lowest minimum" of the sentence for
    several coins compares figures in the order currency only.

  On the pay-for-order page the order's own total and currency are used (with a
  multi-currency plugin they may differ from the store currency); in the checkout, the cart
  total in the store currency. Totals are compared as exact decimals, and a total that cannot be
  read disables nothing; a float total is first rounded to the store's price decimals (at least
  the currency's minor units), so 22.999999999999996 counts as 23.00, not 22.99. A certain
  below-minimum refusal from Liddie is the final word: the core marks that total (and any
  smaller one) for that coin for 30 minutes, so the next attempt disables the coin before the
  click. It yields only to a list fetched after it that shows a lower minimum or proves the
  total, a later refusal with a lower minimum, or expiry. The Checkout block gets the core's
  assessment of the cart total it rendered along with the thresholds, so a refused coin is
  disabled there exactly as in the classic checkout (for that total and any smaller one).

  A list that cannot be read, is malformed or is absurd disables nothing. If Liddie still
  refuses a payment for the amount (`AMOUNT_BELOW_MINIMUM`, or a bare HTTP 400 that the
  published minimum corroborates), the payer sees "This amount is below the minimum for the
  selected payment method (minimum 4.60 EUR)..." with the figure Liddie stated ("...below the
  minimum to pay with crypto..." when the payer picks the coin on Liddie; "may be below",
  without a figure, when Liddie did not say so for certain), and the merchant gets an order
  note naming the coin and the minimum. The refusal is also kept on the order
  (`_liddie_refusal`), so the order's return page shows that sentence and a "Return to
  checkout" button instead of "Payment not found". When no coin can take the order, the
  checkout says so with the lowest minimum ("to pay with crypto" when several coins are
  accepted).
- **One wording.** Coin names ("USDT (Tron)"), the method title, the coin selector, the minimum
  line, the status words and the payer messages come from the core term table shared by every
  Liddie store plugin; coin icons ship in the core bundle (`lib/liddie-core/assets/coins`).

## Refunds

Refunds are made in the Liddie dashboard, not in WooCommerce: a crypto refund needs the payer's
address, and Liddie sends it from the merchant balance. The plugin does not declare refund
support, so WooCommerce offers only "Refund manually", which records the refund on the order
(and restocks items when asked) but sends no money. The order panel links to the payment in the Liddie
dashboard. Marking an order Cancelled or Refunded also cancels its Liddie payment while no money
has been received; a payment that is already receiving money is left as it is, with an order
note.

## Troubleshooting

| Symptom | Cause and fix |
| --- | --- |
| "The request was stopped by the network protection in front of Liddie" | An edge challenge (HTTP 403 page from the network protection, not a Liddie answer). Wait a few minutes and retry. If it persists, contact Liddie support with your server's public IP. Webhooks that hit it answer 503 so Liddie retries; the scheduled check also retries. |
| Payment method missing at checkout | Gateway disabled, key or secret missing, or the store currency is not USD or EUR. Run Test connection. |
| "This payment method is not available right now" at checkout | Often a display-currency conflict (the settings page shows a notice). Set the store currency to the Liddie display currency. |
| Order stays on hold, panel "Under review" | The payment did not match the order (amount, currency, reference or store). Read the order notes, compare with the Liddie dashboard, then use the order action "Mark the Liddie review as done". |
| Order on hold, panel status "Underpaid (Expired)" | The payment ended after part of the amount arrived. Contact the payer: refund the received amount from the Liddie dashboard or agree on the rest, then use "Mark the Liddie review as done". The payer is not offered a new payment for this order. |
| Order stays pending after paying | The payment is still confirming on the network. The return page refreshes by itself; the scheduled check also runs every 10 minutes (`wp liddie reconcile` runs it now). |
| Webhook answers 401 | Wrong signing secret, or the server clock is more than 5 minutes off. |

## Development

```bash
composer install                      # dev tools only; the plugin has no runtime Composer deps
vendor/bin/phpunit -c phpunit.xml.dist    # unit tests (no WordPress needed)
vendor/bin/phpcs                      # WordPress Coding Standards
vendor/bin/phpstan analyse --memory-limit=1G
bin/build-zip.sh                      # build/liddie-for-woocommerce.zip (honours .distignore)
bin/update-core-bundle.sh             # refresh lib/liddie-core from ../liddie-plugin-core
```

Integration tests run inside the plugin-lab WordPress container against the real WordPress,
WooCommerce and database, with the Liddie transport replaced by a fake. The plugin's options are
served from memory during the run (never written to the database) and the reconcile only sees the
tests' own orders, so the suite can run while the lab store takes e2e checkouts:

```bash
docker exec -u www-data -w /var/www/html/wp-content/plugins/liddie-for-woocommerce \
  liddie-plugin-lab-woocommerce-1 php vendor/bin/phpunit -c phpunit-integration.xml.dist
```

Lab versions: WordPress 7.2.0 (`wordpress:7.2.0-php8.4-apache`), WP-CLI 3.0.1,
WooCommerce 11.4.1, Plugin Check 2.2.0, MariaDB 11.8.10.

Directory assets live in `.wordpress-org/` (banners, icon, screenshots); re-render the banners
and icon with `bin/wporg-assets/render.sh`.
