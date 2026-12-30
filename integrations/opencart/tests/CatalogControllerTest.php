<?php

declare(strict_types=1);

namespace Suawave\Tests;

use Suawave\CallbackProcessor;
use Suawave\CallbackRequest;
use Suawave\HttpResponse;
use Suawave\HttpTransport;
use Suawave\KeyStorage;
use Suawave\OpenCartOrderGateway;
use Suawave\PaymentRecord;
use Suawave\PaymentStore;
use Suawave\SignatureVerifier;
use Suawave\TestMode;
use Suawave\Tests\Support\CheckoutModel;
use Suawave\Tests\Support\Config;
use Suawave\Tests\Support\Language;
use Suawave\Tests\Support\Loader;
use Suawave\Tests\Support\Log;
use Suawave\Tests\Support\Order;
use Suawave\Tests\Support\OrderDb;
use Suawave\Tests\Support\Registry;
use Suawave\Tests\Support\Response;
use Suawave\Tests\Support\Session;
use PHPUnit\Framework\TestCase;

if (!defined('DIR_EXTENSION')) {
    define('DIR_EXTENSION', dirname(__DIR__) . '/upload/extension/');
}
if (!defined('DB_PREFIX')) {
    define('DB_PREFIX', 'oc_');
}
require_once __DIR__ . '/Support/OpenCartStubs.php';
require_once DIR_EXTENSION . 'suawave/catalog/controller/payment/suawave.php';

final class TestableCatalogController extends \Opencart\Catalog\Controller\Extension\Suawave\Payment\Suawave
{
    public static PaymentStore $store;
    public static HttpTransport $transport;
    public static KeyStorage $keys;

    protected function keyStorage(): KeyStorage
    {
        return self::$keys;
    }

    protected function paymentStore(): PaymentStore
    {
        return self::$store;
    }

    protected function httpTransport(): HttpTransport
    {
        return self::$transport;
    }
}

final class ControllerTransport implements HttpTransport
{
    public array $requested = [];
    public ?\Closure $during = null;

    public function __construct(private readonly array $answers)
    {
    }

    public function get(string $url): HttpResponse
    {
        $this->requested[] = $url;
        $during = $this->during;
        $this->during = null;
        if ($during !== null) {
            $during();
        }
        return $this->answers[count($this->requested) - 1] ?? new HttpResponse(503, '{}');
    }
}

final class CatalogControllerTest extends TestCase
{
    private const ORIGIN = 'https://shop.example';
    private const PATH = '/index.php?route=extension/suawave/payment/suawave.callback';
    private const PENDING = 1;
    private const PAID = 5;
    private const TRON = 'TBGHBoMgSxw5vqEJnHCNtkwwjeuUvAR7RK';
    private const EVM = '0xd633124153b8a87ce7eb583841da8f696f1a001d';

    private TestKeyPair $pair;
    private InMemoryPaymentStore $store;
    private Order $order;
    private CheckoutModel $model;
    private Response $response;
    private array $historyUnderLock = [];
    private string $method = 'suawave.suawave';

    protected function setUp(): void
    {
        $this->pair = TestKeyPair::generate();
        $this->store = new InMemoryPaymentStore();
        $this->order = new Order(self::PENDING, '25.0000');
        $this->model = new CheckoutModel($this->order);
        $this->order->onHistory = function (): void {
            $this->historyUnderLock[] = $this->store->holdsOrderLock(55);
        };
        TestableCatalogController::$store = $this->store;
        TestableCatalogController::$keys = new MemoryKeyStorage();
        $this->transport([]);
    }

    public function testPaymentArrivingRightAfterTheRenewalIsNotRevertedByTheDeadlineHistory(): void
    {
        $old = $this->expiredAttempt();
        $this->transport([$this->answer('TB', time() + 3600)]);
        $this->store->afterUnlock = function () use ($old): void {
            $this->assertSame('paid', $this->deliver($old, 'uuid-old'));
        };

        $json = $this->confirm();

        $this->assertSame(self::PAID, $this->order->statusId);
        $this->assertSame([self::PENDING, self::PAID], array_column($this->order->history, 'status'));
        $this->assertStringStartsWith('Pay before ', $this->order->history[0]['comment']);
        $this->assertSame([true, true], $this->historyUnderLock);
        $this->assertSame('TB', $json['address']);
        $this->assertSame(PaymentRecord::PAID, $this->store->records['TA']->status);
    }

