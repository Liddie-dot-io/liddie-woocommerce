# Changelog

All notable changes to Liddie Crypto Payments for WooCommerce are documented here. The format
follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[Semantic Versioning](https://semver.org/).

## [Unreleased]

### Fixed

- PHP 8.6 deprecation: the webhook controller declared a class constant called `NAMESPACE`,
  which PHP 8.6 deprecates. It is now `WebhookController::REST_NAMESPACE`; the webhook
  address (`/wp-json/liddie/v1/webhook`) is unchanged.
- On the pay-for-order page the coin minimums were judged in the store currency while the total
  was the order's, so an order in another currency (a multi-currency plugin) could disable the
  wrong coins or name a figure in the wrong currency. The total and every minimum now use the
  order currency there, and the total is read as an exact decimal instead of through a float.
- A below-minimum refusal without a stated figure taught the checkout nothing, so the payer
  could pick the same coin again. The refusal now marks that total for the coin (core
  `PublishedMinimums::rememberRefusal()`), and the next attempt disables it before the click.
- The return page heading said "Unknown" when Liddie had no payment for the order; it now says
  "Payment not found" (core `Terms::STATUS_PAYMENT_NOT_FOUND`).

### Changed

- "WC tested up to" is 11.4 (tested with WooCommerce 11.4.1).
- Bundled core 0.3.0 at 91672d7. The checkout uses the core's `PublishedMinimums::assessAll()`,
  `assess()` and `rememberRefusal()` instead of its own copies (`Minimums::thresholds()`,
  `hint()` and `learn()` were removed), and the order panel and return page use the core's
  `Decimal::subtract()` and `Decimal::fromUnits()` (`ReturnPage::subtract()` was removed).
- The return page polls while the payment is awaited, not only while it confirms: every 15
  seconds, at most 40 reloads, one Liddie read per order every 10 seconds at most. This is a
  deliberate reversal of the 0.2.0 choice of sparing the merchant's API budget (an open tab
  costs at most 40 reads); the code comment and the README now say so.
- `bin/annotate-bundle.php` reads its argument from `$_SERVER['argv']`, like the core's
  bundler, so it runs on PHP 8.6 with `register_argc_argv` off.
- The PHP 8.6 compatibility test tokenizes every constant declaration (lists such as
  `const A = 1, NAMESPACE = 2;` and typed constants such as `const string NAMESPACE = ...`) and
  is itself tested against those forms; `bin/` is scanned too. The Node tests cover the
  Checkout block's minimum status bands and the cart total's minor-unit shift.

## [0.3.1] - 2026-12-17

### Fixed

- An amount could wrap apart from its currency ("23.00" on one line, "EUR" on the next) in
  narrow coin tiles, in the below-minimum notice and in the order panel cells (received,
  outstanding, invoiced, order total). The space inside every figure is now a non-breaking space,
  in the classic picker, the Checkout block script and the order panel; the term table wording is
  unchanged.
- The classic checkout at 1280px squeezed six coin tiles into one row, so names such as
  "USDT (BNB Smart Chain)" wrapped into three lines. In a payment box at least 480px wide the
  tiles are at least 180px wide and wrap to a second row; phones keep two tiles per row.

### Changed

- The term-parity test also scans the READMEs, the translation template, the plugin header and
  any template or XML file, and a Node test (`node --test tests/js`) renders the Checkout block
  script.

## [0.3.0] - 2026-12-17

### Changed

- Bundled core 0.3.0. Coin names ("USDT (Tron)", "BTC (Bitcoin)"), the method title and
  description, the method name in admin ("Liddie"), the coin selector ("Choose a coin"), the
  minimum line ("Minimum 23.00 EUR"), "Unavailable", the status words and the payer messages come
  from the core term table shared by every Liddie store plugin. A store that kept the 0.2.0
  default description shows the new one. A unit test fails on any local variant.
- The checkout reads minimums through the core's `PublishedMinimums` prefetch (one public read
  of `GET /api/v1/min-orders`, cached in transients, refreshed by the scheduled check), so a coin
  below its minimum is disabled before the click with its "Minimum" line. A list that cannot be
  read, is malformed or absurd disables nothing.
- Coin icons come from the core bundle (`lib/liddie-core/assets/coins`); the LTC icon uses the
  official Litecoin blue. The plugin's own copies were removed.
- The return page headings use the status words (Expired, Cancelled, Awaiting payment,
  Partially paid, Confirming, Under review), and the awaiting-payment page reloads like the
  confirming one, at most 40 times.

### Fixed

- A return page reloaded within ten seconds of the last read showed "Confirming" for an expired
  or cancelled payment; the visit now repeats the last answer.
- On a phone, the classic checkout split a coin name inside a word ("(Polygon" and ")"); names
  now break between words and narrow tiles use a smaller icon and gaps.
- The order panel showed the order total on the "Invoiced" line, hiding the amount mismatch on
  orders held for review. It now shows the fiat amount Liddie invoiced (from the payment
  read-back), lists the order total separately and marks a difference.
- After a refused settings save the fields showed the stored values; they now keep what the
  merchant typed (never the API key or the signing secret) next to the error.
