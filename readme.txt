=== Liddie Crypto Payments for WooCommerce ===
Contributors: liddieio
Tags: crypto, payments, bitcoin, usdt, stablecoin
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 0.3.2
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Accept Bitcoin, stablecoins and other cryptocurrencies in WooCommerce. Every payment is verified with Liddie before an order is marked as paid.

== Description ==

Liddie Crypto Payments for WooCommerce adds Liddie as a payment method to your store. The payer picks a coin at checkout, pays on the Liddie payment page, and returns to your store. The order is marked as paid only after Liddie confirms the payment.

**Features**

* Works with the classic checkout and with the Cart and Checkout blocks.
* Compatible with WooCommerce High-Performance Order Storage (HPOS).
* Choose which coins you accept: BTC, LTC, ETH, USDT and USDC on several networks, and more.
* Coins whose minimum is above the order total are disabled at checkout before the payer clicks, with the minimum ("Minimum 23.00 EUR"), so the payer is never sent to a payment that cannot start.
* A clear message to the payer when a total is below the minimum for the selected coin, instead of a generic error.
* Sandbox mode for testing with test keys before you go live.
* A scheduled check (Action Scheduler) that confirms payments whose notification was lost.
* Order screen panel with the Liddie payment, its status and the amounts.

**How payments are verified**

A webhook from Liddie is treated as a notification, never as proof:

1. The signature is checked over the raw body in constant time, with a five-minute timestamp window. Unsigned, stale or replayed deliveries change nothing.
2. The plugin then reads the payment back from the Liddie API and checks that it belongs to this store and this order, in the order's currency and for the order total.
3. The order is marked as paid exactly once, guarded at database level, even when the webhook, the return page and the scheduled check arrive at the same time.

A payment that does not match (another amount, another currency, another order) puts the order on hold for review instead of fulfilling it.

**Requirements**

* A Liddie merchant account and an API key with the payments:read and payments:create permissions.
* The webhook signing secret from the Liddie dashboard.
* The store currency must be the same as the display currency of your Liddie account (USD or EUR).

== External services ==

This plugin connects to the Liddie API to create and read payments. It is required for the payment method to work.

