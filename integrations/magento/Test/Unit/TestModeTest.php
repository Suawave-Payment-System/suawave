<?php

declare(strict_types=1);

namespace Suawave\Payment\Test\Unit;

use Suawave\Payment\Core\ExpectedPayment;
use Suawave\Payment\Core\InvalidKeyException;
use Suawave\Payment\Model\AttemptOpener;
use Suawave\Payment\Model\CachedPublicKeyProvider;
use Suawave\Payment\Model\Config;
use Suawave\Payment\Model\TestModeNotice;
use Suawave\Payment\Observer\CreatePaymentAddress;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Event\Observer;
use Magento\Framework\Notification\MessageInterface;
use Magento\Sales\Model\Order;
use PHPUnit\Framework\TestCase;

final class MemoryScopeConfig implements ScopeConfigInterface
{
    public array $reads = [];

    public function __construct(public array $values)
    {
    }

    public function getValue($path, $scopeType = 'default', $scopeCode = null)
    {
        $this->reads[] = $path;
        return $this->values[$path] ?? null;
    }
}

final class MemoryCache implements CacheInterface
{
    public array $saved = [];

    public function __construct(public array $entries = [])
    {
    }

    public function load($identifier)
    {
        return $this->entries[$identifier] ?? false;
    }

    public function save($data, $identifier, $tags = [], $lifeTime = null)
    {
        $this->saved[$identifier] = $data;
        $this->entries[$identifier] = $data;
        return true;
    }
}

final class TestModePayment
{
    public array $info = [];

    public function getMethod(): string
    {
        return Config::METHOD_CODE;
    }

    public function getAdditionalInformation($key = null)
    {
        return $key === null ? $this->info : ($this->info[$key] ?? null);
    }

    public function setAdditionalInformation($key, $value)
    {
        $this->info[$key] = $value;
        return $this;
    }
}

final class TestModeTest extends TestCase
{
    private const LIVE_KEY = "-----BEGIN PUBLIC KEY-----\nLIVE\n-----END PUBLIC KEY-----";

    public function testTestModeIsOffByDefaultAndTheConfiguredBaseUrlIsUsed(): void
    {
        $config = $this->config(['api_base_url' => 'https://gw.example']);
        self::assertFalse($config->testMode());
        self::assertSame('https://gw.example', $config->baseUrl());
        $defaults = simplexml_load_file(dirname(__DIR__, 2) . '/etc/config.xml');
        self::assertSame('0', (string) $defaults->default->payment->suawave->test_mode);
        self::assertSame('https://api.suawave.com', (string) $defaults->default->payment->suawave->api_base_url);
    }

    public function testTestModeAlwaysUsesTheTestHostWhateverTheConfiguredBaseUrl(): void
    {
        $config = $this->config(['test_mode' => '1', 'api_base_url' => 'https://gw.example']);
        self::assertTrue($config->testMode());
        self::assertSame('https://testapi.suawave.com', Config::TEST_BASE_URL);
        self::assertSame(Config::TEST_BASE_URL, $config->baseUrl());
    }

    public function testTestModeKeyIsUsedWithoutTouchingTheLiveCacheOrNetwork(): void
    {
        $pair = KeyPair::generate(2048);
        $cache = new MemoryCache(['suawave_gateway_callback_public_key' => self::LIVE_KEY]);
        $provider = new CachedPublicKeyProvider($this->config([
            'test_mode' => '1',
            'test_callback_public_key' => "\n" . $pair->publicPem . "\n",
        ]), $cache);
        self::assertSame(trim($pair->publicPem), $provider->current());
        self::assertSame(trim($pair->publicPem), $provider->refresh());
        self::assertSame([], $cache->saved);
    }

    public function testEscapedJsonTestKeyIsNormalizedWhenRead(): void
    {
        $pair = KeyPair::generate(2048);
        $provider = new CachedPublicKeyProvider($this->config([
            'test_mode' => '1',
            'test_callback_public_key' => '"' . str_replace("\n", '\\n', $pair->publicPem) . '"',
        ]), new MemoryCache());
        self::assertSame(trim($pair->publicPem), $provider->current());
    }

    public function testMagento247PostedGroupsPreserveEscapedKeyThroughConfig(): void
    {
        $pair = KeyPair::generate(2048);
        foreach ([$pair->publicPem, str_replace("\n", '\\n', $pair->publicPem), '"' . str_replace("\n", '\\n', $pair->publicPem) . '"'] as $pasted) {
            $groups = ['suawave' => ['fields' => ['test_callback_public_key' => ['value' => $pasted]]]];
            parse_str(http_build_query(['groups' => $groups]), $post);
            $saved = $post['groups']['suawave']['fields']['test_callback_public_key']['value'];
            self::assertSame($pasted, $saved);
            $provider = new CachedPublicKeyProvider($this->config([
                'test_mode' => '1', 'test_callback_public_key' => $saved,
            ]), new MemoryCache());
            self::assertSame(trim($pair->publicPem), $provider->current());
            self::assertSame(trim($pair->publicPem), $provider->refresh());
        }
    }

