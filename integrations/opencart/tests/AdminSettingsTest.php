<?php

declare(strict_types=1);

namespace Suawave\Tests;

use PHPUnit\Framework\TestCase;
use Suawave\CallbackKeys;
use Suawave\HttpResponse;
use Suawave\HttpTransport;
use Suawave\KeyStorage;
use Suawave\TestMode;
use Suawave\Tests\Support\Config;
use Suawave\Tests\Support\Language;
use Suawave\Tests\Support\Loader;
use Suawave\Tests\Support\Registry;
use Suawave\Tests\Support\Response;
use Suawave\Tests\Support\Session;

if (!defined('DIR_EXTENSION')) {
    define('DIR_EXTENSION', dirname(__DIR__) . '/upload/extension/');
}
if (!defined('DB_PREFIX')) {
    define('DB_PREFIX', 'oc_');
}
require_once __DIR__ . '/Support/OpenCartStubs.php';
require_once DIR_EXTENSION . 'suawave/admin/controller/payment/suawave.php';

final class AdminSettingsController extends \Opencart\Admin\Controller\Extension\Suawave\Payment\Suawave
{
    public static HttpTransport $transport;
    public static KeyStorage $storage;

    protected function httpTransport(): HttpTransport
    {
        return self::$transport;
    }

    protected function keyStorage(): KeyStorage
    {
        return self::$storage;
    }
}

final class AdminKeyTransport implements HttpTransport
{
    public array $requested = [];

    public function __construct(private readonly array $answers)
    {
    }

    public function get(string $url): HttpResponse
    {
        $this->requested[] = $url;
        foreach ($this->answers as $prefix => $answer) {
            if (str_starts_with($url, $prefix)) {
                return new HttpResponse(200, (string) json_encode($answer));
            }
        }
        return new HttpResponse(503, '{}');
    }
}

final class OrderedKeyStorage implements KeyStorage
{
    public function __construct(private readonly \ArrayObject $log)
    {
    }

    public function load(string $name): array
    {
        $this->log[] = 'load:' . $name;
        return [];
    }

    public function save(string $name, array $state): void
    {
        $this->log[] = 'save:' . $name;
    }

    public function claim(string $name, int $now, int $window): bool
    {
        $this->log[] = 'claim:' . $name;
        return false;
    }

    public function claimedAt(string $name): ?int
    {
        $this->log[] = 'claimedAt:' . $name;
        return null;
    }
}

final class AdminSettingsTest extends TestCase
{
    private const TRON = 'TBGHBoMgSxw5vqEJnHCNtkwwjeuUvAR7RK';
    private const EVM = '0xd633124153b8a87ce7eb583841da8f696f1a001d';

    private string $liveKey;
    private string $testKey;
    private object $settings;
    private Response $response;
    private Loader $loader;
    private MemoryKeyStorage $storage;
    private AdminKeyTransport $transport;
    private array $texts = [];
    private object $model;

    protected function setUp(): void
    {
        $this->liveKey = TestKeyPair::generate()->publicPem;
        $this->testKey = TestKeyPair::generate()->publicPem;
        $this->storage = new MemoryKeyStorage();
        AdminSettingsController::$storage = $this->storage;
        $this->model = new class {
            public array $calls = [];

            public function install(): void
            {
                $this->calls[] = 'install';
            }

            public function ensureSchema(mixed $marker): void
            {
                $this->calls[] = ['ensureSchema', $marker];
            }
        };
        $this->transport = new AdminKeyTransport([
            TestMode::BASE_URL . '/' => ['status' => 'success', 'livemode' => '0', 'pubkey' => str_replace("\n", '\\n', $this->testKey)],
            'https://api.suawave.com/' => ['status' => 'success', 'pubkey' => $this->liveKey],
        ]);
        AdminSettingsController::$transport = $this->transport;
    }

