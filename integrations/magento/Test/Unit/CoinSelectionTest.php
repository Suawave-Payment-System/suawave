<?php

declare(strict_types=1);

namespace Suawave\Payment\Test\Unit;

use Suawave\Payment\Block\Adminhtml\System\Config\Fieldset;
use Suawave\Payment\Core\GatewayClient;
use Suawave\Payment\Core\PublicKeyProviderInterface;
use Suawave\Payment\Model\AttemptOpener;
use Suawave\Payment\Model\Config;
use Suawave\Payment\Model\Config\Backend\Wallet;
use Suawave\Payment\Model\SetupNotice;
use Suawave\Payment\Model\Ui\ConfigProvider;
use Suawave\Payment\Observer\AssignCoin;
use Suawave\Payment\Observer\CheckAvailability;
use Magento\Framework\DataObject;
use Magento\Framework\Data\Form\Element\AbstractElement;
use Magento\Framework\Event\Observer;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\View\Asset\Repository;
use Magento\Sales\Model\Order;
use PHPUnit\Framework\TestCase;

final class FixedKeys implements PublicKeyProviderInterface
{
    public int $asked = 0;

    public function __construct(private string $pem)
    {
    }

    public function pinned(): string
    {
        $this->asked++;
        return $this->pem;
    }

    public function candidate(): string
    {
        return '';
    }

    public function refetch(): string
    {
        return '';
    }

    public function promote(string $pem): void
    {
    }
}

final class QuotePayment
{
    public array $info = [];

    public function getQuote()
    {
        return new StoreStub();
    }

    public function setAdditionalInformation($key, $value)
    {
        $this->info[$key] = $value;
        return $this;
    }
}

final class CoinSelectionTest extends TestCase
{
    private const BOTH = ['wallet_tron' => ShopConfig::TRON, 'wallet_bsc' => ShopConfig::EVM];

    public function testCheckoutReceivesTheOfferedCoinsAndTheLogo(): void
    {
        $config = (new ConfigProvider(ShopConfig::config(['wallet_eth' => ShopConfig::EVM] + self::BOTH), new Repository(), new StoreStub()))->getConfig();
        self::assertSame([
            ['value' => 'trc20/usdt', 'label' => 'USDT on TRON (TRC20) (about 1 minute, network fees vary by wallet)'],
            ['value' => 'bep20/usdt', 'label' => 'USDT on BNB Smart Chain (BEP20) (under 1 minute, typically low network fees)'],
            ['value' => 'bep20/usdc', 'label' => 'USDC on BNB Smart Chain (BEP20) (under 1 minute, typically low network fees)'],
            ['value' => 'erc20/usdt', 'label' => 'USDT on Ethereum (ERC20) (15–20 minutes, often higher network fees)'],
            ['value' => 'erc20/usdc', 'label' => 'USDC on Ethereum (ERC20) (15–20 minutes, often higher network fees)'],
        ], $config['payment']['suawave']['coins']);
        self::assertStringEndsWith('Suawave_Payment/images/suawave-logo.png', $config['payment']['suawave']['logo']);
        $single = (new ConfigProvider(ShopConfig::config(['wallet_eth' => ShopConfig::EVM]), new Repository(), new StoreStub()))->getConfig();
        self::assertCount(2, $single['payment']['suawave']['coins']);
    }

    public function testCustomersChoiceIsStoredAsSent(): void
    {
        self::assertSame('bep20/usdc', $this->assign(['suawave_ticker' => ' BEP20/USDC ']));
        self::assertSame('erc20/usdt', $this->assign(['suawave_ticker' => 'erc20/usdt']));
        self::assertSame('', $this->assign(null));
        self::assertSame('', $this->assign(['suawave_ticker' => ['x']]));
        self::assertSame(32, strlen($this->assign(['suawave_ticker' => str_repeat('a', 100)])));
    }

    public function testMethodIsHiddenWithoutAWalletOrWithoutAVerifiedKey(): void
    {
        self::assertTrue($this->available(self::BOTH, 'PEM'));
        self::assertFalse($this->available([], 'PEM'));
        self::assertFalse($this->available(['wallet_tron' => 'Tnot-valid'], 'PEM'));
        self::assertFalse($this->available(self::BOTH, ''));
        $keys = new FixedKeys('PEM');
        self::assertFalse($this->available(self::BOTH, 'PEM', false, $keys));
        self::assertSame(0, $keys->asked);
        self::assertTrue($this->available(self::BOTH, 'PEM', true, $keys, 'checkmo'));
        self::assertSame(0, $keys->asked);
    }

    public function testOrderUsesTheChosenCoinItsWalletAndTheStoreCallbackUrl(): void
    {
        [$opener, $gateway] = $this->opener(self::BOTH, 'https://shop.example/');
        $opened = $opener->open($this->order('12.0000', 'USD'), 'bep20/usdc');
        self::assertSame('bep20/usdc', $opened['ticker']);
        self::assertSame('12.00', $opened['expected']);
        self::assertCount(1, $gateway->urls);
        parse_str((string) parse_url($gateway->urls[0], PHP_URL_QUERY), $query);
        self::assertStringStartsWith('https://testapi.suawave.com/bep20/usdc/create/?', $gateway->urls[0]);
        self::assertSame(ShopConfig::EVM, $query['address']);
        self::assertStringStartsWith('https://shop.example/suawave/callback/index?order=000000042&nonce=', $query['callback']);
    }

