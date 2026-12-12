=== Orboni for Easy Digital Downloads ===
Contributors: orboni
Tags: crypto, cryptocurrency, usdt, bitcoin, easy digital downloads
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.7
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sell digital products for USDT, USDC, BTC, ETH and other coins, paid straight to your own wallets. Non-custodial: Orboni never holds your money.

== Description ==

Orboni adds "Crypto" to your Easy Digital Downloads checkout. The buyer presses Purchase, picks a coin on Orboni's payment page and pays from any wallet or exchange. The money goes straight to the wallet addresses you set in your Orboni dashboard; Orboni never receives, holds or forwards it. When the payment is final on the chain, the order is completed by itself: the receipt is emailed and the files unlock.

**What buyers can pay with**

* **USDT** on TRON, Ethereum, BNB Chain, Solana, TON, Polygon, Arbitrum, Optimism and Avalanche
* **USDC** on Ethereum, Base, Solana, Polygon, Arbitrum, Optimism, Avalanche, BNB Chain and Stellar
* **DAI** and **PYUSD**
* **BTC**, **ETH**, **BNB**, **SOL**, **TRX**, **POL**, **AVAX**, **LTC**, **DOGE**, **BCH**, **XRP**, **XLM** and TON's **GRAM**

The payment page offers only the coins you have set a wallet for in the Orboni dashboard.

**How it works**

* The buyer picks "Crypto" at checkout and is sent to Orboni's payment page, in their language, with the order's items and total in your store's currency.
* The page shows the exact amount in the chosen coin, an address and a QR code, and follows the transfer on the chain.
* Orboni tells your store with a signed webhook, and the order moves on: Processing while the payment confirms, then Completed once it is final.
* Without a webhook the plugin still reads the payment back when the buyer returns to your store, and checks again by itself ten minutes after the page opens and after it expires, until a day later, since Orboni still accepts a payment that arrives late. A payment still on its way or held for your review is checked, further apart, for up to 14 days. A paid order is checked for two more days, in case its payment leaves the chain.

**Built for real orders**

* Underpaid and reversed payments, and payments held for your review, put the order On Hold with a note, so no access is given by mistake. If money on its way, held, part paid, or paid short of a total that grew since, then leaves the chain or is never confirmed, the order is Pending again, or Abandoned once its payment page has run out, and you get an email. Such money on another payment page of a paid order, or on an order that is refunded or in the trash, gets a note and an email too, and the order is left as it is. An overpaid order is completed, and its note says how much arrived.
* An order paid through Orboni and then set back to another status gets a note and an email: saved from an order screen opened before the payment, asking you to set it back; changed on its screen otherwise, saying so; by another change, asking you to check it. Easy Digital Downloads' weekly clean-up of week-old pending orders never abandons such an order.
* An order whose payment page runs out with nothing paid is Abandoned, but not while the buyer may still be paying: when they had chosen a coin on that page, or on another payment page of the same order, the order stays Pending until an hour after that page's end, with a note, since a payment sent from an exchange can take that long to be seen.
* Once an order is paid, through Orboni, another payment method or by hand, its other payment pages are closed while nobody has begun paying them, so it cannot be paid twice. They are closed after your store has answered: when Orboni's webhook paid the order, by a background task a minute later (Action Scheduler, or WP-Cron where there is none). A page where the buyer has chosen a coin, or with money on its way, stays open: if it is paid as well, a note and an email ask you to send that payment back (an order you completed by hand takes it as its payment instead, with a note). Money held for your review or part paid on another page of a paid order, and more money after it was paid that Orboni's webhook reports, get a note and an email too. Part of a payment on a page that would still pay the order (one you completed by hand, or one whose money left the chain) is said as such: the page asks the buyer for the rest, and nothing is to be sent back yet.
* A buyer who comes back and presses Purchase again gets the same payment page while it has more than five minutes left, or whatever time it has left once they have chosen a coin on it, and a fresh one after that, or one for a cart that changed, which closes the page it replaces while nobody has begun paying it; an order left unpaid can be taken up again. If a payment has already arrived or is on its way, they see that order instead, or the page that asks for the rest of a part payment while it asks what the order comes to now. A buyer coming back from a payment page is never sent back to one that asks less than the order's total.
* The payment page's back link closes that page while nothing is paid and no coin is chosen on it, so a buyer who goes back to pay another way cannot pay it as well. A page where the buyer has chosen a coin is left open, since they may have sent the payment from an exchange, and a note says so. Orboni's payment page chooses the coin by itself when it offers a single coin on a single network, so then the back link leaves the page open. An order marked Failed or Abandoned, moved to the trash or deleted has its payment pages closed at Orboni while they could still be paid, so money sent to one later is held for your review instead of completing the order. A page with a payment already on its way is left open, and a note asks you to check it in the Orboni dashboard. When an order is marked Failed or Abandoned by anything but someone who manages your orders (the buyer's own failure page, Easy Digital Downloads' scheduled clean-up, another plugin), a page where the buyer has chosen a coin stays open, with a note, and is closed an hour after its end unless money is on its way on it. An order in the trash stays there whatever arrives on its pages: a note says what arrived, and money to send back emails you.
* Test keys let you try the whole flow before you take real payments.