    public function testPaymentDuringTheCreateRequestWritesNoHistoryForThePaidOrderAndShowsNoAddress(): void
    {
        $old = $this->expiredAttempt();
        $transport = $this->transport([$this->answer('TB', time() + 3600)]);
        $transport->during = function () use ($old): void {
            $this->assertSame('paid', $this->deliver($old, 'uuid-old'));
        };

        $json = $this->confirm();

        $this->assertSame(['status' => 'paid', 'window_closed' => false], $json);
        $this->assertSame(self::PAID, $this->order->statusId);
        $this->assertSame([self::PAID], array_column($this->order->history, 'status'));
        $this->assertArrayNotHasKey('TB', $this->store->records);
    }

    public function testConfirmOnAPaidOrderWritesNoHistoryEvenWhenTheOrderStatusIsStillZero(): void
    {
        $this->store->save(new PaymentRecord(55, 'n', 'trc20/usdt', 'TA', 'TPayout', '25.00', '10.000000', '25.000000', PaymentRecord::PAID, time() - 60));
        $this->order->statusId = 0;
        $transport = $this->transport([]);

        $json = $this->confirm();

        $this->assertSame(['status' => 'paid', 'window_closed' => false], $json);
        $this->assertSame([], $this->order->history);
        $this->assertSame([], $transport->requested);
    }

    public function testFirstConfirmSetsTheWaitingStatusWithTheDeadlineUnderTheLock(): void
    {
        $this->order->statusId = 0;
        $this->transport([$this->answer('TA', time() + 3600)]);

        $json = $this->confirm();

        $this->assertSame('TA', $json['address']);
        $this->assertSame('TA', $json['qr_text']);
        $this->assertSame([self::PENDING], array_column($this->order->history, 'status'));
        $this->assertTrue($this->order->history[0]['notify']);
        $this->assertSame([true], $this->historyUnderLock);
    }

    public function testPollingSwitchesFromAddressToNetworkConfirmationThenPaid(): void
    {
        $this->transport([$this->answer('TA', time() + 3600)]);
        $this->assertSame('TA', $this->confirm()['address']);
        $record = $this->store->findByAddressIn('TA');
        $this->assertSame('pending', $this->deliver($record, 'detected', '1'));

        $payload = $this->poll();
        $this->assertSame('detected', $payload['status']);
        $this->assertSame('Payment received — confirming on TRON, usually about 1 minute.', $payload['message']);
        $this->assertArrayNotHasKey('address', $payload);
        $this->assertArrayNotHasKey('qr_text', $payload);
        $this->assertSame(self::PENDING, $this->order->statusId);
        $this->assertSame('0', $this->store->findByAddressIn('TA')->received);

        $this->assertSame('paid', $this->deliver($record, 'confirmed'));
        $this->assertSame('duplicate', $this->deliver($record, 'confirmed'));
        $this->assertSame('paid', $this->poll()['status']);
        $this->assertSame(self::PAID, $this->order->statusId);
        $this->assertSame('25.000000', $this->store->findByAddressIn('TA')->received);
    }

    public function testStatusAfterTheDeadlineAddsOneClosedNoteKeepsTheStatusAndHidesTheAddress(): void
    {
        $this->expiredAttempt();

        $first = $this->poll();
        $second = $this->poll();

        foreach ([$first, $second] as $json) {
            $this->assertSame('closed', $json['status']);
            $this->assertSame(55, $json['order_id']);
            $this->assertStringContainsString('order 55', $json['closed_text']);
            $this->assertStringNotContainsString('TA', (string) json_encode($json));
        }
        $this->assertCount(1, $this->order->history);
        $this->assertSame(self::PENDING, $this->order->statusId);
        $this->assertTrue($this->order->history[0]['notify']);
        $this->assertSame([true], $this->historyUnderLock);
    }

    public function testStatusOfAnOrderPaidOnAPreviousAttemptReportsPaidWithoutANote(): void
    {
        $this->store->save(new PaymentRecord(55, 'n1', 'trc20/usdt', 'TA', 'TPayout', '25.00', '10.000000', '25.000000', PaymentRecord::PAID, time() - 60));
        $this->store->save(new PaymentRecord(55, 'n2', 'trc20/usdt', 'TB', 'TPayout', '25.00', '10.000000', '0', PaymentRecord::AWAITING, time() - 30));

        $json = $this->poll();

        $this->assertSame(['status' => 'paid', 'window_closed' => false], $json);
        $this->assertSame([], $this->order->history);
    }

