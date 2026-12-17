# Changelog

All notable changes to Liddie Crypto Payments for WooCommerce are documented here. The format
follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[Semantic Versioning](https://semver.org/).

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
