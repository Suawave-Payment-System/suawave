<?php

declare(strict_types=1);

namespace Suawave\Tests;

use PHPUnit\Framework\TestCase;
use Suawave\HttpTransport;
use Suawave\KeyStorage;
use Suawave\Tests\Support\Config;
use Suawave\Tests\Support\Loader;
use Suawave\Tests\Support\Log;
use Suawave\Tests\Support\Registry;

if (!defined('DIR_EXTENSION')) {
    define('DIR_EXTENSION', dirname(__DIR__) . '/upload/extension/');
}
if (!defined('DB_PREFIX')) {
    define('DB_PREFIX', 'oc_');
}
require_once __DIR__ . '/Support/OpenCartStubs.php';
require_once DIR_EXTENSION . 'suawave/catalog/model/payment/suawave.php';

final class TestableCatalogModel extends \Opencart\Catalog\Model\Extension\Suawave\Payment\Suawave
{
    public static KeyStorage $keys;
    public static HttpTransport $transport;

    protected function keyStorage(): KeyStorage
    {
        return self::$keys;
    }

    protected function httpTransport(): HttpTransport
    {
        return self::$transport;
    }
}

final class CatalogModelTest extends TestCase
{
    private const TRON = 'TBGHBoMgSxw5vqEJnHCNtkwwjeuUvAR7RK';
    private const EVM = '0xd633124153b8a87ce7eb583841da8f696f1a001d';

    private MemoryKeyStorage $storage;
    private KeyTransport $transport;

    protected function setUp(): void
    {
        $this->storage = new MemoryKeyStorage();
        $this->storage->states['key_live'] = ['pem' => trim(TestKeyPair::generate()->publicPem)];
        $this->transport = new KeyTransport();
        TestableCatalogModel::$keys = $this->storage;
        TestableCatalogModel::$transport = $this->transport;
    }

    public function testNoWalletMeansNoPaymentMethod(): void
    {
        $this->assertSame([], $this->methods([]));
        $this->assertSame([], $this->methods(['payment_suawave_wallet_tron' => 'TBGHBoMgSxw5vqEJnHCNtkwwjeuUvAR7RL']));
    }

    public function testOneCoinShowsOneOptionWithTheTitleAndTheLogo(): void
    {
        $method = $this->methods(['payment_suawave_wallet_tron' => self::TRON, 'payment_suawave_title' => 'Pay with crypto']);

        $this->assertSame(['suawave' => ['code' => 'suawave.suawave', 'name' => 'Pay with crypto']], $method['option']);
        $this->assertStringContainsString('<img src="https://shop.example/extension/suawave/catalog/view/image/suawave.png"', $method['name']);
        $this->assertStringEndsWith('Pay with crypto', $method['name']);
    }

    public function testManyCoinsShowOneOptionPerCoin(): void
    {
        $method = $this->methods(['payment_suawave_wallet_tron' => self::TRON, 'payment_suawave_wallet_eth' => self::EVM, 'payment_suawave_wallet_bsc' => self::EVM]);

        $this->assertSame([
            'trc20_usdt' => ['code' => 'suawave.trc20_usdt', 'name' => 'USDT on TRON (TRC20) (about 1 minute, network fees vary by wallet)'],
            'bep20_usdt' => ['code' => 'suawave.bep20_usdt', 'name' => 'USDT on BNB Smart Chain (BEP20) (under 1 minute, typically low network fees)'],
            'bep20_usdc' => ['code' => 'suawave.bep20_usdc', 'name' => 'USDC on BNB Smart Chain (BEP20) (under 1 minute, typically low network fees)'],
            'erc20_usdt' => ['code' => 'suawave.erc20_usdt', 'name' => 'USDT on Ethereum (ERC20) (15–20 minutes, often higher network fees)'],
            'erc20_usdc' => ['code' => 'suawave.erc20_usdc', 'name' => 'USDC on Ethereum (ERC20) (15–20 minutes, often higher network fees)'],
        ], $method['option']);
    }

    public function testTheMethodIsHiddenWithoutAUsableKey(): void
    {
        $this->storage->states = [];

        $this->assertSame([], $this->methods(['payment_suawave_wallet_tron' => self::TRON]));
        $this->assertSame(['https://api.suawave.com/pubkey/'], $this->transport->requested);
        $this->assertSame([], $this->methods(['payment_suawave_wallet_tron' => self::TRON]));
        $this->assertCount(1, $this->transport->requested);
    }

    public function testTheTestKeyIsRequiredInTestMode(): void
    {
        $this->assertSame([], $this->methods(['payment_suawave_wallet_tron' => self::TRON, 'payment_suawave_test_mode' => '1']));
        $this->assertSame(['https://testapi.suawave.com/pubkey/'], $this->transport->requested);
    }

    public function testADisabledExtensionShowsNothing(): void
    {
        $this->assertSame([], $this->methods(['payment_suawave_wallet_tron' => self::TRON, 'payment_suawave_status' => '0']));
    }

    public function testTheMethodListUpgradesALegacySchemaBeforeReadingTheKey(): void
    {
        $db = new FakeDb();

        $methods = $this->methods(['payment_suawave_wallet_tron' => self::TRON], $db);

        $this->assertNotSame([], $methods);
        $this->assertContains('INSERT INTO `oc_setting` SET `store_id` = 0, `code` = "payment_suawave", `key` = "payment_suawave_schema", `value` = "3", `serialized` = 0', $db->queries);

        $current = new FakeDb();
        $this->methods(['payment_suawave_wallet_tron' => self::TRON, 'payment_suawave_schema' => \Suawave\Schema::VERSION], $current);
        $this->assertSame([], $current->queries);
    }

    public function testAFailingSchemaUpgradeHidesTheMethodAndIsLogged(): void
    {
        $db = new class {
            public function query(string $sql): object
            {
                throw new \RuntimeException('ALTER command denied');
            }
        };

        $this->assertSame([], $this->methods(['payment_suawave_wallet_tron' => self::TRON], $db));
    }

    private function methods(array $config, ?object $db = null): array
    {
        $registry = new Registry();
        $registry->set('config', new Config($config + ['payment_suawave_status' => '1', 'config_url' => 'https://shop.example/']));
        $registry->set('load', new Loader($registry, []));
        require dirname(__DIR__) . '/upload/extension/suawave/catalog/language/en-gb/payment/suawave.php';
        $registry->set('language', new \Suawave\Tests\Support\Language($_));
        $registry->set('log', new Log());
        $registry->set('db', $db ?? new FakeDb());
        return (new TestableCatalogModel($registry))->getMethods();
    }
}
