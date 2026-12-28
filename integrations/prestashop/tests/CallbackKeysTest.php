<?php

declare(strict_types=1);

namespace Suawave\Tests;

use PHPUnit\Framework\TestCase;
use Suawave\CallbackKeys;
use Suawave\CallbackProcessor;
use Suawave\CallbackRequest;
use Suawave\GatewayClient;
use Suawave\HttpResponse;
use Suawave\HttpTransport;
use Suawave\PaymentRecord;
use Suawave\RefreshSlot;
use Suawave\SqlConnection;

final class CallbackKeysTest extends TestCase
{
    private const ORIGIN = 'https://shop.example';
    private const PATH = '/index.php?fc=module&module=suawave&controller=callback';

    private array $state = [];
    private int $now = 1789000000;
    private SlotDb $slots;
    private QueueTransport $transport;

    protected function setUp(): void
    {
        $this->slots = new SlotDb();
        $this->transport = new QueueTransport();
    }

    public function testFirstUseFetchesAndStoresTheKeyThroughTheSlot(): void
    {
        $pem = TestKeyPair::generate()->publicPem;
        $this->transport->answers = [$this->answer($pem, true)];

        $this->assertSame(trim($pem), $this->keys(true)->current());
        $this->assertSame(['https://testapi.example/pubkey/'], $this->transport->requested);
        $this->assertSame(trim($pem), $this->state['pem']);
        $this->assertSame(1, $this->slots->rows['pubkey_test']['claims']);
    }

    public function testStoredKeyIsUsedWithoutAnyRequest(): void
    {
        $pem = TestKeyPair::generate()->publicPem;
        $this->state = ['pem' => $pem];

        $this->assertSame(trim($pem), $this->keys(false)->current());
        $this->assertSame([], $this->transport->requested);
        $this->assertSame([], $this->slots->rows);
    }

    public function testConcurrentFirstAcquisitionsMakeOneRequest(): void
    {
        $this->transport->answers = [new HttpResponse(502, 'bad gateway')];

        $this->assertSame('', $this->keys(false)->current());
        $this->assertSame('', $this->keys(false)->current());
        $this->assertSame('', $this->keys(false)->current());

        $this->assertCount(1, $this->transport->requested);
    }

    public function testFailedFetchIsRetriedOnlyAfterTheWindowEvenWhenTheAdminSavesAgain(): void
    {
        $keys = $this->keys(false);

        $this->assertSame(0, $keys->retryIn());
        $this->assertSame('', $keys->current());
        $this->assertSame(CallbackKeys::RETRY_SECONDS, $keys->retryIn());
        $this->now += CallbackKeys::RETRY_SECONDS - 1;
        $this->assertSame('', $keys->current());
        $this->assertSame('', $keys->ensure());
        $this->assertSame('', $keys->ensure());
        $this->assertSame(1, $keys->retryIn());
        $this->assertCount(1, $this->transport->requested);
        $this->assertSame(1, $this->slots->rows['pubkey_live']['claims']);
        $this->now += 1;
        $this->assertSame(0, $keys->retryIn());
        $this->assertSame('', $keys->ensure());
        $this->assertCount(2, $this->transport->requested);
        $this->assertSame(CallbackKeys::RETRY_SECONDS, $keys->retryIn());
    }

    public function testConcurrentSettingsSavesMakeOneRequest(): void
    {
        $pem = TestKeyPair::generate()->publicPem;
        $this->transport->answers = [new HttpResponse(502, 'bad gateway'), $this->answer($pem, false)];

        $this->assertSame('', $this->keys(false)->ensure());
        $this->assertSame('', $this->keys(false)->ensure());
        $this->assertSame('', $this->keys(false)->ensure());
        $this->assertCount(1, $this->transport->requested);
        $this->assertSame(CallbackKeys::RETRY_SECONDS, $this->keys(false)->retryIn());

        $this->now += CallbackKeys::RETRY_SECONDS;
        $this->assertSame(trim($pem), $this->keys(false)->ensure());
        $this->assertCount(2, $this->transport->requested);
    }

    public function testRetryInIsZeroWithoutASlotReader(): void
    {
        $keys = new CallbackKeys(
            new GatewayClient('https://api.example', $this->transport),
            false,
            fn (): array => [],
            function (array $state): void {
            },
            fn (string $name, int $now, int $window): bool => false
        );

        $this->assertSame(0, $keys->retryIn());
    }