    public function testOrderWithoutAChoiceUsesTheOnlyOrFirstCoin(): void
    {
        [$opener, $gateway] = $this->opener(['wallet_tron' => ShopConfig::TRON], 'https://shop.example/magento/index.php/', true);
        $opened = $opener->open($this->order('12.0000', 'EUR'), '');
        self::assertSame('trc20/usdt', $opened['ticker']);
        self::assertStringContainsString('/trc20/usdt/convert/', $gateway->urls[0]);
        parse_str((string) parse_url($gateway->urls[1], PHP_URL_QUERY), $query);
        self::assertSame(ShopConfig::TRON, $query['address']);
        self::assertStringStartsWith('https://shop.example/magento/index.php/suawave/callback/index?', $query['callback']);
    }

    public function testChosenCoinThatIsNoLongerOfferedIsRefusedInsteadOfSwitched(): void
    {
        [$opener, $gateway] = $this->opener(['wallet_tron' => ShopConfig::TRON], 'https://shop.example/');
        try {
            $opener->open($this->order('12.0000', 'USD'), 'bep20/usdc');
            self::fail('the order was moved to another coin');
        } catch (LocalizedException $refused) {
            self::assertStringContainsString('USDC on BNB Smart Chain (BEP20) is not accepted', $refused->getMessage());
        }
        self::assertSame([], $gateway->urls);
    }

    public function testFiatTotalUsesTheOrderCurrencyPrecisionAndIsKeptWithTheAttempt(): void
    {
        foreach ([['1234.5600', 'JPY', '1235'], ['12.3456', 'KWD', '12.346'], ['12.0050', 'USD', '12.01'], ['12.0049', 'EUR', '12.00']] as [$total, $currency, $quoted]) {
            [$opener, $gateway] = $this->opener(['wallet_tron' => ShopConfig::TRON], 'https://shop.example/', $currency !== 'USD');
            $opened = $opener->open($this->order($total, $currency), 'trc20/usdt');
            self::assertSame($quoted, $opened['fiat_amount'], $currency);
            self::assertSame($currency, $opened['fiat_currency']);
            self::assertStringStartsWith('https://shop.example/suawave/callback/index?order=', $opened['callback_url']);
            $info = \Suawave\Payment\Core\ExpectedPayment::attemptInfo($opened);
            self::assertSame($opened['callback_url'], $info[\Suawave\Payment\Core\ExpectedPayment::CALLBACK_URL]);
            self::assertSame($quoted, $info[\Suawave\Payment\Core\ExpectedPayment::FIAT_AMOUNT]);
            if ($currency !== 'USD') {
                self::assertStringContainsString('value=' . $quoted . '&from=' . strtolower($currency), $gateway->urls[0]);
            }
        }
    }

    public function testOrderWithoutAnyWalletIsRefused(): void
    {
        [$opener] = $this->opener([], 'https://shop.example/');
        $this->expectException(LocalizedException::class);
        $opener->open($this->order('12.0000', 'USD'), 'trc20/usdt');
    }

    public function testCallbackOriginComesFromTheStoreBaseUrl(): void
    {
        self::assertSame('https://shop.example', ShopConfig::config([], 'https://shop.example/')->callbackOrigin());
        self::assertSame('https://Shop.example:8443', ShopConfig::config([], 'https://Shop.example:8443/sub/index.php/')->callbackOrigin());
        self::assertSame('https://shop.example/sub/suawave/callback/index', ShopConfig::config([], 'https://shop.example/sub/')->callbackBaseUrl(1));
        self::assertSame('', ShopConfig::config([], 'not a url')->callbackOrigin());
    }

    public function testWalletFieldRefusesAnAddressOfTheWrongFormat(): void
    {
        self::assertSame(ShopConfig::TRON, $this->saveWallet('wallet_tron', ' ' . ShopConfig::TRON . "\n"));
        self::assertSame('', $this->saveWallet('wallet_bsc', ''));
        self::assertSame(ShopConfig::EVM, $this->saveWallet('wallet_eth', ShopConfig::EVM));
        foreach ([['wallet_tron', ShopConfig::EVM, 'TRON wallet (USDT TRC20)'], ['wallet_bsc', ShopConfig::TRON, 'BNB Smart Chain wallet'], ['wallet_eth', '0x123', 'starts with 0x']] as [$field, $value, $message]) {
            try {
                $this->saveWallet($field, $value);
                self::fail($field . ' accepted ' . $value);
            } catch (LocalizedException $refused) {
                self::assertStringContainsString($message, $refused->getMessage());
            }
        }
    }

    public function testAdminGroupHeaderShowsTheLogo(): void
    {
        $element = new AbstractElement(['legend' => 'Suawave payments']);
        $html = (new Fieldset())->render($element);
        self::assertStringContainsString('<img src="https://shop.example/static/adminhtml/Suawave_Payment/images/suawave-logo.png"', $html);
        self::assertStringContainsString('Suawave payments', $html);
    }

