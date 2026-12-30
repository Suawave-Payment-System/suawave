# Suawave Payments for WooCommerce

A WooCommerce payment gateway (also usable from plain WordPress) that takes USDT and USDC payments through Suawave and forwards each one straight to the merchant's own wallet. The merchant only pastes a wallet address. At checkout the plugin creates a deposit address, shows the exact amount, the address and a QR code, and marks the order paid only when Suawave sends a callback whose RSA signature checks out.

## Requirements

- WordPress 6.0 or newer, PHP 8.3 or newer with the `bcmath` and `openssl` extensions.
- WooCommerce 8 or newer for the checkout gateway. Plain WordPress works without it (see the end).
- Your site must be reachable from the internet over HTTPS, and it must be able to open outgoing HTTPS connections to `api.suawave.com` (and `testapi.suawave.com` in test mode).

## Install

1. In WordPress admin, go to Plugins > Add New, search "Suawave", install Suawave Payments and activate it.
2. Click Settings under the plugin name (or open WooCommerce > Settings > Payments > Suawave Payments).
3. Paste your wallet address, tick Enable, save. Done.

Alternatively, install the repository zip:

1. Run `make integrations-package` in the repository root and take `dist/integrations/suawave-payment.zip`; it contains `suawave-payments/suawave-payment.php`, `readme.txt`, `includes/` and the files in `assets/` (`assets/blocks.js`, `assets/payment-status.js`, `assets/suawave-icon.png`, `assets/suawave-logo.png`). The plugin has no runtime dependencies. The wordpress.org images are in `.wordpress-org/`.
2. WordPress admin, Plugins, Add New, Upload Plugin. Activate it.
3. WooCommerce, Settings, Payments, Suawave Payments.

## Settings