    public function testMissingTestKeyAnswersAsAnUnavailableKey(): void
    {
        $provider = new CachedPublicKeyProvider($this->config(['test_mode' => '1']), new MemoryCache());
        $this->expectException(InvalidKeyException::class);
        $provider->current();
    }

    public function testLiveModeIgnoresTheTestKeyAndReadsTheLiveCache(): void
    {
        $pair = KeyPair::generate(2048);
        $provider = new CachedPublicKeyProvider($this->config([
            'test_mode' => '0',
            'test_callback_public_key' => $pair->publicPem,
        ]), new MemoryCache(['suawave_gateway_callback_public_key' => self::LIVE_KEY]));
        self::assertSame(self::LIVE_KEY, $provider->current());
    }

    public function testOrderPlacedInTestModeGetsTheTestModeCommentAndFlag(): void
    {
        $order = $this->placeOrder(['test_mode' => '1']);
        self::assertSame('1', $order->payment->getAdditionalInformation(Config::TEST_MODE_INFO_KEY));
        self::assertCount(1, $order->comments);
        self::assertStringContainsString('Suawave test-mode order', $order->comments[0][0]);
        self::assertStringContainsString('No real funds', $order->comments[0][0]);
        self::assertStringContainsString(Config::TEST_BASE_URL, $order->comments[0][0]);
    }

    public function testOrderPlacedInLiveModeHasNoTestMarker(): void
    {
        $order = $this->placeOrder([]);
        self::assertNull($order->payment->getAdditionalInformation(Config::TEST_MODE_INFO_KEY));
        self::assertSame([], $order->comments);
        self::assertSame('n1', $order->payment->getAdditionalInformation(ExpectedPayment::NONCE));
    }

    public function testAdminNoticeIsShownOnlyWhileTestModeIsOn(): void
    {
        $on = new TestModeNotice($this->config(['test_mode' => '1']));
        self::assertTrue($on->isDisplayed());
        self::assertSame(MessageInterface::SEVERITY_MAJOR, $on->getSeverity());
        self::assertStringContainsString('Suawave test mode is on', $on->getText());
        self::assertStringContainsString(Config::TEST_BASE_URL, $on->getText());
        self::assertFalse((new TestModeNotice($this->config([])))->isDisplayed());
    }

    public function testAdminNoticeIsRegisteredForTheAdminArea(): void
    {
        $xml = simplexml_load_file(dirname(__DIR__, 2) . '/etc/adminhtml/di.xml');
        $items = $xml->xpath('//type[@name="Magento\Framework\Notification\MessageList"]//item');
        self::assertSame([TestModeNotice::class], array_map('strval', $items));
    }

    public function testSettingsPageHasBothTestModeFields(): void
    {
        $xml = simplexml_load_file(dirname(__DIR__, 2) . '/etc/adminhtml/system.xml');
        $mode = $xml->xpath('//group[@id="suawave"]/field[@id="test_mode"]')[0];
        $key = $xml->xpath('//group[@id="suawave"]/field[@id="test_callback_public_key"]')[0];
        self::assertSame('select', (string) $mode['type']);
        self::assertSame('Magento\Config\Model\Config\Source\Yesno', (string) $mode->source_model);
        self::assertSame('textarea', (string) $key['type']);
        self::assertStringContainsString('https://testapi.suawave.com/pubkey/', (string) $key->comment);
    }

    private function placeOrder(array $values): Order
    {
        $config = $this->config($values);
        $opener = new class ($config) extends AttemptOpener {
            public function open(Order $order): array
            {
                return [
                    'nonce' => 'n1',
                    'address_in' => Fixtures::ADDRESS,
                    'ticker' => Fixtures::TICKER,
                    'expected' => '10',
                    'expires_at' => null,
                ];
            }
        };
        $order = new Order();
        $order->payment = new TestModePayment();
        $event = new class ($order) {
            public function __construct(private Order $order)
            {
            }

            public function getOrder(): Order
            {
                return $this->order;
            }
        };
        (new CreatePaymentAddress($opener, $config))->execute(new Observer(['event' => $event]));
        return $order;
    }

    private function config(array $values): Config
    {
        $prefixed = [];
        foreach ($values as $field => $value) {
            $prefixed['payment/suawave/' . $field] = $value;
        }
        return new Config(new MemoryScopeConfig($prefixed));
    }
}
