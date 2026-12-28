<?php

declare(strict_types=1);

namespace Suawave\Payment\Test\Unit;

use Suawave\Payment\Core\CallbackKeys;
use Suawave\Payment\Core\CallbackProcessor;
use Suawave\Payment\Core\CallbackRequest;
use Suawave\Payment\Core\GatewayClient;
use Suawave\Payment\Core\GatewayException;
use Suawave\Payment\Core\HttpResponse;
use Suawave\Payment\Core\HttpTransportInterface;
use Suawave\Payment\Core\SignatureVerifier;
use PHPUnit\Framework\TestCase;

final class CallbackKeysTest extends TestCase
{
    private static KeyPair $first;
    private static KeyPair $second;
    private MemoryKeyStore $store;
    private int $now = 1_000_000;
    private array $served = [];
    private int $fetches = 0;

    public static function setUpBeforeClass(): void
    {
        self::$first = KeyPair::generate(2048);
        self::$second = KeyPair::generate(2048);
    }

    protected function setUp(): void
    {
        $this->store = new MemoryKeyStore();
        $this->served = [self::$first->publicPem];
    }

    public function testFirstUseFetchesOncePinsTheKeyAndThenReadsItFromTheStore(): void
    {
        $keys = $this->keys();
        self::assertSame(trim(self::$first->publicPem), $keys->pinned());
        self::assertSame(trim(self::$first->publicPem), $keys->pinned());
        self::assertSame(1, $this->fetches);
        self::assertSame(trim(self::$first->publicPem), $this->store->rows['live']['pinned']);
    }

    public function testConcurrentFirstUseMakesOneRequest(): void
    {
        $other = $this->keys();
        $seenByOther = null;
        $keys = $this->keys(function () use ($other, &$seenByOther): string {
            $seenByOther = $other->pinned();
            return self::$first->publicPem;
        });
        self::assertSame(trim(self::$first->publicPem), $keys->pinned());
        self::assertSame('', $seenByOther);
        self::assertSame(0, $this->fetches);
        self::assertSame([true, false], array_column($this->store->claims, 2));
    }

    public function testConcurrentRefetchesMakeOneRequest(): void
    {
        $this->pin(self::$first);
        $this->served = [self::$second->publicPem];
        $other = $this->keys();
        $seenByOther = null;
        $keys = $this->keys(function () use ($other, &$seenByOther): string {
            $seenByOther = $other->refetch();
            return self::$second->publicPem;
        });
        self::assertSame(trim(self::$second->publicPem), $keys->refetch());
        self::assertSame('', $seenByOther);
        self::assertSame(0, $this->fetches);
    }

    public function testFailedFirstFetchIsRetriedOnlyAfterTheShortCooldown(): void
    {
        $this->served = [new GatewayException('down'), self::$first->publicPem];
        $keys = $this->keys();
        self::assertSame('', $keys->pinned());
        $this->now += CallbackKeys::FIRST_FETCH_COOLDOWN_SECONDS - 1;
        self::assertSame('', $keys->pinned());
        self::assertSame(1, $this->fetches);
        $this->now += 1;
        self::assertSame(trim(self::$first->publicPem), $keys->pinned());
        self::assertSame(2, $this->fetches);
    }

    public function testShortOrUnparseableFetchedKeysAreNeverStored(): void
    {
        $this->served = [KeyPair::generate(1024)->publicPem, "-----BEGIN PUBLIC KEY-----\nAAAA\n-----END PUBLIC KEY-----"];
        $keys = $this->keys();
        self::assertSame('', $keys->pinned());
        $this->now += CallbackKeys::FIRST_FETCH_COOLDOWN_SECONDS;
        self::assertSame('', $keys->pinned());
        self::assertSame('', $this->store->rows['live']['pinned']);
    }

    public function testRefetchKeepsANewKeyAsACandidateWithoutReplacingThePinnedKey(): void
    {
        $this->pin(self::$first);
        $this->served = [self::$second->publicPem];
        $keys = $this->keys();
        self::assertSame(trim(self::$second->publicPem), $keys->refetch());
        self::assertSame(trim(self::$first->publicPem), $keys->pinned());
        self::assertSame(trim(self::$second->publicPem), $keys->candidate());
        $this->served = [self::$second->publicPem];
        self::assertSame('', $keys->refetch());
        self::assertSame(1, $this->fetches);
        $this->now += CallbackKeys::REFETCH_COOLDOWN_SECONDS;
        self::assertSame(trim(self::$second->publicPem), $keys->refetch());
        self::assertSame(2, $this->fetches);
    }

    public function testRefetchOfTheSameKeyStoresNoCandidate(): void
    {
        $this->pin(self::$first);
        $keys = $this->keys();
        self::assertSame('', $keys->refetch());
        self::assertSame('', $keys->candidate());
        self::assertSame(1, $this->fetches);
    }

    public function testPromotionReplacesThePinnedKeyAndClearsTheCandidate(): void
    {
        $this->pin(self::$first);
        $this->store->saveCandidate('live', trim(self::$second->publicPem));
        $keys = $this->keys();
        $keys->promote(trim(self::$second->publicPem));
        self::assertSame(trim(self::$second->publicPem), $keys->pinned());
        self::assertSame('', $keys->candidate());
        $keys->promote('garbage');
        self::assertSame(trim(self::$second->publicPem), $keys->pinned());
    }

    public function testLiveAndTestKeysAreStoredSeparately(): void
    {
        $this->pin(self::$first);
        $this->served = [self::$second->publicPem];
        $test = $this->keys(null, CallbackKeys::TEST);
        self::assertSame(trim(self::$second->publicPem), $test->pinned());
        self::assertSame(trim(self::$first->publicPem), $this->keys()->pinned());
        self::assertSame(1, $this->fetches);
    }

