=== Suawave Payments ===
Contributors: suawave
Tags: crypto payment gateway, usdt, usdc, trc20, woocommerce
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 8.3
Stable tag: 1.0.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Crypto payment gateway for WooCommerce: accept USDT and USDC stablecoins on TRC20, BEP20, ERC20. No account, no API key, paid to your wallet.

== Description ==

Suawave Payments is a crypto payment gateway plugin for WooCommerce. Your customer pays in USDT or USDC, and the payment is forwarded to your own wallet, minus fees. There is no registration, no account and no API key: you enter your wallet address, choose a token and network, and paste one public key.

The order is marked paid only when the API sends a callback whose RSA signature verifies. A pending callback never pays an order.

= How a payment works =

1. The customer chooses the crypto payment method at checkout and places the order.
2. The thank-you page shows the exact amount, the deposit address, the network and a QR code. The order email repeats the amount and the address.
3. The customer sends the payment from any wallet or exchange that supports the network.
4. Once the network confirms the deposit, Suawave forwards it to your wallet, minus fees, and sends your shop a signed callback. The plugin checks the signature and marks the order paid.

= Supported tokens and networks =

* USDT on TRON: `trc20/usdt`
* USDT on BNB Smart Chain: `bep20/usdt`
* USDC on BNB Smart Chain: `bep20/usdc`
* USDT on Ethereum: `erc20/usdt`
* USDC on Ethereum: `erc20/usdc`

The shop offers one token and network at a time, and you can change it in the settings. Fees and minimum payments depend on the network: [see the fees](https://suawave.com/docs/fees.html).

= Features =

* Shows the deposit address, the amount, the network and the minimum deposit on the thank-you page and in the order email, and a QR code on the thank-you page.
* Verifies every callback with the API public key (RSA-SHA256) before reading it.
* Ignores repeated deliveries of the same callback.
* Keeps the order on hold after a partial payment and adds a later deposit to the running total.
* Calculates amounts as exact decimal strings, never as floating point numbers.
* Works with WooCommerce 8 or newer and declares compatibility with HPOS (custom order tables).
* Test mode against the Suawave test environment (mock chains, no real money) with its own callback public key.
* Has no bundled third-party code and no runtime dependencies.

== External services ==

This plugin relies on the Suawave payment gateway API, a third-party service operated by Suawave (https://suawave.com). The plugin cannot take payments without it. It needs no account and no API key.

What the service is used for: it gives each order a deposit address, reports the minimum deposit, converts the order total to the asset amount when the "convert" price mode is on, draws the payment QR code, forwards every confirmed deposit to your payout address and calls your site back with the deposit status.

Which servers the plugin contacts:

* The live API at the "Gateway API base URL" you configure, by default `https://api.suawave.com`.
* The test environment `https://testapi.suawave.com` (mock chains, no real money), only while "Test mode" is on. In test mode the live API is not contacted.

What data is sent and when:

* When an order is placed: the payout address you configured, the asset and chain (for example `trc20/usdt`) and a callback URL of your site that contains the order number and a random nonce. The service answers with the deposit address and the minimum deposit.
* When the thank-you page shows the payment instructions: the deposit address and the amount, to draw the QR code.
* When an order is placed with the "convert" price mode: the order total and the store currency, to get the asset amount.
* No customer name, e-mail address, phone number or postal address is ever sent. Like any HTTP request, each call reveals your server's IP address to the service.
* The service sends deposit status callbacks to your site's callback URL. The plugin accepts a callback only when its RSA signature verifies with the public key you configured.

Service provider: Suawave, https://suawave.com
Terms of Service: https://suawave.com/terms
Privacy Policy: https://suawave.com/privacy
Documentation: https://suawave.com/docs

== Installation ==

1. In WordPress, open Plugins, Add New, search for "Suawave" and install Suawave Payments. You can also upload the zip there, or copy the `suawave-payments` folder to `/wp-content/plugins/`.
2. Activate the plugin.
3. Open WooCommerce, Settings, Payments, Suawave payment.
4. Enter the gateway API base URL, the asset and chain (for example `trc20/usdt`), your payout address and the gateway public key.
5. Make sure your site is reachable by the gateway over HTTPS.
6. Optional: tick "Test mode" and paste the test callback public key to try the checkout on the test environment first. Turn test mode off before taking real payments.

== Frequently Asked Questions ==

= Do I need an account or an API key? =

No. The plugin uses the public Suawave API, which needs no registration and no key.

= Which tokens and networks are supported? =

USDT on TRON (TRC20), BNB Smart Chain (BEP20) and Ethereum (ERC20), and USDC on BNB Smart Chain and Ethereum. Enter the ticker in the "Asset and chain" setting, for example `trc20/usdt`.

= What does it cost? =

The plugin is free. Suawave takes a service fee and a network fee from each payment before it forwards the rest to your wallet. The current fees and the minimum payment for each network are at https://suawave.com/docs/fees.html.

= How long does the customer have to pay? =

24 hours from the moment the deposit address is created. The order page shows the deadline. A payment sent after it is held and does not mark the order paid.

= Where do I get the callback public key? =

Run `curl https://api.suawave.com/pubkey/` once and paste the `pubkey` value in the settings as shown. The `\n` sequences and the surrounding quotes are accepted.

= How do I test without real money? =

Tick "Test mode" and paste the `pubkey` field of `https://testapi.suawave.com/pubkey/` into "Test callback public key". The plugin then uses `https://testapi.suawave.com` (mock chains), accepts only test callbacks (`livemode=0`) and marks each new order with a "Suawave test-mode order" note. A test deposit is made with `POST https://testapi.suawave.com/test_helpers/{ticker}/deposit/?callback=<the order's callback URL>`. With test mode off, test callbacks are refused and never mark an order paid.

= Can a customer pay less than the order total? =

A smaller confirmed deposit leaves the order on hold with a note. A later deposit is added to the running total, and the order is paid when the total reaches the order amount.

= Does it work without WooCommerce? =

Yes. The functions `suawave_create_invoice()` and `suawave_invoice_is_paid()` create an invoice and read its state from any plugin or theme.

= Why does the callback have no nonce? =

The callback is a signed server-to-server request from the API, not a form of a logged-in user. The RSA signature in the `x-ca-signature` header authenticates it instead.

== Screenshots ==

1. The payment method at checkout.
2. The amount, deposit address, network, deadline and QR code after the order is placed.
3. The plugin settings: token and network, and your payout address.
4. The plugin settings: callback public key and test mode.

== Changelog ==

= 1.0.1 =
* After a partial payment the instructions show what is still to pay, or the minimum deposit when the rest is below it.
* The callback public key can be pasted as shown by the API.

= 1.0.0 =
* First release.

== Upgrade Notice ==

= 1.0.1 =
After a partial payment the instructions show what is still to pay, or the minimum deposit when the rest is below it. The callback public key can be pasted as shown by the API.

= 1.0.0 =
First release.
