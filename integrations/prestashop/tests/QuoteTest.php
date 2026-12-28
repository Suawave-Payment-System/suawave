<?php

declare(strict_types=1);

namespace Suawave\Tests;

use PHPUnit\Framework\TestCase;
use Suawave\CheckoutService;
use Suawave\CoinUnavailable;
use Suawave\GatewayClient;
use Suawave\GatewayException;
use Suawave\HttpResponse;
use Suawave\PaymentRecord;
use Suawave\Quote;
use Suawave\ShopUrl;

final class QuoteTest extends TestCase
{
    private const BSC = '0xd633124153b8a87ce7eb583841da8f696f1a001d';

    public function testUsdIsPaidOneToOneWithoutAConversion(): void
    {
        $transport = new ScriptedTransport([$this->created('TDeposit', 'TPayout')]);

        $record = $this->service($transport, new InMemoryPaymentStore())->begin(7, 'trc20/usdt', new Quote('25.00', 'usd'));

        $this->assertSame('25.00', $record->amount);
        $this->assertSame('25.00 USD', $record->quote);
        $this->assertCount(1, $transport->requested);
        $this->assertStringNotContainsString('/convert/', $transport->requested[0]);
    }

    public function testOtherCurrenciesAreConvertedWithTheGatewayRateAndRoundedUp(): void
    {
        $transport = new SequenceTransport([
            new HttpResponse(200, json_encode(['status' => 'success', 'value_coin' => '26.705710000000000001', 'exchange_rate' => '1.068'])),
            $this->created('0xdeposit', self::BSC),
        ]);

        $record = $this->service($transport, new InMemoryPaymentStore())->begin(7, 'bep20/usdc', new Quote('25.00', 'EUR'));

        $this->assertSame('https://api.example/bep20/usdc/convert/?value=25.00&from=eur', $transport->requested[0]);
        $this->assertStringStartsWith('https://api.example/bep20/usdc/create/?', $transport->requested[1]);
        $this->assertStringContainsString('address=' . self::BSC, $transport->requested[1]);
        $this->assertSame('26.705711', $record->amount);
        $this->assertSame('25.00 EUR', $record->quote);
        $this->assertSame('bep20/usdc', $record->ticker);
    }

    public function testTheSameFiatQuoteReusesTheAttemptWithoutAskingForANewRate(): void
    {
        $store = new InMemoryPaymentStore();
        $transport = new SequenceTransport([
            new HttpResponse(200, json_encode(['status' => 'success', 'value_coin' => '26.70'])),
            $this->created('0xdeposit', self::BSC),
        ]);
        $service = $this->service($transport, $store);

        $first = $service->begin(7, 'bep20/usdt', new Quote('25.00', 'EUR'));
        $again = $service->begin(7, 'bep20/usdt', new Quote('25.00', 'EUR'));

        $this->assertSame($first, $again);
        $this->assertCount(2, $transport->requested);
    }

    public function testAnotherCoinOrTotalCreatesANewAttempt(): void
    {
        $store = new InMemoryPaymentStore();
        $transport = new SequenceTransport([
            $this->created('TDeposit', 'TPayout'),
            $this->created('0xdeposit', self::BSC),
            $this->created('0xdeposit2', self::BSC),
        ]);
        $service = $this->service($transport, $store);

        $first = $service->begin(7, 'trc20/usdt', new Quote('25.00', 'USD'));
        $second = $service->begin(7, 'bep20/usdt', new Quote('25.00', 'USD'));
        $third = $service->begin(7, 'bep20/usdt', new Quote('26.00', 'USD'));

        $this->assertSame(PaymentRecord::SUPERSEDED, $store->records['TDeposit']->status);
        $this->assertSame('bep20/usdt', $second->ticker);
        $this->assertSame('26.00', $third->amount);
        $this->assertCount(3, $transport->requested);
        $this->assertSame($first->cartId, $third->cartId);
    }