    public function testForgedCallbackDuringRotationCannotBlockTheGenuineOne(): void
    {
        $this->pin(self::$first);
        $this->served = [self::$second->publicPem];
        $ledger = new MemoryLedger('100.000000');
        $processor = $this->processor($ledger);
        $forger = KeyPair::generate(2048);
        $body = $this->body('forged-1');
        $forged = $processor->handle(new CallbackRequest('POST', $this->url(), $body, 'application/json', $forger->sign($body)));
        self::assertSame(401, $forged->status);
        self::assertSame(1, $this->fetches);
        self::assertSame(trim(self::$first->publicPem), $this->store->rows['live']['pinned']);

        $this->now += 10;
        $body = $this->body('genuine-1');
        $genuine = $processor->handle(new CallbackRequest('POST', $this->url(), $body, 'application/json', self::$second->sign($body)));
        self::assertTrue($genuine->isAcknowledged());
        self::assertSame(1, $this->fetches);
        self::assertCount(1, $ledger->applied);
        self::assertSame(trim(self::$second->publicPem), $this->store->rows['live']['pinned']);
        self::assertSame('', $this->store->rows['live']['candidate']);
    }

    public function testOldKeyStillVerifiesWhileACandidateWaits(): void
    {
        $this->pin(self::$first);
        $this->store->saveCandidate('live', trim(self::$second->publicPem));
        $ledger = new MemoryLedger('100.000000');
        $body = $this->body('old-key');
        $response = $this->processor($ledger)->handle(new CallbackRequest('POST', $this->url(), $body, 'application/json', self::$first->sign($body)));
        self::assertTrue($response->isAcknowledged());
        self::assertSame(0, $this->fetches);
        self::assertSame(trim(self::$first->publicPem), $this->store->rows['live']['pinned']);
    }

    public function testGatewayClientRefusesAKeyForTheOtherEnvironment(): void
    {
        $test = ['status' => 'success', 'livemode' => '0', 'pubkey' => str_replace("\n", '\\n', self::$first->publicPem)];
        $live = ['status' => 'success', 'pubkey' => self::$first->publicPem];
        self::assertSame(trim(self::$first->publicPem), (new GatewayClient('https://t', new ScriptedGateway([$test])))->publicKey(true));
        self::assertSame(trim(self::$first->publicPem), (new GatewayClient('https://l', new ScriptedGateway([$live])))->publicKey(false));
        foreach ([[$test, false], [$live, true]] as [$answer, $testMode]) {
            try {
                (new GatewayClient('https://x', new ScriptedGateway([$answer])))->publicKey($testMode);
                self::fail('a key for the other environment was accepted');
            } catch (GatewayException $expected) {
                self::assertStringContainsString('other environment', $expected->getMessage());
            }
        }
    }

    public function testProviderFetchesFromTheModesHostAndChecksTheEnvironment(): void
    {
        $transport = new class (self::$first->publicPem) implements HttpTransportInterface {
            public array $urls = [];

            public function __construct(private string $pem)
            {
            }

            public function get(string $url): HttpResponse
            {
                $this->urls[] = $url;
                return new HttpResponse(200, (string) json_encode(['status' => 'success', 'livemode' => '0', 'pubkey' => $this->pem]));
            }
        };
        $config = new class (new ShopConfig(['payment/suawave/test_mode' => '1']), new StoreStub(), $transport) extends \Suawave\Payment\Model\Config {
            public function __construct($scope, $store, private HttpTransportInterface $transport)
            {
                parent::__construct($scope, $store);
            }

            public function client(?int $storeId = null): GatewayClient
            {
                return new GatewayClient($this->baseUrl($storeId), $this->transport);
            }
        };
        $provider = new \Suawave\Payment\Model\CallbackKeyProvider($config, $this->store, new SignatureVerifier());
        self::assertSame(trim(self::$first->publicPem), $provider->pinned());
        self::assertSame(['https://testapi.suawave.com/pubkey/'], $transport->urls);
        self::assertArrayHasKey('test', $this->store->rows);
        self::assertArrayNotHasKey('live', $this->store->rows);
    }

    private function pin(KeyPair $pair): void
    {
        $this->store->promote('live', trim($pair->publicPem));
    }

    private function keys(?callable $fetch = null, string $mode = CallbackKeys::LIVE): CallbackKeys
    {
        return new CallbackKeys(
            $this->store,
            $mode,
            $fetch ?? function (): string {
                $this->fetches++;
                $next = array_shift($this->served);
                if ($next instanceof \Throwable) {
                    throw $next;
                }
                return (string) $next;
            },
            new SignatureVerifier(),
            fn (): int => $this->now
        );
    }

    private function processor(MemoryLedger $ledger): CallbackProcessor
    {
        $events = new MemoryEvents();
        return new CallbackProcessor(new SignatureVerifier(), $this->keys(), $ledger, $events, new RecordingTransaction($events, $ledger));
    }

    private function url(): string
    {
        return 'https://shop.example/suawave/callback/index?order=' . Fixtures::ORDER . '&nonce=' . Fixtures::NONCE;
    }

    private function body(string $uuid): string
    {
        return (string) json_encode([
            'uuid' => $uuid,
            'address_in' => Fixtures::ADDRESS,
            'txid_in' => 'tx-' . $uuid,
            'coin' => str_replace('/', '_', Fixtures::TICKER),
            'pending' => '0',
            'value_coin' => '100.000000',
            'order' => Fixtures::ORDER,
            'nonce' => Fixtures::NONCE,
        ]);
    }
}
