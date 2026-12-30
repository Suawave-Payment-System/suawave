=== Suawave Payments ===
Contributors: suawave
Tags: crypto payment gateway, usdt, usdc, trc20, woocommerce
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 8.3
Stable tag: 1.1.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Crypto payment gateway for WooCommerce: accept USDT and USDC stablecoins on TRC20, BEP20, ERC20. No account, no API key, paid to your wallet.

== Description ==

Suawave Payments is a crypto payment gateway plugin for WooCommerce. Your customer pays in USDT or USDC, and each payment is forwarded straight to your own wallet, minus fees. There is no registration, no account and no API key: install the plugin, paste your wallet address, and you are done.

Everything else is automatic: the plugin talks to the Suawave API, builds the callback address of your shop, converts the order total when your store does not sell in USD, and downloads the Suawave signing key by itself. The order is marked paid only when Suawave sends a callback whose RSA signature verifies. A pending callback never pays an order.

= How a payment works =

1. The customer chooses the crypto payment method at checkout and places the order.
2. The thank-you page shows the exact amount, the deposit address, the network and a QR code. The order email repeats the amount and the address.
3. The customer sends the payment from any wallet or exchange that supports the network.
4. Once the network confirms the deposit, Suawave sends your shop a signed callback. The plugin checks the signature and marks the order paid. Suawave then forwards the payment to your wallet, minus fees.

= Supported tokens and networks =

* USDT on TRON: `trc20/usdt`
* USDT on BNB Smart Chain: `bep20/usdt`
* USDC on BNB Smart Chain: `bep20/usdc`
* USDT on Ethereum: `erc20/usdt`
* USDC on Ethereum: `erc20/usdc`

