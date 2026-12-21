# Changelog

All notable changes to Liddie Crypto Payments for WooCommerce are documented here. The format
follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[Semantic Versioning](https://semver.org/).

## [0.3.2] - 2026-12-21

### Fixed

- Core b46ce25 bundle (still 0.3.1): core eac219c and b46ce25. The minimums list is read in the
  store currency (`GET /api/v1/min-orders?fiat=USD|EUR`); a row's `minimumAmount` is the exact
  floor Liddie enforces, so in a EUR store a coin below it is disabled before the click and
  quoted with the exact EUR figure ("Minimum 23.00 EUR") instead of a USD figure or the 0.8 to
  1.6 band. The scheduled refresh (`Minimums::refresh()`) warms the list of the store currency,
  the one the checkout reads. A list in the older shape keeps the earlier behaviour. A refusal
  is never quoted with a figure its own refused total meets.
- Core b705eac bundle (still 0.3.1): core 802131a, d4b83e4 and b705eac.
- **Money safety:** the order-received page of a partly paid order printed the raw figures of
  the latest read, so two reads of 0.3 then a stale 0.1 showed Received 0.1 / Remaining 0.4 and
  invited an overpayment. The live partial view now shows the core's monotonic
  `ReturnView::figures()` (the last confirmed state the read was just merged into): Requested,
  Received (never lowered) and Remaining derived from it. With core d4b83e4 a payment that took
  money (Paid, Partially paid, Underpaid, Under review) never prints "Received 0" after a
  WAITING read stored 0 and a later read lost the amount; the row is left out instead.
- Below the minimum in a EUR store with no EUR figure known (cold cache), a coin disabled by the
  rate band read "Unavailable" and a refusal named no figure. The line under the coin, the
  single-coin notice and the refusal sentence (checkout notice, order note, kept refusal on the
  order-received page) now use the core's `MinimumHint::quote()`: the order-currency figure when
  known, else Liddie's own USD figure ("minimum 25.00 USD"), never a converted one. The
  "lowest minimum" of the several-coins sentence still compares order-currency figures only.
- The scheduled check scanned only the 200 newest orders, so an order outside them whose
  webhook was lost was never read again. `OrderRepository::findAwaitingPayment()` now fills the
  batch in two lanes (core b705eac contract): the newest never-checked orders, then the least
  recently checked (never checked first, lowest id first), each lane from its own bounded
  scan; a scanned cancelled order not worth reading is marked checked so it moves to the back.
- The order panel Status row of an unpaid order held for review read Liddie's "Paid" next to the
  review banner; it now reads "Under review (Paid)" (`Terms::REVIEW_LABEL`). The on-hold note
  keeps "needs review", the wording of the core's own review note (`Terms::NOTE_REVIEW`).
- Core d46136f (still 0.3.1): Liddie not knowing the order's latest payment counts as a failed
  read (last stored state, no payment step); a stored Partially paid stays Partially paid; the
  order-received page never promises a step it does not show: without a payment link, Awaiting
  payment, Partially paid, Expired and Cancelled read "... Please check again in a moment."
  (`CustomerMessages::*_CHECK_AGAIN`), and a stored part payment shows its Remaining; order notes
  and the order panel print "not confirmed" (`Terms::FIGURE_NOT_CONFIRMED`) instead of "?".

- **Money safety:** when Liddie could not be read, the order-received page said the payment
  was "being confirmed" and still offered "Return to the payment page" / "Pay for this order",
  also for an order whose payment had already ended Underpaid, Expired or Cancelled. The page now
  renders the core's `ReturnHandler::view()` (core 0.3.1): after a failed read it shows the last
  STORED state (an Underpaid order stays Underpaid, also when it is on hold; only an open order
  reads Confirming), the sentence "We could not check your payment just now. This is its last
  confirmed status." (`CustomerMessages::STATUS_LAST_CONFIRMED`) and the last confirmed
  Requested / Received figures (Remaining only while the payment is still open), and never a
  payment step: every payment link is gated on `ReturnView::mayOfferPayment()`. A store error
  during the read takes the same path. A throttled reload repeats the stored answer.
- The order store keeps the last confirmed state of the order's latest payment
  (`Port\StoresPaymentSnapshots`): `OrderRepository::saveLiddieSnapshot()` /
  `loadLiddieSnapshot()`, one order meta value `_liddie_last_confirmed` written through the
  WooCommerce order API (HPOS and posts storage), at most 1024 bytes. Display only: nothing that
  decides money reads it.
- The Liddie order panel shows, after a failed read ("Check the Liddie payment now" or the
  return page, remembered as `_liddie_read_failed_at` until the next successful read), the
  sentence "Liddie could not be reached just now. The status and figures shown are the last
  confirmed ones." (`Terms::LAST_CONFIRMED_NOTICE`), a "Last confirmed" time and the core's last
  confirmed status, Requested, Received and Remaining instead of the recorded display figures.
  The same figures are used when the recorded ones are missing. The order note of the check
  action says so too.
- The panel of a paid order no longer repeats the payment id in a "Paid by" row; the row is
  shown only when another payment than the latest one paid the order.

### Changed

- "Needs review" is gone: the order panel badge reads "Under review: read the order notes, ..."
  (`Terms::REVIEW_LABEL`) and the admin banner "Liddie payments under review."
  (`Terms::REVIEW_NOTICE`); the term scan bans the old wording. The order panel "Coin" row, the
  "Environment" setting, the payment lifetime label, placeholder, help and error, and the logo
  text now come from `Messages` helpers pinned to the core term table.
- Bundled core 0.3.1 (edb9c60). Translation template regenerated.

### Fixed (also in 0.3.2)

- **Money risk:** a Liddie payment that ended (expired, cancelled or failed) after part of the
  amount arrived was treated as a clean expiry: the order stayed pending and the payer was
  offered "Pay for this order" for the full total, so they could pay twice. The core
  (liddie-plugin-core ad54105) now holds it as Underpaid (on-hold, "Under review", note
  `Terms::NOTE_UNDERPAID_ENDED`), or for review when the ended payment claims the whole amount;
  a stale "0" or a missing amount after a partial deposit counts as unknown, never as nothing.
  In the plugin:
  - `ProcessedEventsTable::has()` (the new core port method) reads the table and throws when it
    cannot (never "not recorded"). The core's received marker
    (`liddie:<order>:received:<payment>`) is also kept on the order (`_liddie_received`), so the
    90-day prune of old rows and an uninstall never make such a payment look clean again;
  - WooCommerce's own "Pay" buttons (My account > Orders, the order-pay endpoint, the invoice
    email, the order-received page) are driven by `needs_payment()`: a new filter
    (`Checkout\PayAgainGuard`) answers "no" from stored state for an order whose payment
    ended with money, before the reconcile has held it, and when the markers cannot be read;
  - the order-received page shows "Underpaid", the core sentence ("Your payment was received
    but it is less than the order total. The store will contact you.") and the Received
    figure, with no payment link and no Remaining, even on a throttled repeat or a later
    clean read;
  - the checkout re-attempt answers the core's refusal (`ORDER_NOT_PAYABLE` after money was
    received) with the same sentence and an order note, and the core's already-settled
    answer with the order page; no new payment is created;
  - the order panel reads "Underpaid (Expired)" with Requested / Received / Remaining
    (Received "?" when the last read lost an amount an earlier read showed);
  - WooCommerce's held-stock job no longer cancels such an order, and the reconcile reads an
    order it already cancelled once more, so it is flagged for review (a cancelled order is
    only flagged, never moved).