    public function testConfirmWithTestModeOffUsesTheConfiguredBaseUrlAndNoTestNote(): void
    {
        $this->order->statusId = 0;
        $transport = $this->transport([$this->answer('TA', time() + 3600)]);

        $this->confirm(['payment_suawave_test_mode' => '0']);

        $this->assertStringStartsWith('https://api.suawave.com/trc20/usdt/create/?', $transport->requested[0]);
        $this->assertStringNotContainsString('test-mode', $this->order->history[0]['comment']);
    }

    public function testConfirmInTestModeUsesTheTestEnvironmentAndMarksTheOrder(): void
    {
        $this->order->statusId = 0;
        $transport = $this->transport([$this->answer('TA', time() + 3600)]);

        $json = $this->confirm(['payment_suawave_test_mode' => '1']);

        $this->assertSame('TA', $json['address']);
        $this->assertStringStartsWith(TestMode::BASE_URL . '/trc20/usdt/create/?', $transport->requested[0]);
        $this->assertStringStartsWith('Suawave test-mode order, no real funds. Pay before ', $this->order->history[0]['comment']);
        $this->assertTrue($this->order->history[0]['notify']);
    }

    public function testCallbackInTestModeVerifiesWithTheTestKeyAndNeedsLivemodeZero(): void
    {
        $record = $this->awaitingAttempt();
        $live = TestKeyPair::generate();
        $config = [
            'payment_suawave_test_mode' => '1',
            'payment_suawave_public_key' => $live->publicPem,
            'payment_suawave_test_public_key' => $this->pair->publicPem,
        ];

        $this->assertSame(401, $this->deliverToController($config, $live, $record, 'uuid-a', ['livemode' => '0']));
        $this->assertSame(400, $this->deliverToController($config, $this->pair, $record, 'uuid-b', []));
        $this->assertSame(self::PENDING, $this->order->statusId);
        $this->assertSame(200, $this->deliverToController($config, $this->pair, $record, 'uuid-c', ['livemode' => '0']));
        $this->assertSame(self::PAID, $this->order->statusId);
    }

    public function testCallbackWithTestModeOffVerifiesWithTheLiveKeyAndRefusesLivemodeZero(): void
    {
        $record = $this->awaitingAttempt();
        $test = TestKeyPair::generate();
        $config = [
            'payment_suawave_test_mode' => '0',
            'payment_suawave_public_key' => $this->pair->publicPem,
            'payment_suawave_test_public_key' => $test->publicPem,
        ];

        $this->assertSame(401, $this->deliverToController($config, $test, $record, 'uuid-a', ['livemode' => '0']));
        $this->assertSame(400, $this->deliverToController($config, $this->pair, $record, 'uuid-b', ['livemode' => '0']));
        $this->assertSame(self::PENDING, $this->order->statusId);
        $this->assertSame(200, $this->deliverToController($config, $this->pair, $record, 'uuid-c', []));
        $this->assertSame(self::PAID, $this->order->statusId);
    }

    public function testTheChosenCoinPicksTheTickerItsWalletAndTheShopCallbackUrl(): void
    {
        $this->order->statusId = 0;
        $this->method = 'suawave.bep20_usdc';
        $transport = $this->transport([$this->answer('0xDeposit', time() + 3600)]);

        $json = $this->confirm(['payment_suawave_wallet_bsc' => self::EVM]);

        $this->assertSame('0xDeposit', $json['address']);
        $this->assertSame('USDC on BNB Smart Chain (BEP20)', $json['asset']);
        $this->assertStringStartsWith('https://api.suawave.com/bep20/usdc/create/?', $transport->requested[0]);
        parse_str((string) parse_url($transport->requested[0], PHP_URL_QUERY), $query);
        $this->assertSame(self::EVM, $query['address']);
        $this->assertStringStartsWith(self::ORIGIN . self::PATH . '&order=55&nonce=', $query['callback']);
        $this->assertSame('bep20/usdc', $this->store->records['0xDeposit']->ticker);
    }

