# Suawave Payments for Magento 2

Accept stablecoin payments (USDT and USDC on TRON, BNB Smart Chain and Ethereum) in a Magento 2 store. At checkout the module asks Suawave for a deposit address, shows the amount, the address and a QR code, and marks the order paid and invoices it only when Suawave sends a signed, verified "confirmed" callback.

The merchant only pastes the wallet that receives the money. The module uses the public Suawave API: no account, no API key, no shared secret, and no gateway URL, key or callback address to copy.

Website: https://suawave.com. Magento page: https://suawave.com/integrations/magento.html. Packagist: https://packagist.org/packages/suawave/module-payment.

## Requirements

- Magento Open Source or Adobe Commerce 2.4.7 or newer, PHP 8.3 or newer.
- PHP extensions `bcmath`, `curl`, `json`, `openssl`.
- Outgoing HTTPS from the store to `https://api.suawave.com` (and `https://testapi.suawave.com` for test mode).
- A store that Suawave can reach over HTTPS from the public internet at its secure base URL. Callbacks to private, loopback or link-local addresses are refused.
- Your own wallet address on at least one network: TRON, BNB Smart Chain or Ethereum.

## Install

With Composer, from the Magento root:

```
composer require suawave/module-payment
bin/magento module:enable Suawave_Payment
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento setup:static-content:deploy -f
bin/magento cache:flush
```

Alternatively, copy the module into `app/code`:

```
mkdir -p app/code/Suawave/Payment
cp -r <this directory>/. app/code/Suawave/Payment/
rm -rf app/code/Suawave/Payment/vendor app/code/Suawave/Payment/Test
bin/magento module:enable Suawave_Payment
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento setup:static-content:deploy -f
bin/magento cache:flush
```

`make integrations-package` in the repository root builds `dist/integrations/suawave-module-payment-<version>.zip` (module at the zip root, no tests). The merchant guide is `docs/USER_GUIDE.md`.

`setup:upgrade` creates the tables `suawave_callback_event`, which remembers processed callback events, and `suawave_callback_key`, which keeps the signing key per mode.

### Update from 1.0.x

Run `composer require suawave/module-payment:^1.1` and the same `setup:upgrade`, `setup:di:compile`, `setup:static-content:deploy -f` and `cache:flush` commands. The data patch `MigrateWalletSettings` keeps what each scope used before: for every scope that set its own Payout address or Ticker, the effective address goes into the wallet field of the effective ticker's network (an address that does not fit the ticker goes to the network it belongs to), and a wallet inherited from a parent scope for another network is cleared with an empty value at that scope, so a website never starts paying into the default scope's wallet. A wallet field you already filled is kept. The old Gateway base URL, Test callback public key and Ticker values are no longer read; the old Public store origin is read only to verify GET callbacks of orders placed with 1.0.x. Orders placed with 1.0.x keep their address, amount and callback URL and are paid as before.

## Configure

Stores > Configuration > Sales > Payment Methods > Suawave payments.

| Field | Meaning |
|---|---|
| Enabled | Turns the method on. |
| TRON wallet (USDT TRC20) | Your TRON address (starts with `T`, 34 characters, Base58Check verified). Offers USDT on TRON. |
| BNB Smart Chain wallet (USDT/USDC BEP20) | Your address (`0x` and 40 hex characters; a mixed-case address must carry its EIP-55 checksum). Offers USDT and USDC on BNB Smart Chain. |
| Ethereum wallet (USDT/USDC ERC20) | Same format. Offers USDT and USDC on Ethereum. |
| Title | Name shown at checkout, default "Pay with crypto". |
| Test mode | Yes uses the Suawave test environment with test coins, no real money (default scope only). |
| Payment from applicable countries, specific countries, Sort order | Magento's standard settings. |

Each payment goes straight to the wallet of the coin the customer pays with. A wallet that does not match its network's format is refused on save with a message. Leave a field empty to not offer that network. With more than one coin available the customer picks one at checkout ("Pay with"); with one coin it is shown without a choice. Orders placed through the REST API without a choice get the first available coin. A chosen coin that the shop no longer offers is refused with a message, never swapped for another coin; a renewal keeps the order's coin and is refused the same way if that coin is no longer offered.

Everything else is automatic:

- Gateway: `https://api.suawave.com`, or `https://testapi.suawave.com` while Test mode is Yes.
- Callback address: the store's secure base URL plus `suawave/callback/index`.
- Signing key: fetched from `{gateway}/pubkey/` on first use and stored per mode (see Callback verification).
- Price: a USD order is charged 1:1 in USDT or USDC; any other currency is converted with the gateway rate (`/{ticker}/convert/`) when the order is placed. The order total is rounded to the order currency's minor units (0 for JPY, 3 for KWD, 2 for most). The quoted total, currency and callback URL are stored with every payment attempt.

The method is hidden at checkout while no valid wallet is set or no verified signing key is stored. An admin system message then says which of the two is missing.

## Test mode

With Test mode Yes the module talks only to the Suawave test environment `https://testapi.suawave.com`: same API, mock chains, its own callback signing key, fetched and stored separately from the live key. While it is on:

- Every admin page shows a system message "Suawave test mode is on".
- Each new Suawave order gets the comment "Suawave test-mode order ... No real funds are involved; do not ship goods for it." and the payment information shows "Mode: Suawave test mode, no real funds".
- Callbacks are verified with the test environment's key (`https://testapi.suawave.com/pubkey/`, which says `livemode=0`); the live key is not used. A key answer for the other environment is refused.
- A callback is processed only when it carries `livemode=0` (the test environment adds it to every callback). A signed callback without it answers 403 and changes nothing.

With Test mode No the module behaves exactly as before, and any callback carrying `livemode=0` answers 403 and never pays an order, even if its signature verifies. Switch Test mode off and flush the cache before taking real payments. Orders created in one mode are not paid by callbacks of the other.

On the test host `POST https://testapi.suawave.com/test_helpers/{ticker}/deposit/?callback=<the order's callback URL>` simulates a deposit to an order's address; the normal signed pending and confirmed callbacks follow.

A USD order is charged 1:1. Any other store currency must be a fiat code the gateway can convert from (for example EUR); the order total is converted at checkout, and if no fresh price exists the method refuses the order and the customer picks another method.

## Checkout flow

1. The customer picks the method, picks the coin if more than one is offered, and places the order. The module takes the order total 1:1 (USD) or converts it, then creates a deposit address through `GET /{ticker}/create/` with the wallet of that coin's network and a callback URL `<secure base URL>suawave/callback/index?order=<increment id>&nonce=<random>`, and stores coin, amount, address and nonce on the order payment.
2. The success page shows the amount, the address and a QR code (the gateway's `/{ticker}/qrcode/` endpoint, a PNG data URI; no third-party service and no bundled QR library).
3. The customer sends the exact amount. The order stays `pending` until a confirmed callback arrives.

## Payment window

The gateway answers the create call with `expires_at`. The module stores it with the attempt and shows the deadline in the store timezone on the success page and in the payment information block (order page, admin and order emails). While the order waits, the payment information block also shows the coin, the amount (and what is still to pay after a partial payment) and the deposit address. A renewal keeps the coin of the order.

- Once the deadline passes and the order is unpaid, address and QR code are no longer rendered. The page shows "Payment window closed" with the order number and a "Get a new payment address" button. A paid order shows "Payment received" and never the address again.
- The button posts to `suawave/payment/renew` (form key, the checkout session's last order or an order of the logged-in customer). Under the order row lock the module checks that the order is still unpaid, the window is still closed and the attempt is still the one the customer saw, then moves it to the order's previous attempts and stores a new address, nonce and deadline. A callback that paid the old attempt while the new address was being created wins and the renewal is dropped. The customer is sent to `suawave/payment/index`, which shows the new instructions.
- The callback takes the same lock before it compares nonce, address and coin with the current attempt and the previous ones. While the order is unpaid, a confirmed callback for any of its attempts counts towards that attempt's amount and pays the order once it is reached; the paying attempt's nonce and address are kept in `suawave_paid_by`. Once the order is paid, every further confirmed callback (current or previous attempt) is acknowledged and only adds one order comment "payment received on a previous attempt, reconcile"; the status is never changed again. An on-time deposit that the gateway finalizes after the deadline therefore still pays the order. The old addresses stay on the order so these callbacks can be matched.
- One comment per attempt records that its window closed without payment: written under the lock, keyed by the attempt's nonce, never once the order is paid. A cron job every five minutes pages through unpaid, unnoted Suawave orders with an id cursor (lookback 31 days, the gateway's 720 hour maximum plus a day); the success page notes it as well.

All attempt data lives in the payment's `additional_information`. It is shown to customers only through the module's own blocks; the order REST API is admin only and the customer GraphQL `payment_methods` returns empty `additional_data`.

## Callback verification

The endpoint is `/suawave/callback/index`. It accepts GET, form POST and JSON POST. For each request it:

1. Rejects (401) a missing `x-ca-signature` header.
2. Verifies the base64 RSA-SHA256 PKCS1v15 signature. The signed bytes are the raw body for POST, and for GET the full URL built from the origin of the callback URL stored with the attempt (found by the `order` and `nonce` query values) plus the request URI exactly as received, so the query order is preserved. An attempt from 1.0.x without a stored URL uses the old Public store origin setting if it is set, otherwise the store's secure base URL; so does a request that matches no attempt. Keys, per mode (live and test), in `suawave_callback_key`:
   - The pinned key is fetched from `{gateway}/pubkey/` on first use (an RSA key of at least 2048 bits, from the right environment) and stored. No stored key answers 503 and changes nothing, and checkout hides the method.
   - A callback is checked against the pinned key, then against a stored candidate key. If both fail, the key is fetched again; a key that differs from the pinned one is kept as the candidate. A candidate replaces the pinned key only after a callback verified with it, so a fetch can never replace the pinned key by itself, and a forged callback that triggers a fetch cannot block genuine callbacks: they verify against the pinned key or the candidate.
   - Fetches are rate limited per mode: one per 5 minutes for a refetch, one per 30 seconds while no key is stored. The slot is claimed with one conditional `UPDATE` before the HTTP request, so concurrent callbacks cause one `/pubkey/` request.
   - An order is never paid without a verified signature.
3. Rejects (401) any failed verification. The order is not touched.
4. Rejects (403) a callback whose mode does not match Test mode: `livemode=0` while Test mode is No, or no `livemode=0` while it is Yes. For a POST only the signed body counts, never the query string. The order is not touched.
5. Acknowledges a signed pending callback (`pending=1`) with `*ok*` and does nothing else. A pending callback never pays an order.
6. For a confirmed callback (`pending=0`) checks that `value_coin` is a positive plain decimal string.
7. Opens a database transaction and takes a row lock (`SELECT ... FOR UPDATE` on the order's `sales_order` row). Everything below happens inside it, so two callbacks for one order, or a callback and a renewal, are processed one after the other and the order is paid and invoiced exactly once. Under the lock it checks that the order exists and that the `nonce`, deposit address and coin match the current attempt (or a previous one, see Payment window).
8. Claims the event `uuid` in `suawave_callback_event` (primary key). The gateway sends one event per credited transfer and reuses the uuid on a retry, so the uuid alone is the identity: a uuid seen before is acknowledged and ignored, a new uuid is a new deposit even when its `txid_in` repeats (one chain transaction can carry several transfers). The `txid_in` is stored with the event for reconciliation only. Any failure rolls the claim back and answers a server error so the gateway retries.
9. Adds `value_coin` to the amount received so far with `bcmath`, re-read under the lock. When the total reaches the expected token amount the order is invoiced offline (status `processing`). Less than expected only adds an order comment; later deposits accumulate. If the order's grand total or currency no longer matches the total quoted for that attempt (changed in the admin after the address was created), the deposit is recorded with a comment but never pays the order; a renewal after the window closes quotes the current total.

Answers: `200 *ok*` accepted or duplicate, `400` malformed, `401` signature, `403` order mismatch or a callback of the other mode, `404` unknown order, `503` verification key unavailable. The gateway retries anything that is not `200 *ok*`.

Amounts are decimal strings everywhere; no PHP float is used for money. A USDT or USDC amount is shown on the page and sent to the QR code endpoint rounded up to 6 decimals (never half up), so a customer who pays the shown amount always covers the stored amount; the callback is matched against the exact stored amount. Order comments show deposits and totals exactly, without trailing zeros.

## Quick checks

- `https://<your store>/suawave/callback/index` answers `401 missing signature` to a plain browser request. That means the route is reachable.
- Order comments list every confirmed deposit with the transaction hash and the running total.

## Tests

PHPUnit runs without Magento:

```
composer install
vendor/bin/phpunit -c phpunit.xml.dist
```

They cover the wallet formats (TRON Base58Check, EVM with EIP-55 checksum), the coins offered and the coin choice, the settings migration from 1.0.x, the signing key store (first fetch, concurrent fetches, candidate and promotion, forged callbacks during a rotation, separate live and test keys), the 1:1 USD price, the payment attempts against the real order ledger (renewal with a new nonce and address, previous-attempt callbacks paying an unpaid order and only noting a paid one, the renewal and callback races, one expiry note per attempt), the expiry cron's paging, the rendered instructions template for open, closed and paid attempts, the signature verifier (a fixed fixture vector for body and GET URL, bad signature, signature over different bytes, reordered query, another key, unparseable, non-RSA and short keys), the callback processor with in-memory ledger and event store (missing header, rotated and unknown keys, replayed uuid, pending never pays, underpayment, accumulation, wrong nonce, address or coin) and the gateway client, plus test mode: the base URL switch, live callbacks refused in test mode and test callbacks refused in live mode (POST body, GET query, pending), the test-order comment and payment line, and the admin notices.

Not covered without Magento: invoice creation against a real order, the controllers, the layout and the checkout JavaScript at runtime.

## End-to-end check against a running gateway

Not part of the test command. Run it on a machine the gateway can call back on loopback (mock gateway):

```
php bin/complete-mock-payment.php <gateway-base-url> <payout-address> [ticker] [listen-port] [timeout-seconds] [test-mode]
```

It reads the gateway public key (pass `1` as test-mode for the test environment's key), creates a deposit address with a local callback listener on `127.0.0.1:<listen-port>` (default 18080, ticker default `trc20/usdt`), prints the address and the minimum amount, then waits. Deposit at least that amount to the address on the mock chain. The script verifies callbacks with the same processor the module uses and prints `PASS` once a confirmed callback has been verified and the order would be marked paid, or `FAIL` after the timeout. Callbacks with bad signatures are reported as rejected. Pass `1` as test-mode against a gateway that marks its callbacks `livemode=0` (a local test profile); with the default `0` such callbacks are rejected, as in the module. The public API takes no API key, so none is asked for.

## License

MIT, see [LICENSE](LICENSE). QR codes come from the gateway itself, so no QR library is bundled and no third-party license applies.
