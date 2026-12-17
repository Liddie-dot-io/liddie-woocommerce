# Changelog

All notable changes to Liddie Crypto Payments for WooCommerce are documented here. The format
follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[Semantic Versioning](https://semver.org/).

## [Unreleased]

### Fixed

- A EUR store now warns about and disables a cryptocurrency whose USD minimum is certainly above
  the order total (for example USDT (TRON), minimum 25 USD, on a 1 or 3 EUR cart), in the classic
  and block checkouts; a total that may be below shows the minimum without disabling. A refused
  below-minimum payment names the minimum in USD in every store currency.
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
