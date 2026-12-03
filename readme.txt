=== Orboni for Easy Digital Downloads ===
Contributors: orboni
Tags: crypto, cryptocurrency, usdt, bitcoin, easy digital downloads
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.4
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

* Underpaid and reversed payments, and payments held for your review, put the order On Hold with a note, so no access is given by mistake. An overpaid order is completed, and its note says how much arrived.
* A buyer who comes back and presses Purchase again gets the same payment page while it has more than five minutes left, and a fresh one after that; an order left unpaid can be taken up again. If a payment has already arrived or is on its way, they see that order instead, or the page that asks for the rest of a part payment.
* The payment page's back link closes that page, so a buyer who goes back to pay another way cannot pay it as well. An order marked Failed or Abandoned, moved to the trash or deleted has its payment pages closed at Orboni while they could still be paid, so money sent to one later is held for your review instead of completing the order. A page with a payment already on its way is left open, and a note asks you to check it in the Orboni dashboard.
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
* **When the buyer leaves the payment page by its back link**, the plugin asks Orboni to close that page by its session id, so it can no longer be paid. **When an order is marked Failed or Abandoned, moved to the trash or deleted**, the plugin reads its payment pages (not one it last saw paid, or run out more than a day ago) and asks Orboni to close each that could still be paid and has no payment on its way.
* **Orboni sends your store webhooks** about the payment to `/wp-json/orboni-edd/v1/webhook`, signed with your endpoint's secret.
* The buyer pays on Orboni's own payment page at `https://orboni.com/pay/…`.

Every request carries your Orboni secret key. Orboni's [Terms of Service](https://orboni.com/page/terms-of-service) and [Privacy Policy](https://orboni.com/page/privacy-policy) apply.

== Screenshots ==

1. "Crypto" at checkout.
2. Orboni's payment page: the coin, the amount, the address and its QR code.
3. The plugin's settings in Downloads → Settings → Payments → Orboni.
4. An order paid with crypto, with Orboni's notes.

== Changelog ==

= 1.0.4 =
* The buyer's way back from the payment page names that page, and it is read first. While it can still be paid, the buyer is sent back to it, never to a newer one, and the cart is kept.
* The payment page's back link closes that page, and no other, so a buyer who goes back to pay another way cannot pay it as well. The order stays pending, to be paid again.
* When the order's payment page cannot be read, pressing Purchase again asks the buyer to try again in a minute, instead of opening a second page beside one that may have money on it. Only a page Orboni does not have is replaced.
* Scheduled checks go on until a day after the payment page expires, since Orboni still accepts a payment that arrives late. Before, they stopped an hour after it. A payment on its way or held for your review is checked, further apart, for up to 14 days.
* A check that fails while a payment is on its way, part paid or held for your review is tried again for as long as that payment is checked, not only for three days. A page Orboni does not know (after switching between test and live keys, say) is no longer read again every few minutes, and its webhook is answered as handled.
* An order marked Failed or Abandoned, moved to the trash or deleted (by you, Easy Digital Downloads' weekly clean-up of old pending orders or another plugin) has its payment pages closed at Orboni while they could still be paid: open, or expired less than a day ago and not held for review. Money sent to one then is held for your review in the Orboni dashboard. A note says so, or asks you to close the page there when that could not be done. A page with money on its way, part paid while open, or paid and not recorded yet is never closed, since that would hold the payment for review: a note asks you to check it in the Orboni dashboard. A page that cannot be read is not closed either: a note names it. A page last seen paid, or run out more than a day ago, is not asked about, so the weekly clean-up and putting many old orders in the trash send nothing to Orboni. When Orboni does not answer, the change waits five seconds at most, not for each page. An order abandoned because its page ran out with nothing paid keeps that page, so a late payment still completes it.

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
