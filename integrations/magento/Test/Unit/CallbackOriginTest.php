<?php

declare(strict_types=1);

namespace Suawave\Payment\Test\Unit;

use Suawave\Payment\Core\CallbackProcessor;
use Suawave\Payment\Core\CallbackRequest;
use Suawave\Payment\Core\ExpectedPayment;
use Suawave\Payment\Core\PaymentLedgerInterface;
use Suawave\Payment\Core\SignatureVerifier;
use Suawave\Payment\Model\CallbackOriginResolver;
use Suawave\Payment\Model\OrderPaymentLedger;
use PHPUnit\Framework\TestCase;

final class InfoLedger implements PaymentLedgerInterface
{
    public function __construct(public array $info, public ?int $storeId = null)
    {
    }

    public function find(string $orderReference): ?ExpectedPayment
    {
        return $orderReference === Fixtures::ORDER
            ? ExpectedPayment::fromInfo($orderReference, $this->info, [], $this->storeId)
            : null;
    }

    public function recordPending(string $orderReference, string $nonce, string $depositTransaction, string $ticker): void
    {
    }

    public function applyDeposit(
        string $orderReference,
        string $eventUuid,
        string $depositTransaction,
        string $depositAmount,
        string $newReceivedTotal,
        bool $fullyPaid,
        ?int $previousAttempt = null,
        bool $quoteChanged = false,
        string $payoutTransaction = ''
    ): void {
        $this->info[ExpectedPayment::RECEIVED] = $newReceivedTotal;
        $this->info[ExpectedPayment::PAID] = $fullyPaid ? '1' : '0';
    }

    public function noteReconcile(string $orderReference, string $eventUuid, string $depositTransaction, string $depositAmount): void
    {
    }
}

final class CallbackOriginTest extends TestCase
{
    private const NEW_NONCE = 'aaaabbbbccccddddeeeeffff00001111';

    public function testStoredCallbackUrlDecidesTheOriginEvenAfterTheBaseUrlChanged(): void
    {
        $resolver = $this->resolver($this->info('https://old-shop.example:8443/sub/suawave/callback/index?order=1&nonce=n'), 'https://legacy.example');
        self::assertSame('https://old-shop.example:8443', $resolver->resolve(Fixtures::ORDER, Fixtures::NONCE));
    }

    public function testOneZeroAttemptWithoutAStoredUrlUsesTheLegacyOriginOrTheStore(): void
    {
        self::assertSame('https://legacy.example', $this->resolver($this->info(''), 'https://legacy.example/')->resolve(Fixtures::ORDER, Fixtures::NONCE));
        self::assertSame('https://shop.example', $this->resolver($this->info(''), '')->resolve(Fixtures::ORDER, Fixtures::NONCE));
    }

    public function testUnknownOrderNonceOrMalformedReferenceUsesTheStoreOrigin(): void
    {
        $resolver = $this->resolver($this->info('https://old-shop.example/suawave/callback/index'), 'https://legacy.example');
        self::assertSame('https://shop.example', $resolver->resolve('000000999', Fixtures::NONCE));
        self::assertSame('https://shop.example', $resolver->resolve(Fixtures::ORDER, 'other-nonce'));
        self::assertSame('https://shop.example', $this->resolver($this->info(''), 'https://legacy.example')->resolve(Fixtures::ORDER, 'other-nonce'));
        self::assertSame('https://shop.example', $resolver->resolve(Fixtures::ORDER, ''));
        self::assertSame('https://shop.example', $resolver->resolve('../x', Fixtures::NONCE));
    }