    public function testLegacyRowWithoutAQuoteComparesTheAmount(): void
    {
        $store = new InMemoryPaymentStore();
        $store->records['TOld'] = new PaymentRecord(7, 55, 'n', 'trc20/usdt', 'TOld', 'TPayout', '25.00', '10', '0', PaymentRecord::AWAITING, null);
        $transport = new ScriptedTransport([$this->created('TNew', 'TPayout')]);

        $kept = $this->service($transport, $store)->begin(7, 'trc20/usdt', new Quote('25.00', 'USD'));
        $this->assertSame('TOld', $kept->addressIn);
        $this->assertSame([], $transport->requested);

        $resumed = $this->service($transport, $store)->resume(7);
        $this->assertSame('TOld', $resumed->addressIn);
    }

    public function testResumeWithTheCurrentOrderTotalCreatesAFreshQuoteWhenTheOrderChanged(): void
    {
        $store = new InMemoryPaymentStore();
        $store->records['TOld'] = new PaymentRecord(7, 55, 'n', 'trc20/usdt', 'TOld', 'TPayout', '25.00', '10', '0', PaymentRecord::AWAITING, null, '25.00 USD');
        $transport = new ScriptedTransport([$this->created('TNew', 'TPayout')]);
        $service = $this->service($transport, $store);

        $kept = $service->resume(7, new Quote('25.00', 'USD'));
        $this->assertSame('TOld', $kept->addressIn);
        $this->assertSame([], $transport->requested);

        $fresh = $service->resume(7, new Quote('100.00', 'USD'));
        $this->assertSame('TNew', $fresh->addressIn);
        $this->assertSame('100.00', $fresh->amount);
        $this->assertSame('100.00 USD', $fresh->quote);
        $this->assertSame('https://shop.example', $fresh->callbackOrigin);
        $this->assertSame(PaymentRecord::SUPERSEDED, $store->records['TOld']->status);
    }

    public function testRenewalKeepsTheCoinAndFailsClearlyWhenItsWalletWasRemoved(): void
    {
        $store = new InMemoryPaymentStore();
        $store->records['0xOld'] = new PaymentRecord(7, 55, 'n', 'bep20/usdt', '0xOld', self::BSC, '25.00', '10', '0', PaymentRecord::AWAITING, 1, '25.00 USD');
        $transport = new ScriptedTransport([$this->created('TNew', 'TPayout')]);

        try {
            $this->service($transport, $store, ['trc20/usdt' => 'TPayout'])->resume(7, new Quote('25.00', 'USD'));
            $this->fail('the renewal switched coins');
        } catch (CoinUnavailable $refused) {
            $this->assertStringContainsString('bep20/usdt', $refused->getMessage());
        }
        $this->assertSame([], $transport->requested);
        $this->assertSame(['0xOld'], array_keys($store->records));
        $this->assertSame(PaymentRecord::AWAITING, $store->records['0xOld']->status);
    }

    public function testShopUrlSignedOriginKeepsTheSchemeAndPort(): void
    {
        $this->assertSame('https://shop.example', ShopUrl::signedOrigin('https://Shop.Example/index.php?fc=module'));
        $this->assertSame('http://shop.example:8080', ShopUrl::signedOrigin('http://shop.example:8080/store/'));
        $this->assertSame('https://shop.example', ShopUrl::signedOrigin('https://shop.example/'));
        $this->assertSame('', ShopUrl::signedOrigin('ftp://shop.example'));
        $this->assertSame('', ShopUrl::signedOrigin(''));
    }