* Which service: Liddie (https://liddie.io). Production requests go to https://api.liddie.io, sandbox requests to https://sandbox.liddie.io. The payer is redirected to the Liddie payment page on https://dash.liddie.io (production) or https://sandbox.liddie.io (sandbox).
* When: when a payer places an order with Liddie, when the payer returns to the order page (and, while the payment is awaited or confirming, every 15 seconds from that open page, at most 40 times), when Liddie sends a webhook, during the scheduled payment check (every 10 minutes while an order awaits payment), at checkout to read the published minimum order of every coin (one request, without the API key), and when the merchant clicks "Test connection".
* What is sent: the order total and currency, the chosen coin, the order number, the order id, the platform name and a random store id (so a payment is bound to its order), and the URLs of your store to return the payer to. No payer name, address, email or phone number is sent. The API key is sent in the Authorization header.
* Terms of service: https://liddie.io/legal/terms and API terms: https://liddie.io/legal/api-terms
* Privacy policy: https://liddie.io/legal/privacy

== Installation ==

1. Install and activate WooCommerce.
2. Upload the `liddie-for-woocommerce` folder to `/wp-content/plugins/`, or install the zip from Plugins > Add New > Upload Plugin, then activate it.
3. Go to WooCommerce > Settings > Payments > Liddie.
4. Choose the environment (Sandbox to test, Production to accept real payments).
5. Paste your Liddie API key (lid_test_ for sandbox, lid_live_ for production) and the webhook signing secret.
6. Copy the webhook URL shown on the settings page into the Liddie dashboard (Webhooks).
7. Choose the coins you accept and click "Test connection", then save.

== Frequently Asked Questions ==

= Do I need a Liddie account? =

Yes. Create a merchant account at https://liddie.io and an API key in the dashboard. Use a sandbox key (lid_test_) to test without real funds. While the sandbox environment is active, the checkout shows "Test mode: no real money is moved." at the top of the payment method, above the coins.

= When is an order marked as paid? =

Only after the plugin has read the payment back from Liddie and found it settled, bound to this store and order, for the right amount and currency. A webhook alone never marks an order as paid.

= What happens if the webhook does not arrive? =

Nothing is lost. When the payer returns to the order page, the plugin reads the payment from Liddie. A scheduled check also reads every order still awaiting payment every 10 minutes.

= How do I refund a payment? =

Refund it in the Liddie dashboard (the order panel links to the payment). A crypto refund needs the payer's address and is sent from your Liddie balance, so WooCommerce offers only "Refund manually": it records the refund on the order but sends no money. Cancelling or refunding an order in WooCommerce also cancels its Liddie payment while no money has been received.

= Why does the checkout say the amount is below the minimum? =

Each coin has a minimum order, because network fees make very small payments uneconomic. The checkout shows each minimum in the order currency ("Minimum 23.00 EUR") and disables a coin whose minimum is above the order total. In a EUR store a coin may at first be quoted with Liddie's own USD minimum ("Minimum 25.00 USD"), until Liddie has stated the EUR minimum once; a figure is never converted at a guessed rate. If the payer still reaches a refusal, the checkout explains that the total is below the minimum and asks for another coin or more items. The order's confirmation page then says the same and links back to the checkout.

= The checkout says the payment method is not available. =

Open WooCommerce > Settings > Payments > Liddie and click "Test connection". A common cause is a store currency different from the display currency of your Liddie account: the settings page shows a notice when that happens.

= "Test connection" says the request was stopped by the network protection. =

The request was challenged by the network protection in front of Liddie, not refused by Liddie itself. Wait a few minutes and try again. If it persists, contact Liddie support with the public IP address of your server.

= Does the plugin store my API key in plain text in the page? =

No. The API key and the webhook signing secret are stored in a separate option that is not autoloaded, are never printed into the settings page (only a masked hint), and are never written to the log.

= Which coins are supported? =

BTC, LTC, ETH (Ethereum and Base), USDT and USDC on several networks (for example Tron, Polygon, BNB Smart Chain, Solana and Ethereum), and the other currencies enabled on your Liddie account.

= Where are the logs? =

WooCommerce > Status > Logs, source `liddie-for-woocommerce`. Turn on "Debug log" in the settings for detailed lines. Keys and secrets are always redacted.

== Screenshots ==

1. Settings page: environment, API key, webhook signing secret, webhook URL and connection test.
2. Checkout: the coin picker. Coins whose minimum is above the order total are disabled, with the minimum.
3. Order screen: the Liddie payment panel with its status and amounts.

== Changelog ==

= 0.3.2 =
* Money safety: a payment that expired or was cancelled after part of the amount arrived is held as Underpaid and the payer is never offered a new payment for the full total.
* When Liddie cannot be reached, the return page shows the last confirmed status and amounts and offers no payment step; the order panel says so and shows the last confirmed amounts.
* The order panel and the admin notice use the shared term "Under review"; a paid order no longer shows its payment id twice.
* The return page of a partly paid order never lowers the received amount after a stale read, so the remaining amount is never overstated, and a payment that took money never shows "Received 0".
* The checkout reads Liddie's minimums in the store currency: in a EUR store a coin below its minimum is disabled and quoted with the exact EUR figure Liddie states ("Minimum 23.00 EUR"); without one it quotes Liddie's own USD minimum, never a converted figure.
* The scheduled payment check reaches every awaiting order within a bounded number of runs, also in stores with more than 200 recent orders.
* The order panel of an unpaid order held for review reads "Under review" instead of "Paid".

= 0.3.1 =
* An amount and its currency ("23.00 EUR") always stay on one line in the coin tiles, the checkout notices and the order panel.
* On a wide checkout the coin tiles wrap to a second row instead of squeezing six into one row.

= 0.3.0 =
* One wording with every Liddie store plugin: coin names such as "USDT (Tron)", "Choose a coin", "Minimum 23.00 EUR" and the status words come from the shared term table.
* Coins below their minimum are disabled before the click, from the published minimum list.
* Official Litecoin colour for the LTC icon.
* The order panel shows the amount Liddie requested next to the order total and marks a difference.
* A refused settings save keeps what you typed, next to the error.
* Block themes: the order-received heading names the payment state (Expired, Cancelled, ...).
* The settings header wraps cleanly on narrow screens.

= 0.2.0 =
* Minimums are shown and explained in the store currency (EUR or USD), with the figure Liddie states; the checkout says so when no cryptocurrency can take the order.
* A paid order moved back to pending, on-hold or failed is never fulfilled a second time.
* Cancelling or refunding an order cancels its unfunded Liddie payment.
* The return page lets the payer pay again after an expired or cancelled payment.
* The order panel links to the payment in the Liddie dashboard and shows what is outstanding.
* Clearer settings errors, a warning when Liddie cannot reach the webhook address, and a link from the review alert to the flagged orders.
* Each order note is written once; uninstall clears every cached value.

= 0.1.0 =
* First release: classic and block checkout, HPOS, cryptocurrency picker with minimums, verified webhooks, return page and scheduled payment check, order panel, connection test.

== Upgrade Notice ==

= 0.3.2 =
Money-safety fix: a partly paid payment that ended is never offered for payment again, and the return page never offers a payment step when Liddie cannot be reached. Update every store.

= 0.3.1 =
Checkout layout fixes: amounts stay next to their currency and coin tiles wrap to a second row on wide screens.

= 0.3.0 =
Shared Liddie wording, coins below their minimum disabled before the click, and the invoiced amount on the order panel. Recommended for every store.

= 0.2.0 =
Minimums in the store currency, no second fulfilment of a paid order, and automatic cancellation of unfunded payments. Recommended for every store.

= 0.1.0 =
First release.