    public function testOneZeroAttemptUsesTheOrdersWebsiteNotTheRequestsStore(): void
    {
        $stores = new class implements \Magento\Store\Model\StoreManagerInterface {
            public function getStore($storeId = null)
            {
                return new StoreStub($storeId === 2 ? 'https://shop-b.example/' : 'https://shop-a.example/', $storeId ?? 1);
            }
        };
        $scope = new class implements \Magento\Framework\App\Config\ScopeConfigInterface {
            public array $legacy = [1 => 'https://legacy-a.example', 2 => 'https://legacy-b.example'];

            public function getValue($path, $scopeType = 'default', $scopeCode = null)
            {
                return $path === 'payment/suawave/external_origin' ? ($this->legacy[$scopeCode ?? 1] ?? '') : null;
            }
        };
        $config = new \Suawave\Payment\Model\Config($scope, $stores);
        $resolver = new CallbackOriginResolver($config, new InfoLedger($this->info(''), 2));
        self::assertSame('https://legacy-b.example', $resolver->resolve(Fixtures::ORDER, Fixtures::NONCE));
        $scope->legacy[2] = '';
        self::assertSame('https://shop-b.example', $resolver->resolve(Fixtures::ORDER, Fixtures::NONCE));
        self::assertSame('https://shop-b.example', $resolver->resolve(Fixtures::ORDER, 'other-nonce'));
        self::assertSame('https://shop-a.example', $resolver->resolve('000000999', Fixtures::NONCE));

        $pair = KeyPair::generate(2048);
        $scope->legacy[2] = 'https://legacy-b.example';
        $query = http_build_query([
            'order' => Fixtures::ORDER, 'nonce' => Fixtures::NONCE, 'uuid' => 'get-b', 'address_in' => Fixtures::ADDRESS,
            'txid_in' => 'tx-get-b', 'coin' => 'trc20_usdt', 'pending' => '0', 'value_coin' => '25.000000',
        ], '', '&', PHP_QUERY_RFC3986);
        $uri = '/suawave/callback/index?' . $query;
        $ledger = new InfoLedger($this->info(''), 2);
        $processor = new CallbackProcessor(new SignatureVerifier(), new MemoryKeys($pair->publicPem, $pair->publicPem), $ledger, new MemoryEvents(), new class implements \Suawave\Payment\Core\OrderTransactionInterface {
            public function runLocked(string $orderReference, callable $work): mixed
            {
                return $work();
            }
        });
        $origin = (new CallbackOriginResolver($config, $ledger))->resolve(Fixtures::ORDER, Fixtures::NONCE);
        $response = $processor->handle(new CallbackRequest('GET', $origin . $uri, '', '', $pair->sign('https://legacy-b.example' . $uri)));
        self::assertTrue($response->isAcknowledged());
        self::assertSame('1', $ledger->info[ExpectedPayment::PAID]);
    }

    public function testPreviousAttemptKeepsItsOwnCallbackOrigin(): void
    {
        $info = ExpectedPayment::supersededInfo(
            $this->info('https://old-shop.example/suawave/callback/index'),
            ['nonce' => self::NEW_NONCE, 'address_in' => 'TNew', 'ticker' => Fixtures::TICKER, 'expected' => '1', 'expires_at' => '', 'callback_url' => 'https://new-shop.example/suawave/callback/index']
        );
        $resolver = $this->resolver($info, '');
        self::assertSame('https://old-shop.example', $resolver->resolve(Fixtures::ORDER, Fixtures::NONCE));
        self::assertSame('https://new-shop.example', $resolver->resolve(Fixtures::ORDER, self::NEW_NONCE));
    }