    public function testKeyFromTheWrongEnvironmentOrTooShortIsRefused(): void
    {
        $pem = TestKeyPair::generate()->publicPem;
        $this->transport->answers = [$this->answer($pem, true), $this->answer($pem, false), $this->answer(TestKeyPair::generate(1024)->publicPem, false)];

        $this->assertSame('', $this->keys(false)->ensure());
        $this->assertSame('', $this->keys(true)->ensure());
        $this->now += CallbackKeys::RETRY_SECONDS;
        $this->assertSame('', $this->keys(false)->ensure());
        $this->assertCount(3, $this->transport->requested);
        $this->assertSame('', $this->state['pem'] ?? '');
    }

    public function testEscapedLineBreaksInTheAnswerAreAccepted(): void
    {
        $pem = TestKeyPair::generate()->publicPem;
        $this->transport->answers = [new HttpResponse(200, '{"pubkey":' . json_encode(str_replace("\n", '\\n', $pem)) . ',"status":"success"}')];

        $this->assertSame(trim($pem), $this->keys(false)->current());
    }

    public function testCandidateIsKeptDuringTheCooldownAndPinnedOnlyAfterVerification(): void
    {
        $old = TestKeyPair::generate()->publicPem;
        $new = TestKeyPair::generate()->publicPem;
        $this->state = ['pem' => $old];
        $this->transport->answers = [$this->answer($new, false)];
        $keys = $this->keys(false);

        $this->assertSame(trim($new), $keys->candidate());
        $this->assertSame(trim($old), $keys->current());
        $this->assertSame(trim($new), $this->state['candidate']);
        $this->assertSame(trim($new), $keys->candidate());
        $this->assertCount(1, $this->transport->requested);

        $keys->pin($new);
        $this->assertSame(trim($new), $keys->current());
        $this->assertSame('', $this->state['candidate']);
    }

    public function testCandidateIsEmptyWhenTheGatewayStillServesTheStoredKey(): void
    {
        $old = TestKeyPair::generate()->publicPem;
        $this->state = ['pem' => $old, 'candidate' => TestKeyPair::generate()->publicPem];
        $this->transport->answers = [$this->answer($old, false)];

        $this->assertSame('', $this->keys(false)->candidate());
        $this->assertSame('', $this->state['candidate']);
    }

    public function testUnusableKeyIsNeverPinned(): void
    {
        $old = TestKeyPair::generate()->publicPem;
        $this->state = ['pem' => $old];
        $keys = $this->keys(false);

        $keys->pin('garbage');
        $keys->pin(TestKeyPair::generate(1024)->publicPem);

        $this->assertSame(trim($old), $keys->current());
    }

    public function testForgedCallbackThenGenuineCallbackWithTheRotatedKeyPays(): void
    {
        $old = TestKeyPair::generate();
        $new = TestKeyPair::generate();
        $this->state = ['pem' => $old->publicPem];
        $this->transport->answers = [$this->answer($new->publicPem, false)];
        $store = new InMemoryPaymentStore();
        $store->save(new PaymentRecord(7, 55, 'n0nce', 'trc20/usdt', 'TDeposit', 'TPayout', '12.00', '10', '0', PaymentRecord::AWAITING));
        $orders = new RecordingOrderGateway();
        $orders->anyQuote = new \Suawave\Quote('12.00', 'USD');
        $processor = new CallbackProcessor($this->keys(false), self::ORIGIN, $store, $orders);
        $uri = self::PATH . '&' . http_build_query([
            'cart' => '7', 'nonce' => 'n0nce', 'uuid' => 'u-1', 'address_in' => 'TDeposit', 'address_out' => 'TPayout',
            'coin' => 'trc20_usdt', 'pending' => '0', 'value_coin' => '12.00',
        ]);

        $forged = $processor->process(new CallbackRequest('GET', $uri, '', '', TestKeyPair::generate()->sign(self::ORIGIN . $uri)));
        $this->assertSame(401, $forged->httpStatus);
        $this->assertSame(trim($old->publicPem), trim($this->state['pem']));
        $this->assertSame(trim($new->publicPem), $this->state['candidate']);

        $this->now += 10;
        $genuine = $processor->process(new CallbackRequest('GET', $uri, '', '', $new->sign(self::ORIGIN . $uri)));

        $this->assertSame('paid', $genuine->reason);
        $this->assertSame([55], $orders->paidOrders);
        $this->assertSame(trim($new->publicPem), $this->state['pem']);
        $this->assertCount(1, $this->transport->requested);
    }