- Block themes: the Order Confirmation heading read "Order received" for an expired or cancelled
  payment; it now names the payment state.
- The settings header no longer squeezes its text into a narrow column on small screens.

## [0.2.0] - 2026-12-17

### Added

- Cancelling or refunding an order cancels its Liddie payment while no money has been received;
  a payment already receiving money is kept, with an order note.
- The order panel links to the payment in the Liddie dashboard and shows the invoiced amount and
  what is received and outstanding, with an approximate store-currency figure.
- The return page has a page title per state and a "Pay for this order" link after an expired or
  cancelled payment.
- The review alert links to the list of flagged orders and counts all of them (it was capped at
  100); it shows only on the dashboard and WooCommerce screens.
- Stored settings the core refuses are logged once per six hours (field name only) and shown to
  shop managers, instead of hiding the payment method silently.
- `wp liddie reconcile` exits with status 1 when a payment could not be read or the run stopped
  early.
- README and FAQ: how refunds work (in the Liddie dashboard; "Refund manually" sends no money).
- The test suites are analysed with PHPStan at level 6 (`phpstan-tests.neon.dist`), and the admin
  nonce and capability guards and the uninstall routine have tests.

### Fixed

- Minimums are named in the store currency. A refused payment shows the minimum Liddie stated
  (for example "minimum 4.60 EUR" for LTC); the picker reuses that figure and the EUR/USD rate it
  implies. Before Liddie has stated one, a EUR store disables a cryptocurrency only when the total
  is certainly below its minimum and otherwise shows "Below the minimum". When no cryptocurrency
  can take the order, the checkout says so and names the lowest minimum. The minimum line sits
  under the coin name and the picker keeps two columns on phones.
- A paid order that the merchant moves back to pending, on-hold or failed is never fulfilled a
  second time by a webhook, the return page or the scheduled check.
- Each order note is written once, also after the plugin's event memory was lost (reinstall).
- Settings errors are shown inline per field with one summary notice; a warning appears when the
  webhook address is not public HTTPS; the stored webhook secret shows as "Stored (hidden)".
- Uninstall clears every named transient through the transient API (persistent object caches).
- Failure notes on the order name the cause in plain English.

### Changed

- Liddie plugin core 0.2.0 (bundled): "awaiting payment" and "partially paid" payer states, and
  the stated minimum carried in a coded below-minimum refusal.
- The checkout reads all minimums with one public request (2 second timeout) instead of one per
  cryptocurrency; the scheduled check keeps the cache warm.
- Choosing another cryptocurrency for the same order cancels the unfunded payment and starts one
  in the new coin; a payment already receiving money is kept.
- WooCommerce's held-stock job no longer cancels a pending Liddie order whose payment can still
  settle. Money settled on a cancelled order raises the review flag (also through the scheduled
  check when the webhook is lost), and a standing admin notice lists the orders that need review.
- A failing `woocommerce_payment_complete` listener no longer releases the paid claim of an order
  WooCommerce already saved as paid (which produced a false "refund the duplicate" note). A claim
  left half-way by a crashed request is completed by the next read.
- A signed `underpaid: false` is honoured only when the read-back shortfall is rounding dust.
- An exact replay of a signed webhook is answered without another read-back.
- The order-received page tells "not received yet" and "partially paid" apart from "confirming",
  links back to the payment page, and reloads only while confirming (at most 40 times).
- Uninstall keeps the store id, so a reinstall still recognises the payments of existing orders;
  a payment under an old store id flags its order for review instead of being ignored silently.
- Payment ids of an order are read in attach order on every storage (HPOS returned them unordered).
- The integration suite serves the plugin options from memory and scopes the reconcile to its own
  orders, so it can run while the lab store takes real checkouts.

## [0.1.0] - 2026-12-17

### Added

- Liddie payment method for WooCommerce (`WC_Payment_Gateway`), for the classic checkout and the
  Cart and Checkout blocks, with HPOS compatibility declared.
- Cryptocurrency picker at checkout. A cryptocurrency whose published minimum is above a USD
  order total is shown as unavailable with its minimum.
- A clear payer message when a total is below the minimum for the selected cryptocurrency, also
  when the API refuses with a bare HTTP 400 and the published minimum corroborates it; the
  merchant gets an order note with the cryptocurrency and the minimum.
- Webhook REST route (`/wp-json/liddie/v1/webhook`): signature over the raw body with a
  timestamp window, deduplication, then a read-back of the payment before any change.
- Return page and Action Scheduler payment check (every 10 minutes) with the same read-back.
- Exactly-once paid transition guarded by a database claim (`liddie_wc_paid_orders`).
- Order screen panel, order actions "Check the Liddie payment now" and "Mark the Liddie review
  as done", and a WP-CLI command (`wp liddie reconcile`, `wp liddie test-connection`).
- Settings page with masked secrets, webhook URL with copy button, connection test, and a notice
  when the store currency differs from the Liddie display currency.
- Liddie plugin core 0.1.0 and Liddie PHP SDK v0.1.0, scoped under `LiddieWooCommerce\Vendor\`.