    public function testSignedGetCallbackOfAOneZeroOrderVerifiesAgainstTheLegacyOrigin(): void
    {
        $pair = KeyPair::generate(2048);
        $ledger = new InfoLedger($this->info(''));
        $query = http_build_query([
            'order' => Fixtures::ORDER, 'nonce' => Fixtures::NONCE, 'uuid' => 'get-1', 'address_in' => Fixtures::ADDRESS,
            'txid_in' => 'tx-get-1', 'coin' => 'trc20_usdt', 'pending' => '0', 'value_coin' => '25.000000',
        ], '', '&', PHP_QUERY_RFC3986);
        $uri = '/suawave/callback/index?' . $query;
        $signature = $pair->sign('https://legacy.example' . $uri);
        $events = new MemoryEvents();
        $processor = new CallbackProcessor(new SignatureVerifier(), new MemoryKeys($pair->publicPem, $pair->publicPem), $ledger, $events, new class implements \Suawave\Payment\Core\OrderTransactionInterface {
            public function runLocked(string $orderReference, callable $work): mixed
            {
                return $work();
            }
        });
        $withStore = $processor->handle(new CallbackRequest('GET', 'https://shop.example' . $uri, '', '', $signature));
        self::assertSame(401, $withStore->status);
        $origin = $this->resolver($ledger->info, 'https://legacy.example')->resolve(Fixtures::ORDER, Fixtures::NONCE);
        $response = $processor->handle(new CallbackRequest('GET', $origin . $uri, '', '', $signature));
        self::assertTrue($response->isAcknowledged());
        self::assertSame('1', $ledger->info[ExpectedPayment::PAID]);
    }

    public function testChangedOrderTotalKeepsTheOrderUnpaidWithANote(): void
    {
        $shop = new AttemptHarness();
        $shop->order->payment->info[ExpectedPayment::FIAT_AMOUNT] = '25.00';
        $shop->order->payment->info[ExpectedPayment::FIAT_CURRENCY] = 'EUR';
        $shop->order->grandTotal = '30.0000';
        self::assertTrue($shop->confirm(AttemptHarness::OLD_NONCE, AttemptHarness::OLD_ADDRESS, 'changed-1')->isAcknowledged());
        self::assertSame('0', $shop->info(ExpectedPayment::PAID));
        self::assertSame('new', $shop->order->state);
        self::assertSame(1, $shop->notesContaining('The order total or currency changed'));
    }

    public function testChangedOrderCurrencyKeepsTheOrderUnpaid(): void
    {
        $shop = new AttemptHarness();
        $shop->order->payment->info[ExpectedPayment::FIAT_AMOUNT] = '25.00';
        $shop->order->payment->info[ExpectedPayment::FIAT_CURRENCY] = 'EUR';
        $shop->order->orderCurrency = 'GBP';
        $shop->confirm(AttemptHarness::OLD_NONCE, AttemptHarness::OLD_ADDRESS, 'changed-2');
        self::assertSame('0', $shop->info(ExpectedPayment::PAID));
    }

    public function testUnchangedOrderTotalPaysAsBefore(): void
    {
        $shop = new AttemptHarness();
        $shop->order->payment->info[ExpectedPayment::FIAT_AMOUNT] = '25.00';
        $shop->order->payment->info[ExpectedPayment::FIAT_CURRENCY] = 'EUR';
        $shop->order->grandTotal = '25.0000';
        $shop->confirm(AttemptHarness::OLD_NONCE, AttemptHarness::OLD_ADDRESS, 'same-1');
        self::assertSame('1', $shop->info(ExpectedPayment::PAID));
        self::assertSame(0, $shop->notesContaining('The order total or currency changed'));
        self::assertStringContainsString('changed after this payment address was quoted', OrderPaymentLedger::QUOTE_CHANGED_NOTE);
    }

    private function info(string $callbackUrl): array
    {
        return ExpectedPayment::attemptInfo([
            'nonce' => Fixtures::NONCE,
            'address_in' => Fixtures::ADDRESS,
            'ticker' => Fixtures::TICKER,
            'expected' => '25.000000',
            'expires_at' => '',
            'callback_url' => $callbackUrl,
        ]);
    }

    private function resolver(array $info, string $legacyOrigin): CallbackOriginResolver
    {
        return new CallbackOriginResolver(
            ShopConfig::config(['external_origin' => $legacyOrigin], 'https://shop.example/'),
            new InfoLedger($info)
        );
    }
}