    public function testSlotClaimStatementsUseTheTableAndTheWindow(): void
    {
        $slot = new RefreshSlot($this->slots, 'ps_');

        $this->assertTrue($slot->claim('pubkey_live', 1000, 300));
        $this->assertFalse($slot->claim('pubkey_live', 1100, 300));
        $this->assertTrue($slot->claim('pubkey_live', 1100, 0));
        $this->assertTrue($slot->claim('pubkey_live', 1100, 0));
        $this->assertFalse($slot->claim('pubkey_live', 1399, 300));
        $this->assertTrue($slot->claim('pubkey_live', 1400, 300));
        $this->assertTrue($slot->claim('pubkey_test', 1400, 300));
        $this->assertStringStartsWith("INSERT IGNORE INTO `ps_suawave_slot`", $this->slots->statements[0]);
        $this->assertStringContainsString("WHERE `name` = 'pubkey_live' AND `claimed_at` <= 800", $this->slots->statements[2]);
        $this->assertSame(1400, $slot->claimedAt('pubkey_live'));
        $this->assertNull($slot->claimedAt('pubkey_other'));
        $this->assertSame("SELECT `claimed_at` FROM `ps_suawave_slot` WHERE `name` = 'pubkey_other'", end($this->slots->queries));
    }

    private function keys(bool $testMode): CallbackKeys
    {
        return new CallbackKeys(
            new GatewayClient($testMode ? 'https://testapi.example' : 'https://api.example', $this->transport),
            $testMode,
            fn (): array => $this->state,
            function (array $state): void {
                $this->state = $state;
            },
            fn (string $name, int $now, int $window): bool => (new RefreshSlot($this->slots, 'ps_'))->claim($name, $now, $window),
            fn (): int => $this->now,
            fn (string $name): ?int => (new RefreshSlot($this->slots, 'ps_'))->claimedAt($name)
        );
    }

    private function answer(string $pem, bool $test): HttpResponse
    {
        return new HttpResponse(200, json_encode(($test ? ['livemode' => '0'] : []) + ['pubkey' => $pem, 'status' => 'success']));
    }
}

final class QueueTransport implements HttpTransport
{
    public array $requested = [];
    public array $answers = [];

    public function get(string $url): HttpResponse
    {
        $this->requested[] = $url;
        return array_shift($this->answers) ?? new HttpResponse(503, '{"status":"error"}');
    }
}

final class SlotDb implements SqlConnection
{
    public array $rows = [];
    public array $statements = [];
    public array $queries = [];
    private int $affected = 0;

    public function execute(string $sql): void
    {
        $this->statements[] = $sql;
        if (preg_match("/^INSERT IGNORE INTO `ps_suawave_slot` \(`name`, `claimed_at`, `claims`\) VALUES \('([a-z_]+)', (\d+), 1\)$/D", $sql, $m) === 1) {
            $this->affected = isset($this->rows[$m[1]]) ? 0 : 1;
            $this->rows[$m[1]] ??= ['claimed_at' => (int) $m[2], 'claims' => 1];
            return;
        }
        if (preg_match("/^UPDATE `ps_suawave_slot` SET `claimed_at` = (\d+), `claims` = `claims` \+ 1 WHERE `name` = '([a-z_]+)' AND `claimed_at` <= (-?\d+)$/D", $sql, $m) === 1) {
            $row = $this->rows[$m[2]] ?? null;
            $this->affected = 0;
            if ($row !== null && $row['claimed_at'] <= (int) $m[3]) {
                $this->rows[$m[2]] = ['claimed_at' => (int) $m[1], 'claims' => $row['claims'] + 1];
                $this->affected = 1;
            }
            return;
        }
        throw new \LogicException('unexpected statement ' . $sql);
    }

    public function fetchFirstRow(string $sql): ?array
    {
        $this->queries[] = $sql;
        if (preg_match("/^SELECT `claimed_at` FROM `ps_suawave_slot` WHERE `name` = '([a-z_]+)'$/D", $sql, $m) !== 1) {
            throw new \LogicException('unexpected query ' . $sql);
        }
        return isset($this->rows[$m[1]]) ? ['claimed_at' => (string) $this->rows[$m[1]]['claimed_at']] : null;
    }

    public function fetchRows(string $sql): array
    {
        return [];
    }

    public function affectedRows(): int
    {
        return $this->affected;
    }

    public function escape(string $value): string
    {
        return addslashes($value);
    }
}