Your store can sell in US dollars, euros, pounds, Swiss francs, złoty, Czech koruna, forints, lei, Danish, Swedish and Norwegian kroner, Icelandic krónur, lira, yen, won, yuan, Hong Kong and Singapore dollars, rupees, rupiah, ringgit, pesos (Philippine and Mexican), baht, shekels, Australian, New Zealand and Canadian dollars, reais, rand, hryvnias, Argentine and Chilean pesos, dirhams, riyals, Taiwan dollars and đồng. Orboni turns the price into dollars at the rate of the day (the European Central Bank's, or the market's for a currency the ECB does not publish), and the buyer pays that in the coin they pick. A payment is worth at least $1.

== Installation ==

1. Install and activate the plugin (Easy Digital Downloads 3.1 or later must be active).
2. Sign up at [orboni.com](https://orboni.com), add a project and set the wallet addresses you want to be paid to.
3. In the Orboni dashboard, under Developers → API keys, copy the secret key. Use a test key (`sk_test_…`) first.
4. In WordPress, go to Downloads → Settings → Payments → Orboni and paste the secret key. Then tick "Orboni (crypto)" under Downloads → Settings → Payments → General → Active Gateways.
5. In the Orboni dashboard, under Developers → Webhooks, add an endpoint with the address shown on the plugin's settings (`https://your-store.example/wp-json/orboni-edd/v1/webhook`) and paste its signing secret (`whsec_…`) into the plugin's settings.
6. Place a test order. Once it works, switch to your live key.

== Frequently Asked Questions ==

= Does Orboni hold my money? =

No. Buyers pay to the wallet addresses you set in your dashboard, and the money is yours from the moment it is on the chain. Orboni watches the chain and tells your store; it never has your keys or your coins.

= My store is not in US dollars. =

Orboni takes 37 currencies, listed above: the payment page shows the order's total in your store's currency, and the buyer pays its worth at the rate of the day. In a store with a currency outside the list crypto is not offered at checkout, and the settings page says so.

= What happens if a buyer sends too little or too much? =

Too little: the payment page asks for the rest, and the order is On Hold with a note. If the page expires part paid, the order stays On Hold for you to settle with the buyer. Too much: the order is completed, and a note says how much arrived in all; send the difference back from your own wallet. Only a payment far above the total (over twice it, and over $50 more) to a Bitcoin-style address is held for your review in the Orboni dashboard first, since it may be someone else's payment; the order stays On Hold until you accept it there.

= How do refunds work? =

The money is in your wallet, so you send a refund from there. Record it in the Orboni dashboard to keep your records and the buyer's receipt right.

= Where are the logs? =

Turn on "Debug log" in the plugin's settings, then look under Downloads → Tools → Debug Log for lines starting with "Orboni:". Errors are logged even with it off. Keys and signing secrets are never logged.

= Can I use one Orboni project for several stores? =

Yes. Each store adds its own webhook endpoint, and each one acts only on its own orders. A site that runs Orboni for WooCommerce too keeps the two apart.

== External services ==

This plugin connects to Orboni (https://orboni.com), the payment service it exists for. Without it the plugin does nothing.

* **When a buyer presses Purchase with "Crypto"**, the plugin sends Orboni the order's total and currency, the order's items and number, your store's name, the buyer's email address, the buyer's language, the addresses to return the buyer to, the order's id and a short hash of your site's address (to tell your stores apart). Orboni uses them to draw the payment page and to send the buyer a receipt.
* **When the buyer returns or presses Purchase again, when a webhook arrives, and in scheduled checks**, the plugin asks Orboni for the payment's status by its session id. The checks run after the payment page is opened and after it expires, until a day after it expires; while a payment is on its way or held for your review, for up to 14 days; for two days after the order is paid or taken back; and again later when one could not be finished, until three days after the page expires.
* **When the buyer leaves the payment page by its back link**, the plugin asks Orboni to close that page by its session id while nothing is paid and no coin is chosen on it, so it can no longer be paid. **When an order is paid, or a new payment page replaces one for a cart that changed**, the plugin reads the order's other payment pages (not one it last saw paid or run out) and asks Orboni to close each that is open with nothing paid and no coin chosen. **When an order is marked Failed or Abandoned, moved to the trash or deleted**, the plugin reads its payment pages (not one it last saw paid, or run out more than a day ago) and asks Orboni to close each that could still be paid and has no payment on its way. A page it left open then for the coin chosen on it is read again at its end, and asked to close an hour after it, while the order is still Failed or Abandoned and nothing is paid or on its way on that page.
* **Orboni sends your store webhooks** about the payment to `/wp-json/orboni-edd/v1/webhook`, signed with your endpoint's secret.
* The buyer pays on Orboni's own payment page at `https://orboni.com/pay/…`.

Every request carries your Orboni secret key. Orboni's [Terms of Service](https://orboni.com/page/terms-of-service) and [Privacy Policy](https://orboni.com/page/privacy-policy) apply.

== Screenshots ==

1. "Crypto" at checkout.
2. Orboni's payment page: the coin, the amount, the address and its QR code.
3. The plugin's settings in Downloads → Settings → Payments → Orboni.
4. An order paid with crypto, with Orboni's notes.

== Changelog ==

= 1.0.7 =
* Payment pages are now marked with your site's home address as saved in WordPress, not as a language plugin (WPML's language folders, say) or a request over https gives it, so a payment made while the buyer browsed in another language is still recognised as your store's. Pages made by earlier versions are still recognised.
* An order whose payment page runs out with nothing paid is no longer abandoned while the buyer may still be paying: a page where they had chosen a coin, the one that ran out or another page of the same order, keeps the order Pending until an hour after that page's end, with a note. A page closed or held for review in the Orboni dashboard does not hold it.
* A buyer coming back from a payment page, or pressing Purchase again after part of a payment, is no longer sent back to a page that asks less than the order now totals.
* What the buyer is told on coming back is true of the order: an order you set back after its payment says the payment was received, one you put On Hold with nothing paid says the payment has not been seen yet, and one whose payment left the chain says it did not go through.
* When your site cannot send an email to its admin (a mailer that refuses it), the log says it could not be sent, instead of saying it was emailed.

= 1.0.6 =
* An order paid through Orboni and then set back to Pending (by an order screen opened before the payment, say) is no longer abandoned by Easy Digital Downloads' weekly clean-up of week-old pending orders.
* A change made on a paid order's screen is told apart: a screen opened before the payment and saved after it asks you to set the order back to Completed; a screen opened after the payment gets a note and an email saying that the status was changed there.
* When an order is marked Failed or Abandoned by anything but someone who manages your orders (the buyer's own failure page, a scheduled task, another plugin), a payment page where the buyer has chosen a coin is no longer closed at once: it stays open, with a note, since the buyer may have sent the payment from an exchange, and is closed an hour after its end unless money is on its way on it. An order you mark so still has the page closed.
* Money on its way or held for your review on another payment page of a paid order, or on an order that is refunded or in the trash, that then leaves the chain or is never confirmed is now noted, with an email.
* An order in the trash is no longer taken out of it by money arriving on its payment page: what arrived is noted, the order stays in the trash, and money to send back (a payment in full included) emails you. Money held for your review on the page of a refunded or revoked order gets a note that the order no longer waits for a payment.
* When Orboni's webhook pays an order, its other payment pages are closed by a background task a minute later, so Orboni gets its answer at once. In other requests they are closed after the page is sent to the browser. A close that the database refuses to keep is now written to the debug log; one that the background queue does not take is logged too and done by the next scheduled check.
* Uninstalling also removes the closes kept for later, their background task and the orders' locks.

= 1.0.5 =
* When money that was on its way, held for your review, part paid, or paid short of a total that grew since, leaves the chain or is never confirmed, the order no longer stays On Hold or Processing for good: it is Pending again, or Abandoned once its payment page has run out, as an unpaid order is. A note says what happened, and you get an email.
* The payment page's back link no longer closes a page where the buyer has chosen a coin, since they may have sent the payment from an exchange (it stays open, with a note, once), nor one past its time. Pressing Purchase again goes back to a page with a coin chosen instead of opening a second one beside it.
* A payment page of another site or another order (in a copy of your site's database, say) is never closed from your store.
* A paid order set back to another status gets a note and an email: from its screen, as one opened before the payment and saved after it does, asking you to set it back; by another change, asking you to check it.
* Long product names are shortened for the payment page without PHP's mbstring extension, which WordPress does not require.
* Once an order is paid (through Orboni, another payment method or by hand), its other payment pages are closed while nobody has begun paying them, and so is a page replaced for a cart that changed, so the order cannot be paid twice. A page where the buyer has chosen a coin, or with money on its way, stays open.
* A second payment on an order already paid ("paid as well"), more money after it was paid (as Orboni's webhook reports it), and money held for your review or part paid on another of its payment pages now email you too, besides the note on the order. Part of a payment on a page that would still pay the order is said as such, with nothing to send back yet.

= 1.0.4 =
* The buyer's way back from the payment page names that page, and it is read first. While it can still be paid, the buyer is sent back to it, never to a newer one, and the cart is kept.
* The payment page's back link closes that page, and no other, so a buyer who goes back to pay another way cannot pay it as well. The order stays pending, to be paid again.
* When the order's payment page cannot be read, pressing Purchase again asks the buyer to try again in a minute, instead of opening a second page beside one that may have money on it. Only a page Orboni does not have is replaced.
* Scheduled checks go on until a day after the payment page expires, since Orboni still accepts a payment that arrives late. Before, they stopped an hour after it. A payment on its way or held for your review is checked, further apart, for up to 14 days.
* A check that fails while a payment is on its way, part paid or held for your review is tried again for as long as that payment is checked, not only for three days. A page Orboni does not know (after switching between test and live keys, say) is no longer read again every few minutes, and its webhook is answered as handled.
* An order marked Failed or Abandoned, moved to the trash or deleted (by you, Easy Digital Downloads' weekly clean-up of old pending orders or another plugin) has its payment pages closed at Orboni while they could still be paid (since 1.0.6, when anyone but you marks it Failed or Abandoned, a page where the buyer has chosen a coin stays open until an hour after its end): open, or expired less than a day ago and not held for review. Money sent to one then is held for your review in the Orboni dashboard. A note says so, or asks you to close the page there when that could not be done. A page with money on its way, part paid while open, or paid and not recorded yet is never closed, since that would hold the payment for review: a note asks you to check it in the Orboni dashboard. A page that cannot be read is not closed either: a note names it. A page last seen paid, or run out more than a day ago, is not asked about, so the weekly clean-up and putting many old orders in the trash send nothing to Orboni. When Orboni does not answer, the change waits five seconds at most, not for each page. An order abandoned because its page ran out with nothing paid keeps that page, so a late payment still completes it.

= 1.0.3 =
* When the money that paid an order left the chain and the buyer then pays another payment page of that order, that payment completes the order. 1.0.2 added a note to send it back.

= 1.0.2 =
* When the order, its transaction or its items could not be updated, the payment is tried again for about three days: by the webhook, the buyer's return or a scheduled check. Before, that update could be lost.
* When another plugin stops a purchase half-way, the files are unlocked, the receipt is sent and a note says what to check. Actions that had begun are not run twice.
* Scheduled checks find a payment that left the chain, for two days after the order is paid, also when the webhook was lost. They also find a payment made on an earlier payment page.
* Pressing Purchase again when a payment has arrived or is on its way shows that order, or the page that asks for the rest, instead of a new payment page.
* A payment is recorded when the buyer had gone back and chosen another payment method. If the order was paid that way as well, a note says so.
* On Easy Digital Downloads 3.1, an order taken up again has the payment method the buyer chose last, so it is not abandoned while it waits for that one.
* When another payment completed the order while this one could not be recorded, its transaction is kept and a note says the order was paid twice.
* When an order was completed by hand before its payment was recorded, the payment is added to it. Before, a note could ask you to send that payment back.
* An amount Orboni does not take is named at checkout, instead of "not available right now".
* Uninstalling removes the plugin's scheduled checks, and Orboni as the default gateway.

= 1.0.1 =
* The notice that Easy Digital Downloads 3.1 or later is needed shows on the Plugins screen only.

= 1.0.0 =
* First release: prices in 37 currencies, signed webhooks, read-backs without a webhook, Easy Digital Downloads' order recovery.