    public function testQuoteFromAnAmountUsesTheCurrencyPrecision(): void
    {
        $this->assertSame('10.123 KWD', Quote::fromAmount(10.123, 3, 'kwd')->label());
        $this->assertSame('10.12 EUR', Quote::fromAmount(10.123, 2, 'EUR')->label());
        $this->assertSame('1500 JPY', Quote::fromAmount(1499.6, 0, 'JPY')->label());
        $this->assertSame('3 JPY', Quote::fromAmount(2.5, -1, 'JPY')->label());
        $this->assertTrue(Quote::fromAmount(10.1, 3, 'KWD')->sameAs(new Quote('10.10', 'KWD')));
        $this->assertFalse(Quote::fromAmount(10.123, 3, 'KWD')->sameAs(new Quote('10.12', 'KWD')));
        $this->assertFalse((new Quote('10.12', 'KWD'))->sameAs(new Quote('10.12', 'BHD')));
        $this->assertTrue((new Quote('10.123450', 'USD'))->matches(new Quote('10.12', 'USD')));
        $this->assertTrue((new Quote('10.125', 'USD'))->matches(new Quote('10.13', 'USD')));
        $this->assertFalse((new Quote('10.125', 'USD'))->matches(new Quote('10.12', 'USD')));
        $this->assertTrue((new Quote('12', 'USD'))->matches(new Quote('12.00', 'USD')));
        $this->assertFalse((new Quote('12', 'USD'))->matches(new Quote('12.40', 'USD')));
        $this->assertFalse((new Quote('10.12', 'USD'))->matches(new Quote('10.12', 'EUR')));
        $this->assertSame('10.12', (new Quote('10.123450', 'USD'))->roundedTo(2));
        $this->assertSame('11', (new Quote('10.5', 'USD'))->roundedTo(0));
        $this->assertSame('10.5', (new Quote('10.5', 'USD'))->roundedTo(3));
        $this->assertSame(6, (new Quote('10.123450', 'USD'))->scale());
        $this->expectException(GatewayException::class);
        Quote::fromAmount(0.001, 2, 'EUR');
    }

    public function testCoinWithoutAWalletIsRefusedBeforeAnyRequest(): void
    {
        $transport = new ScriptedTransport([$this->created('TDeposit', 'TPayout')]);

        try {
            $this->service($transport, new InMemoryPaymentStore())->begin(7, 'erc20/usdt', new Quote('25.00', 'USD'));
            $this->fail('expected a refusal');
        } catch (GatewayException $refused) {
            $this->assertStringContainsString('erc20/usdt', $refused->getMessage());
        }
        $this->assertSame([], $transport->requested);
    }

    public function testQuoteLabelRoundTripsAndRefusesNonsense(): void
    {
        $this->assertSame('12.50 TRY', Quote::fromLabel('12.50 TRY')->label());
        $this->assertNull(Quote::fromLabel(''));
        $this->assertNull(Quote::fromLabel('12.50'));
        $this->assertNull(Quote::fromLabel('-1 USD'));
        $this->assertNull(Quote::fromLabel('1 DOLLARS'));
        $this->expectException(GatewayException::class);
        new Quote('0', 'USD');
    }

    private function service($transport, InMemoryPaymentStore $store, ?array $payouts = null): CheckoutService
    {
        return new CheckoutService(
            new GatewayClient('https://api.example', $transport),
            $store,
            $payouts ?? ['trc20/usdt' => 'TPayout', 'bep20/usdt' => self::BSC, 'bep20/usdc' => self::BSC],
            'https://shop.example/cb'
        );
    }

    private function created(string $address, string $payout): HttpResponse
    {
        return new HttpResponse(200, json_encode([
            'status' => 'success', 'address_in' => $address, 'address_out' => $payout,
            'callback_url' => 'u', 'minimum_transaction_coin' => '10.000000', 'expires_at' => '2099-01-01T00:00:00Z',
        ]));
    }
}

final class SequenceTransport implements \Suawave\HttpTransport
{
    public array $requested = [];

    public function __construct(private array $responses)
    {
    }

    public function get(string $url): HttpResponse
    {
        $this->requested[] = $url;
        return array_shift($this->responses) ?? new HttpResponse(500, '{}');
    }
}
