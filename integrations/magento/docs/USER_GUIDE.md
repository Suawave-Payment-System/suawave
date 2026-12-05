# Suawave Payments user guide

Version 1.0.0. Compatible with Magento Open Source and Adobe Commerce 2.4.4 or newer on PHP 8.3 or newer.

## What it does

Suawave Payments adds a stablecoin payment method to checkout. The customer places the order and sees the amount, a deposit address and a QR code on the success page. The customer then sends the payment from any wallet.

The order is invoiced and moves to `processing` only after the Suawave API sends a signed, confirmed callback that the module has verified.

The module uses the public Suawave API. No account, API key or shared secret is needed.

## Before you start

1. A store reachable from the public internet over HTTPS. The gateway refuses callbacks to private or loopback addresses.
2. PHP extensions `bcmath`, `curl`, `json` and `openssl`.
3. A payout wallet address on the network of the token you want to accept (for example `trc20/usdt` on TRON or `bep20/usdt` on BNB Smart Chain).
4. The store currency must be a fiat code the gateway can convert from, such as USD or EUR.

## Install with Composer

```
composer require suawave/module-payment
bin/magento module:enable Suawave_Payment
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento setup:static-content:deploy -f
bin/magento cache:flush
```

## Install from the zip

1. Unzip the package into `app/code/Suawave/Payment`, so that `app/code/Suawave/Payment/registration.php` exists.
2. Run the same `module:enable`, `setup:upgrade`, `setup:di:compile`, `setup:static-content:deploy` and `cache:flush` commands as above.

`setup:upgrade` creates the table `suawave_callback_event`, which remembers processed callback events.

## Configure

Open Stores, Configuration, Sales, Payment Methods, Suawave payments.

| Field | What to enter |
|---|---|
| Enabled | Yes turns the method on. |
| Title | The name customers see at checkout. |
| Gateway base URL | `https://api.suawave.com`, without a trailing slash. Used only while Test mode is No. |
| Test mode | No for real payments. Yes sends checkout to the Suawave test environment `https://testapi.suawave.com` (no real money), whatever the Gateway base URL says. |
| Test callback public key | Copy the `pubkey` field of `https://testapi.suawave.com/pubkey/`, the whole text from `-----BEGIN PUBLIC KEY-----` to `-----END PUBLIC KEY-----`. Used only while Test mode is Yes. |
| Ticker | Token ticker with the slash, lowercase: `trc20/usdt` or `bep20/usdt`. |
| Payout address | Your wallet on the ticker's network. Settlements are paid here. |
| Public store origin | The HTTPS origin the gateway reaches your store on, for example `https://shop.example`, with no path. |
| Payment from applicable countries, Sort order | Optional, the usual Magento payment restrictions. |

Save the configuration and flush the cache.

## Test mode

Use Test mode to try the whole checkout without real money.

1. Open `https://testapi.suawave.com/pubkey/` and copy the value of `pubkey` into Test callback public key.
2. Set Test mode to Yes, save and flush the cache. Every admin page now shows "Suawave test mode is on".
3. Place an order with Suawave payments. It gets the comment "Suawave test-mode order" and its payment information shows "Mode: Suawave test mode, no real funds". Do not ship goods for it.
4. Simulate the customer's payment on the test environment: `POST https://testapi.suawave.com/test_helpers/{ticker}/deposit/?callback=<the order's callback URL>`. The test environment then sends the usual signed callbacks and the order is invoiced as in live mode.

While Test mode is Yes the store accepts only test callbacks; while it is No it refuses every test callback, so a test payment can never mark a real order paid. Set Test mode back to No and flush the cache before you take real payments.

## What your customer sees

1. At checkout the customer picks Suawave payments and places the order.
2. The success page shows the amount in the token, the deposit address, the network and a QR code.
3. After the customer pays, the order stays `pending` until the gateway confirms the deposit. A confirmed deposit invoices the order and sets it to `processing`.
4. A smaller payment adds an order comment and keeps the order open. A later deposit is added to the total.
5. The page and the order's payment information show the deadline. After it, an unpaid order shows "Payment window closed" with the order number and no address; the customer can ask for a new payment address with one button. A paid order shows "Payment received".

## What you see as the merchant

Every confirmed deposit is written as an order comment with the transaction hash and the running total. A closed payment window and a renewed address are written as comments too. A deposit to a replaced address still pays an unpaid order. A deposit that arrives after the order is already paid adds the comment "payment received on a previous attempt, reconcile" and never changes the order status, so check it against the gateway and refund it by hand. Nothing the customer's browser sends changes an order.

## Check that it works

Open `https://<your store>/suawave/callback/index` in a browser. The answer `401 missing signature` means the route is reachable and refusing unsigned requests, as it should.

## Troubleshooting

| Symptom | Cause |
|---|---|
| The method is missing at checkout | Not enabled, an empty payout address or gateway URL, an unsupported store currency or no fresh price from the gateway. |
| Order stays pending after payment | The gateway could not reach the store: check the Public store origin, HTTPS and any firewall or CDN in front of the store. |
| Callback answers 503 | The gateway public key could not be fetched or is not an RSA key of at least 2048 bits. Check the Gateway base URL and flush the cache. In Test mode, paste the Test callback public key again. |
| Callback answers 403 "test callback refused" or "live callback refused" | Test mode does not match the environment that created the order. Use Test mode Yes only with testapi.suawave.com orders and No with live orders. |

## Support

Documentation: https://suawave.com/docs. Support: https://suawave.com.
