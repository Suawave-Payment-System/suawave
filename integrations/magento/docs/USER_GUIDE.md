# Suawave Payments user guide

Version 1.1.0. Compatible with Magento Open Source and Adobe Commerce 2.4.7 or newer on PHP 8.3 or newer.

## What it does

Suawave Payments adds a stablecoin payment method to checkout. The customer picks USDT or USDC on TRON, BNB Smart Chain or Ethereum, places the order and sees the amount, a deposit address and a QR code on the success page, then sends the payment from any wallet.

The order is invoiced and moves to `processing` only after the Suawave API sends a signed, confirmed callback that the module has verified with the signing key it fetches by itself.

You only paste your wallet address. The module uses the public Suawave API: no account, API key, shared secret or gateway setting is needed.

## Before you start

1. A store reachable from the public internet over HTTPS at its secure base URL. Suawave refuses callbacks to private or loopback addresses.
2. PHP extensions `bcmath`, `curl`, `json` and `openssl`, and outgoing HTTPS to `api.suawave.com`.
3. Your own wallet address on at least one network: TRON, BNB Smart Chain or Ethereum.
4. A USD store is charged 1:1. Another store currency must be one the gateway can convert from, such as EUR.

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

`setup:upgrade` creates the tables `suawave_callback_event` (processed callbacks) and `suawave_callback_key` (the signing key).

## Update from 1.0.x

Run `composer require suawave/module-payment:^1.1`, then the same `setup:upgrade`, `setup:di:compile`, `setup:static-content:deploy` and `cache:flush` commands. Your Payout address moves into the wallet field of the network of your old Ticker by itself, in each website and store view that had its own settings, so every website keeps paying into the same wallet as before. The old Gateway base URL, Test callback public key, Ticker and Public store origin settings are no longer used. Open orders keep their address and are paid as before.

## Configure

Open Stores, Configuration, Sales, Payment Methods, Suawave payments.

| Field | What to enter |
|---|---|
| Enabled | Yes turns the method on. |
| TRON wallet (USDT TRC20) | Your TRON address, starting with `T`. |
| BNB Smart Chain wallet (USDT/USDC BEP20) | Your address starting with `0x`. |
| Ethereum wallet (USDT/USDC ERC20) | Your address starting with `0x`. |
| Title | The name customers see at checkout, "Pay with crypto" by default. |
| Test mode | No for real payments. Yes tries the checkout with test coins, no real money. |
| Payment from applicable countries, Sort order | Optional, the usual Magento payment restrictions. |

Fill one or more wallets; leave a network empty to not offer it. If you remove a network, open orders in that coin cannot get a new payment address after their window closes. Paste each address from your wallet: an address in the wrong format is refused when you save. Each payment goes straight to the wallet of the coin the customer pays with. With more than one coin the customer picks one at checkout. Save the configuration and flush the cache.

That is all. The module finds the Suawave API, builds the callback address from your store's base URL and fetches the signing key by itself. Until it has a wallet and a verified key, the method stays hidden at checkout and an admin message says what is missing.

## Test mode

Use Test mode to try the whole checkout without real money.

1. Set Test mode to Yes, save and flush the cache. Every admin page now shows "Suawave test mode is on". The test environment's signing key is fetched by itself and kept apart from the live key.
2. Place an order with Suawave payments. It gets the comment "Suawave test-mode order" and its payment information shows "Mode: Suawave test mode, no real funds". Do not ship goods for it.
3. Simulate the customer's payment on the test environment: `POST https://testapi.suawave.com/test_helpers/{ticker}/deposit/?callback=<the order's callback URL>&value=<amount>`, for example with the ticker `trc20/usdt`. The test environment then sends the usual signed callbacks and the order is invoiced as in live mode.

While Test mode is Yes the store accepts only test callbacks; while it is No it refuses every test callback, so a test payment can never mark a real order paid. Set Test mode back to No and flush the cache before you take real payments.

## What your customer sees

1. At checkout the customer picks Pay with crypto (with the Suawave logo), chooses the coin if you offer more than one, and places the order.
2. The success page shows the amount in the coin, the deposit address and a QR code.
3. After the customer pays, the order stays `pending` until the gateway confirms the deposit. A confirmed deposit invoices the order and sets it to `processing`.
4. A smaller payment adds an order comment and keeps the order open. A later deposit is added to the total.
5. The page and the order's payment information show the deadline. After it, an unpaid order shows "Payment window closed" with the order number and no address; the customer can ask for a new payment address with one button. A paid order shows "Payment received".

## What you see as the merchant

While the order waits, its payment information in the admin shows the coin, the amount, the deposit address and the deadline. Every confirmed deposit is written as an order comment with the transaction hash and the running total. A closed payment window and a renewed address are written as comments too. A deposit to a replaced address still pays an unpaid order. A deposit that arrives after the order is already paid adds the comment "payment received on a previous attempt, reconcile" and never changes the order status, so check it against the gateway and refund it by hand. Nothing the customer's browser sends changes an order.

## Check that it works

Open `https://<your store>/suawave/callback/index` in a browser. The answer `401 missing signature` means the route is reachable and refusing unsigned requests, as it should.

## Troubleshooting

| Symptom | Cause |
|---|---|
| The method is missing at checkout | Not enabled, no valid wallet, the signing key could not be fetched yet (the admin message says which), an unsupported store currency or no fresh price from the gateway. |
| Order stays pending after payment | Suawave could not reach the store: check that the secure base URL is the public HTTPS address of the store, and any firewall or CDN in front of it. |
| Callback answers 503 | The store has no signing key yet because it cannot reach `api.suawave.com` (or `testapi.suawave.com` in Test mode). It retries by itself. |
| Callback answers 403 "test callback refused" or "live callback refused" | Test mode does not match the environment that created the order. Use Test mode Yes only with testapi.suawave.com orders and No with live orders. |

## Support

Documentation: https://suawave.com/docs. Support: https://suawave.com.