    public function testACoinWithoutAWalletIsRefused(): void
    {
        $this->method = 'suawave.erc20_usdt';
        $transport = $this->transport([$this->answer('TA', time() + 3600)]);

        $json = $this->confirm(['payment_suawave_wallet_bsc' => self::EVM]);

        $this->assertSame(['error' => 'error_coin'], $json);
        $this->assertSame([], $transport->requested);
    }

    public function testANonUsdOrderIsConvertedOnceAndTheQuoteKeepsTheAddressWhenTheRateMoves(): void
    {
        $this->order->statusId = 0;
        $this->order->currency = 'EUR';
        $this->order->currencyValue = '1.00000000';
        $transport = $this->transport([
            new HttpResponse(200, (string) json_encode(['status' => 'success', 'value_coin' => '26.700000', 'exchange_rate' => '1.068'])),
            $this->answer('TA', time() + 3600),
        ]);

        $first = $this->confirm();
        $second = $this->confirm();

        $this->assertCount(2, $transport->requested);
        $this->assertStringStartsWith('https://api.suawave.com/trc20/usdt/convert/?value=25.00&from=eur', $transport->requested[0]);
        $this->assertSame('26.700000', $this->store->records['TA']->amount);
        $this->assertSame('25.00 EUR', $this->store->records['TA']->quote);
        $this->assertSame($first['address'], $second['address']);
        $this->assertSame('26.70', $second['amount']);
    }

    public function testAKuwaitiDinarOrderIsQuotedWithThreeDecimalsAndPaidAgainstThem(): void
    {
        TestableCatalogController::$keys->states['key_live'] = ['pem' => trim($this->pair->publicPem)];
        $this->order->statusId = 0;
        $this->order->total = '10.1230';
        $this->order->currency = 'KWD';
        $this->order->decimalPlace = '3';
        $transport = $this->transport([
            new HttpResponse(200, (string) json_encode(['status' => 'success', 'value_coin' => '25.000000', 'exchange_rate' => '2.47'])),
            $this->answer('TA', time() + 3600),
        ]);

        $this->confirm();

        $this->assertStringStartsWith('https://api.suawave.com/trc20/usdt/convert/?value=10.123&from=kwd', $transport->requested[0]);
        $record = $this->store->records['TA'];
        $this->assertSame('10.123 KWD', $record->quote);
        $this->assertSame(self::ORIGIN, $record->callbackOrigin);
        $this->assertSame('25.000000', $record->amount);
        $this->assertSame(200, $this->deliverToController([], $this->pair, $record, 'uuid-a', []));
        $this->assertSame(self::PAID, $this->order->statusId);
    }

    public function testAZeroDecimalCurrencyIsRoundedToWholeUnits(): void
    {
        $this->order->statusId = 0;
        $this->order->total = '1234.5000';
        $this->order->currency = 'JPY';
        $this->order->decimalPlace = '0';
        $transport = $this->transport([
            new HttpResponse(200, (string) json_encode(['status' => 'success', 'value_coin' => '12.000000', 'exchange_rate' => '0.0097'])),
            $this->answer('TA', time() + 3600),
        ]);

        $this->confirm();

        $this->assertStringStartsWith('https://api.suawave.com/trc20/usdt/convert/?value=1235&from=jpy', $transport->requested[0]);
        $this->assertSame('1235 JPY', $this->store->records['TA']->quote);
    }

    public function testACurrencyWithoutAStoredPrecisionFallsBackToTwoDecimals(): void
    {
        $this->order->statusId = 0;
        $this->order->total = '10.1250';
        $this->order->decimalPlace = null;
        $this->transport([$this->answer('TA', time() + 3600)]);

        $this->confirm();

        $this->assertSame('10.13 USD', $this->store->records['TA']->quote);
        $this->assertSame('10.13', $this->store->records['TA']->amount);
    }

    public function testAThirdDecimalChangeOfTheOrderTotalIsAnOrderChange(): void
    {
        TestableCatalogController::$keys->states['key_live'] = ['pem' => trim($this->pair->publicPem)];
        $this->order->statusId = 0;
        $this->order->total = '10.1230';
        $this->order->currency = 'KWD';
        $this->order->decimalPlace = '3';
        $this->transport([
            new HttpResponse(200, (string) json_encode(['status' => 'success', 'value_coin' => '25.000000', 'exchange_rate' => '2.47'])),
            $this->answer('TA', time() + 3600),
        ]);
        $this->confirm();
        $this->order->total = '10.1240';

        $this->assertSame(200, $this->deliverToController([], $this->pair, $this->store->records['TA'], 'uuid-a', []));
        $this->assertNotSame(self::PAID, $this->order->statusId);
        $this->assertStringContainsString('no longer matches the order total', (string) end($this->order->history)['comment']);
    }

