# Suawave payment extension for OpenCart

Lets customers pay an OpenCart order in USDT or USDC through the Suawave public API, straight to the merchant's own wallet. The merchant enters only the wallet address(es); the customer picks the coin at checkout. The shop creates a deposit address, shows the amount, the address and a QR code, and marks the order paid only when Suawave sends a signed, confirmed callback.

Targets OpenCart 4.0.2.x. See "OpenCart 3.x" at the end for what differs.

## Requirements

- OpenCart 4.0.2.x on PHP 8.3 or newer with the `bcmath`, `curl`, `openssl` and `json` extensions.
- A wallet address that receives the funds on at least one network: TRON (USDT TRC20), BNB Smart Chain (USDT and USDC BEP20) or Ethereum (USDT and USDC ERC20).
- A shop reachable over `https` from the internet at its configured store URL (Suawave only calls public `https` callback URLs).
- Outgoing HTTPS from the shop to `https://api.suawave.com` (and `https://testapi.suawave.com` in test mode).
- No composer packages are needed at runtime.

## Install

1. Run `make integrations-package` in the repository root and upload `dist/integrations/suawave.ocmod.zip` with Extensions > Installer (`install.json`, `admin/`, `catalog/` and `system/` at the zip root; the file name must stay `suawave.ocmod.zip` because OpenCart derives the extension code from it). Copying the folder into `extension/` by hand does not work: OpenCart 4 lists only extensions registered by the Installer.
2. In the admin go to Extensions > Extensions, choose "Payments", find "Suawave" and click Install. This creates the tables `suawave_payment`, `suawave_event` and `suawave_key`. Then click Edit, enter your wallet address(es), turn Status on and Save. Updating an existing installation: see "Update without losing settings" below. Install and Save both run the schema routine, which adds the `suawave_key` table, missing columns (`expires_at`, `expiry_noted_at`, `quote`) and the `expires_at` index with `ALTER TABLE` only after an `information_schema` check, so it is safe to repeat.
3. Grant your admin user group access to `extension/suawave/payment/suawave` (System > Users > User Groups) if the Edit page says you lack permission.

### Update without losing settings

The settings live in `oc_setting` under `payment_suawave_*` and the tables `suawave_payment` and `suawave_event` hold the payments. OpenCart 4.0.2.3 cannot update a registered extension through the Installer: uploading the zip again answers "Extension already installed!", Installer > Uninstall is refused while the payment is installed ("There are 1 extensions that need to be uninstalled before this extension can be safely removed!"), and a re-upload also needs Installer > Delete first. So update by copying the files:

1. Unzip the new `suawave.ocmod.zip` over the existing `extension/suawave/` folder of the shop, as the web server user, so every file is replaced and the owner stays the same (for example `sudo -u www-data unzip -o suawave.ocmod.zip -d <shop root>/extension/suawave/`).
2. Open Extensions > Extensions > Payments > Suawave > Edit and click Save once. The wallet fields are kept (from 1.0.x the payout address is moved into its wallet field) and the signing key is fetched if no old pasted key carries over.

The new tables and columns do not wait for that Save: the settings page, the admin order tab, the checkout steps and the callback each compare the stored schema version (`payment_suawave_schema`) with the installed one and run the schema routine first when it differs, so copied files never meet an old schema.

The Installer route (Extensions > Extensions > Payments > Uninstall, then Installer > Uninstall, Delete, upload and Install, then Payments > Install) works too, but Payments > Uninstall deletes every `payment_suawave_*` setting, so note the values first and enter them again on the Edit page. `install()` in the admin controller is safe to repeat: it creates missing tables and columns and fills only status settings that are empty, so an existing configuration is never overwritten.

## Settings