- The return page no longer fails when the payment could not be applied (a store error): the
  payer reads that the payment is being checked; the webhook and the reconcile retry.

### Changed

- The underpaid order note speaks in the order panel words (core `Terms::NOTE_UNDERPAID`):
  "Liddie payment ... status: Underpaid. Requested: ... Received: ... Remaining: ... The order
  was not fulfilled: review it, then refund the payer or ask for the remaining amount." instead
  of "settled underpaid (received x of y)".

- One wording and layout across the four Liddie plugins (core 1d5d13f term table):
  - the sandbox notice "Test mode: no real money is moved." comes first in the payment method,
    above the coins, in the classic checkout and the Checkout block (it was at the bottom; the
    PrestaShop and OpenCart modules show it on top);
  - the order panel rows are Coin, Order total, then Requested / Received / Remaining
    (`Terms::REQUESTED`, it said "Invoiced"; the mismatch note says "Does not match the amount
    Liddie requested."). Received reads 0 before a deposit;
  - the return page of an order Liddie refused below the minimum is headed "Amount below the
    minimum" (`Terms::STATUS_BELOW_MINIMUM`) instead of "Awaiting payment", which contradicted
    the sentence under it;
  - every below-minimum sentence closes with "Please choose another payment method ..." like
    the other refusals; the lifetime field takes its bounds from the core
    (`Settings\PaymentLifetime`).
- The partial-payment order note speaks in the order panel words (core
  `Terms::NOTE_PARTIALLY_PAID`): "Liddie payment ... status: Partially paid. Requested: ...
  Received: ... Remaining: ... The payer can still send the remaining amount." instead of
  "x of y received so far. Waiting for the rest.". Remaining is exact; a read-back without
  usable figures prints "?" instead of a made-up remainder.
- Core bundle rebuilt from liddie-plugin-core ad54105 (now 0.3.1, above).

### Fixed

- On a phone-width screen the settings page fits the screen: the description and the accepted
  coins (400px on a desktop) take the column width, so the page is no longer 430px wide at
  390px.
- The "Payment lifetime (minutes)" field showed the stored value in seconds (a saved 60 read
  3600), so the next save refused it as over 2880 minutes. The form now shows whole minutes; a
  value saved in seconds by an earlier version shows, and is sent, as the nearest whole minute.

- The Checkout block ignored a total Liddie had refused: it received only the core's thresholds,
  which do not know the refusal record, so a coin the classic checkout disabled stayed
  selectable there. Each coin now also carries the core's `assess()` of the rendered total
  (`assessed`: total in minor units, status, disabled, figure); the script applies it to that
  total and its "below" to any smaller one. The server-side check is unchanged.
- `Minimums::exact_total()` read a float total such as 22.999999999999996 as 22.99 (one cent
  low), which could disable a coin whose minimum the total meets. A float is now rounded to the
  store's price decimals (at least the currency's minor units, at most 8) first; plain decimal
  strings stay exact. The method takes the total's currency.