    public function testAnOrderTotalRaisedInTheAdminIsNotPaidByTheOldQuoteAndTheNextConfirmQuotesAgain(): void
    {
        TestableCatalogController::$keys->states['key_live'] = ['pem' => trim($this->pair->publicPem)];
        $this->order->statusId = 0;
        $this->transport([$this->answer('TA', time() + 3600), $this->answer('TB', time() + 3600)]);
        $this->confirm();
        $old = $this->store->records['TA'];
        $this->assertSame('25.00 USD', $old->quote);

        $this->order->total = '100.0000';
        $this->assertSame(200, $this->deliverToController([], $this->pair, $old, 'uuid-a', []));

        $this->assertSame(self::PENDING, $this->order->statusId);
        $this->assertSame('25.000000', $this->store->records['TA']->received);
        $this->assertSame(PaymentRecord::AWAITING, $this->store->records['TA']->status);
        $this->assertStringContainsString('no longer matches the order total', (string) end($this->order->history)['comment']);

        $json = $this->confirm();

        $this->assertSame('TB', $json['address']);
        $this->assertSame('100.00 USD', $this->store->records['TB']->quote);
        $this->assertSame('100.00', $this->store->records['TB']->amount);
        $this->assertSame(PaymentRecord::SUPERSEDED, $this->store->records['TA']->status);
    }

    public function testEveryCatalogEntryUpgradesTheSchemaBeforeTouchingTheExtensionTables(): void
    {
        $record = $this->awaitingAttempt();
        TestableCatalogController::$keys->states['key_live'] = ['pem' => trim($this->pair->publicPem)];
        $this->model->schemaReady = false;
        $transport = $this->transport([$this->answer('TB', time() + 3600)]);

        $this->assertSame(['error' => 'error_gateway'], $this->confirm());
        $this->assertSame(503, $this->deliverToController([], $this->pair, $record, 'uuid-a', []));
        $this->assertSame('schema_unavailable', $this->response->output);
        $this->poll();
        $this->controller()->index();

        $this->assertSame(4, $this->model->schemaChecks);
        $this->assertSame([], $transport->requested);
        $this->assertSame(self::PENDING, $this->order->statusId);

        $this->model->schemaReady = true;
        $this->assertSame(200, $this->deliverToController([], $this->pair, $record, 'uuid-a', []));
        $this->assertSame(self::PAID, $this->order->statusId);
    }

    public function testTheControllerHandsTheLegacyOriginSettingToTheCallbackCheck(): void
    {
        $record = $this->awaitingAttempt();
        TestableCatalogController::$keys->states['key_live'] = ['pem' => trim($this->pair->publicPem)];

        $this->assertSame(401, $this->deliverToController(['payment_suawave_external_origin' => 'https://elsewhere.example/'], $this->pair, $record, 'uuid-a', []));
        $this->assertSame(200, $this->deliverToController(['payment_suawave_external_origin' => self::ORIGIN . '/'], $this->pair, $record, 'uuid-a', []));
        $this->assertSame(self::PAID, $this->order->statusId);
    }

    public function testARenewalKeepsTheCoinOfThePendingOrderWhenTheWalletsChanged(): void
    {
        $this->expiredAttempt();
        $transport = $this->transport([$this->answer('TB', time() + 3600)]);

        $json = $this->confirm(['payment_suawave_wallet_bsc' => self::EVM]);

        $this->assertSame('TB', $json['address']);
        $this->assertStringStartsWith('https://api.suawave.com/trc20/usdt/create/?', $transport->requested[0]);
        $this->assertSame('trc20/usdt', $this->store->records['TB']->ticker);
    }

