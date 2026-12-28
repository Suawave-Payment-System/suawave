<?php

declare(strict_types=1);

namespace Suawave\Tests;

use PHPUnit\Framework\TestCase;
use Suawave\CallbackKeys;
use Suawave\CallbackProcessor;
use Suawave\CallbackRequest;
use Suawave\HttpResponse;
use Suawave\HttpTransport;
use Suawave\OpenCartKeyStorage;
use Suawave\PaymentRecord;
use Suawave\Quote;

final class KeyTransport implements HttpTransport
{
    public array $requested = [];
    public array $answers = [];
    public ?\Closure $during = null;

    public function get(string $url): HttpResponse
    {
        $this->requested[] = $url;
        $during = $this->during;
        $this->during = null;
        if ($during !== null) {
            $during();
        }
        $answer = array_shift($this->answers);
        if ($answer === null) {
            return new HttpResponse(503, '{}');
        }
        return new HttpResponse(200, (string) json_encode($answer));
    }

    public function serve(string $pem, bool $test = false): void
    {
        $this->answers[] = ($test ? ['livemode' => '0'] : []) + ['status' => 'success', 'pubkey' => $pem];
    }
}

final class CallbackKeysTest extends TestCase
{
    private const ORIGIN = 'https://shop.example';
    private const PATH = '/index.php?route=extension/suawave/payment/suawave.callback';

    private KeyTransport $transport;
    private MemoryKeyStorage $storage;
    private int $now = 1000000;

    protected function setUp(): void
    {
        $this->transport = new KeyTransport();
        $this->storage = new MemoryKeyStorage();
    }

    public function testTheFirstKeyIsFetchedOnceAndStoredPerMode(): void
    {
        $live = TestKeyPair::generate();
        $test = TestKeyPair::generate();
        $this->transport->serve($live->publicPem);
        $this->transport->serve($test->publicPem, true);

        $this->assertSame(trim($live->publicPem), $this->keys(false)->ensure());
        $this->assertSame(trim($live->publicPem), $this->keys(false)->ensure());
        $this->assertSame(trim($test->publicPem), $this->keys(true)->ensure());

        $this->assertSame(['https://api.suawave.com/pubkey/', 'https://testapi.suawave.com/pubkey/'], $this->transport->requested);
        $this->assertSame(trim($live->publicPem), $this->storage->states['key_live']['pem']);
        $this->assertSame(trim($test->publicPem), $this->storage->states['key_test']['pem']);
    }

    public function testAKeyFromTheOtherEnvironmentIsRefused(): void
    {
        $this->transport->serve(TestKeyPair::generate()->publicPem, true);
        $this->transport->serve(TestKeyPair::generate()->publicPem);

        $this->assertSame('', $this->keys(false)->ensure());
        $this->assertSame('', $this->keys(true)->ensure());
        $this->assertSame([], $this->storage->states);
    }

    public function testAFailedFirstFetchIsRetriedOnlyAfterTheCooldown(): void
    {
        $pair = TestKeyPair::generate();

        $this->assertSame('', $this->keys(false)->ensure());
        $this->transport->serve($pair->publicPem);
        $this->assertSame('', $this->keys(false)->ensure());
        $this->assertCount(1, $this->transport->requested);

        $this->now += CallbackKeys::RETRY_SECONDS;
        $this->assertSame(trim($pair->publicPem), $this->keys(false)->ensure());
        $this->assertCount(2, $this->transport->requested);
    }

    public function testConcurrentFirstAcquisitionsMakeOneRequest(): void
    {
        $pair = TestKeyPair::generate();
        $this->transport->serve($pair->publicPem);
        $second = '';
        $this->transport->during = function () use (&$second): void {
            $second = $this->keys(false)->ensure();
        };

        $first = $this->keys(false)->ensure();

        $this->assertSame(trim($pair->publicPem), $first);
        $this->assertSame('', $second);
        $this->assertCount(1, $this->transport->requested);
        $this->assertSame([true, false], array_column($this->storage->claims, 3));
    }

    public function testEveryFetchWaitsForTheFullWindowAndRetryInCountsItDown(): void
    {
        $this->assertSame(0, $this->keys(false)->retryIn());
        $this->keys(false)->ensure();
        $this->transport->serve(TestKeyPair::generate()->publicPem);

        $this->now += 60;
        $this->assertSame('', $this->keys(false)->ensure());
        $this->assertSame(CallbackKeys::RETRY_SECONDS - 60, $this->keys(false)->retryIn());
        $this->assertSame(0, $this->keys(true)->retryIn());
        $this->assertSame([CallbackKeys::RETRY_SECONDS], array_unique(array_column($this->storage->claims, 2)));
        $this->assertCount(1, $this->transport->requested);

        $this->now += CallbackKeys::RETRY_SECONDS - 60;
        $this->assertSame(0, $this->keys(false)->retryIn());
        $this->assertNotSame('', $this->keys(false)->ensure());
        $this->assertCount(2, $this->transport->requested);
    }