The shop offers every coin of each network you paste a wallet for, and the customer chooses one at checkout. Fees and minimum payments depend on the network: [see the fees](https://suawave.com/docs/fees.html).

= Features =

* One setting: your wallet address. Fill the TRON wallet for USDT TRC20, the BNB Smart Chain wallet for USDT and USDC BEP20, the Ethereum wallet for USDT and USDC ERC20, or several of them.
* When you accept more than one coin, the customer picks the coin at checkout (classic and block checkout).
* Shows the deposit address, the amount, the network and the minimum deposit on the thank-you page and in the order email, and a QR code on the thank-you page.
* The order screen shows the coin, the amount to pay, the deposit address and the deadline while the order waits for payment.
* Verifies every callback with the Suawave signing key (RSA-SHA256) before reading it. The key is fetched and cached automatically and renews itself if Suawave rotates it.
* Ignores repeated deliveries of the same callback.
* Keeps the order on hold after a partial payment and adds a later deposit to the running total.
* Calculates amounts as exact decimal strings, never as floating point numbers.
* Works with WooCommerce 8 or newer and declares compatibility with HPOS (custom order tables).
* Test mode against the Suawave test environment (mock chains, no real money).
* Has no bundled third-party code and no runtime dependencies.

== External services ==

This plugin relies on the Suawave payment gateway API, a third-party service operated by Suawave (https://suawave.com). The plugin cannot take payments without it. It needs no account and no API key.

What the service is used for: it gives each order a deposit address, reports the minimum deposit, converts the order total to the coin amount when the store currency is not USD, draws the payment QR code, publishes the public key that signs its callbacks, forwards every confirmed deposit to your wallet and calls your site back with the deposit status.

Which servers the plugin contacts:

* The live API `https://api.suawave.com`.
* The test environment `https://testapi.suawave.com` (mock chains, no real money), only while "Test mode" is on. In test mode the live API is not contacted.

What data is sent and when:

* When an order is placed: your wallet address for the coin the customer chose, the coin and network (for example `trc20/usdt`) and a callback URL of your site that contains the order number and a random nonce. The service answers with the deposit address and the minimum deposit.
* When the thank-you page shows the payment instructions: the deposit address and the amount, to draw the QR code.
* When an order is placed in a store currency other than USD: the order total and the store currency, to get the coin amount.
* When the plugin needs the signing key (first use, the settings page, or a callback that does not verify with the stored key, at most once every 5 minutes): a plain request to `/pubkey/` without any data.
* No customer name, e-mail address, phone number or postal address is ever sent. Like any HTTP request, each call reveals your server's IP address to the service.
* The service sends deposit status callbacks to your site's callback URL. The plugin accepts a callback only when its RSA signature verifies with the Suawave public key.

Service provider: Suawave, https://suawave.com
Terms of Service: https://suawave.com/terms
Privacy Policy: https://suawave.com/privacy
Documentation: https://suawave.com/docs

== Installation ==

1. In WordPress, open Plugins, Add New, search for "Suawave" and install Suawave Payments. You can also upload the zip there.
2. Activate the plugin.
3. Click "Settings" under Suawave Payments in the plugins list.
4. Paste your wallet address, tick "Enable" and save. Done.

You can paste a TRON wallet (USDT TRC20), a BNB Smart Chain wallet (USDT and USDC BEP20), an Ethereum wallet (USDT and USDC ERC20), or several. To try the checkout without real money first, tick "Test mode", and turn it off before taking real payments.

== Frequently Asked Questions ==

= Do I need an account or an API key? =

No. The plugin uses the public Suawave API, which needs no registration and no key.

= Which tokens and networks are supported? =

USDT on TRON (TRC20), BNB Smart Chain (BEP20) and Ethereum (ERC20), and USDC on BNB Smart Chain and Ethereum. Paste a wallet for each network you want to accept; every coin of that network is then offered at checkout.

= My store does not sell in USD. Does it still work? =

Yes. A USD store charges the order total 1:1 in the stablecoin. For any other store currency the plugin converts the order total with the Suawave rate when the order is placed.

= I used version 1.0. Do I need to change anything? =

No. After the update your payout address moves into the wallet field of its network, and the old API URL, public key and price fields are no longer needed. The plugin fetches the signing key by itself.

= What does it cost? =

The plugin is free. Suawave takes a service fee and a network fee from each payment before it forwards the rest to your wallet. The current fees and the minimum payment for each network are at https://suawave.com/docs/fees.html.

= How long does the customer have to pay? =

24 hours from the moment the deposit address is created. The order page shows the deadline. A payment sent after it is held and does not mark the order paid.

= What do I have to set up? =

Only your wallet address. The plugin uses the Suawave API at `https://api.suawave.com`, builds the callback address from your WordPress address, and downloads the Suawave signing key from `https://api.suawave.com/pubkey/` by itself. If your server cannot reach Suawave, the settings page says so and the payment method stays hidden at checkout until it can.

= How do I test without real money? =

Tick "Test mode" and save. The plugin then uses `https://testapi.suawave.com` (mock chains) with its own signing key, accepts only test callbacks (`livemode=0`) and marks each new order with a "Suawave test-mode order" note. A test deposit is made with `POST https://testapi.suawave.com/test_helpers/{ticker}/deposit/?callback=<the order's callback URL>`. With test mode off, test callbacks are refused and never mark an order paid.

= Can a customer pay less than the order total? =

A smaller confirmed deposit leaves the order on hold with a note. A later deposit is added to the running total, and the order is paid when the total reaches the order amount.

= Does it work without WooCommerce? =

Yes. The functions `suawave_create_invoice()` and `suawave_invoice_is_paid()` create an invoice and read its state from any plugin or theme.

= Why does the callback have no nonce? =

The callback is a signed server-to-server request from the API, not a form of a logged-in user. The RSA signature in the `x-ca-signature` header authenticates it instead.

== Screenshots ==

1. The payment method with the coin choice at checkout.
2. The amount, deposit address, network, deadline and QR code after the order is placed.
3. The plugin settings: your wallet addresses, title, description and test mode.
4. The payment box on the order screen while the order waits for payment.

== Changelog ==

= 1.1.2 =
* The order page updates when Suawave detects a payment and hides transfer instructions while the network confirms it. Plain WordPress invoices can display the same state.
* Checkout shows estimated confirmation times and network fee hints, with TRON and BNB Smart Chain ahead of Ethereum.
* Suawave marks the order paid as soon as the deposit is final and forwards the payment to your wallet after that. The order note names the network and the deposit transaction, says that the payout follows, and shows the payout transaction only when Suawave already sent it.

= 1.1.1 =
* A 0x wallet address in mixed upper and lower case must carry a valid EIP-55 checksum, the same check the gateway applies; a saved address that fails it is reported on the settings page.
* An order whose total or currency changed after its payment was quoted is no longer marked paid by a deposit for the old quote: the deposit is recorded, the order stays on hold with a note, and paying again quotes the current total.
* A waiting order keeps the callback address it was created with, so a later change of the shop URL, or an external origin set in 1.0.x, no longer makes its callbacks fail.
* Paying an order again keeps its coin; if the shop no longer has a wallet for that coin, the customer sees a clear message and the order is never switched to another coin.
* The settings page no longer fetches the signing key on every load; it keeps the 5-minute retry window and says when the next try is.

= 1.1.0 =
* The wallet address is the only setting: one field per network (TRON, BNB Smart Chain, Ethereum), each checked for the right address format.
* With more than one coin the customer picks the coin at checkout, in the classic and the block checkout.
* The Suawave signing key is fetched and cached automatically and renews itself after a key rotation. The API URL, public key, site origin and price fields are gone.
* A USD store charges 1:1, other store currencies are converted with the Suawave rate.
* Suawave logo in the payments list and at checkout, a Settings link in the plugins list, and a payment box on the order screen.
* Settings from 1.0.x carry over: the payout address moves into the wallet field of its network.

= 1.0.1 =
* After a partial payment the instructions show what is still to pay, or the minimum deposit when the rest is below it.
* The callback public key can be pasted as shown by the API.

= 1.0.0 =
* First release.

== Upgrade Notice ==

= 1.1.2 =
Shoppers see when a transfer is received, and available networks show estimated confirmation times and fee hints.

= 1.1.1 =
Mixed-case wallet addresses are checked with EIP-55, an order changed after its payment quote is no longer marked paid by the old quote, and waiting orders keep their callback address.

= 1.1.0 =
Setup is now one field: your wallet address. The signing key is fetched automatically, and your current payout address carries over.

= 1.0.1 =
After a partial payment the instructions show what is still to pay, or the minimum deposit when the rest is below it. The callback public key can be pasted as shown by the API.

= 1.0.0 =
First release.