    public function testARenewalFailsClearlyWhenTheWalletOfItsCoinWasRemovedAndNeverSwitchesCoin(): void
    {
        $this->expiredAttempt();
        $transport = $this->transport([$this->answer('0xNew', time() + 3600)]);
        $this->order->statusId = self::PENDING;

        $generic = $this->confirm(['payment_suawave_wallet_tron' => '', 'payment_suawave_wallet_bsc' => self::EVM]);
        $this->method = 'suawave.trc20_usdt';
        $explicit = $this->confirm(['payment_suawave_wallet_tron' => '', 'payment_suawave_wallet_bsc' => self::EVM]);

        $this->assertSame(['error' => 'error_coin_removed USDT on TRON (TRC20)'], $generic);
        $this->assertSame($generic, $explicit);
        $this->assertSame([], $transport->requested);
        $this->assertSame(['TA'], array_keys($this->store->records));
    }

    public function testAnExplicitOtherCoinStillRenewsInTheCoinOfTheExistingAttempt(): void
    {
        $this->expiredAttempt();
        $this->method = 'suawave.bep20_usdt';
        $transport = $this->transport([$this->answer('TB', time() + 3600)]);

        $json = $this->confirm(['payment_suawave_wallet_bsc' => self::EVM]);

        $this->assertSame('TB', $json['address']);
        $this->assertStringStartsWith('https://api.suawave.com/trc20/usdt/create/?', $transport->requested[0]);
        $this->assertSame('trc20/usdt', $this->store->records['TB']->ticker);
        $this->assertSame(PaymentRecord::SUPERSEDED, $this->store->records['TA']->status);
    }

    public function testAnExplicitOtherCoinFailsClearlyWhenTheAttemptsWalletIsGone(): void
    {
        $this->awaitingAttempt();
        $this->method = 'suawave.bep20_usdt';
        $transport = $this->transport([$this->answer('0xNew', time() + 3600)]);

        $json = $this->confirm(['payment_suawave_wallet_tron' => '', 'payment_suawave_wallet_bsc' => self::EVM]);

        $this->assertSame(['error' => 'error_coin_removed USDT on TRON (TRC20)'], $json);
        $this->assertSame([], $transport->requested);
        $this->assertSame(PaymentRecord::AWAITING, $this->store->records['TA']->status);
    }

    public function testThePaymentPanelNamesTheCoinOfTheExistingAttempt(): void
    {
        $this->awaitingAttempt();
        $this->method = 'suawave.bep20_usdt';

        $controller = $this->controller(['payment_suawave_wallet_bsc' => self::EVM]);
        $controller->index();

        $this->assertSame('USDT on TRON (TRC20)', $controller->load->views['extension/suawave/payment/suawave']['coin']);
    }

    public function testWithoutAPreviousAttemptTheGenericOptionStillNeedsExactlyOneCoin(): void
    {
        $this->order->statusId = 0;
        $transport = $this->transport([$this->answer('0xFirst', time() + 3600)]);

        $this->confirm(['payment_suawave_wallet_tron' => '', 'payment_suawave_wallet_bsc' => self::EVM, 'payment_suawave_wallet_eth' => '']);

        $this->assertSame([], $transport->requested);
        $this->assertSame('error_coin', json_decode($this->response->output, true)['error']);
    }

    public function testACallbackSignedWithARotatedKeyPinsTheNewKey(): void
    {
        $record = $this->awaitingAttempt();
        $old = TestKeyPair::generate();
        TestableCatalogController::$keys->states['key_live'] = ['pem' => trim($old->publicPem)];
        $this->transport([new HttpResponse(200, (string) json_encode(['status' => 'success', 'pubkey' => $this->pair->publicPem]))]);

        $this->assertSame(200, $this->deliverToController([], $this->pair, $record, 'uuid-a', []));
        $this->assertSame(self::PAID, $this->order->statusId);
        $this->assertSame(trim($this->pair->publicPem), TestableCatalogController::$keys->states['key_live']['pem']);
    }

    public function testACallbackWithoutAnyKeyIsNotAcknowledged(): void
    {
        $record = $this->awaitingAttempt();

        $this->assertSame(503, $this->deliverToController([], $this->pair, $record, 'uuid-a', []));
        $this->assertSame(self::PENDING, $this->order->statusId);
    }

    private function awaitingAttempt(): PaymentRecord
    {
        $record = new PaymentRecord(55, bin2hex(random_bytes(16)), 'trc20/usdt', 'TA', 'TPayout', '25.00', '10.000000', '0', PaymentRecord::AWAITING, time() + 3600);
        $this->store->save($record);
        return $record;
    }