    public function testACandidateIsKeptDuringTheCooldownAndPinnedOnlyAfterAVerifiedCallback(): void
    {
        $old = TestKeyPair::generate();
        $new = TestKeyPair::generate();
        $this->storage->states['key_live'] = ['pem' => trim($old->publicPem)];
        $this->transport->serve($new->publicPem);

        $keys = $this->keys(false);
        $this->assertSame(trim($new->publicPem), $keys->candidate());
        $this->assertSame(trim($old->publicPem), $keys->current());
        $this->assertSame(trim($new->publicPem), $this->storage->states['key_live']['candidate']);

        $this->assertSame(trim($new->publicPem), $this->keys(false)->candidate());
        $this->assertCount(1, $this->transport->requested);

        $keys->pin(trim($new->publicPem));
        $this->assertSame(['pem' => trim($new->publicPem)], $this->storage->states['key_live']);
    }

    public function testTheSameKeyFetchedAgainLeavesNoCandidate(): void
    {
        $pair = TestKeyPair::generate();
        $this->storage->states['key_live'] = ['pem' => trim($pair->publicPem), 'candidate' => trim(TestKeyPair::generate()->publicPem)];
        $this->transport->serve($pair->publicPem);

        $this->assertSame('', $this->keys(false)->candidate());
        $this->assertSame(['pem' => trim($pair->publicPem)], $this->storage->states['key_live']);
    }

    public function testALegacyPastedKeyIsAdoptedOnlyWithoutAStoredKey(): void
    {
        $legacy = TestKeyPair::generate();
        $stored = TestKeyPair::generate();

        $keys = $this->keys(false);
        $keys->adopt('"' . str_replace("\n", '\\n', $legacy->publicPem) . '"');
        $this->assertSame(trim($legacy->publicPem), $keys->current());
        $keys->adopt($stored->publicPem);
        $this->assertSame(trim($legacy->publicPem), $keys->current());
        $keys->adopt('not a key');
        $this->assertSame([], $this->transport->requested);
    }

    public function testAForgedCallbackBeforeTheGenuineOneDoesNotBlockTheRotatedKey(): void
    {
        $old = TestKeyPair::generate();
        $new = TestKeyPair::generate();
        $forger = TestKeyPair::generate();
        $this->storage->states['key_live'] = ['pem' => trim($old->publicPem)];
        $this->transport->serve($new->publicPem);
        $store = new InMemoryPaymentStore();
        $store->save(new PaymentRecord(7, 'nonce7', 'trc20/usdt', 'TA', 'TPayout', '12.00', '10.000000', '0', PaymentRecord::AWAITING, null, null, '12.00 USD'));
        $orders = new RecordingOrderGateway();
        $orders->quotes[7] = new Quote('12.00', 'USD');

        $forged = $this->process($store, $orders, $forger, 'uuid-forged');
        $this->now += 10;
        $genuine = $this->process($store, $orders, $new, 'uuid-genuine');

        $this->assertSame(401, $forged->httpStatus);
        $this->assertSame('paid', $genuine->reason);
        $this->assertSame([7], $orders->paidOrders);
        $this->assertCount(1, $this->transport->requested);
        $this->assertSame(['pem' => trim($new->publicPem)], $this->storage->states['key_live']);
    }

    public function testTheKeyStorageClaimsTheSlotAtomically(): void
    {
        $db = new FakeDb();
        $storage = new OpenCartKeyStorage($db, 'oc_');

        $this->assertTrue($storage->claim('refresh_live', 1000, 300));
        $db->affected = 0;
        $this->assertFalse($storage->claim('refresh_live', 1001, 300));

        $this->assertStringStartsWith('INSERT IGNORE INTO `oc_suawave_key` SET `name` = "refresh_live", `value` = "1000:', $db->queries[0]);
        $this->assertStringStartsWith('UPDATE `oc_suawave_key` SET `value` = "1001:', $db->queries[2]);
        $this->assertStringEndsWith('WHERE `name` = "refresh_live" AND CAST(SUBSTRING_INDEX(`value`, ":", 1) AS UNSIGNED) <= 701', $db->queries[2]);
    }

    public function testTheKeyStorageReadsTheClaimTimeOfASlot(): void
    {
        $db = new FakeDb();
        $storage = new OpenCartKeyStorage($db, 'oc_');

        $this->assertNull($storage->claimedAt('refresh_live'));
        $db->rows['SELECT'] = ['value' => '1700000000:ab12cd34'];
        $this->assertSame(1700000000, $storage->claimedAt('refresh_live'));
        $db->rows['SELECT'] = ['value' => '{"pem":"x"}'];
        $this->assertNull($storage->claimedAt('refresh_live'));
        $this->assertSame('SELECT `value` FROM `oc_suawave_key` WHERE `name` = "refresh_live"', $db->queries[0]);
    }

    private function keys(bool $test): CallbackKeys
    {
        return new CallbackKeys($test ? 'https://testapi.suawave.com' : 'https://api.suawave.com', $test, $this->transport, $this->storage, fn (): int => $this->now);
    }

    private function process(InMemoryPaymentStore $store, RecordingOrderGateway $orders, TestKeyPair $signer, string $uuid): \Suawave\CallbackOutcome
    {
        $uri = self::PATH . '&' . http_build_query([
            'order' => '7', 'nonce' => 'nonce7', 'uuid' => $uuid, 'address_in' => 'TA', 'address_out' => 'TPayout',
            'coin' => 'trc20_usdt', 'pending' => '0', 'value_coin' => '12.00',
        ]);
        $processor = new CallbackProcessor($this->keys(false), self::ORIGIN, $store, $orders);
        return $processor->process(new CallbackRequest('GET', $uri, '', '', $signer->sign(self::ORIGIN . $uri)));
    }
}