    public function testSavingWalletsInTestModeStoresOnlyTheNewSettingsAndFetchesTheTestKey(): void
    {
        $json = $this->save(['payment_suawave_wallet_tron' => ' ' . self::TRON . ' ', 'payment_suawave_wallet_bsc' => self::EVM, 'payment_suawave_test_mode' => '1']);

        $this->assertArrayHasKey('success', $json);
        $this->assertSame([TestMode::BASE_URL . '/pubkey/'], $this->transport->requested);
        $saved = $this->settings->saved[0];
        $this->assertSame(self::TRON, $saved['payment_suawave_wallet_tron']);
        $this->assertSame(self::EVM, $saved['payment_suawave_wallet_bsc']);
        $this->assertSame('', $saved['payment_suawave_wallet_eth']);
        $this->assertSame('1', $saved['payment_suawave_test_mode']);
        $this->assertSame('Pay with crypto', $saved['payment_suawave_title']);
        foreach (['base_url', 'ticker', 'payout_address', 'public_key', 'test_public_key', 'external_origin', 'order_currency'] as $legacy) {
            $this->assertArrayNotHasKey('payment_suawave_' . $legacy, $saved);
        }
        $this->assertSame(trim($this->testKey), trim($this->storage->states[CallbackKeys::TEST_STATE]['pem']));
        $this->assertArrayNotHasKey(CallbackKeys::LIVE_STATE, $this->storage->states);
    }

    public function testSavingInLiveModeFetchesTheLiveKey(): void
    {
        $json = $this->save(['payment_suawave_wallet_eth' => self::EVM, 'payment_suawave_title' => 'Crypto']);

        $this->assertArrayHasKey('success', $json);
        $this->assertSame(['https://api.suawave.com/pubkey/'], $this->transport->requested);
        $this->assertSame('Crypto', $this->settings->saved[0]['payment_suawave_title']);
        $this->assertSame(trim($this->liveKey), trim($this->storage->states[CallbackKeys::LIVE_STATE]['pem']));
    }

    public function testInvalidAddressesAreRefusedPerFieldAndNothingIsSaved(): void
    {
        $json = $this->save([
            'payment_suawave_wallet_tron' => 'TBGHBoMgSxw5vqEJnHCNtkwwjeuUvAR7RL',
            'payment_suawave_wallet_bsc' => '0xd633124153b8a87ce7eb583841da8f696f1a001',
            'payment_suawave_wallet_eth' => self::EVM,
        ]);

        $this->assertSame('error_wallet_tron', $json['error']['wallet_tron']);
        $this->assertSame('error_wallet_bsc', $json['error']['wallet_bsc']);
        $this->assertArrayNotHasKey('wallet_eth', $json['error']);
        $this->assertSame('error_warning', $json['error']['warning']);
        $this->assertSame([], $this->settings->saved);
        $this->assertSame([], $this->transport->requested);
    }

    public function testAMixedCaseEvmAddressWithAWrongChecksumIsRefusedAndTheChecksummedOneSaved(): void
    {
        $this->texts = ['error_wallet_eth' => 'This is not a valid Ethereum address. A mixed upper and lower case address must match its checksum exactly.'];
        $refused = $this->save(['payment_suawave_wallet_eth' => '0x5aAeb6053F3E94C9b9A09f33669435E7Ef1BeAeD']);

        $this->assertStringContainsString('upper and lower case', $refused['error']['wallet_eth']);
        $this->assertSame([], $this->settings->saved);

        $saved = $this->save(['payment_suawave_wallet_eth' => '0x5aAeb6053F3E94C9b9A09f33669435E7Ef1BeAed']);

        $this->assertArrayHasKey('success', $saved);
        $this->assertSame('0x5aAeb6053F3E94C9b9A09f33669435E7Ef1BeAed', $this->settings->saved[0]['payment_suawave_wallet_eth']);
    }

    public function testTheLanguageFileExplainsTheChecksumForBothEvmNetworks(): void
    {
        $_ = [];
        require DIR_EXTENSION . 'suawave/admin/language/en-gb/payment/suawave.php';

        foreach (['error_wallet_bsc', 'error_wallet_eth'] as $key) {
            $this->assertStringContainsString('upper and lower case', $_[$key]);
            $this->assertStringContainsString('checksum', $_[$key]);
        }
        $this->assertSame(1, substr_count($_['error_key_fetch'], '%d'));
        $this->assertSame(1, substr_count($_['text_key_retry'], '%d'));
    }

    public function testRepeatedSavesInsideTheRetryWindowFetchTheKeyOnceAndTellWhenTheNextTryIs(): void
    {
        AdminSettingsController::$transport = new AdminKeyTransport([]);
        $this->texts = ['error_key_fetch' => 'next try in %d minute(s)', 'text_key_retry' => 'retrying in %d minute(s)'];

        $first = $this->save(['payment_suawave_wallet_tron' => self::TRON]);
        $second = $this->save(['payment_suawave_wallet_tron' => self::TRON]);
        $page = $this->index(['payment_suawave_wallet_tron' => self::TRON]);

        $this->assertSame('next try in 5 minute(s)', $first['error']['warning']);
        $this->assertMatchesRegularExpression('/^next try in [45] minute\(s\)$/', $second['error']['warning']);
        $this->assertCount(1, AdminSettingsController::$transport->requested);
        $this->assertSame([CallbackKeys::RETRY_SECONDS], array_unique(array_column($this->storage->claims, 2)));
        $this->assertMatchesRegularExpression('/^retrying in [45] minute\(s\)$/', $page['key_notice']);
    }