- The return page of an order Liddie refused as below the minimum said "Payment not found /
  We could not find a payment for this order". The refusal is now kept on the order
  (`RefusalRecord`, meta `_liddie_refusal`: coin, certain, figure in the order currency) and the
  page shows the below-minimum sentence (with the minimum when Liddie stated it), the heading
  "Awaiting payment" and a "Return to checkout" button. A later payment or another failure
  removes the record; a record that does not read back cleanly is ignored.
- The partly paid return page was one long paragraph ("Received: X of Y LTC. Remaining: ...").
  It now shows the sentence, a short Received / Remaining list and the action as a
  button-styled link, in block and classic themes (spans only, since WooCommerce prints it
  inside a paragraph). Every action link on the return page is button-styled.
- The "Accepted coins" multiselect no longer forces a 400px minimum width on phones.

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

- Bundled core at a8d8601: the admin order panel row "Outstanding" is "Remaining", the same
  word as the return page (`Terms::RECEIVED` / `Terms::REMAINING`, both through
  `Messages::received_label()` / `remaining_label()`); the term scan bans "Outstanding" and
  "Still to pay". The unsupported-currency and invalid-amount refusals end with "Please
  choose another payment method." (core sentences).
- Bundled core at 5ccd305 (core 0.3.0 plus the Unreleased changes): one rule for published
  minimums (a certain refusal is the final word; a USD store now uses the figure Liddie stated;
  a figure is kept only with its USD anchor). Payer refusal texts follow
  `CustomerMessages::forRefusal()` / `belowMinimum()` in the order context:
  `Messages::for_creation_failure( $failure, $ticker, $currency )` and
  `Messages::below_minimum( $ticker, $certain, $figure )`; a payer who picks the coin on
  Liddie, and a checkout where none of several coins can take the total, read "below the
  minimum to pay with crypto"; an uncertain refusal never quotes a figure (the
  "may be below ... (25.00 USD)" variant is gone).
- The checkout (classic and blocks) shows "Test mode: no real money is moved."
  (`Terms::TEST_MODE_NOTICE`) while the sandbox environment is active.
- Settings: "Accepted currencies" is "Accepted coins" (`Terms::ACCEPTED_COINS`) and its
  description says coin for the crypto asset; the environment badge uses the same labels as
  the select (`Terms::ENVIRONMENT_SANDBOX` / `ENVIRONMENT_PRODUCTION`). The order panel row
  naming the coin says "Coin". Translation template regenerated.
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
