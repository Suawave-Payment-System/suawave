<?php

declare(strict_types=1);

namespace Suawave\Tests;

require_once __DIR__ . '/Support/BlocksStubs.php';

use PHPUnit\Framework\TestCase;
use Suawave\CallbackHandler;
use Suawave\CallbackKeys;
use Suawave\CallbackProcessor;
use Suawave\GatewayException;
use Suawave\Tests\Support\FakeDb;
use Suawave\Tests\Support\MemoryOrders;
use Suawave\WpLedger;
use Suawave\WpOrderLock;
use Suawave\WpRefreshSlot;

final class CallbackKeysTest extends TestCase
{
    private const ORIGIN = 'https://shop.example';
    private const NONCE = '7f3a9c0000000000000000000000aaaa';
    private const ADDRESS = 'TDepositAddressExample0000000000';

    private array $options = [];
    private int $now = 1_800_000_000;
    private array $requests = [];
    private array $answers = [];
    private ?FakeDb $slots = null;

    protected function setUp(): void
    {
        $this->slots = new FakeDb();
    }

    private static function keyPair(int $bits = 2048): array
    {
        $private = openssl_pkey_new(['private_key_bits' => $bits, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        return [$private, openssl_pkey_get_details($private)['key']];
    }

    private static function answer(string $pem, bool $test = false): array
    {
        $body = ['pubkey' => str_replace("\n", '\\n', $pem)];
        if ($test) {
            $body = ['livemode' => '0'] + $body;
        }
        return [200, (string) json_encode($body)];
    }

    private function keys(bool $testMode = false): CallbackKeys
    {
        return new CallbackKeys(
            $testMode ? 'https://testapi.suawave.com' : 'https://api.suawave.com/',
            $testMode,
            function (string $url): array {
                $this->requests[] = $url;
                $next = array_shift($this->answers);
                if ($next instanceof \Throwable) {
                    throw $next;
                }
                return $next ?? [503, ''];
            },
            fn (string $name): mixed => $this->options[$name] ?? [],
            function (string $name, array $value): bool {
                $this->options[$name] = $value;
                return true;
            },
            fn (string $name, int $now, int $window): bool => (new WpRefreshSlot($this->slots))->claim($name, $now, $window),
            fn (): int => $this->now
        );
    }

    public function testFirstUseFetchesNormalizesAndCachesTheKey(): void
    {
        [, $pem] = self::keyPair();
        $this->answers = [self::answer($pem)];
        self::assertSame(trim($pem), $this->keys()->ensure());
        self::assertSame(['https://api.suawave.com/pubkey/'], $this->requests);
        self::assertSame(trim($pem), $this->options['suawave_callback_key_live']['pem']);
        self::assertSame(trim($pem), $this->keys()->ensure());
        self::assertCount(1, $this->requests);
    }

    public function testTestModeUsesItsOwnOptionAndRequiresTheTestEnvironment(): void
    {
        [, $live] = self::keyPair();
        [, $test] = self::keyPair();
        $this->answers = [self::answer($test)];
        self::assertSame('', $this->keys(true)->ensure());
        $this->now += CallbackKeys::RETRY_SECONDS;
        $this->answers = [self::answer($test, true)];
        self::assertSame(trim($test), $this->keys(true)->ensure());
        self::assertSame('https://testapi.suawave.com/pubkey/', $this->requests[1]);
        $this->answers = [self::answer($live, true)];
        self::assertSame('', $this->keys(false)->ensure());
        self::assertArrayNotHasKey('suawave_callback_key_live', $this->options);
        self::assertSame(['suawave_key_refresh_test', 'suawave_key_refresh_live'], array_keys($this->slots->rows));
        self::assertSame(trim($test), $this->options['suawave_callback_key_test']['pem']);
    }

    public function testFailedFetchesAreRateLimitedToOncePerWindow(): void
    {
        [, $pem] = self::keyPair();
        [, $weak] = self::keyPair(1024);
        $this->answers = [new GatewayException('timeout')];
        self::assertSame('', $this->keys()->ensure());
        self::assertSame('', $this->keys()->ensure());
        self::assertCount(1, $this->requests);
        $this->now += CallbackKeys::RETRY_SECONDS - 1;
        self::assertSame('', $this->keys()->ensure());
        self::assertCount(1, $this->requests);
        $this->now += 1;
        $this->answers = [self::answer($weak)];
        self::assertSame('', $this->keys()->ensure());
        self::assertCount(2, $this->requests);
        $this->now += CallbackKeys::RETRY_SECONDS;
        $this->answers = [[200, '{"pubkey":"not a key"}']];
        self::assertSame('', $this->keys()->ensure());
        $this->now += CallbackKeys::RETRY_SECONDS;
        $this->answers = [self::answer($pem)];
        self::assertSame(trim($pem), $this->keys()->ensure());
        self::assertCount(4, $this->requests);
    }

    public function testRepeatedSettingsPageLoadsFetchOncePerWindowAndTellWhenTheNextTryIs(): void
    {
        $slot = new WpRefreshSlot($this->slots);
        $keys = fn (): CallbackKeys => new CallbackKeys(
            'https://api.suawave.com',
            false,
            function (string $url): array {
                $this->requests[] = $url;
                return [503, ''];
            },
            fn (string $name): mixed => $this->options[$name] ?? [],
            fn (string $name, array $value): bool => true,
            fn (string $name, int $now, int $window): bool => $slot->claim($name, $now, $window),
            fn (): int => $this->now,
            fn (string $name): ?int => $slot->claimedAt($name)
        );
        self::assertSame(0, $keys()->secondsUntilRetry());
        for ($load = 0; $load < 5; $load++) {
            self::assertSame('', $keys()->ensure());
        }
        self::assertCount(1, $this->requests);
        self::assertSame(CallbackKeys::RETRY_SECONDS, $keys()->secondsUntilRetry());
        $this->now += 61;
        self::assertSame(CallbackKeys::RETRY_SECONDS - 61, $keys()->secondsUntilRetry());
        self::assertStringContainsString('The next try is in 4 minutes', \Suawave\WooGateway::keyMissingText('https://api.suawave.com', $keys()->secondsUntilRetry()));
        $this->now += CallbackKeys::RETRY_SECONDS;
        self::assertSame(0, $keys()->secondsUntilRetry());
        self::assertSame('', $keys()->ensure());
        self::assertCount(2, $this->requests);
        self::assertSame(0, $this->keys()->secondsUntilRetry());
    }

    public function testACachedKeyIsPinnedAndNeverReplacedByAnEnsureCall(): void
    {
        [, $first] = self::keyPair();
        [, $second] = self::keyPair();
        $this->options['suawave_callback_key_live'] = ['pem' => trim($first)];
        $this->answers = [self::answer($second)];
        self::assertSame(trim($first), $this->keys()->ensure());
        self::assertSame([], $this->requests);
    }

    public function testCandidateIsRateLimitedAndOnlyReturnsADifferentKey(): void
    {
        [, $first] = self::keyPair();
        [, $second] = self::keyPair();
        $this->options['suawave_callback_key_live'] = ['pem' => trim($first)];
        $this->slots->rows['suawave_key_refresh_live'] = (string) $this->now;
        self::assertSame('', $this->keys()->candidate());
        self::assertSame([], $this->requests);
        $this->now += CallbackKeys::RETRY_SECONDS;
        $this->answers = [self::answer($first)];
        self::assertSame('', $this->keys()->candidate());
        $this->now += CallbackKeys::RETRY_SECONDS;
        $this->answers = [self::answer($second)];
        self::assertSame(trim($second), $this->keys()->candidate());
        self::assertSame(trim($first), $this->keys()->current());
        self::assertSame(trim($second), $this->keys()->candidate());
        self::assertCount(2, $this->requests);
        $this->now += CallbackKeys::RETRY_SECONDS;
        $this->answers = [self::answer($first)];
        self::assertSame('', $this->keys()->candidate());
        self::assertArrayNotHasKey('candidate', $this->options['suawave_callback_key_live']);
    }

    private function handler(string $pem, CallbackKeys $keys, MemoryOrders $orders, FakeDb $db): CallbackHandler
    {
        return new CallbackHandler($pem, self::ORIGIN, new CallbackProcessor($orders, new WpLedger($db), new WpOrderLock($db)), false, $keys);
    }

    private static function signedUri($private, string $uuid): array
    {
        $fields = [
            'uuid' => $uuid, 'address_in' => self::ADDRESS, 'address_out' => 'TPayout', 'txid_in' => 'tx-' . $uuid, 'coin' => 'trc20_usdt',
            'pending' => '0', 'txid_out' => 'out', 'confirmations' => '21', 'value_coin' => '100.000000',
        ];
        $uri = '/?suawave_callback=1&src=woo&order=1001&nonce=' . self::NONCE . '&' . http_build_query($fields, '', '&', PHP_QUERY_RFC3986);
        openssl_sign(self::ORIGIN . $uri, $signature, $private, OPENSSL_ALGO_SHA256);
        return [$uri, base64_encode($signature)];
    }

    public function testARotatedGatewayKeyHealsOnTheFirstGenuineCallback(): void
    {
        [, $old] = self::keyPair();
        [$newPrivate, $new] = self::keyPair();
        $db = new FakeDb();
        $orders = new MemoryOrders($db);
        $orders->add('1001', self::NONCE, self::ADDRESS, 'trc20_usdt', '100.00');
        $this->options['suawave_callback_key_live'] = ['pem' => trim($old)];
        $keys = $this->keys();
        $this->answers = [self::answer($new)];
        [$uri, $signature] = self::signedUri($newPrivate, '11111111-aaaa-bbbb-cccc-000000000001');
        $result = $this->handler($keys->ensure(), $keys, $orders, $db)->handle('GET', $uri, '', '', $signature);
        self::assertSame(200, $result->status);
        self::assertSame(['1001'], $orders->paidCalls);
        self::assertSame(trim($new), $this->options['suawave_callback_key_live']['pem']);
        self::assertCount(1, $this->requests);
    }

    public function testAForgedCallbackNeverPaysAndNeverChangesThePinnedKey(): void
    {
        [, $pinned] = self::keyPair();
        [, $published] = self::keyPair();
        [$attacker] = self::keyPair();
        $db = new FakeDb();
        $orders = new MemoryOrders($db);
        $orders->add('1001', self::NONCE, self::ADDRESS, 'trc20_usdt', '100.00');
        $this->options['suawave_callback_key_live'] = ['pem' => trim($pinned)];
        $keys = $this->keys();
        $this->answers = [self::answer($published)];
        [$uri, $signature] = self::signedUri($attacker, '11111111-aaaa-bbbb-cccc-000000000002');
        $handler = $this->handler($keys->ensure(), $keys, $orders, $db);
        self::assertSame(401, $handler->handle('GET', $uri, '', '', $signature)->status);
        self::assertSame(401, $handler->handle('GET', $uri, '', '', $signature)->status);
        self::assertSame(401, $handler->handle('GET', $uri, '', '', '')->status);
        self::assertSame([], $orders->paidCalls);
        self::assertSame(trim($pinned), $this->options['suawave_callback_key_live']['pem']);
        self::assertSame(trim($published), $this->options['suawave_callback_key_live']['candidate']);
        self::assertCount(1, $this->requests);
    }

    public function testAForgedCallbackRightAfterARotationDoesNotBlockTheGenuineOne(): void
    {
        [, $old] = self::keyPair();
        [$newPrivate, $new] = self::keyPair();
        [$attacker] = self::keyPair();
        $db = new FakeDb();
        $orders = new MemoryOrders($db);
        $orders->add('1001', self::NONCE, self::ADDRESS, 'trc20_usdt', '100.00');
        $this->options['suawave_callback_key_live'] = ['pem' => trim($old)];
        $this->answers = [self::answer($new)];
        $keys = $this->keys();
        [$forgedUri, $forged] = self::signedUri($attacker, '11111111-aaaa-bbbb-cccc-000000000004');
        self::assertSame(401, $this->handler($keys->ensure(), $keys, $orders, $db)->handle('GET', $forgedUri, '', '', $forged)->status);
        self::assertSame(401, $this->handler($keys->ensure(), $keys, $orders, $db)->handle('GET', $forgedUri, '', '', $forged)->status);
        self::assertCount(1, $this->requests);
        $this->now += 10;
        $keys = $this->keys();
        [$uri, $signature] = self::signedUri($newPrivate, '11111111-aaaa-bbbb-cccc-000000000005');
        self::assertSame(200, $this->handler($keys->ensure(), $keys, $orders, $db)->handle('GET', $uri, '', '', $signature)->status);
        self::assertSame(['1001'], $orders->paidCalls);
        self::assertSame(['pem' => trim($new)], $this->options['suawave_callback_key_live']);
        self::assertCount(1, $this->requests);
    }

    public function testConcurrentRequestsFetchTheKeyOnlyOnce(): void
    {
        [, $pem] = self::keyPair();
        $this->answers = [self::answer($pem), self::answer($pem)];
        $first = $this->keys();
        $second = $this->keys();
        $slot = new WpRefreshSlot($this->slots);
        self::assertTrue($slot->claim('suawave_key_refresh_live', $this->now, CallbackKeys::RETRY_SECONDS));
        self::assertSame('', $second->ensure());
        self::assertSame([], $this->requests);
        $this->slots->rows = [];
        self::assertSame(trim($pem), $first->ensure());
        self::assertSame(trim($pem), $second->ensure());
        self::assertCount(1, $this->requests);
        [, $rotated] = self::keyPair();
        $this->now += CallbackKeys::RETRY_SECONDS;
        $this->answers = [self::answer($rotated), self::answer($rotated)];
        self::assertSame(trim($rotated), $first->candidate());
        self::assertSame(trim($rotated), $second->candidate());
        self::assertCount(2, $this->requests);
    }

    public function testTheRefreshSlotIsClaimedByOneRequestPerWindow(): void
    {
        $slot = new WpRefreshSlot($this->slots);
        self::assertTrue($slot->claim('suawave_key_refresh_test', 1000, 300));
        self::assertFalse($slot->claim('suawave_key_refresh_test', 1000, 300));
        self::assertFalse($slot->claim('suawave_key_refresh_test', 1299, 300));
        self::assertTrue($slot->claim('suawave_key_refresh_live', 1299, 300));
        self::assertTrue($slot->claim('suawave_key_refresh_test', 1300, 300));
        self::assertFalse($slot->claim('suawave_key_refresh_test', 1300, 300));
        self::assertTrue($slot->claim('suawave_key_refresh_test', 1300, 0));
        self::assertSame('1300', $this->slots->rows['suawave_key_refresh_test']);
    }

    public function testWithoutAnyKeyNothingIsPaid(): void
    {
        [$private] = self::keyPair();
        $db = new FakeDb();
        $orders = new MemoryOrders($db);
        $orders->add('1001', self::NONCE, self::ADDRESS, 'trc20_usdt', '100.00');
        $keys = $this->keys();
        $this->answers = [[500, 'down']];
        [$uri, $signature] = self::signedUri($private, '11111111-aaaa-bbbb-cccc-000000000003');
        self::assertSame(401, $this->handler($keys->ensure(), $keys, $orders, $db)->handle('GET', $uri, '', '', $signature)->status);
        self::assertSame([], $orders->paidCalls);
        self::assertCount(1, $this->requests);
    }
}