    public function testTheSettingsPageUpgradesTheSchemaBeforeItReadsTheKeyState(): void
    {
        $log = new \ArrayObject();
        $this->model = new class ($log) {
            public function __construct(private readonly \ArrayObject $log)
            {
            }

            public function ensureSchema(mixed $marker): void
            {
                $this->log[] = 'schema:' . var_export($marker, true);
            }
        };
        AdminSettingsController::$storage = new OrderedKeyStorage($log);

        $page = $this->index(['payment_suawave_payout_address' => self::TRON]);

        $this->assertSame(['schema:NULL', 'load:key_live', 'load:key_live', 'claimedAt:refresh_live'], $log->getArrayCopy());
        $this->assertSame('text_key_missing', $page['key_notice']);
        $this->assertSame([self::TRON, '', ''], array_column($page['wallets'], 'value'));
        $this->assertSame([['ensureSchema', '2']], array_slice($this->indexWithMarker(), 0, 1));
    }

    private function indexWithMarker(): array
    {
        $this->model = new class {
            public array $calls = [];

            public function ensureSchema(mixed $marker): void
            {
                $this->calls[] = ['ensureSchema', $marker];
            }
        };
        $this->index([\Suawave\Schema::MARKER => '2']);
        return $this->model->calls;
    }

    public function testSavingWritesTheSchemaMarkerAfterTheSchemaRoutine(): void
    {
        $this->save(['payment_suawave_wallet_tron' => self::TRON]);

        $this->assertSame(['install'], $this->model->calls);
        $this->assertSame(\Suawave\Schema::VERSION, $this->settings->saved[0]['payment_suawave_schema']);
    }

    public function testAtLeastOneWalletIsRequired(): void
    {
        $json = $this->save(['payment_suawave_wallet_tron' => '  ']);

        $this->assertSame(['warning' => 'error_no_wallet'], $json['error']);
        $this->assertSame([], $this->settings->saved);
    }

    public function testAnUnreachableGatewaySavesTheSettingsButWarnsThatTheMethodStaysHidden(): void
    {
        AdminSettingsController::$transport = new AdminKeyTransport([]);

        $json = $this->save(['payment_suawave_wallet_tron' => self::TRON]);

        $this->assertSame('error_key_fetch', $json['error']['warning']);
        $this->assertArrayNotHasKey('success', $json);
        $this->assertCount(1, $this->settings->saved);
    }

    public function testATestKeyIsNotAcceptedAsTheLiveKey(): void
    {
        AdminSettingsController::$transport = new AdminKeyTransport([
            'https://api.suawave.com/' => ['status' => 'success', 'livemode' => '0', 'pubkey' => $this->testKey],
        ]);

        $json = $this->save(['payment_suawave_wallet_tron' => self::TRON]);

        $this->assertSame('error_key_fetch', $json['error']['warning']);
        $this->assertSame([], $this->storage->states);
    }

    public function testAPreviouslyPastedKeyIsKeptWithoutAFetch(): void
    {
        $json = $this->save(['payment_suawave_wallet_tron' => self::TRON], ['payment_suawave_public_key' => '"' . str_replace("\n", '\\n', $this->liveKey) . '"']);

        $this->assertArrayHasKey('success', $json);
        $this->assertSame([], $this->transport->requested);
        $this->assertSame(trim($this->liveKey), $this->storage->states[CallbackKeys::LIVE_STATE]['pem']);
    }

    public function testStoredStatusesAndSortOrderSurviveASave(): void
    {
        $this->save(['payment_suawave_wallet_tron' => self::TRON], [
            'payment_suawave_pending_status_id' => '3',
            'payment_suawave_paid_status_id' => '15',
            'payment_suawave_sort_order' => '4',
        ]);

        $saved = $this->settings->saved[0];
        $this->assertSame('3', $saved['payment_suawave_pending_status_id']);
        $this->assertSame('15', $saved['payment_suawave_paid_status_id']);
        $this->assertSame('4', $saved['payment_suawave_sort_order']);
    }