    public function testSetupNoticeNamesTheMissingWalletOrKey(): void
    {
        self::assertFalse((new SetupNotice(ShopConfig::config([]), new FixedKeys('')))->isDisplayed());
        $noWallet = new SetupNotice(ShopConfig::config(['active' => '1']), new FixedKeys('PEM'));
        self::assertTrue($noWallet->isDisplayed());
        self::assertStringContainsString('has no wallet', $noWallet->getText());
        $noKey = new SetupNotice(ShopConfig::config(['active' => '1', 'test_mode' => '1'] + self::BOTH), new FixedKeys(''));
        self::assertTrue($noKey->isDisplayed());
        self::assertStringContainsString('https://testapi.suawave.com', $noKey->getText());
        self::assertFalse((new SetupNotice(ShopConfig::config(['active' => '1'] + self::BOTH), new FixedKeys('PEM')))->isDisplayed());
    }

    public function testCheckoutTemplateSendsTheChoiceAndShowsTheLogo(): void
    {
        $module = dirname(__DIR__, 2);
        $js = (string) file_get_contents($module . '/view/frontend/web/js/view/payment/method-renderer/suawave-method.js');
        self::assertStringContainsString("'suawave_ticker': this.selectedCoin()", $js);
        $html = (string) file_get_contents($module . '/view/frontend/web/template/payment/suawave.html');
        self::assertStringContainsString('options: getCoins()', $html);
        self::assertStringContainsString('if: hasCoinChoice()', $html);
        self::assertStringContainsString('src: getLogoUrl()', $html);
        $events = simplexml_load_file($module . '/etc/events.xml');
        self::assertSame(AssignCoin::class, (string) $events->xpath('//event[@name="payment_method_assign_data_suawave"]/observer/@instance')[0]);
        self::assertSame(CheckAvailability::class, (string) $events->xpath('//event[@name="payment_method_is_active"]/observer/@instance')[0]);
        $di = simplexml_load_file($module . '/etc/frontend/di.xml');
        self::assertSame(ConfigProvider::class, trim((string) $di->xpath('//item[@name="suawave_config_provider"]')[0]));
    }

    private function assign(?array $additional): string
    {
        $payment = new QuotePayment();
        $data = new DataObject($additional === null ? [] : ['additional_data' => $additional]);
        $event = new DataObject(['data' => $data, 'payment_model' => $payment]);
        (new AssignCoin())->execute(new Observer(['event' => $event]));
        return $payment->info[Config::COIN_CHOICE_KEY];
    }

    private function available(array $wallets, string $pem, bool $before = true, ?FixedKeys $keys = null, string $code = 'suawave'): bool
    {
        $result = new DataObject(['is_available' => $before]);
        $event = new class ($result, $code) {
            public function __construct(private DataObject $result, private string $code)
            {
            }

            public function getMethodInstance()
            {
                return new class ($this->code) {
                    public function __construct(private string $code)
                    {
                    }

                    public function getCode(): string
                    {
                        return $this->code;
                    }
                };
            }

            public function getResult(): DataObject
            {
                return $this->result;
            }

            public function getQuote()
            {
                return new StoreStub();
            }
        };
        (new CheckAvailability(ShopConfig::config($wallets), $keys ?? new FixedKeys($pem)))->execute(new Observer(['event' => $event]));
        return (bool) $result->getData('is_available');
    }

    private function opener(array $wallets, string $baseUrl, bool $converts = false): array
    {
        $answers = [['status' => 'success', 'address_in' => 'TDeposit', 'minimum_transaction_coin' => '1.000000', 'expires_at' => '2026-12-30T12:00:00Z']];
        if ($converts) {
            array_unshift($answers, ['status' => 'success', 'value_coin' => '12.500000']);
        }
        $gateway = new ScriptedGateway($answers);
        $config = new class (new ShopConfig(self::prefixed($wallets + ['test_mode' => '1'])), new StoreStub($baseUrl), $gateway) extends Config {
            public function __construct($scope, $store, private ScriptedGateway $gateway)
            {
                parent::__construct($scope, $store);
            }

            public function client(?int $storeId = null): GatewayClient
            {
                return new GatewayClient($this->baseUrl($storeId), $this->gateway);
            }
        };
        return [new AttemptOpener($config), $gateway];
    }

    private static function prefixed(array $values): array
    {
        $prefixed = [];
        foreach ($values as $field => $value) {
            $prefixed['payment/suawave/' . $field] = $value;
        }
        return $prefixed;
    }

    private function order(string $total, string $currency): Order
    {
        return new class ($total, $currency) extends Order {
            public function __construct(private string $total, private string $currency)
            {
            }

            public function getGrandTotal()
            {
                return $this->total;
            }

            public function getOrderCurrencyCode()
            {
                return $this->currency;
            }
        };
    }

    private function saveWallet(string $field, string $value): string
    {
        $model = new Wallet(['path' => 'payment/suawave/' . $field, 'value' => $value]);
        $model->beforeSave();
        return (string) $model->getValue();
    }
}