| Setting | Meaning |
|---|---|
| TRON wallet (USDT TRC20) | Your TRON address (`T` followed by 33 base58 characters, checksum verified). Offers USDT on TRON. |
| BNB Smart Chain wallet (USDT, USDC BEP20) | Your BSC address (`0x` and 40 hexadecimal characters; a mixed-case address must pass the EIP-55 checksum, all lower or all upper case is accepted). Offers USDT and USDC on BNB Smart Chain. |
| Ethereum wallet (USDT, USDC ERC20) | Your Ethereum address (`0x` and 40 hexadecimal characters; a mixed-case address must pass the EIP-55 checksum, all lower or all upper case is accepted). Offers USDT and USDC on Ethereum. |
| Test mode | Off by default. Runs the checkout on the Suawave test environment, no real money moves. See "Test mode" below. |
| Title at checkout | Default "Pay with crypto". |
| Status | Enables the payment method. |

Leave a wallet empty to skip that network; one wallet is enough. A wrong address is refused on save with a message under its field. Everything else is automatic:

- API: `https://api.suawave.com`, or `https://testapi.suawave.com` in test mode. No base URL to enter.
- Callback URL: built from the store URL (`config_url`, which OpenCart takes from `HTTP_SERVER`), always `https`: `https://<shop host>/<base path>/index.php?route=extension/suawave/payment/suawave.callback&order=…&nonce=…`. Each payment attempt stores the origin of its callback URL (`suawave_payment.callback_origin`), and a GET callback is verified against the origin of its own attempt, so changing the store URL later does not break callbacks of open attempts. Attempts from 1.0.x get the old external origin setting written into that column when the schema is upgraded; an attempt without one falls back to that setting and then to `https://<shop host>`. The shop must be reachable at its configured store URL.
- Callback public key: fetched from `{api}/pubkey/` when you save and stored per mode (live and test separately) in the table `suawave_key`. The answer's `livemode` must match the mode. If a callback does not verify with the stored key, the extension fetches the key again (at most once per 5 minutes per mode, the refresh slot is claimed atomically with `INSERT IGNORE` or a conditional `UPDATE`, so concurrent callbacks cause one request) and keeps a different key as a candidate; the candidate replaces the stored key only after a callback verifies with it. A forged callback therefore cannot replace or block the key. Every fetch, including the one on Save, claims the same 5 minute slot, so repeated or concurrent saves cause one request; while the slot is taken the settings page says in how many minutes the next try comes. Without a usable key the payment method is hidden at checkout, the settings page shows a red notice, and callbacks answer HTTP 503 so Suawave retries them. An order is never paid without a verified signature.
- Price: the order total in the order currency (`total × currency_value`, rounded half up to the currency's `decimal_place`, for example 3 places for KWD and 0 for JPY; 2 when the currency row is missing). The callback check uses the same precision. A USD order is paid 1:1 in the stablecoin. Any other currency is converted with `GET {api}/{ticker}/convert/?value=<total>&from=<currency>` when the deposit address is created; the quote (for example `25.00 EUR`) is stored with the attempt, so a moving rate does not create new addresses, and the order is marked paid only while its total and currency still equal the quote. If the order was changed in the admin after the quote, a covering callback records the deposit and adds an order history note but does not mark the order paid, and the next "Show the payment address" creates a fresh quote and address.
- Coin choice: each coin of a network with a wallet is a payment option ("USDT on TRON (TRC20)", "USDC on BNB Smart Chain (BEP20)", …) under the Suawave logo and title. With one coin the option is just the title.
- Order statuses: the waiting status defaults to the store's default order status and the paid status to the status named Processing (else the first `config_processing_status` entry). Values saved by an earlier version are kept.

The admin order page (Sales > Orders > Info) has a "Suawave" tab with the coin, the amount to pay and the order total it was quoted for, the amount received, the deposit address, the deadline, the payout wallet and the state (waiting, detected, paid, closed).

Coming from 1.0.x: the settings page prefills the matching wallet field from the old payout address and ticker, and the first Save keeps an old pasted callback key as the stored key. The old fields (base URL, ticker, payout, keys, origin, currency) are dropped on that Save.

## Test mode

The test environment `https://testapi.suawave.com` serves the same public API on mock chains: no real money moves and it signs callbacks with its own key. Every test-environment answer and callback carries `livemode=0`; production callbacks carry no `livemode` field.

- Test mode on: addresses are created on `https://testapi.suawave.com`, callbacks are verified with the test key, and a callback without `livemode=0` is refused with HTTP 400 (`live_callback_in_test_mode`) and never marks an order paid. The order history entry written when the customer starts the payment begins with "Suawave test-mode order: paid on the Suawave test environment, no real funds." The settings page shows a warning while test mode is on.
- Test mode off: a callback carrying `livemode=0` is refused with HTTP 400 (`test_callback_in_live_mode`) even when its signature is valid.
- The signature check runs first in both modes; the `livemode` check comes right after it, before any order is read.
- Simulate a deposit for a test order with `POST https://testapi.suawave.com/test_helpers/{ticker}/deposit/?callback=<the order's callback URL>&value=<amount>` (the order's callback URL is `https://<shop host>/index.php?route=extension/suawave/payment/suawave.callback&order=<order id>&nonce=<nonce>`, with the nonce from that order's row in `suawave_payment`; URL-encode it as the `callback` value). The signed pending and confirmed callbacks then arrive as for a real payment.
- Turn test mode off before taking real payments. Orders started in test mode cannot be completed by live callbacks, and the other way round.

## How a payment runs

1. The customer picks a coin under "Pay with crypto", confirms the order and clicks "Show the payment address". The extension converts the order total to a decimal string with the currency's decimal places using `bcmath` (no floats anywhere), converts it with the Suawave rate if the order is not in USD, calls `GET {api}/{ticker}/create/?callback=...&address=<wallet of that network>&pending=1`, and stores the address, amount, quote, nonce and coin in `suawave_payment`. The order gets the waiting status. Clicking again for the same quote and coin reuses the stored address. A different total, currency or coin chosen by the customer creates a new address. A renewal under the generic option keeps the coin of the order's earlier attempt; if the wallet of that network was removed, the customer gets a clear error naming the coin and no address is created, the coin is never switched silently.
2. The page shows the amount, the address and a QR code containing the deposit address. The QR code is drawn in the browser by the bundled `qrcode.js`. Nothing is sent to a QR service.
3. The gateway calls your callback URL. A `pending=1` callback only records "detected" and shows a message. It never marks the order paid. A `pending=0` callback adds `value_coin` to the amount received. When the sum reaches the order amount, the order gets your "paid" status through `model_checkout_order->addHistory()`. A smaller deposit leaves the order waiting and adds an order history entry (amount received, outstanding, transaction hash); later deposits add up, and the completing deposit adds the final entry with the total. A larger deposit also counts as paid.
4. The checkout page polls a local status endpoint (it reads your database only) and goes to the success page once the order is paid. The browser can never mark an order paid.

## Payment window

The create answer carries `expires_at` (24h by default on the gateway). The extension stores it with the payment attempt and shows it as "Pay before" in the shop timezone; the first confirm and every renewal add a customer-visible order history entry with that deadline.

- After the deadline the checkout no longer shows the address or the QR code: the status endpoint answers `closed` with the order id, the page drops the address and enables the pay button again. Clicking it requests a fresh address with a new nonce; the old attempt is marked `superseded` and kept so a late callback can still be matched.
- A paid attempt is never renewed and the confirm step answers `paid` without the address. An attempt with a detected deposit is not renewed either, because a deposit seen before the deadline is still confirmed after it; the page shows "detected" without the address.
- Renewal, callbacks and expiry notes for one order are serialized by a MySQL named lock (`GET_LOCK`) taken before the transaction. Renewal reads the current attempt under the lock after the create request and keeps it if it was paid meanwhile. The confirm step's order history entry (waiting status and deadline) is written inside that same lock from the order status read there, and never for a paid order, so a payment that lands right after the renewal cannot be reverted by `addHistory()`. A callback checks nonce and address under the same lock. The order is marked paid once: the first confirmed full payment on any of its attempts, also a superseded one (an on-time deposit finalized after the renewal), pays it and that `suawave_payment` row becomes `paid`, which records the paying attempt (its address is in the history entry). Once the order is paid, every further confirmed deposit on any attempt only adds the history entry "payment received on a previous attempt, reconcile".
- When an unpaid attempt's deadline passes, one customer-visible history entry (the closed-window text with the order id) is added per attempt; the attempt's `expiry_noted_at` column is the marker. No entry is added once the order is paid or for an attempt that is no longer current.
- Expiry entries are written by page-triggered sweeps (the payment step and its status polling), not by a cron job. A shop without checkout traffic adds the entry for an abandoned order only on the next checkout or status request.

## Callback verification

Per the gateway's public API: header `x-ca-signature` is a base64 RSA-SHA256 (PKCS1 v1.5) signature over the exact full request URL for a GET callback (`https://<shop host>` from the store URL plus the received request URI, query order preserved) or over the raw body for a POST callback (form or JSON). The extension asks for GET callbacks.

- Missing, malformed or wrong signature: HTTP 401, nothing is read or changed, no `*ok*`. A wrong signature first gets one check against a refetched key candidate (see Settings).
- Valid signature but the address is unknown: acknowledged without effect. The `coin`, `address_out`, `order` and `nonce` of a GET callback must match the stored payment, otherwise HTTP 400.
- Amounts must be plain decimal strings (`1e2`, signs and commas are refused).
- Every event is deduplicated by `uuid` in `suawave_event` (unique key) inside one database transaction together with the order update. A repeated delivery answers `*ok*` and changes nothing. A new `uuid` is a new deposit and is added. If saving the order status fails, the transaction rolls back and HTTP 500 makes the gateway retry.
- Different `uuid`s for the same order are serialized: the transaction starts with `SELECT ... FOR UPDATE` on the order's `suawave_payment` row, and only then claims the `uuid`, adds `value_coin` and decides. A locking read sees the latest committed total even under REPEATABLE READ, so two concurrent confirmed callbacks credit once each and the order becomes paid exactly once. This needs InnoDB (the extension creates its tables as InnoDB).
- Success and duplicates answer HTTP 200 with the body `*ok*`.
- The scheme has no timestamp, so replay protection is the `uuid` dedupe only.

Events treated as paid: only a verified confirmed callback (`pending=0`) whose accumulated `value_coin` is at least the order amount.

## Limits to know about

- Non-USD orders depend on the Suawave rate at the moment the address is created; the customer pays the converted amount shown.
- The QR code encodes the plain deposit address. The amount is shown next to it and is not part of the QR payload.
- The amount is shown as stored. A USDT or USDC amount with more than 6 decimals would be shown rounded up to 6 (never half up), so paying the shown amount always covers the stored amount; the callback is matched against the exact stored amount. Order history entries show deposits and totals exactly, without trailing zeros.
- Funds sent to the address of a superseded attempt pay the order only while it is unpaid and the attempt's amount still equals the order total; otherwise they are recorded on that attempt and reported in the order history for manual reconciliation.
- Expiry history entries need checkout traffic (see Payment window).
- Make sure PHP's `max_execution_time` and your web server allow the callback to finish within the gateway's 30 second limit.

## Tests

```
cd integrations/opencart
composer install
vendor/bin/phpunit
```

The tests need no OpenCart. They cover a known-good signature vector (GET and JSON POST, `tests/vector.json`), missing, malformed and bad signatures, a signature over different bytes, a reordered query string, a wrong configured origin, unparseable, short and non-RSA keys, a `uuid` replay, partial and over payments, pending callbacks, rollback and retry, the API client request shape and error mapping, and the decimal arithmetic.

They also drive the payment window through `CheckoutService`, `CallbackProcessor` and `ExpiryNotifier` against an in-memory store that enforces the order and row locks: renewal after expiry, a late callback on a superseded attempt, the old callback paying during the renewal's create request, one expiry entry per attempt, the confirm and status payloads (`PaymentPage`) after expiry, and the schema upgrade statements.

`CatalogControllerTest` drives the real catalog controller (`confirm()` and `status()`) with small OpenCart stubs for the registry, loader, config, order model and `addHistory()`: a payment right after the renewal or during its create request keeps the paid status, and no history is written for a paid order.

Test mode is covered by `CallbackProcessorTest` (a `livemode=0` callback refused in live mode, a callback without it refused in test mode, signature checked first) and `CatalogControllerTest` (the testapi base URL, the test-mode history entry and the key used per mode).

The merchant-facing design is covered by `NetworksTest` (TRON base58check with a bad checksum, `0x` addresses, the EIP-55 test vectors with Keccak-256 digests, coin selection for none, one or several wallets, the https shop URL), `AdminSettingsTest` (only wallets, title, test mode and status are saved, per-field address errors, at least one wallet, the key fetch per mode inside the 5 minute slot with the retry minutes, the EIP-55 refusal message, the schema check before the key state is read, a test key refused as live key, an old pasted key kept, the legacy payout moved into its wallet field), `CatalogModelTest` (no option without a wallet or a key, one option with the title for one coin, one option per coin otherwise, the refetch cooldown), `CallbackKeysTest` (first fetch per mode, cooldown, one request for concurrent first acquisitions, every fetch inside the same 5 minute window with the countdown, the candidate kept during the cooldown and pinned only after a verified callback, a forged callback that does not block the rotated key, the atomic claim statements) and `CatalogControllerTest` (the chosen coin picks the ticker, wallet and callback URL; a coin without a wallet is refused; a EUR order converted once and kept while the rate moves; a rotated key pinned by a verified callback; no key means HTTP 503; KWD and JPY precision in quote and callback; an admin-raised total not paid by the old quote and quoted again; the schema check on every catalog entry).

Not covered without a store: the rest of the admin controller and language files, real MySQL locking and SQL execution, and the checkout JavaScript (the template is only checked textually).

## Mock-mode end-to-end script

Run it by hand against a running gateway in mock mode (it is not part of `phpunit`):

```
php scripts/mock_payment.php <base-url> [api-key] \
  --payout=<payout address> --control-url=http://127.0.0.1:<control port>/mock/control \
  --contract=<token contract in the mock registry> [--ticker=trc20/usdt] [--amount=25.00] \
  [--listen=127.0.0.1:8099] [--callback-origin=http://127.0.0.1:8099] \
  [--chain=tron] [--network=mock] [--decimals=6] [--from=<sender address>] [--timeout=60]
```

It fetches the public key, starts a small callback receiver on `--listen`, creates a deposit address with that receiver as the callback, mines and finalizes a mock deposit through the loopback control endpoint, then waits for the signed callback, verifies it with the extension's verifier and checks that a tampered copy is rejected. The public API needs no key, so `api-key` is accepted but not sent. Without `--control-url` it prints the address and waits for you to send funds. The callback host must be accepted by the gateway's callback URL checks (plain `http` loopback is only possible in a mock environment).

## OpenCart 3.x

The classes in `system/library/suawave` need no change (they have no OpenCart dependency except the two small `OpenCart*` adapters); only the `require_once` path in the controllers changes to `DIR_SYSTEM . 'library/suawave/autoload.php'`. What differs:

- Layout: files go to `admin/controller/extension/payment/suawave.php`, `admin/model/...`, `admin/language/en-gb/extension/payment/suawave.php`, `admin/view/template/extension/payment/suawave.twig` (`.tpl` on 3.0.x with PHP templates), and the same under `catalog/`. There is no `extension/suawave` folder and no `install.json`. The library goes to `system/library/suawave`.
- No namespaces: classes are `ControllerExtensionPaymentSuawave` and `ModelExtensionPaymentSuawave`, and routes use `/` instead of `.` (`extension/payment/suawave/callback`).
- The payment method is returned from `getMethod($address, $total)` instead of `getMethods()`, and the confirm step calls `$this->model_checkout_order->addOrderHistory()` instead of `addHistory()`.
- Settings keys are `payment_suawave_*` in 3.x too, saved with `model_setting_setting->editSetting('payment_suawave', ...)`.
- Table creation runs from the admin model's `install()` as in 4.x.

The 3.x port is not included and was not tested.

## License

MIT, see [LICENSE](LICENSE).
