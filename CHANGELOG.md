# Changelog

All notable changes to Liddie Crypto Payments for WooCommerce are documented here. The format
follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[Semantic Versioning](https://semver.org/).

## [Unreleased]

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