    public function testTheSettingsPageShowsTheWalletsAndTheNotices(): void
    {
        $on = $this->index(['payment_suawave_test_mode' => '1', 'payment_suawave_wallet_bsc' => self::EVM]);
        $off = $this->index(['payment_suawave_test_mode' => '0']);

        $this->assertSame('text_test_mode_notice', $on['test_mode_notice']);
        $this->assertSame('text_key_missing', $on['key_notice']);
        $this->assertTrue($on['payment_suawave_test_mode']);
        $this->assertSame(['TRON wallet (USDT TRC20)', 'BNB Smart Chain wallet (USDT, USDC BEP20)', 'Ethereum wallet (USDT, USDC ERC20)'], array_column($on['wallets'], 'label'));
        $this->assertSame(['', self::EVM, ''], array_column($on['wallets'], 'value'));
        $this->assertSame('', $off['test_mode_notice']);
        $this->assertSame('', $off['key_notice']);
        $this->assertSame('Pay with crypto', $off['payment_suawave_title']);
    }

    public function testTheSettingsPageAdoptsAPastedLegacyKeyInsteadOfReportingItMissing(): void
    {
        $page = $this->index(['payment_suawave_payout_address' => self::TRON, 'payment_suawave_test_mode' => '1', 'payment_suawave_test_public_key' => $this->testKey]);

        $this->assertSame('', $page['key_notice']);
        $this->assertSame(trim($this->testKey), $this->storage->states[CallbackKeys::TEST_STATE]['pem']);
        $this->assertSame([], $this->transport->requested);
    }

    public function testTheSettingsPageMovesALegacyPayoutAddressIntoItsWalletField(): void
    {
        $page = $this->index(['payment_suawave_payout_address' => self::EVM, 'payment_suawave_ticker' => 'bep20/usdt']);

        $this->assertSame(['', self::EVM, ''], array_column($page['wallets'], 'value'));
    }

    public function testTheTemplateHasNoGatewayFields(): void
    {
        $template = (string) file_get_contents(DIR_EXTENSION . 'suawave/admin/view/template/payment/suawave.twig');

        $this->assertStringContainsString('{% for wallet in wallets %}', $template);
        $this->assertStringContainsString('name="payment_suawave_test_mode"', $template);
        $this->assertStringContainsString('name="payment_suawave_title"', $template);
        foreach (['base_url', 'ticker', 'payout_address', 'public_key', 'external_origin', 'order_currency', 'pending_status_id', 'sort_order'] as $legacy) {
            $this->assertStringNotContainsString('payment_suawave_' . $legacy, $template);
        }
    }

    private function save(array $post, array $config = []): array
    {
        $this->controller($config, $post)->save();
        return json_decode($this->response->output, true);
    }

    private function index(array $config): array
    {
        $this->controller($config, [])->index();
        return $this->loader->views['extension/suawave/payment/suawave'];
    }

    private function controller(array $config, array $post): AdminSettingsController
    {
        $registry = new Registry();
        $this->response = new Response();
        $this->settings = new class {
            public array $saved = [];

            public function editSetting(string $code, array $data): void
            {
                $this->saved[] = $data;
            }
        };
        $this->loader = new Loader($registry, [
            'extension/suawave/payment/suawave' => $this->model,
            'setting/setting' => $this->settings,
            'localisation/order_status' => new class {
                public function getOrderStatuses(): array
                {
                    return [['order_status_id' => '1', 'name' => 'Pending'], ['order_status_id' => '2', 'name' => 'Processing']];
                }
            },
        ]);
        $registry->set('load', $this->loader);
        $registry->set('config', new Config($config + ['config_order_status_id' => '1']));
        $registry->set('language', new Language($this->texts));
        $registry->set('log', new \Suawave\Tests\Support\Log());
        $registry->set('response', $this->response);
        $registry->set('session', new Session(['user_token' => 't']));
        $registry->set('request', (object) ['post' => $post, 'get' => []]);
        $registry->set('user', new class {
            public function hasPermission(string $action, string $route): bool
            {
                return true;
            }
        });
        $registry->set('url', new class {
            public function link(string $route, string $args = ''): string
            {
                return $route;
            }
        });
        $registry->set('document', new class {
            public function setTitle(string $title): void
            {
            }
        });
        return new AdminSettingsController($registry);
    }
}
