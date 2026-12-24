# @suawave/gateway-client

TypeScript/JavaScript client for the gateway API. Zero runtime dependencies: it uses `fetch` and, for signature checks in Node, `node:crypto`. ESM and CommonJS builds with type declarations. Works in Node 20+ and in browsers.

```
npm install @suawave/gateway-client
```

## Create an order with the keyless public API

No registration or API key is needed. Create one order per payment with a unique callback URL containing your customer id, order reference and an unguessable nonce:

```js
import { GatewayClient } from '@suawave/gateway-client';

const client = new GatewayClient();
const order = await client.publicCreate({
  ticker: 'trc20/usdt',
  address: process.env.PAYOUT_ADDRESS,
  callback: 'https://shop.example/api/crypto?customer=42&order=1001&nonce=7f3a9c',
  json: true,
});
console.log(order.address_in, order.minimum_transaction_coin, order.expires_at);
```

The order is open for 24 hours in production or 15 minutes on `https://testapi.suawave.com`. Use the returned `expires_at` as the deadline and stop showing the address then. The address stays bound to its ticker and callback pair. Repeating create returns the same address and deadline without extending it. Never save an address for a later payment: each new attempt, month or top-up needs another callback URL, for example a fresh `nonce` or `&v=2`. Deposits outside the short timing grace and deposits below the minimum are held without forwarding or callbacks. Poll `publicLogs`: `callbacks` lists eligible deposits and stored attempt `uuid` values; `held_deposits` lists still-held deposits separately, with reasons `below_minimum`, `after_expiry` or `under_review`. Held amounts never count as payment.

## Verify and acknowledge public callbacks (Next.js)

For the JSON POST selected above, verify `x-ca-signature` over the exact raw body before parsing it. Fetch and cache the key from `/pubkey/` with `publicCallbackKey()`. This `app/api/crypto/route.js` handler uses the Node runtime:

```js
import { GatewayClient } from '@suawave/gateway-client';
import { verifyCallbackSignature, SignatureVerificationError } from '@suawave/gateway-client/verify';
import { recordPublicCallback } from '@/lib/orders';

export const runtime = 'nodejs';
const client = new GatewayClient();
let cachedKey;

async function callbackKey() {
  cachedKey ??= (await client.publicCallbackKey()).pubkey;
  return cachedKey;
}

export async function POST(request) {
  const rawBody = Buffer.from(await request.arrayBuffer());
  const publicKeyPem = await callbackKey();
  try {
    verifyCallbackSignature({
      publicKeyPem,
      signature: request.headers.get('x-ca-signature') ?? undefined,
      signedData: rawBody,
    });
  } catch (error) {
    if (error instanceof SignatureVerificationError) {
      return new Response('invalid signature', { status: 401 });
    }
    throw error;
  }
  const fields = JSON.parse(rawBody.toString('utf8'));
  if (fields.livemode === '0') return new Response('test callback', { status: 400 });
  await recordPublicCallback(fields, new URL(request.url).searchParams);
  return new Response('*ok*', { status: 200 });
}
```

`recordPublicCallback` is your database operation: check the stored order, customer, ticker, address and amount; record a unique `uuid` and update the order in one transaction. Ignore a repeated `uuid` and still acknowledge it. Fulfil only on `pending === '0'` after the confirmed amount satisfies your order; `pending === '1'` is detection only. Let storage failures fail the request so delivery can retry. Answer HTTP 200 with `*ok*` after storing the event, within 30 seconds. Pending and confirmed callbacks have different UUIDs.

For default GET callbacks, verify the exact full external URL, preserving query order and encoding; never reconstruct it from parsed query parameters. For form POST, verify the raw body just as for JSON. Signature verification is in the Node-only `/verify` entry point; the main entry can also be used in browsers. Keep test-host keys separate from production keys.

## Amounts are strings

Every amount (`amount`, `received_amount`, fees, minimums) is a decimal string such as `"100.50"`. Never pass or store a JavaScript `number` for money: `0.1 + 0.2` is not `0.3`. The client rejects a non-string or malformed amount before sending anything. USDT and USDC on BNB Smart Chain use 18 decimals; TRON USDT and Ethereum USDT and USDC use 6. `toBaseUnits` needs the correct number for the selected network and asset. If you need arithmetic, use `BigInt` on integer base units:

```js
import { toBaseUnits, fromBaseUnits } from '@suawave/gateway-client';

const units = toBaseUnits('100.50', 6);
const total = fromBaseUnits(units * 3n, 6);
```

## Public operations

No-registration public API (no key): `publicCreate`, `publicInfo`, `publicLogs`, `publicEstimate`, `publicQrCode`, `publicConvert`, `publicTickerConvert`, `publicCallbackKey`. Tickers keep their slash, for example `"trc20/usdt"`.

Test environment only: `simulateDeposit`, `testDeposits` (see Test mode).

Every method accepts `{ signal }` to cancel; `timeoutMs` in the constructor (default 30 seconds) bounds each request.

## Test mode