    private function deliverToController(array $config, TestKeyPair $signer, PaymentRecord $record, string $uuid, array $extra): int
    {
        $uri = self::PATH . '&' . http_build_query([
            'order' => '55', 'nonce' => $record->nonce, 'uuid' => $uuid,
            'address_in' => $record->addressIn, 'address_out' => 'TPayout', 'coin' => 'trc20_usdt',
            'pending' => '0', 'value_coin' => '25.000000',
        ] + $extra);
        $server = $_SERVER;
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = $uri;
        $_SERVER['HTTP_X_CA_SIGNATURE'] = $signer->sign(self::ORIGIN . $uri);
        try {
            $this->controller($config)->callback();
            return (int) http_response_code();
        } finally {
            $_SERVER = $server;
        }
    }

    private function expiredAttempt(): PaymentRecord
    {
        $record = new PaymentRecord(55, bin2hex(random_bytes(16)), 'trc20/usdt', 'TA', 'TPayout', '25.00', '10.000000', '0', PaymentRecord::AWAITING, time() - 60);
        $this->store->save($record);
        return $record;
    }

    private function transport(array $answers): ControllerTransport
    {
        $transport = new ControllerTransport($answers);
        TestableCatalogController::$transport = $transport;
        return $transport;
    }

    private function confirm(array $config = []): array
    {
        $this->controller($config)->confirm();
        return json_decode($this->response->output, true);
    }

    private function poll(): array
    {
        $this->controller()->status();
        return json_decode($this->response->output, true);
    }

    private function controller(array $config = []): TestableCatalogController
    {
        $registry = new Registry();
        $this->response = new Response();
        $registry->set('load', new Loader($registry, [
            'extension/suawave/payment/suawave' => $this->model,
            'checkout/order' => $this->order,
        ]));
        $registry->set('config', new Config($config + [
            'payment_suawave_pending_status_id' => (string) self::PENDING,
            'payment_suawave_paid_status_id' => (string) self::PAID,
            'payment_suawave_wallet_tron' => self::TRON,
            'config_url' => self::ORIGIN . '/',
            'config_timezone' => 'UTC',
            'config_language' => 'en-gb',
        ]));
        require dirname(__DIR__) . '/upload/extension/suawave/catalog/language/en-gb/payment/suawave.php';
        $registry->set('language', new Language([
            'text_pay_before' => 'Pay before %s.',
            'text_closed' => 'The payment window for order %s closed on %s.',
            'text_test_order' => 'Suawave test-mode order, no real funds.',
            'error_coin_removed' => 'error_coin_removed %s',
            'text_detected' => $_['text_detected'],
            'text_eta_tron' => $_['text_eta_tron'],
        ]));
        $registry->set('session', new Session(['order_id' => 55, 'payment_method' => ['code' => $this->method]]));
        $registry->set('response', $this->response);
        $registry->set('log', new Log());
        $registry->set('db', new OrderDb($this->order));
        $registry->set('url', new class {
            public function link(string $route, string $args = ''): string
            {
                return $route;
            }
        });
        return new TestableCatalogController($registry);
    }

    private function deliver(PaymentRecord $record, string $uuid, string $pending = '0'): string
    {
        $processor = new CallbackProcessor(
            new StaticKeys($this->pair->publicPem),
            self::ORIGIN,
            $this->store,
            new OpenCartOrderGateway($this->order, self::PAID, new OrderDb($this->order), 'oc_')
        );
        $uri = self::PATH . '&' . http_build_query([
            'order' => '55', 'nonce' => $record->nonce, 'uuid' => $uuid,
            'address_in' => $record->addressIn, 'address_out' => 'TPayout', 'coin' => 'trc20_usdt',
            'pending' => $pending, 'value_coin' => '25.000000', 'txid_in' => 'same-tx',
        ]);
        return $processor->process(new CallbackRequest('GET', $uri, '', '', $this->pair->sign(self::ORIGIN . $uri)))->reason;
    }

    private function answer(string $address, int $expiresAt): HttpResponse
    {
        return new HttpResponse(200, (string) json_encode([
            'status' => 'success', 'address_in' => $address, 'address_out' => 'TPayout',
            'callback_url' => 'u', 'minimum_transaction_coin' => '10.000000', 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', $expiresAt),
        ]));
    }
}