| Setting | Meaning |
|---|---|
| Enable | Shows the payment method at checkout. |
| TRON wallet (USDT TRC20) | Your own TRON address (`T...`, 34 characters, base58 with checksum). Turns on USDT TRC20. |
| BNB Smart Chain wallet (USDT, USDC BEP20) | Your own BNB Smart Chain address (`0x` and 40 hex digits; mixed case must match the EIP-55 checksum). Turns on USDT and USDC BEP20. |
| Ethereum wallet (USDT, USDC ERC20) | Your own Ethereum address (`0x` and 40 hex digits; mixed case must match the EIP-55 checksum). Turns on USDT and USDC ERC20. |
| Title, Description | What the customer sees at checkout. Defaults: "Pay with crypto" and a one-line hint. |
| Test mode | Off by default. See [Test mode](#test-mode). |

Fill one wallet or more. Every coin of a network with a wallet is offered. With one coin the customer sees no choice; with several, the checkout (classic and block) shows a "Pay with" list and the order uses the chosen coin. An address in the wrong format is refused on save and the old value stays. A `0x` address in all lower or all upper case is accepted; one that mixes upper and lower case must carry a valid EIP-55 checksum (Keccak-256), the same check the gateway applies. A saved address that fails the check (for example one saved with 1.1.0) is reported on the settings page and its coins are not offered.

Everything else is automatic:

- API: `https://api.suawave.com`, or `https://testapi.suawave.com` in test mode. Not configurable.
- Callback URL: built from the WordPress home URL for each order. Each payment attempt keeps the origin its callback URL was built with (`_suawave_callback_origin`), and `GET` callbacks are verified against that stored origin, so a later change of the home URL does not break waiting orders.
- Amount: a USD store charges the order total 1:1 in the stablecoin. Any other store currency is converted with the Suawave rate (`GET {base}/{ticker}/convert/`) when the order is placed.
- Signing key: fetched from `{base}/pubkey/`, see [Signing key](#signing-key).

The gateway shows at checkout only when at least one valid wallet is set and the signing key is available. The settings page says so when either is missing.

## Signing key

- The plugin downloads the `pubkey` field of `{base}/pubkey/` over HTTPS (`wp_safe_remote_get`, no redirects), normalizes it, and accepts it only when it is an RSA key of at least 2048 bits. The `livemode` field must match the mode: `livemode=0` from the test environment in test mode, no `livemode` in live mode.
- The key is cached in the option `suawave_callback_key_live` or `suawave_callback_key_test` (not autoloaded), so live and test keys never mix.
- Every download first claims a per-mode refresh slot (`suawave_key_refresh_live` or `suawave_key_refresh_test`) with one atomic `INSERT IGNORE` or conditional `UPDATE` on the options table, so concurrent requests never fetch together and the key is downloaded at most once every 5 minutes per mode. The settings page uses the same 5-minute slot; while it is taken the page says when the next try is.
- Without a cached key, checkout and the callback endpoint try to fetch it through the slot. Until a key is cached the payment method is hidden and every callback is refused with `401`.
- Once a key is cached it is pinned: it is never replaced on a normal request. When a callback fails verification with the pinned key, the plugin fetches the published key again through the slot. A key different from the pinned one is kept as a candidate (in the same option, separate per mode), and every failing callback is then checked against the candidate too, also while the slot is still taken. The candidate becomes the pinned key only when a callback verifies with it. A gateway key rotation therefore heals on the first genuine callback even right after a forged one, and a forged callback never changes the pinned key or an order.
- Settings from 1.0.x: the old pasted keys are ignored and removed; the key is fetched instead.

## Test mode

The Suawave test environment at `https://testapi.suawave.com` runs the same API on mock chains: no real money moves. Its callbacks are signed with a separate key and carry the field `livemode=0`; production callbacks never carry `livemode`.

- Test mode on: every API call goes to `https://testapi.suawave.com`, callbacks are verified with the test key (fetched from `https://testapi.suawave.com/pubkey/`), and a signed callback without `livemode=0` is refused with `403` and changes nothing.
- Test mode off: `https://api.suawave.com` and the live key are used, and a signed callback carrying `livemode=0` is refused with `403` and changes nothing, so a test deposit can never mark a real order paid.
- An order created while test mode is on gets the note "Suawave test-mode order ... No real funds" and the meta `_suawave_test_mode=yes`. The settings page shows a warning while test mode is on.
- To pay a test order, call `POST https://testapi.suawave.com/test_helpers/{ticker}/deposit/?callback=<the order's callback URL>` (optional `&value=<decimal>`, default the minimum); the deposit then flows through the normal signed pending and confirmed callbacks. `GET https://testapi.suawave.com/test_helpers/{ticker}/deposits/?callback=...` lists the simulated deposits. The callback URL is the one the plugin sent on create (`https://shop.example/?suawave_callback=1&src=woo&order=<id>&nonce=<nonce>`, the nonce is the order meta `_suawave_nonce`).

Turn test mode off before taking real payments.

## What happens

1. The customer picks the coin (when more than one is offered) and places the order. The plugin calls `GET {base}/{ticker}/create/` with the wallet of that coin's network and a callback URL of the form `https://shop.example/?suawave_callback=1&src=woo&order=<id>&nonce=<random>` and `pending=1`. It checks the order amount against the minimum deposit the gateway returns and refuses a smaller order.
2. The order goes on hold. The admin order screen shows a "Suawave payment" box with the coin, the amount still to pay, the deposit address and the deadline (HPOS and posts storage). The thank-you page, the order detail page in the customer account and the order email (HTML and plain text) show the amount, the address, the network, the minimum deposit and the payment deadline. The thank-you and order detail pages also show a QR code.
3. The gateway calls the callback URL for each deposit. The plugin verifies `x-ca-signature` first, then handles the event:
   - Pending callback (`pending=1`): adds a note only. The order is never marked paid from it.
   - Confirmed callback (`pending=0`): adds `value_coin` to the amount received so far. When the total reaches the order amount the order is paid with WooCommerce `payment_complete`. A smaller payment leaves the order on hold with a note, and a later deposit (it has its own `uuid`) tops it up.
4. The plugin answers `200` with `*ok*`.

## Payment window

The gateway answers the create call with `expires_at`; the plugin stores it with the order (`_suawave_expires_at`) and shows it in the shop timezone. Once it passes, every surface (thank-you page, order detail page, HTML and plain-text email) shows "payment window closed" with the order number instead of the address and QR code; a paid order shows "Payment received" and never the address. The address stays on the order so an on-time deposit that the gateway finalizes after the deadline still matches.

- When the window closes without a confirmed payment (a single cron event at the deadline, also checked whenever the instructions render), the plugin adds one note for that attempt and moves the order from on hold to pending payment, which releases its stock and makes the customer's Pay link reach the gateway again. If a deposit was already detected on that attempt the order stays on hold with a note instead. WooCommerce's "Hold stock" setting cancels pending orders that stay unpaid longer than its limit.
- Paying again issues a new attempt with a new nonce and a new deposit address in the same coin as before; the Pay page shows that coin instead of a choice. If the shop has no valid wallet for that coin's network any more, paying again fails with a message to the customer and an order note, and the order is never switched to another coin. The previous attempt is kept on the order as superseded (`_suawave_previous_attempts`). Supersession runs in the same locked transaction as the callbacks, and a renewal is abandoned when the order was paid in the meantime.
- Callbacks take the order lock first, then match the nonce and `address_in` to an attempt of the order (current or superseded). Inside the lock every decision (attempt match, paid state, expiry note, renewal) uses a fresh read: the order object cache, the post cache and the HPOS datastore caches (`orders_data`, `orders_meta`, through `OrdersTableDataStore::clear_cached_data` and, because that skips the meta cache when no `orders_data` entry existed, `OrdersTableDataStoreMeta::clear_cached_data` directly) are cleared and its meta is read with `read_meta_data(true)`; reads before the lock only decide whether to try. While the order is unpaid, a confirmed deposit to any of its attempts counts and can pay it; the paying attempt is recorded (`_suawave_paid_nonce`, `_suawave_paid_address`). Once the order is paid, every further confirmed callback, for any attempt, only adds a note ("payment received on a previous attempt, reconcile") and never changes the status; a paid order is never paid again, renewed or returned to on hold.
- All plugin meta keys start with an underscore, so WordPress treats them as protected: they are not shown to customers or in the custom fields box. The WooCommerce order REST API that serializes order meta needs shop staff credentials.

Only a confirmed callback pays an order. Nothing the browser sends (return URL, query string) changes an order.

## Callback verification

- `GET` callbacks are verified over the origin stored on the payment attempt (or the current home URL origin) plus `REQUEST_URI` byte for byte; an attempt made before 1.1.1 has no stored origin and is checked against the external origin configured in 1.0.x (kept in the option `suawave_legacy_external_origin` when 1.0.x settings are migrated) and the current home URL origin; `POST` (form or JSON) over the raw body. The scheme is base64 RSA-SHA256, PKCS#1 v1.5, using `openssl_verify`.
- A missing, malformed or wrong signature, a key that cannot be parsed or is shorter than 2048 bits, an unsupported method and a body over 64 KB all answer `401` and change nothing.
- After verification the plugin checks that the order id and nonce in the URL belong to an order paid with this gateway (`404` otherwise) and that `address_in` and `coin` in the signed data match what was stored for that order (`400` otherwise). A confirmed callback whose `value_coin` is not a plain decimal string is `400`.
- Everything for one callback runs in a single database transaction that first locks the order's totals row (`SELECT ... FOR UPDATE`, isolation `READ COMMITTED`): the `uuid` is claimed with a unique insert, the running total and the list of counted deposit transactions are read from that locked row, the new total is computed, the order is updated and the row is written, then `COMMIT`. Two callbacks for one order therefore run one after the other and exactly one of them makes the paid transition. A failure rolls back the whole transaction including the `uuid` claim, so the gateway's retry applies it. The database tables must be InnoDB (the WordPress default).
- A repeated delivery of the same `uuid` is acknowledged with `200 *ok*` and does nothing. The `uuid` is the only deduplication identity: one chain transaction can carry several transfers to the same address, each delivered under its own `uuid` with the same `txid_in`, so a repeated `txid_in` under a new `uuid` is a real deposit and is credited. The `txid_in` values are only recorded in the totals row for operator visibility.
- After verification the `livemode` field of the signed data must match the mode: `livemode=0` only in test mode, no `livemode=0` in live mode. A mismatch answers `403` and changes nothing.
- Answers: `200 *ok*`, `400` malformed or mismatching, `401` bad signature, `403` test callback in live mode or live callback in test mode, `404` unknown order, `500` storage failure, `503` the order lock could not be taken (the gateway retries).

## Money handling

Amounts are decimal strings from the order total to the gateway call to the callback. Comparison and addition use `bcmath` on strings. No PHP float, `floatval` or `number_format` touches an amount. A USDT or USDC amount and the minimum deposit are shown rounded up to 6 decimals (never half up) on the thank-you page, the order page and both emails, and the QR code request carries the same shown amount, so a customer who pays it always covers the stored amount (for example a converted `12.011183118544993788` shows as `12.011184`); the callback is matched against the exact stored amount. Received totals and order notes show exact values without trailing zeros.

The order total goes to the gateway exactly as WooCommerce stores it, with all the decimals of the shop currency (a `10.123` KWD order converts `10.123`). Each payment attempt keeps the order total and currency it was quoted for (`_suawave_quote_total`, `_suawave_quote_currency`). The order is paid when the confirmed deposits in the coin of its current attempt (the same ticker, summed over the current and any superseded attempt) reach the amount of the current attempt, and the current attempt's quote still matches the order total and currency. The amounts of superseded attempts are never the target: after a renewal at a new rate only the new amount counts. A deposit in another coin is recorded with a note for a manual check and never counts. When the order was edited after the quote (for example raised from 25 to 100 while it waited for payment), a deposit covering the old quote is recorded but the order stays on hold with a note; setting the order to pending payment lets the customer pay again with a new quote for the current total, the deposits already received in that coin count towards it, and the order is paid at once when they already cover it. An attempt made before 1.1.1 has no stored quote: it pays only while the order is in USD and its total equals the requested amount (the 1:1 rate); otherwise the deposit is recorded and the order is held with a note asking to check it.

## QR code

The QR code is a PNG that your gateway renders at `GET {base}/{ticker}/qrcode/` (the gateway's own no-cost endpoint) and is shown as an inline `data:image/png` image after the plugin has checked that it really is a PNG data URI. Nothing is bundled, no third-party service is called and no extra license applies. If the endpoint fails, the page shows the address and amount without the image.

## Test it

Unit tests (PHPUnit, dev dependency only):

```
composer install
vendor/bin/phpunit
```

They cover the signature verifier (known-good GET and POST vectors made with the openssl CLI, bad signature, signature over reordered or re-serialized bytes, wrong origin, missing header, unparseable and too-short keys), idempotent repeated deliveries, `uuid` replays, an unverified callback leaving the order untouched, a pending callback never paying, the signing key fetch, cache, pinning and rotation, wallet address validation, coin choice, the 1.0.x settings migration and the admin order box.

Mock-mode end to end, run by hand and not part of `phpunit`:

```
php bin/mock-payment.php <base_url> <api_key|-> --payout=<address> [--ticker=trc20/usdt] [--amount=<decimal>]
```

The public API needs no key, so `<api_key>` is accepted for symmetry and not used; pass `-`. Against `https://testapi.suawave.com` the script sees `livemode=0` on `/pubkey/` and verifies in test mode. The script fetches `/pubkey/`, listens on `--callback-host`:`--callback-port` (default `127.0.0.1:18089`), creates an address with a callback to itself, waits for the confirmed callback, verifies it with the plugin's own verifier and processor, then checks that a forged signature is refused with `401` and that a replayed `uuid` is acknowledged without a second credit. It exits `0` on success. The gateway must be able to reach the callback host and port, and in mock mode must allow that destination. For the deposit either make it yourself on the mock chain, or let the script do it with `--control-url=http://127.0.0.1:<mock control port> --chain=<chain key> --contract=<token contract> --decimals=<n>`, which posts a `deposit` and an `advance` to `POST /mock/control` (loopback only).

## Plain WordPress

Without WooCommerce, set the same options (`update_option('woocommerce_suawave_settings', [...])` with one or more of the keys `wallet_tron`, `wallet_bsc`, `wallet_eth`, and optionally `test_mode` set to `yes`) and call:

```php
$invoice = suawave_create_invoice('invoice-42', '25.50');
$invoice = suawave_create_invoice('invoice-43', '25.50', 'bep20/usdc');
```

Without a ticker the first offered coin is used. It returns the address, amount, minimum and QR data URI to show. When the confirmed deposits cover the amount, the action `suawave_invoice_paid` fires once with the reference and invoice, and `suawave_invoice_is_paid('invoice-42')` returns true. The `suawave_invoice_detected` action reports the detected transfer while the invoice waits for network confirmation.

On the customer's authorized invoice page, output `suawave_invoice_instructions($reference)` instead of displaying the initial address and amount directly. It shows the amount still due, updates when a transfer is detected or confirmed, and hides the address during confirmation.

## License

GPL-2.0-or-later, see [LICENSE](LICENSE).