`https://testapi.suawave.com` (exported as `testBaseUrl`) runs the same public API on mock chains: no real money moves. `new GatewayClient({ testMode: true })` selects it when you pass no `baseUrl`; an explicit `baseUrl` always wins. The test host signs callbacks with its own key, so fetch `publicCallbackKey()` from it and keep it apart from the production key. Every test response and every test callback carries `livemode: "0"`; production callbacks never carry the field.

```js
const client = new GatewayClient({ testMode: true });
const order = await client.publicCreate({ ticker: 'trc20/usdt', callback, address: payout, pending: true });

const deposit = await client.simulateDeposit('trc20/usdt', { callback: order.callback_url, value: '25' });
console.log(deposit.txid_in, deposit.value_coin, deposit.forwarded);

const { deposits } = await client.testDeposits('trc20/usdt', order.callback_url);
for (const d of deposits) console.log(d.txid_in, d.state, d.txid_out);
```

`simulateDeposit` sends a deposit to the order's `address_in` on the mock chain (omit `value` for the ticker minimum). It then goes through detection and forwarding, and your callback URL receives the normal signed pending and confirmed callbacks. No order for that ticker and callback answers 404 (`ApiError`), bad parameters 400, too many calls 429 (`RateLimitError`). Both helpers exist only on the test host.

In your callback handler, after the signature check, reject a callback with `livemode === '0'` in production and one without it in your test setup.

## Errors

| Class | When |
|---|---|
| `ApiError` | HTTP error. `status`, `code` (for example `DUPLICATE_EXTERNAL_ID`), `message`, `requestId`, `body`. |
| `RateLimitError` | HTTP 429, extends `ApiError`. `retryAfterSeconds` from the `Retry-After` header, or `undefined`. |
| `NetworkError` | Connection failure, timeout or abort. `aborted` is `true` for timeout and abort. |
| `MalformedResponseError` | A success status with a body that is not the expected JSON. |
| `InvalidAmountError` | An amount that is not a plain decimal string. |

## Develop

```
npm ci
npm run build
npm test
```

The API base URL defaults to `https://api.suawave.com` when `baseUrl` is omitted, or to `https://testapi.suawave.com` with `testMode: true`.

## API-key operations

### Create a merchant payment

Merchant operations need your API key. Keep it on your server, never in browser code.

```js
import { GatewayClient, ApiError, RateLimitError } from '@suawave/gateway-client';

const client = new GatewayClient({
  baseUrl: process.env.GATEWAY_BASE_URL,
  apiKey: process.env.GATEWAY_API_KEY,
});

try {
  const payment = await client.createPayment(
    { external_id: 'order_1001', network: 'TRON', asset: 'USDT', amount: '100.50' },
    { idempotencyKey: 'order_1001-create' },
  );
  console.log(payment.id, payment.deposit_address, payment.expires_at);

  const current = await client.getPayment(payment.id);
  console.log(current.status, current.received_amount);
} catch (error) {
  if (error instanceof RateLimitError) {
    console.error(`slow down, retry in ${error.retryAfterSeconds ?? 1}s`);
  } else if (error instanceof ApiError) {
    console.error(error.status, error.code, error.message, error.requestId);
  } else {
    throw error;
  }
}
```

Without an `idempotencyKey` the client generates a random one. Pass your own, derived from your order, so that retrying after a timeout cannot create a second payment: the gateway returns the stored response for the same key and request.

### Merchant operations

`createPayment`, `getPayment`, `getPaymentByExternalId`, `listPayments` (cursor pages), `iteratePayments` (async iterator over all pages), `listNetworks`, `listFees` all require a server-side API key.

### Verify merchant webhooks

**Merchant webhooks** (`X-Gateway-Signature: v1=<hex>`, HMAC-SHA256 over `timestamp + "." + raw body`, 5 minute tolerance). Express needs the raw bytes, so use `express.raw`:

```js
import express from 'express';
import { constructWebhookEvent, SignatureVerificationError } from '@suawave/gateway-client/verify';

const app = express();

app.post('/webhooks/gateway', express.raw({ type: 'application/json' }), (req, res) => {
  let event;
  try {
    event = constructWebhookEvent({
      secret: process.env.GATEWAY_WEBHOOK_SECRET,
      headers: req.headers,
      rawBody: req.body,
    });
  } catch (error) {
    if (error instanceof SignatureVerificationError) {
      return res.status(401).send(error.reason);
    }
    throw error;
  }
  if (!alreadyProcessed(event.id)) {
    storeAndQueue(event);
  }
  res.sendStatus(200);
});
```

`event.data.amount` and `event.data.received_amount` are decimal strings. Deduplicate on `event.id`, and treat `GET /v1/payments/{id}` as the source of truth. See `docs/api/webhooks.md` for retries and ordering.

### Merchant end-to-end check

End-to-end check against a running gateway (not part of `npm test`):

```
npm run build
node scripts/e2e.mjs https://api.example.test <api-key>
node scripts/e2e.mjs https://api.example.test <api-key> --wait-for-status settled --timeout-seconds 180
```

The first form creates a payment and exercises the API. With `--wait-for-status` the script prints the deposit address and polls until you deposit on the mock chain and the payment reaches that status.

## License

MIT, see [LICENSE](LICENSE).
