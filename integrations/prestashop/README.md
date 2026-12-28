# Suawave payment module for PrestaShop

Lets customers pay a PrestaShop order in USDT or USDC through the Suawave public API. The merchant enters only the wallet address that receives the money; the module does everything else by itself. At checkout the customer picks the coin, the shop creates a deposit address, shows the amount, the address and a QR code on the order confirmation page, and marks the order paid only when Suawave sends a signed, confirmed callback.

Written against PrestaShop 8.1 and 1.7.8 (module declares a minimum of 1.7.7.0). Version 1.1.0 runs end to end in a real PrestaShop 8.2.9 shop (PHP 8.4) against the Suawave test environment; 1.0.x ran in 8.1.7 against the testnet gateway. 1.7.8 was not run in a shop.

## Requirements

- PrestaShop 8.1.x or 1.7.8.x on PHP 8.3 or newer with the `bcmath`, `curl`, `openssl` and `json` extensions.
- A wallet address that receives the funds: TRON (USDT TRC20), BNB Smart Chain (USDT, USDC BEP20) or Ethereum (USDT, USDC ERC20). One is enough.
- Outgoing HTTPS from the shop to `https://api.suawave.com` (and `https://testapi.suawave.com` for test mode).
- A shop reachable over `https` from the internet. The gateway only calls public callback URLs, and it cannot reach a shop that is in maintenance mode.
- MySQL with InnoDB (the module creates its tables as InnoDB, the per-order lock needs it).
- No composer packages are needed at runtime.

## Install

1. Run `make integrations-package` in the repository root and take `dist/integrations/suawave.zip`; the archive contains `suawave/suawave.php` at its top level and no `vendor`, `tests` or `scripts`.
2. In the back office go to Module Manager > Upload a module and upload the zip. Alternatively copy the folder to `modules/suawave` and open Module Manager.
3. Click Install, then Configure. Installing creates the tables `ps_suawave_payment` and `ps_suawave_event` (with your table prefix) and the order status "Awaiting crypto payment". Uninstalling removes the settings but keeps the tables and the status, because they hold payment records.

Updating the files of an existing installation needs no reinstall: the module adds missing columns (today `expires_at` and `quote`) with an `ALTER TABLE` guarded by an `information_schema` check. It runs on install, on enable, when the Configure page opens and on the first request after an update (the applied schema version is kept in the setting `SUAWAVE_SCHEMA`), and it never touches a column that already exists.

## Settings

| Setting | Meaning |
|---|---|
| Title | The name of the payment method at checkout (`SUAWAVE_TITLE`), default "Pay with crypto". |
| TRON wallet (USDT TRC20) | Your TRON address (`SUAWAVE_WALLET_TRON`): starts with `T`, 34 characters, checked with its base58 checksum. |
| BNB Smart Chain wallet (USDT, USDC BEP20) | Your BNB Smart Chain address (`SUAWAVE_WALLET_BSC`): `0x` and 40 hexadecimal characters. |
| Ethereum wallet (USDT, USDC ERC20) | Your Ethereum address (`SUAWAVE_WALLET_ETH`): `0x` and 40 hexadecimal characters. |
| Test mode | Yes or no, default no (`SUAWAVE_TEST_MODE`). Runs the checkout on the Suawave test environment, no real money moves. |

Fill in at least one wallet; leave the others empty. Saving refuses an address that does not match its network and names the field. Every coin of a network with a wallet is offered at checkout: one wallet on TRON gives one payment option "Pay with crypto", wallets on TRON and BNB Smart Chain give three options ("Pay with crypto: USDT on TRON (TRC20)", "... USDT on BNB Smart Chain (BEP20)", "... USDC on BNB Smart Chain (BEP20)"), each with the Suawave logo. Each payment goes to the wallet of the coin the customer chose; the coin and wallet of an attempt are kept with it, so changing a wallet later does not touch an open payment.

Everything else is automatic:

- API: `https://api.suawave.com`, in test mode `https://testapi.suawave.com`.
- Callback URL and signature origin: `https://` plus the shop domain and base path from the PrestaShop shop URL settings, so the callback is `https://<shop domain><base>index.php?fc=module&module=suawave&controller=callback`. You do not register it anywhere: the module passes it, with the cart id and a random nonce, when it creates each address. It works with or without friendly URLs.
- Signing key: fetched from `{api}/pubkey/` when you save and kept per mode (`SUAWAVE_PUBKEY` live, `SUAWAVE_TEST_PUBKEY` test, with the time of the last fetch in `SUAWAVE_PUBKEY_CHECKED` and `SUAWAVE_TEST_PUBKEY_CHECKED`). The answer's `livemode` must match the mode (the test environment answers `livemode=0`), the key must be RSA with at least 2048 bits. Until a usable key is stored the payment method is hidden at checkout and the Configure page shows a warning; saving again retries. See "Callback verification" for key rotation.
- Price: a cart in USD is paid one to one (cart total at the shop's price precision). A cart in any other currency is converted with the Suawave rate at the moment the address is created, `GET {api}/{ticker}/convert/?value=<cart total>&from=<currency>`, and the coin amount is rounded up to 6 decimals. The fiat total is stored with the attempt (column `quote`, for example `25.00 EUR`); returning with the same cart total keeps the address and amount, another total or coin creates a new attempt.

While test mode is on, the Configure page shows a warning and every new order gets a private order message saying it is a Suawave test-mode order with no real funds. Switch test mode only when no order is waiting for payment, because an open attempt keeps the address it was created with.

An installation from 1.0.x keeps working: on upgrade the old payout address moves to the wallet field of its network, the old signing keys stay in use, and the old settings (API URL, ticker, payout, origin, currency) are removed.

## How a payment runs

1. The customer picks the Suawave option of a coin. The module takes the cart total as a decimal string with the shop's price precision, works out the coin amount (see Price above), calls `GET {base}/{ticker}/create/?callback=...&address=<wallet of that coin>&pending=1`, and stores the address, coin, amount, fiat quote, nonce, the gateway's `expires_at` and expected callback in `suawave_payment`. Then PrestaShop creates the order in the status "Awaiting crypto payment" and the customer lands on the order confirmation page. Returning with the same cart, coin and total inside the payment window reuses the stored address.
2. That page and the order detail page show the amount, the coin and network, the address, a QR code and the deadline in the shop timezone; the back office order page shows a Suawave box with the state (waiting, detected, paid, window closed), coin, amount, fiat quote, received so far, deposit address, deadline and the wallet it pays out to; the payment label of the order (shown in the order confirmation email and the order history) follows the current attempt: "Suawave - pay before <deadline>" while the window is open, "Suawave - payment window closed" once the expiry is noted, "Suawave - paid" once paid. The module changes only `orders.payment` and `order_payment.payment_method` with a field-limited `UPDATE`, under the cart lock, from the renewal, the expiry note and the paying callback; it never saves a whole `Order` object, so a stale copy cannot overwrite the order status, and a paid order's label is never set back. The QR code is produced by the gateway: the module calls `GET {base}/{ticker}/qrcode/?address=...&value=...&size=256` and embeds the returned PNG data URI. Nothing is bundled and no third party is contacted. If the call fails the page simply shows the address without a QR code.
3. The gateway calls the callback URL. A `pending=1` callback only records "detected" and never marks anything paid. A `pending=0` callback adds `value_coin` to the amount received. When the sum reaches the order amount the order moves to the shop's standard "Payment accepted" status. A smaller deposit leaves the order waiting and later deposits add up. A larger deposit also counts as paid.
4. The confirmation page does not refresh by itself. The customer reloads it or checks the order history; the browser can never mark an order paid.

## Payment window and retries

- Each row of `suawave_payment` is one payment attempt of a cart; the newest row is the current attempt. Once `expires_at` has passed, an unpaid order shows "Payment window closed" with the order reference and id, and neither the address nor the QR code is rendered again; a paid order shows "paid". The address stays stored, because a deposit seen before the deadline can still be confirmed later and its callback must still match.
- The closed page offers "Request a new payment address" while the order is still "Awaiting crypto payment". It posts the order id and the order's secure key to the validation controller, which never calls `validateOrder()` again for a cart that already has an order: it creates a new attempt (new nonce, new address, new deadline) on the existing order, sets the payment label inside the renewal transaction and shows the confirmation page again. A paid order is never renewed.
- Renewal and callbacks take the same lock: `SELECT ... WHERE id_cart = ? FOR UPDATE` over all attempts of the cart. The gateway create request runs before the lock; under the lock the module checks again that no attempt was paid and that nobody renewed meanwhile, marks the previous attempt `superseded` and inserts the new one in the same transaction. If the old attempt was paid while the create request ran, the renewal is dropped and the paid attempt is kept.
- An order is marked paid once. A deposit seen before an attempt's deadline can be confirmed after a renewal: while the order is unpaid, a confirmed callback for that superseded attempt pays the order like the current one, under the same cart lock, and its row becomes `paid` (the paid comment names the address), so the order records which attempt paid it and the pages show "paid". Once the order is paid, any further confirmed callback, for any attempt, only adds the private message "Suawave payment received on a previous attempt, reconcile" (or "... after the order was paid, reconcile" for the paying attempt) with the amount and address, and never changes the order status.
- When the window of the current attempt closes without a confirmed payment, the order gets one private message per attempt; the attempt's status `expired` is the marker, the check and the message happen under the cart lock, and nothing is written once the order is paid or the attempt was superseded.
- Limitation: the expiry message is written by page-triggered work only: a sweep of up to 50 overdue attempts when the payment options are built at checkout or when a cron module fires `actionCronJob`, and a check of the shown order on its confirmation and order detail pages. A shop without traffic and without a cron module adds the message late, on the next such request.

## Callback verification

Header `x-ca-signature` is a base64 RSA-SHA256 (PKCS1 v1.5) signature over the exact full request URL for a GET callback (the shop's `https` origin plus the received request URI, query order preserved) or over the raw body for a POST callback. The module asks for GET callbacks.

- The key comes from `GET /pubkey/` and is stored per mode. When a signature does not match the stored key, the module fetches the key again (at most once every 5 minutes); only if the fetched key differs and verifies this same callback is it stored in place of the old one, so a key rotation heals by itself and a forged callback can never replace the key. Without any usable key the module tries a fetch (same 5 minute limit) and otherwise answers HTTP 503 so the gateway retries; nothing is paid without a verified signature. A key that cannot be parsed, is not RSA, is shorter than 2048 bits or comes from the other environment is never stored.
- Missing, malformed or wrong signature: HTTP 401, nothing is read or changed, no `*ok*`.
- Environment check after the signature: every test environment callback carries `livemode=0`, production callbacks carry no `livemode`. With test mode off a callback with `livemode=0` is refused with HTTP 400 `test_callback_in_live_mode`; with test mode on a callback without `livemode=0` is refused with HTTP 400 `live_callback_in_test_mode`. Nothing is recorded and no order is marked paid.
- Valid signature but unknown deposit address: acknowledged without effect. For a GET callback the `coin`, `address_out`, `cart` and `nonce` must match the stored payment, otherwise HTTP 400. A confirmed callback that arrives before the order row exists answers 503 so the gateway retries.
- Amounts must be plain decimal strings (`1e2`, signs and commas are refused). All arithmetic uses `bcmath`; the module never converts an amount to a PHP float. The only float in the flow is the cart total PrestaShop itself returns, which is turned into a string with `number_format` at the shop's price precision before anything else happens, and handed back unchanged to `validateOrder()`. A USDT or USDC amount and the per-transfer minimum are shown rounded up to 6 decimals (never half up), and the QR code request carries the same shown amount, so a customer who pays it always covers the stored amount; the callback is matched against the exact stored amount. The amount received so far and the order messages show exact values without trailing zeros. A paid order email that cannot be sent is logged as "suawave mail failed" (severity 3); the callback itself succeeded and the order is paid.
- The only deduplication key is the callback `uuid` (unique key in `suawave_event`). A repeated delivery answers `*ok*` and changes nothing. `txid_in` is deliberately not used: one chain transaction can carry several transfers to the same address, each with its own `uuid`, and each is a real deposit.
- Callbacks for one order are serialized. The database transaction starts with `START TRANSACTION`, reads the attempt by its address to learn the cart, then `SELECT ... FOR UPDATE` on every `suawave_payment` row of that cart (the rows hold the running totals), checks `coin`, `address_out`, `cart`, `nonce` and whether the attempt is the current one under that lock, then the `uuid` is claimed (`INSERT IGNORE`), the total is summed, the order status and the row are written, and the transaction commits. A locking read sees the latest committed total even under REPEATABLE READ, so two concurrent confirmed callbacks credit once each and the order becomes paid exactly once. If saving the order status fails the transaction rolls back and HTTP 500 makes the gateway retry.
- Success and duplicates answer HTTP 200 with the body `*ok*`.
- The scheme has no timestamp, so replay protection is the `uuid` dedupe only.

Events treated as paid: only a verified confirmed callback (`pending=0`) whose accumulated `value_coin` is at least the order amount.

## Limits to know about

- The cart total is the amount to pay, including tax and shipping. Carts in a currency other than USD are converted at the Suawave rate when the address is created; the rate is not updated during the payment window.
- The QR code encodes what the gateway returns for the address and amount (for some chains the plain address, the amount is then only shown next to it).
- Funds sent to an older attempt of the same cart (an older amount or an expired window) count against that older attempt: they pay an unpaid order when they reach that attempt's amount, otherwise they are recorded on it; after the order is paid they only add a reconcile message.
- Make sure PHP's `max_execution_time` and your web server allow the callback to finish within the gateway's 30 second limit.

## Tests

```
cd integrations/prestashop
composer install
vendor/bin/phpunit
```

The tests need no PrestaShop. They cover a known-good signature vector (GET and JSON POST, `tests/vector.json`), missing, malformed and bad signatures, a signature over different bytes, a reordered query string, a wrong configured origin, unparseable, short and non-RSA keys, key rotation with one re-fetch, the `livemode` check in both directions (test callback refused in live mode, live callback refused in test mode, test callback accepted in test mode with a valid signature only), the test mode switch of the base URL and key setting, the wallet validation (TRON base58 checksum, `0x` addresses), the coins offered for none, one or several wallets, the key store (first fetch, rate limit, forced fetch on save, wrong environment, rotation candidate, pinning only a usable key), USD versus converted prices and the reuse of an attempt by its fiat quote, the back office order box values, the test-mode order note, a `uuid` replay, two different `uuid`s crediting once each with a single paid transition, two `uuid`s sharing one `txid_in` both credited, partial and over payments, pending callbacks, rollback and retry, the exact statement order against a fake database (transaction start, lock, claim, write, commit), the API client request shape and error mapping including the QR call, the decimal arithmetic, the payment window (deadline parsing, renewal of an expired attempt with a new nonce and address that supersedes the old one under the cart lock, a superseded attempt paying an unpaid order once and only noting on a paid one, the old attempt paying during the create request, one expiry message per attempt and none once paid), the `payment_return.tpl` output rendered from the real view variables (address and QR hidden after the deadline and for paid orders, order id shown, retry form), the validation controller run against stubbed PrestaShop classes (an existing order is renewed, never validated twice), and the schema upgrade statements.

### Not covered by the unit tests

These parts are exercised in the real PrestaShop 8.1.7 and 8.2.9 runs, not by `phpunit`: the files `suawave.php`, `controllers/front/callback.php` beyond its start-up order, and the `Prestashop*` classes in `src` (configuration page, payment options, back office order box, the real `validateOrder()`, order status change through `OrderHistory`, the `Db` wrapper, hook registration). The template is rendered by a test renderer for the Smarty subset it uses, not by Smarty itself. The SQL strings are only checked against a fake connection, not against a real MySQL, so the lock behaviour under real concurrency is not covered by a test.

## Mock-mode end-to-end script

Run it by hand against a running gateway in mock mode (it is not part of `phpunit`):

```
php scripts/mock_payment.php <base-url> <payout-address> \
  --control-url=http://127.0.0.1:<control port>/mock/control \
  --contract=<token contract in the mock registry> [--ticker=trc20/usdt] [--amount=25.00] \
  [--listen=127.0.0.1:8099] [--callback-origin=http://127.0.0.1:8099] \
  [--chain=tron] [--network=mock] [--decimals=6] [--from=<sender address>] [--timeout=60]
```

It fetches the public key, starts a small callback receiver on `--listen`, creates a deposit address with that receiver as the callback, mines and finalizes a mock deposit through the loopback control endpoint, then waits for the signed callback, verifies it with the module's verifier and checks that a tampered copy is rejected. Without `--control-url` it prints the address and waits for you to send funds. The callback host must be accepted by the gateway's callback URL checks (plain `http` loopback is only possible in a mock environment).

## License

MIT, see [LICENSE](LICENSE).
