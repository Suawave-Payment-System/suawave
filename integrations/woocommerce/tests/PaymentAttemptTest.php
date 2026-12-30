<?php

declare(strict_types=1);

namespace Suawave\Tests;

require_once __DIR__ . '/Support/BlocksStubs.php';

use PHPUnit\Framework\TestCase;
use Suawave\CallbackProcessor;
use Suawave\CallbackResult;
use Suawave\GatewayClient;
use Suawave\OrderLock;
use Suawave\OrderRecord;
use Suawave\Tests\Support\FakeDb;
use Suawave\Tests\Support\FakeWoo;
use Suawave\WooOrderStore;
use Suawave\WooPayments;
use Suawave\WpLedger;
use Suawave\WpOrderLock;

final class PaymentAttemptTest extends TestCase
{
    private const ORDER = 55;
    private const OLD_NONCE = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const OLD_ADDRESS = 'TOldAddress';
    private const NEW_ADDRESS = 'TNewAddress';
    private const DEADLINE = 1_800_000_000;

    private FakeDb $db;
    private WooOrderStore $store;
    private CallbackProcessor $processor;
    private int $qrCalls = 0;
    private array $qrAmounts = [];
    private array $urls = [];
    private ?\Closure $duringCreate = null;

    protected function setUp(): void
    {
        $this->db = new FakeDb();
        FakeWoo::reset($this->db);
        $this->store = new WooOrderStore();
        $this->processor = new CallbackProcessor($this->store, new WpLedger($this->db), new WpOrderLock($this->db));
        FakeWoo::seed(self::ORDER, 'on-hold', [
            '_suawave_nonce' => self::OLD_NONCE,
            '_suawave_address' => self::OLD_ADDRESS,
            '_suawave_coin' => 'trc20_usdt',
            '_suawave_ticker' => 'trc20/usdt',
            '_suawave_amount' => '100.00',
            '_suawave_minimum' => '10.000000',
            '_suawave_received' => '0',
            '_suawave_expires_at' => (string) self::DEADLINE,
            '_suawave_qr' => 'data:image/png;base64,OLD',
        ]);
        $this->db->log = [];
    }

    private function payments(): WooPayments
    {
        return new WooPayments($this->store, new WpOrderLock($this->db), function (string $ticker, string $address, string $amount): string {
            $this->qrCalls++;
            $this->qrAmounts[] = $amount;
            return 'data:image/png;base64,QR' . $address;
        });
    }

    private function client(): GatewayClient
    {
        return new GatewayClient('https://gw.example', function (string $url): array {
            $this->urls[] = $url;
            if ($this->duringCreate !== null) {
                ($this->duringCreate)();
            }
            return [200, (string) json_encode(['status' => 'success', 'address_in' => self::NEW_ADDRESS, 'minimum_transaction_coin' => '10.000000', 'expires_at' => '2027-01-20T08:00:00Z'])];
        });
    }

    private function confirmed(string $nonce, string $address, string $uuid, string $value = '100.000000', string $coin = 'trc20_usdt', ?string $txid = null): CallbackResult
    {
        return $this->processor->process(['order' => (string) self::ORDER, 'nonce' => $nonce, 'src' => 'woo'], [
            'uuid' => $uuid, 'address_in' => $address, 'coin' => $coin, 'pending' => '0',
            'txid_in' => $txid ?? 'tx-' . $uuid, 'txid_out' => 'out', 'value_coin' => $value,
        ]);
    }

    private function pending(string $nonce, string $address, string $uuid, ?string $txid = null): CallbackResult
    {
        return $this->processor->process(['order' => (string) self::ORDER, 'nonce' => $nonce, 'src' => 'woo'], [
            'uuid' => $uuid, 'address_in' => $address, 'coin' => 'trc20_usdt', 'pending' => '1', 'txid_in' => $txid ?? 'tx-' . $uuid, 'value_coin' => '60.000000',
        ]);
    }

    private function renew(): string
    {
        $this->payments()->closeIfExpired((string) self::ORDER, self::DEADLINE + 10);
        return $this->payments()->open(FakeWoo::order(self::ORDER), $this->client(), 'trc20/usdt', 'TPayout', '100.00');
    }

    private function notesLike(string $needle): array
    {
        return array_values(array_filter(FakeWoo::order(self::ORDER)->notes, static fn (string $note): bool => str_contains($note, $needle)));
    }

    public function testEighteenDecimalAmountRoundsUpOnEverySurfaceAndTheQrCarriesTheShownAmount(): void
    {
        $this->seedEighteenDecimals();
        $order = FakeWoo::order(self::ORDER);
        $html = $this->payments()->html($order, true, self::DEADLINE - 60, new \DateTimeZone('UTC'));
        $email = $this->payments()->html($order, true, self::DEADLINE - 60, new \DateTimeZone('UTC'), true);
        $text = $this->payments()->text($order, self::DEADLINE - 60, new \DateTimeZone('UTC'));

        foreach ([$html, $email] as $rendered) {
            $this->assertStringContainsString('<strong>10.511184 USDT</strong>', $rendered);
            $this->assertStringContainsString('Minimum deposit: 10.000001 USDT', $rendered);
            $this->assertStringContainsString('Received so far: 1.50 USDT', $rendered);
            $this->assertStringNotContainsString('12.011183', $rendered);
        }
        $this->assertStringContainsString('Still to pay: 10.511184 USDT', $text);
        $this->assertStringContainsString('Minimum deposit: 10.000001 USDT', $text);
        $this->assertSame(['10.511184', '10.511184'], $this->qrAmounts);
        $this->assertSame('12.011183118544993788', FakeWoo::order(self::ORDER)->meta['_suawave_amount']);
    }

    public function testPartialPaymentDiscardsTheOldQrAmountAndCoveredAmountDoesNotRequestQr(): void
    {
        $order = FakeWoo::order(self::ORDER);
        $order->update_meta_data('_suawave_amount', '12.00');
        $order->update_meta_data('_suawave_received', '10.00');
        $order->save();
        $html = $this->payments()->html($order, true, self::DEADLINE - 60, new \DateTimeZone('UTC'));
        $this->assertStringContainsString('<strong>10.00 USDT</strong>', $html);
        $this->assertStringNotContainsString('base64,OLD', $html);
        $this->assertSame(['10.00'], $this->qrAmounts);
        $order->update_meta_data('_suawave_received', '12.00');
        $order->save();
        $html = $this->payments()->html($order, true, self::DEADLINE - 60, new \DateTimeZone('UTC'));
        $this->assertStringContainsString('Do not send more funds.', $html);
        $this->assertStringNotContainsString('<img', $html);
        foreach ([$html, $this->payments()->text($order, self::DEADLINE - 60, new \DateTimeZone('UTC'))] as $rendered) {
            $this->assertStringNotContainsString((string) $order->get_meta('_suawave_address'), $rendered);
            $this->assertStringContainsString('Received so far: 12.00 USDT', $rendered);
        }
        $this->assertSame(['10.00'], $this->qrAmounts);
    }

    public function testPayingTheShownAmountPaysTheOrder(): void
    {
        $this->seedEighteenDecimals();
        $this->assertSame(200, $this->confirmed(self::OLD_NONCE, self::OLD_ADDRESS, '30000000-0000-0000-0000-000000000001', '12.011184')->status);
        $this->assertSame('processing', FakeWoo::order(self::ORDER)->status);
    }

    public function testTheMatchUsesTheExactStoredAmount(): void
    {
        $this->seedEighteenDecimals();
        $this->assertSame(200, $this->confirmed(self::OLD_NONCE, self::OLD_ADDRESS, '30000000-0000-0000-0000-000000000001', '12.011183')->status);
        $this->assertSame('on-hold', FakeWoo::order(self::ORDER)->status);
        $this->assertCount(1, $this->notesLike('Total received 12.011183 of 12.011183118544993788.'));

        $this->assertSame(200, $this->confirmed(self::OLD_NONCE, self::OLD_ADDRESS, '30000000-0000-0000-0000-000000000002', '0.000001')->status);
        $this->assertSame('processing', FakeWoo::order(self::ORDER)->status);
    }

    public function testDepositNotesShowAmountsWithoutTrailingZeros(): void
    {
        $this->assertSame(200, $this->confirmed(self::OLD_NONCE, self::OLD_ADDRESS, '30000000-0000-0000-0000-000000000003', '100.000000000000000000')->status);
        $this->assertCount(1, $this->notesLike('Confirmed deposit of 100.00 to ' . self::OLD_ADDRESS));
        $this->assertCount(1, $this->notesLike('Total received 100.00 of 100.00.'));
        $this->assertCount(0, $this->notesLike('100.000000'));
    }

    public function testPaidNoteWithoutPayoutTransactionSaysThePayoutFollows(): void
    {
        $result = $this->processor->process(['order' => (string) self::ORDER, 'nonce' => self::OLD_NONCE, 'src' => 'woo'], [
            'uuid' => '30000000-0000-0000-0000-000000000004', 'address_in' => self::OLD_ADDRESS, 'coin' => 'trc20_usdt', 'pending' => '0',
            'txid_in' => 'tx-final', 'value_coin' => '100.000000',
        ]);
        $this->assertSame(200, $result->status);
        $this->assertSame('processing', FakeWoo::order(self::ORDER)->status);
        $this->assertSame(
            ['Confirmed deposit of 100.00 to ' . self::OLD_ADDRESS . ' on TRON (current attempt, tx tx-final). Total received 100.00 of 100.00. Payout to your wallet follows.'],
            $this->notesLike('Confirmed deposit')
        );
        $this->assertCount(0, $this->notesLike('payout )'));
        $this->assertCount(0, $this->notesLike('Paid out'));
    }

    public function testPaidNoteWithPayoutTransactionNamesIt(): void
    {
        $this->assertSame(200, $this->confirmed(self::OLD_NONCE, self::OLD_ADDRESS, '30000000-0000-0000-0000-000000000005', '100.000000', 'trc20_usdt', 'tx-in')->status);
        $this->assertSame(
            ['Confirmed deposit of 100.00 to ' . self::OLD_ADDRESS . ' on TRON (current attempt, tx tx-in). Total received 100.00 of 100.00. Paid out to your wallet (tx out).'],
            $this->notesLike('Confirmed deposit')
        );
    }

    private function seedEighteenDecimals(): void
    {
        FakeWoo::editTotal(self::ORDER, '11.25', 'EUR');
        $order = FakeWoo::order(self::ORDER);
        $order->update_meta_data('_suawave_amount', '12.011183118544993788');
        $order->update_meta_data('_suawave_minimum', '10.000000000000000001');
        $order->update_meta_data('_suawave_received', '1.500000000000000000');
        $order->update_meta_data('_suawave_quote_total', '11.25');
        $order->update_meta_data('_suawave_quote_currency', 'EUR');
        $order->delete_meta_data('_suawave_qr');
        $order->save();
    }

    public function testClosedWindowMovesTheOrderToPendingWithOneNoteAndDropsTheQr(): void
    {
        $this->assertFalse($this->payments()->closeIfExpired((string) self::ORDER, self::DEADLINE - 1));
        $this->assertTrue($this->payments()->closeIfExpired((string) self::ORDER, self::DEADLINE));
        $this->assertFalse($this->payments()->closeIfExpired((string) self::ORDER, self::DEADLINE + 60));
        $this->payments()->closeFromSchedule((string) self::ORDER);
        $order = FakeWoo::order(self::ORDER);
        $this->assertSame('pending', $order->status);
        $this->assertCount(1, $this->notesLike('payment window closed'));
        $this->assertSame(self::OLD_NONCE, $order->meta[WooOrderStore::EXPIRY_NOTED]);
        $this->assertArrayNotHasKey('_suawave_qr', $order->meta);
        $this->assertSame(self::OLD_ADDRESS, $order->meta['_suawave_address']);
    }

    public function testExpiryCheckAndNoteRunInsideTheOrderLock(): void
    {
        $this->payments()->closeIfExpired((string) self::ORDER, self::DEADLINE);
        $lock = array_search('SELECT option_value FROM wp_options WHERE option_name = %s FOR UPDATE', $this->db->log, true);
        $save = array_search('order:save', $this->db->log, true);
        $commit = array_search('COMMIT', $this->db->log, true);
        $this->assertNotFalse($lock);
        $this->assertGreaterThan($lock, $save);
        $this->assertGreaterThan($save, $commit);
    }

    public function testNoExpiryNoteOnceTheOrderIsPaid(): void
    {
        $this->assertSame(200, $this->confirmed(self::OLD_NONCE, self::OLD_ADDRESS, '10000000-0000-0000-0000-000000000001')->status);
        $this->assertSame('processing', FakeWoo::order(self::ORDER)->status);
        $this->assertFalse($this->payments()->closeIfExpired((string) self::ORDER, self::DEADLINE + 10));
        $this->assertSame([], $this->notesLike('payment window closed'));
        $this->assertSame('processing', FakeWoo::order(self::ORDER)->status);
    }

    public function testPendingDepositHidesInstructionsAndOnlyItsConfirmationAddsCredit(): void
    {
        FakeWoo::order(self::ORDER)->update_status('pending');
        $zone = new \DateTimeZone('UTC');
        $render = fn (): string => $this->payments()->html(FakeWoo::order(self::ORDER), true, self::DEADLINE - 1, $zone);
        $pending = '10000000-0000-0000-0000-000000000010';
        $confirmed = '10000000-0000-0000-0000-000000000011';

        $this->assertStringContainsString('Send exactly', $render());
        $this->assertSame(200, $this->pending(self::OLD_NONCE, self::OLD_ADDRESS, $pending, 'same-tx')->status);
        $this->assertSame(200, $this->pending(self::OLD_NONCE, self::OLD_ADDRESS, $pending, 'same-tx')->status);
        $html = $render();
        $order = FakeWoo::order(self::ORDER);
        $this->assertSame('on-hold', $order->status);
        $this->assertSame('0', $order->get_meta('_suawave_received'));
        $this->assertCount(1, $this->notesLike('Deposit detected'));
        $this->assertStringContainsString('confirming on TRON, usually about 1 minute', $html);
        $this->assertStringNotContainsString(self::OLD_ADDRESS, $html);
        $this->assertStringNotContainsString('Send exactly', $html);
        $this->assertStringNotContainsString('<img', $html);

        $this->assertSame(200, $this->confirmed(self::OLD_NONCE, self::OLD_ADDRESS, $confirmed, '60.000000', txid: 'same-tx')->status);
        $this->assertSame(200, $this->confirmed(self::OLD_NONCE, self::OLD_ADDRESS, $confirmed, '60.000000', txid: 'same-tx')->status);
        $this->assertSame(200, $this->pending(self::OLD_NONCE, self::OLD_ADDRESS, '10000000-0000-0000-0000-000000000012', 'same-tx')->status);
        $order = FakeWoo::order(self::ORDER);
        $this->assertSame('60.000000', $order->get_meta('_suawave_received'));
        $this->assertFalse($order->is_paid());
        $this->assertStringContainsString('Still to pay: <strong>40.00 USDT', $render());

        $this->assertSame(200, $this->confirmed(self::OLD_NONCE, self::OLD_ADDRESS, '10000000-0000-0000-0000-000000000013', '40.000000')->status);
        $this->assertTrue(FakeWoo::order(self::ORDER)->is_paid());
        $this->assertStringContainsString('Payment received. Thank you.', $render());
    }

    public function testDetectedDepositKeepsTheOrderOnHoldWhenTheWindowCloses(): void
    {
        $this->assertSame(200, $this->pending(self::OLD_NONCE, self::OLD_ADDRESS, '10000000-0000-0000-0000-000000000002')->status);
        $this->assertTrue($this->payments()->closeIfExpired((string) self::ORDER, self::DEADLINE));
        $this->assertSame('on-hold', FakeWoo::order(self::ORDER)->status);
        $this->assertCount(1, $this->notesLike('waiting for confirmation'));
    }

    public function testConfirmingOrderClosesAfterGraceAndAcceptsLatePaymentOnTheOldAddress(): void
    {
        $payments = $this->payments();
        $order = FakeWoo::order(self::ORDER);
        $zone = new \DateTimeZone('UTC');
        $lapse = self::DEADLINE + 86400;
        $this->assertSame(200, $this->pending(self::OLD_NONCE, self::OLD_ADDRESS, '10000000-0000-0000-0000-000000000021', 'late-tx')->status);
        $this->assertTrue($payments->closeIfExpired((string) self::ORDER, self::DEADLINE));
        $this->assertFalse($payments->closeIfExpired((string) self::ORDER, $lapse - 1));
        $this->assertStringContainsString('confirming on TRON', $payments->html($order, true, $lapse - 1, $zone, watch: true));
        $this->assertSame('on-hold', FakeWoo::order(self::ORDER)->status);

        $this->assertTrue($payments->closeIfExpired((string) self::ORDER, $lapse));
        $this->assertFalse($payments->closeIfExpired((string) self::ORDER, $lapse + 1));
        $this->assertSame('pending', FakeWoo::order(self::ORDER)->status);
        $this->assertCount(1, $this->notesLike('transfer detected but never confirmed — check before shipping or cancelling'));
        $closed = $payments->html($order, true, $lapse, $zone, watch: true);
        $this->assertStringContainsString('Please contact the shop', $closed);
        $this->assertStringNotContainsString('confirming on', $closed);
        $this->assertStringNotContainsString('data-suawave-status=', $closed);
        $this->assertStringContainsString('Please contact the shop', $payments->text($order, $lapse, $zone));

        $this->assertSame(WooPayments::RENEWED, $this->renew());
        $this->assertSame(200, $this->confirmed(self::OLD_NONCE, self::OLD_ADDRESS, '10000000-0000-0000-0000-000000000022', txid: 'late-tx')->status);
        $this->assertTrue(FakeWoo::order(self::ORDER)->is_paid());
        $this->assertSame(self::OLD_NONCE, FakeWoo::order(self::ORDER)->get_meta(WooOrderStore::PAID_NONCE));
    }

    public function testPendingCallbackSchedulesTheGraceDeadline(): void
    {
        $expiresAt = time() + 3600;
        $order = FakeWoo::order(self::ORDER);
        $order->update_meta_data('_suawave_expires_at', (string) $expiresAt);
        $order->save();

        $this->assertSame(200, $this->pending(self::OLD_NONCE, self::OLD_ADDRESS, '10000000-0000-0000-0000-000000000023')->status);
        $this->assertSame([[$expiresAt + 86400, WooOrderStore::EXPIRY_HOOK, [self::ORDER]]], FakeWoo::$scheduled);
    }

    public function testRenewalAfterExpiryIssuesANewNonceAndAddressAndSupersedesTheOldAttempt(): void
    {
        $this->assertSame(WooPayments::RENEWED, $this->renew());
        $order = FakeWoo::order(self::ORDER);
        $newNonce = $order->meta['_suawave_nonce'];
        $this->assertNotSame(self::OLD_NONCE, $newNonce);
        $this->assertSame(self::NEW_ADDRESS, $order->meta['_suawave_address']);
        $this->assertSame((string) strtotime('2027-01-20T08:00:00Z'), $order->meta['_suawave_expires_at']);
        $this->assertSame('on-hold', $order->status);
        $this->assertSame(self::OLD_NONCE, $order->meta[WooOrderStore::PREVIOUS_ATTEMPTS][0]['nonce']);
        $this->assertSame(self::OLD_ADDRESS, $order->meta[WooOrderStore::PREVIOUS_ATTEMPTS][0]['address']);
        $this->assertStringContainsString($newNonce, urldecode($this->urls[0]));
        $this->assertStringNotContainsString(self::OLD_NONCE, urldecode($this->urls[0]));
        $this->assertSame([[strtotime('2027-01-20T08:00:00Z') + 1, WooOrderStore::EXPIRY_HOOK, [self::ORDER]]], FakeWoo::$scheduled);
        $current = $this->store->load('55', $newNonce);
        $this->assertSame([self::NEW_ADDRESS, true], [$current->addressIn, $current->current]);
        $this->assertFalse($this->store->load('55', self::OLD_NONCE)->current);
    }

    public function testAttemptKeepsTheFiatQuoteItWasMadeFor(): void
    {
        FakeWoo::editTotal(self::ORDER, '10.123', 'kwd');
        $this->renew();
        $order = FakeWoo::order(self::ORDER);
        $this->assertSame('10.123', $order->meta['_suawave_quote_total']);
        $this->assertSame('KWD', $order->meta['_suawave_quote_currency']);
        $this->assertSame('', $order->meta[WooOrderStore::PREVIOUS_ATTEMPTS][0]['quote_total']);
        $current = $this->store->load('55', $order->meta['_suawave_nonce']);
        $this->assertSame(['10.123', 'KWD', '10.123', 'kwd'], [$current->quoteTotal, $current->quoteCurrency, $current->orderTotal, $current->orderCurrency]);
        $this->assertTrue($current->quoteMatchesOrder());
    }

    public function testCallbackForTheOldQuoteDoesNotPayAnOrderWhoseTotalWasRaised(): void
    {
        FakeWoo::editTotal(self::ORDER, '25.00');
        $this->renew();
        $nonce = FakeWoo::order(self::ORDER)->meta['_suawave_nonce'];
        FakeWoo::editTotal(self::ORDER, '120.00');
        $this->assertSame(200, $this->confirmed($nonce, self::NEW_ADDRESS, '60000000-0000-0000-0000-000000000001')->status);
        $order = FakeWoo::order(self::ORDER);
        $this->assertSame('on-hold', $order->status);
        $this->assertSame([], $order->completedWith);
        $this->assertSame('100.000000', $order->meta['_suawave_received']);
        $this->assertArrayNotHasKey(WooOrderStore::PAID_NONCE, $order->meta);
        $this->assertCount(1, $this->notesLike('Confirmed deposit of 100.00'));
        $notes = $this->notesLike('did not mark this order paid');
        $this->assertCount(1, $notes);
        $this->assertStringContainsString('quoted for 25.00 USD, the order is now 120.00 USD', $notes[0]);
        $this->assertSame(200, $this->confirmed($nonce, self::NEW_ADDRESS, '60000000-0000-0000-0000-000000000001')->status);
        $this->assertCount(1, $this->notesLike('did not mark this order paid'));
    }

    public function testCallbackDoesNotPayWhenTheOrderCurrencyChanged(): void
    {
        $this->renew();
        $nonce = FakeWoo::order(self::ORDER)->meta['_suawave_nonce'];
        FakeWoo::editTotal(self::ORDER, '100.00', 'EUR');
        $this->confirmed($nonce, self::NEW_ADDRESS, '61000000-0000-0000-0000-000000000001');
        $this->assertSame('on-hold', FakeWoo::order(self::ORDER)->status);
        $this->assertCount(1, $this->notesLike('the order is now 100.00 EUR'));
    }

    public function testLoweredTotalAlsoNeedsAFreshQuote(): void
    {
        $this->renew();
        $nonce = FakeWoo::order(self::ORDER)->meta['_suawave_nonce'];
        FakeWoo::editTotal(self::ORDER, '60.00');
        $this->confirmed($nonce, self::NEW_ADDRESS, '62000000-0000-0000-0000-000000000001');
        $this->assertSame('on-hold', FakeWoo::order(self::ORDER)->status);
        $this->assertCount(1, $this->notesLike('did not mark this order paid'));
    }

    public function testPartialDepositOnAChangedOrderIsRecordedWithoutAMismatchNote(): void
    {
        $this->renew();
        $nonce = FakeWoo::order(self::ORDER)->meta['_suawave_nonce'];
        FakeWoo::editTotal(self::ORDER, '120.00');
        $this->confirmed($nonce, self::NEW_ADDRESS, '63000000-0000-0000-0000-000000000001', '40.000000');
        $this->assertSame('40.000000', FakeWoo::order(self::ORDER)->meta['_suawave_received']);
        $this->assertSame([], $this->notesLike('did not mark this order paid'));
    }

    private function openFor(string $amount, string $ticker = 'trc20/usdt'): string
    {
        $order = FakeWoo::order(self::ORDER);
        if ($order->status !== 'pending') {
            $order->update_status('pending');
        }
        $outcome = $this->payments()->open(FakeWoo::order(self::ORDER), $this->client(), $ticker, 'TPayout', $amount);
        $this->assertSame(WooPayments::RENEWED, $outcome);
        return (string) FakeWoo::order(self::ORDER)->meta['_suawave_nonce'];
    }

    private function raisedOrderWithTwoQuotes(): array
    {
        $first = $this->openFor('100.00');
        FakeWoo::editTotal(self::ORDER, '150.00');
        $second = $this->openFor('150.00');
        $order = FakeWoo::order(self::ORDER);
        $this->assertSame('150.00', $order->meta['_suawave_quote_total']);
        $this->assertSame('100.00', end($order->meta[WooOrderStore::PREVIOUS_ATTEMPTS])['quote_total']);
        return [$first, $second];
    }

    public function testCreditOnTheNewQuoteFirstThenTheOldAttemptPaysOnceTheBalanceCoversTheCurrentQuote(): void
    {
        [$first, $second] = $this->raisedOrderWithTwoQuotes();
        $this->confirmed($second, self::NEW_ADDRESS, '64000000-0000-0000-0000-000000000001', '100.000000');
        $this->assertSame('on-hold', FakeWoo::order(self::ORDER)->status);
        $this->assertSame([], $this->notesLike('did not mark this order paid'));
        $this->confirmed($first, self::NEW_ADDRESS, '64000000-0000-0000-0000-000000000002', '50.000000');
        $order = FakeWoo::order(self::ORDER);
        $this->assertSame('processing', $order->status);
        $this->assertSame('150.000000', $order->meta['_suawave_received']);
        $this->assertCount(1, $order->completedWith);
    }

    public function testCreditOnTheOldAttemptFirstThenTheNewQuotePaysOnceTheBalanceCoversIt(): void
    {
        [$first, $second] = $this->raisedOrderWithTwoQuotes();
        $this->confirmed($first, self::NEW_ADDRESS, '65000000-0000-0000-0000-000000000001', '100.000000');
        $this->assertSame('on-hold', FakeWoo::order(self::ORDER)->status);
        $this->assertSame('100.000000', FakeWoo::order(self::ORDER)->meta['_suawave_received']);
        $this->assertSame([], $this->notesLike('did not mark this order paid'));
        $this->confirmed($second, self::NEW_ADDRESS, '65000000-0000-0000-0000-000000000002', '50.000000');
        $order = FakeWoo::order(self::ORDER);
        $this->assertSame('processing', $order->status);
        $this->assertSame($second, $order->meta[WooOrderStore::PAID_NONCE]);
    }

    public function testOldAttemptAloneNeverPaysTheRaisedOrderEvenWhenItCoversItsOwnQuote(): void
    {
        [$first] = $this->raisedOrderWithTwoQuotes();
        $this->confirmed($first, self::NEW_ADDRESS, '66000000-0000-0000-0000-000000000001', '120.000000');
        $this->assertSame('on-hold', FakeWoo::order(self::ORDER)->status);
        $this->confirmed($first, self::NEW_ADDRESS, '66000000-0000-0000-0000-000000000002', '30.000000');
        $this->assertSame('processing', FakeWoo::order(self::ORDER)->status);
    }

    public function testRenewalWhoseQuoteIsAlreadyCoveredByTheReceivedCreditPaysTheOrder(): void
    {
        $first = $this->openFor('100.00');
        FakeWoo::editTotal(self::ORDER, '150.00');
        $this->confirmed($first, self::NEW_ADDRESS, '67000000-0000-0000-0000-000000000001', '160.000000');
        $this->assertSame('on-hold', FakeWoo::order(self::ORDER)->status);
        FakeWoo::order(self::ORDER)->update_status('pending');
        $this->assertSame(WooPayments::ALREADY_PAID, $this->payments()->open(FakeWoo::order(self::ORDER), $this->client(), 'trc20/usdt', 'TPayout', '150.00'));
        $order = FakeWoo::order(self::ORDER);
        $this->assertSame('processing', $order->status);
        $this->assertCount(1, $order->completedWith);
        $this->assertSame($order->meta['_suawave_nonce'], $order->meta[WooOrderStore::PAID_NONCE]);
        $this->assertCount(1, $this->notesLike('did not mark this order paid'));
        $this->assertCount(1, $this->notesLike('cover the new quote of 150.00 for the current order total of 150.00 USD'));
        $this->assertSame(200, $this->confirmed($first, self::NEW_ADDRESS, '67000000-0000-0000-0000-000000000002', '1.000000')->status);
        $this->assertCount(1, FakeWoo::order(self::ORDER)->completedWith);
        $this->assertCount(1, $this->notesLike('reconcile'));
    }

    public function testRenewalThatTheCreditDoesNotCoverStaysOnHold(): void
    {
        $first = $this->openFor('100.00');
        FakeWoo::editTotal(self::ORDER, '150.00');
        $this->confirmed($first, self::NEW_ADDRESS, '68000000-0000-0000-0000-000000000001', '100.000000');
        $this->openFor('150.00');
        $order = FakeWoo::order(self::ORDER);
        $this->assertSame('on-hold', $order->status);
        $this->assertSame('100.000000', $order->meta['_suawave_received']);
        $this->assertSame([], $order->completedWith);
    }

    public function testOnlyTheCurrentAttemptAmountIsTheThresholdAfterARateChange(): void
    {
        FakeWoo::editTotal(self::ORDER, '100.00', 'EUR');
        $first = $this->openFor('100.000000');
        $second = $this->openFor('120.000000');
        $this->assertSame(200, $this->confirmed($second, self::NEW_ADDRESS, '70000000-0000-0000-0000-000000000001', '100.000000')->status);
        $order = FakeWoo::order(self::ORDER);
        $this->assertSame('on-hold', $order->status);
        $this->assertSame('100.000000', $order->meta['_suawave_received']);
        $this->assertSame([], $this->notesLike('did not mark this order paid'));
        $this->assertSame(200, $this->confirmed($first, self::NEW_ADDRESS, '70000000-0000-0000-0000-000000000002', '10.000000')->status);
        $this->assertSame('on-hold', FakeWoo::order(self::ORDER)->status);
        $this->assertSame(200, $this->confirmed($second, self::NEW_ADDRESS, '70000000-0000-0000-0000-000000000003', '10.000000')->status);
        $order = FakeWoo::order(self::ORDER);
        $this->assertSame('processing', $order->status);
        $this->assertSame('120.000000', $order->meta['_suawave_received']);
    }

    public function testOldAttemptAloneDoesNotPayTheRenewedQuoteAfterARateChange(): void
    {
        FakeWoo::editTotal(self::ORDER, '100.00', 'EUR');
        $first = $this->openFor('100.000000');
        $this->openFor('120.000000');
        $this->confirmed($first, self::NEW_ADDRESS, '71000000-0000-0000-0000-000000000001', '100.000000');
        $this->assertSame('on-hold', FakeWoo::order(self::ORDER)->status);
        $this->assertSame([], FakeWoo::order(self::ORDER)->completedWith);
    }

    public function testDepositInAnotherCoinNeverCountsAndLeavesANote(): void
    {
        $usdc = $this->openFor('100.00', 'bep20/usdc');
        $usdt = $this->openFor('100.00');
        $this->assertSame(200, $this->confirmed($usdc, self::NEW_ADDRESS, '72000000-0000-0000-0000-000000000001', '100.000000', 'bep20_usdc')->status);
        $order = FakeWoo::order(self::ORDER);
        $this->assertSame('on-hold', $order->status);
        $this->assertSame('0', $order->meta['_suawave_received']);
        $notes = $this->notesLike('did not count this deposit');
        $this->assertCount(1, $notes);
        $this->assertStringContainsString('100.00 in bep20_usdc arrived on the superseded attempt', $notes[0]);
        $this->assertStringContainsString('waits for a payment in trc20_usdt', $notes[0]);
        $this->assertSame(200, $this->confirmed($usdt, self::NEW_ADDRESS, '72000000-0000-0000-0000-000000000002', '60.000000')->status);
        $this->assertSame('on-hold', FakeWoo::order(self::ORDER)->status);
        $this->assertSame('60.000000', FakeWoo::order(self::ORDER)->meta['_suawave_received']);
        $this->assertSame(200, $this->confirmed($usdt, self::NEW_ADDRESS, '72000000-0000-0000-0000-000000000003', '40.000000')->status);
        $this->assertSame('processing', FakeWoo::order(self::ORDER)->status);
    }

    public function testDepositsOnTheCurrentCoinSumUpToItsAmount(): void
    {
        $usdc = $this->openFor('100.00', 'bep20/usdc');
        $this->confirmed($usdc, self::NEW_ADDRESS, '73000000-0000-0000-0000-000000000001', '50.000000', 'bep20_usdc');
        $this->confirmed($usdc, self::NEW_ADDRESS, '73000000-0000-0000-0000-000000000002', '60.000000', 'bep20_usdc');
        $this->assertSame('processing', FakeWoo::order(self::ORDER)->status);
    }

    public function testRenewalInAnotherCoinIgnoresTheEarlierCoinsCredit(): void
    {
        $usdc = $this->openFor('100.00', 'bep20/usdc');
        $this->confirmed($usdc, self::NEW_ADDRESS, '74000000-0000-0000-0000-000000000001', '50.000000', 'bep20_usdc');
        $this->openFor('100.00');
        $order = FakeWoo::order(self::ORDER);
        $this->assertSame('on-hold', $order->status);
        $this->assertSame('0', $order->meta['_suawave_received']);
        $this->assertSame([], $order->completedWith);
    }

    public function testReplayedDepositIsCountedOnce(): void
    {
        $nonce = $this->openFor('120.000000');
        $this->assertSame(200, $this->confirmed($nonce, self::NEW_ADDRESS, '75000000-0000-0000-0000-000000000001', '100.000000')->status);
        $this->assertSame(200, $this->confirmed($nonce, self::NEW_ADDRESS, '75000000-0000-0000-0000-000000000001', '100.000000')->status);
        $order = FakeWoo::order(self::ORDER);
        $this->assertSame('on-hold', $order->status);
        $this->assertSame('100.000000', $order->meta['_suawave_received']);
        $this->assertCount(1, $this->notesLike('Confirmed deposit of 100.00'));
    }

    public function testTotalsRowWithoutAPerCoinSplitCountsForAnOrderThatOnlyUsedOneCoin(): void
    {
        $legacy = \Suawave\Totals::fromJson('{"received":"40.00","txids":["a"],"paid":false}');
        $this->assertSame('40.00', $legacy->credit('trc20_usdt', true));
        $this->assertSame('0', $legacy->credit('trc20_usdt', false));
        $next = $legacy->withDeposit('trc20_usdt', '60.00', 'b');
        $this->assertSame('100.00', $next->credit('trc20_usdt', true));
        $this->assertSame('60.00', $next->credit('trc20_usdt', false));
        $this->assertSame('{"received":"100.00","txids":["a","b"],"paid":false,"by_coin":{"trc20_usdt":"60.00"}}', $next->toJson());
        $this->assertEquals($next, \Suawave\Totals::fromJson($next->toJson()));
        $this->expectException(\RuntimeException::class);
        \Suawave\Totals::fromJson('{"received":"1","txids":[],"paid":false,"by_coin":{"x":1}}');
    }

    public function testLegacyUsdAttemptStillPaysWhileTheOrderTotalEqualsItsAmount(): void
    {
        $this->assertSame(200, $this->confirmed(self::OLD_NONCE, self::OLD_ADDRESS, '69000000-0000-0000-0000-000000000001')->status);
        $this->assertSame('processing', FakeWoo::order(self::ORDER)->status);
    }

    public function testLegacyAttemptOnAChangedOrderIsHeldWithANote(): void
    {
        FakeWoo::editTotal(self::ORDER, '999.00');
        $this->assertSame(200, $this->confirmed(self::OLD_NONCE, self::OLD_ADDRESS, '69100000-0000-0000-0000-000000000001')->status);
        $order = FakeWoo::order(self::ORDER);
        $this->assertSame('on-hold', $order->status);
        $this->assertSame('100.000000', $order->meta['_suawave_received']);
        $notes = $this->notesLike('started before Suawave 1.1.1');
        $this->assertCount(1, $notes);
        $this->assertStringContainsString('The order is now 999.00 USD', $notes[0]);
    }

    public function testLegacyAttemptInAnotherCurrencyCannotBeCheckedAndIsHeld(): void
    {
        FakeWoo::editTotal(self::ORDER, '100.00', 'EUR');
        $this->confirmed(self::OLD_NONCE, self::OLD_ADDRESS, '69200000-0000-0000-0000-000000000001');
        $this->assertSame('on-hold', FakeWoo::order(self::ORDER)->status);
        $this->assertCount(1, $this->notesLike('started before Suawave 1.1.1'));
    }

    public function testQuoteComparisonUsesTheExactDecimals(): void
    {
        $record = static fn (string $quote, string $total, string $currency = 'KWD'): OrderRecord => new OrderRecord('n', 'a', 'c', '1', true, $quote, 'KWD', $total, $currency);
        $this->assertFalse($record('10.123', '10.12')->quoteMatchesOrder());
        $this->assertTrue($record('10.120', '10.12')->quoteMatchesOrder());
        $this->assertTrue($record('10.123', '10.123', 'kwd')->quoteMatchesOrder());
        $this->assertFalse($record('10.123', '10.123', 'BHD')->quoteMatchesOrder());
        $this->assertFalse($record('10.123', '')->quoteMatchesOrder());
        $this->assertFalse((new OrderRecord('n', 'a', 'c', '1'))->quoteMatchesOrder());
        $this->assertTrue((new OrderRecord('n', 'a', 'c', '100.000000', true, '', '', '100.00', 'usd'))->quoteMatchesOrder());
        $this->assertFalse((new OrderRecord('n', 'a', 'c', '100.000000', true, '', '', '100.00', 'EUR'))->quoteMatchesOrder());
        $this->assertTrue((new OrderRecord('n', 'a', 'c', '1'))->payable());
        $plain = new OrderRecord('n', 'a', 'c', '1');
        $this->assertSame($plain, $plain->latest());
    }

    public function testEachAttemptKeepsItsCallbackOriginAndLegacyAttemptsFallBackToTheOldConfiguredOrigin(): void
    {
        unset($GLOBALS['suawave_test_options'][\Suawave\Config::LEGACY_ORIGIN_OPTION]);
        $this->assertSame([], $this->store->callbackOrigins('55', self::OLD_NONCE));
        $GLOBALS['suawave_test_options'][\Suawave\Config::LEGACY_ORIGIN_OPTION] = 'https://public.example';
        $this->assertSame(['https://public.example'], $this->store->callbackOrigins('55', self::OLD_NONCE));

        $this->renew();
        $order = FakeWoo::order(self::ORDER);
        $newNonce = $order->meta['_suawave_nonce'];
        $this->assertSame('https://shop.example', $order->meta['_suawave_callback_origin']);
        $this->assertSame(['https://shop.example'], $this->store->callbackOrigins('55', $newNonce));
        $this->assertSame(['https://public.example'], $this->store->callbackOrigins('55', self::OLD_NONCE));
        $this->assertSame([], $this->store->callbackOrigins('55', 'ffffffffffffffffffffffffffffffff'));
        $this->assertSame([], $this->store->callbackOrigins('56', $newNonce));
        unset($GLOBALS['suawave_test_options'][\Suawave\Config::LEGACY_ORIGIN_OPTION]);
    }

    public function testTestModeAttemptMarksTheOrderOnceAndLiveAttemptDoesNot(): void
    {
        $this->renew();
        $this->assertSame([], $this->notesLike('Suawave test-mode order'));
        $this->assertArrayNotHasKey(WooOrderStore::TEST_MODE, FakeWoo::order(self::ORDER)->meta);

        $this->payments()->open(FakeWoo::order(self::ORDER), $this->client(), 'trc20/usdt', 'TPayout', '100.00', true);
        $this->payments()->open(FakeWoo::order(self::ORDER), $this->client(), 'trc20/usdt', 'TPayout', '100.00', true);
        $this->assertSame([WooOrderStore::TEST_MODE_NOTE], $this->notesLike('Suawave test-mode order'));
        $this->assertStringContainsString('No real funds', WooOrderStore::TEST_MODE_NOTE);
        $this->assertSame('yes', FakeWoo::order(self::ORDER)->meta[WooOrderStore::TEST_MODE]);
        $this->assertArrayNotHasKey('test_mode', FakeWoo::order(self::ORDER)->meta[WooOrderStore::PREVIOUS_ATTEMPTS][0]);
    }

    public function testRenewalWritesHappenInsideTheOrderLock(): void
    {
        $this->payments()->closeIfExpired((string) self::ORDER, self::DEADLINE + 10);
        $this->db->log = [];
        $this->payments()->open(FakeWoo::order(self::ORDER), $this->client(), 'trc20/usdt', 'TPayout', '100.00');
        $lock = array_search('SELECT option_value FROM wp_options WHERE option_name = %s FOR UPDATE', $this->db->log, true);
        $save = array_search('order:save', $this->db->log, true);
        $commit = array_search('COMMIT', $this->db->log, true);
        $this->assertNotFalse($lock);
        $this->assertGreaterThan($lock, $save);
        $this->assertGreaterThan(max(array_keys($this->db->log, 'order:save', true)), $commit);
    }

    public function testSupersededAttemptCallbackAfterTheNewAttemptPaidAddsOneNoteAndKeepsTheStatus(): void
    {
        $this->renew();
        $newNonce = FakeWoo::order(self::ORDER)->meta['_suawave_nonce'];
        $this->assertSame(200, $this->confirmed($newNonce, self::NEW_ADDRESS, '20000000-0000-0000-0000-000000000001')->status);
        $this->assertSame('processing', FakeWoo::order(self::ORDER)->status);
        $this->assertSame(['tx-20000000-0000-0000-0000-000000000001'], FakeWoo::order(self::ORDER)->completedWith);

        $this->assertSame(200, $this->confirmed(self::OLD_NONCE, self::OLD_ADDRESS, '20000000-0000-0000-0000-000000000002')->status);
        $this->assertSame(200, $this->confirmed(self::OLD_NONCE, self::OLD_ADDRESS, '20000000-0000-0000-0000-000000000002')->status);
        $order = FakeWoo::order(self::ORDER);
        $this->assertSame('processing', $order->status);
        $this->assertCount(1, $order->completedWith);
        $this->assertCount(1, $this->notesLike('payment received on a previous attempt, reconcile'));
        $this->assertSame('100.000000', $order->meta['_suawave_received']);
        $this->assertSame($newNonce, $order->meta[WooOrderStore::PAID_NONCE]);
        $this->assertSame(self::NEW_ADDRESS, $order->meta[WooOrderStore::PAID_ADDRESS]);

        $this->assertSame(200, $this->confirmed($newNonce, self::NEW_ADDRESS, '20000000-0000-0000-0000-000000000003')->status);
        $order = FakeWoo::order(self::ORDER);
        $this->assertSame('processing', $order->status);
        $this->assertCount(1, $order->completedWith);
        $this->assertCount(2, $this->notesLike('payment received on a previous attempt, reconcile'));
        $this->assertSame($newNonce, $order->meta[WooOrderStore::PAID_NONCE]);
    }

    public function testSupersededAttemptCallbackOnAnUnpaidOrderPaysItAndRecordsThePayingAttempt(): void
    {
        $this->renew();
        $newNonce = FakeWoo::order(self::ORDER)->meta['_suawave_nonce'];
        $this->assertSame(200, $this->pending(self::OLD_NONCE, self::OLD_ADDRESS, '30000000-0000-0000-0000-000000000002')->status);
        $this->assertCount(1, $this->notesLike('Deposit detected'));
        $this->assertSame(200, $this->confirmed(self::OLD_NONCE, self::OLD_ADDRESS, '30000000-0000-0000-0000-000000000001')->status);
        $order = FakeWoo::order(self::ORDER);
        $this->assertSame('processing', $order->status);
        $this->assertCount(1, $order->completedWith);
        $this->assertSame(self::OLD_NONCE, $order->meta[WooOrderStore::PAID_NONCE]);
        $this->assertSame(self::OLD_ADDRESS, $order->meta[WooOrderStore::PAID_ADDRESS]);
        $this->assertSame($newNonce, $order->meta['_suawave_nonce']);
        $this->assertSame([], $this->notesLike('reconcile'));

        $this->assertSame(200, $this->confirmed($newNonce, self::NEW_ADDRESS, '30000000-0000-0000-0000-000000000003')->status);
        $order = FakeWoo::order(self::ORDER);
        $this->assertSame('processing', $order->status);
        $this->assertCount(1, $order->completedWith);
        $this->assertCount(1, $this->notesLike('payment received on a previous attempt, reconcile'));
        $this->assertSame(self::OLD_NONCE, $order->meta[WooOrderStore::PAID_NONCE]);
    }

    public function testOldNonceCannotCreditTheReplacementAddress(): void
    {
        $this->renew();
        $this->assertSame(400, $this->confirmed(self::OLD_NONCE, self::NEW_ADDRESS, '40000000-0000-0000-0000-000000000001')->status);
        $this->assertSame('on-hold', FakeWoo::order(self::ORDER)->status);
        $this->assertSame([], $this->notesLike('reconcile'));
    }

    public function testOldCallbackPayingDuringTheCreateRequestStopsTheRenewal(): void
    {
        $this->duringCreate = function (): void {
            $this->assertSame(200, $this->confirmed(self::OLD_NONCE, self::OLD_ADDRESS, '50000000-0000-0000-0000-000000000001')->status);
        };
        $this->assertSame(WooPayments::ALREADY_PAID, $this->payments()->open(FakeWoo::order(self::ORDER), $this->client(), 'trc20/usdt', 'TPayout', '100.00'));
        $order = FakeWoo::order(self::ORDER);
        $this->assertSame('processing', $order->status);
        $this->assertSame(self::OLD_NONCE, $order->meta['_suawave_nonce']);
        $this->assertSame(self::OLD_ADDRESS, $order->meta['_suawave_address']);
        $this->assertArrayNotHasKey(WooOrderStore::PREVIOUS_ATTEMPTS, $order->meta);
        $this->assertSame([], FakeWoo::$scheduled);
        $this->assertCount(1, $order->completedWith);
        $this->assertSame(self::OLD_NONCE, $order->meta[WooOrderStore::PAID_NONCE]);
    }

    public function testRenewalThatTakesTheLockBeforeAnOldCallbackStillLetsTheSupersededAttemptPayOnce(): void
    {
        $this->payments()->closeIfExpired((string) self::ORDER, self::DEADLINE + 10);
        $inner = new WpOrderLock($this->db);
        $renewFirst = new class ($inner, fn (): string => $this->payments()->open(FakeWoo::order(self::ORDER), $this->client(), 'trc20/usdt', 'TPayout', '100.00')) implements OrderLock {
            private ?\Closure $before;

            public function __construct(private OrderLock $inner, \Closure $before)
            {
                $this->before = $before;
            }

            public function transactional(string $key, callable $work): mixed
            {
                if ($this->before !== null) {
                    $before = $this->before;
                    $this->before = null;
                    $before();
                }
                return $this->inner->transactional($key, $work);
            }
        };
        $processor = new CallbackProcessor($this->store, new WpLedger($this->db), $renewFirst);
        $result = $processor->process(['order' => (string) self::ORDER, 'nonce' => self::OLD_NONCE, 'src' => 'woo'], [
            'uuid' => '80000000-0000-0000-0000-000000000001', 'address_in' => self::OLD_ADDRESS, 'coin' => 'trc20_usdt', 'pending' => '0',
            'txid_in' => 'tx-race', 'txid_out' => 'out', 'value_coin' => '100.000000',
        ]);
        $this->assertSame(200, $result->status);
        $order = FakeWoo::order(self::ORDER);
        $this->assertSame(self::NEW_ADDRESS, $order->meta['_suawave_address']);
        $this->assertSame('processing', $order->status);
        $this->assertCount(1, $order->completedWith);
        $this->assertSame(self::OLD_NONCE, $order->meta[WooOrderStore::PAID_NONCE]);
        $this->assertSame([], $this->notesLike('reconcile'));
        $this->assertSame(WooPayments::ALREADY_PAID, $this->payments()->open(FakeWoo::order(self::ORDER), $this->client(), 'trc20/usdt', 'TPayout', '100.00'));
        $this->assertSame('processing', FakeWoo::order(self::ORDER)->status);
    }

    public function testTwoRequestsThatCachedAnUnnotedOrderAddOnlyOneExpiryNote(): void
    {
        FakeWoo::inRequest('a', fn () => wc_get_order(self::ORDER));
        FakeWoo::inRequest('b', fn () => wc_get_order(self::ORDER));
        $this->assertTrue(FakeWoo::inRequest('a', fn (): bool => $this->payments()->closeIfExpired((string) self::ORDER, self::DEADLINE + 5)));
        $this->assertSame('on-hold', FakeWoo::inRequest('b', fn (): string => wc_get_order(self::ORDER)->status));
        $this->assertFalse(FakeWoo::inRequest('b', fn (): bool => $this->payments()->closeIfExpired((string) self::ORDER, self::DEADLINE + 6)));
        $this->assertCount(1, $this->notesLike('payment window closed'));
        $this->assertSame('pending', FakeWoo::order(self::ORDER)->status);
    }

    public function testStaleMetaCacheWithoutAnOrdersDataEntryIsClearedToo(): void
    {
        FakeWoo::inRequest('a', fn () => wc_get_order(self::ORDER));
        FakeWoo::inRequest('b', fn () => wc_get_order(self::ORDER));
        FakeWoo::inRequest('b', fn (): bool => FakeWoo::forgetOrdersData(self::ORDER));
        $this->assertTrue(FakeWoo::inRequest('a', fn (): bool => $this->payments()->closeIfExpired((string) self::ORDER, self::DEADLINE + 5)));
        $this->assertFalse(FakeWoo::inRequest('b', fn (): bool => $this->payments()->closeIfExpired((string) self::ORDER, self::DEADLINE + 6)));
        $this->assertCount(1, $this->notesLike('payment window closed'));
    }

    public function testCallbackOnAStaleSnapshotValidatesAgainstTheRenewedAttemptAfterTheForcedRefresh(): void
    {
        FakeWoo::inRequest('callback', fn () => wc_get_order(self::ORDER));
        FakeWoo::inRequest('customer', fn (): string => $this->renew());
        $newNonce = FakeWoo::order(self::ORDER)->meta['_suawave_nonce'];
        $this->assertSame(self::OLD_NONCE, FakeWoo::inRequest('callback', fn (): string => wc_get_order(self::ORDER)->get_meta('_suawave_nonce')));

        $result = FakeWoo::inRequest('callback', fn (): CallbackResult => $this->confirmed($newNonce, self::NEW_ADDRESS, '90000000-0000-0000-0000-000000000001'));
        $this->assertSame(200, $result->status);
        $order = FakeWoo::order(self::ORDER);
        $this->assertSame('processing', $order->status);
        $this->assertSame($newNonce, $order->meta[WooOrderStore::PAID_NONCE]);
        $this->assertCount(1, $this->notesLike('(current attempt'));
    }

    public function testStaleSnapshotDoesNotTreatTheSupersededAttemptAsCurrent(): void
    {
        FakeWoo::inRequest('callback', fn () => wc_get_order(self::ORDER));
        FakeWoo::inRequest('customer', fn (): string => $this->renew());
        $result = FakeWoo::inRequest('callback', fn (): CallbackResult => $this->confirmed(self::OLD_NONCE, self::OLD_ADDRESS, '90000000-0000-0000-0000-000000000002'));
        $this->assertSame(200, $result->status);
        $order = FakeWoo::order(self::ORDER);
        $this->assertSame(self::NEW_ADDRESS, $order->meta['_suawave_address']);
        $this->assertSame(self::OLD_NONCE, $order->meta[WooOrderStore::PAID_NONCE]);
        $this->assertCount(1, $this->notesLike('(superseded attempt'));
    }

    public function testCallbackForAnAttemptCommittedWhileItWaitsForTheLockIsApplied(): void
    {
        $knownNonce = 'cccccccccccccccccccccccccccccccc';
        $inner = new WpOrderLock($this->db);
        $attempt = ['nonce' => $knownNonce, 'address' => self::NEW_ADDRESS, 'coin' => 'trc20_usdt', 'ticker' => 'trc20/usdt', 'amount' => '100.00', 'minimum' => '10.000000', 'expires_at' => '1900000000'];
        $renewal = fn () => FakeWoo::inRequest('customer', fn () => $inner->transactional('55', fn (\Suawave\Totals $totals): array => [$this->store->renew('55', $attempt, $totals), $totals]));
        $waiting = new class ($inner, $renewal) implements OrderLock {
            private ?\Closure $before;

            public function __construct(private OrderLock $inner, \Closure $before)
            {
                $this->before = $before;
            }

            public function transactional(string $key, callable $work): mixed
            {
                if ($this->before !== null) {
                    $before = $this->before;
                    $this->before = null;
                    $before();
                }
                return $this->inner->transactional($key, $work);
            }
        };
        $processor = new CallbackProcessor($this->store, new WpLedger($this->db), $waiting);
        $result = FakeWoo::inRequest('callback', fn (): CallbackResult => $processor->process(['order' => '55', 'nonce' => $knownNonce, 'src' => 'woo'], [
            'uuid' => 'a0000000-0000-0000-0000-000000000001', 'address_in' => self::NEW_ADDRESS, 'coin' => 'trc20_usdt', 'pending' => '0',
            'txid_in' => 'tx-wait', 'txid_out' => 'out', 'value_coin' => '100.000000',
        ]));
        $this->assertSame(200, $result->status);
        $order = FakeWoo::order(self::ORDER);
        $this->assertSame('processing', $order->status);
        $this->assertSame($knownNonce, $order->meta[WooOrderStore::PAID_NONCE]);
    }

    public function testCallbackReadsTheOrderOnlyAfterTakingTheLock(): void
    {
        $this->db->log = [];
        FakeWoo::inRequest('callback', fn (): CallbackResult => $this->confirmed(self::OLD_NONCE, self::OLD_ADDRESS, 'a0000000-0000-0000-0000-000000000002'));
        $lock = array_search('SELECT option_value FROM wp_options WHERE option_name = %s FOR UPDATE', $this->db->log, true);
        $firstRead = array_search('order:read', $this->db->log, true);
        $this->assertNotFalse($lock);
        $this->assertNotFalse($firstRead);
        $this->assertGreaterThan($lock, $firstRead);
    }

    public function testPaidOrderIsNeverRenewedOrReturnedToOnHold(): void
    {
        $this->confirmed(self::OLD_NONCE, self::OLD_ADDRESS, '60000000-0000-0000-0000-000000000001');
        $this->assertSame(WooPayments::ALREADY_PAID, $this->payments()->open(FakeWoo::order(self::ORDER), $this->client(), 'trc20/usdt', 'TPayout', '100.00'));
        $this->assertSame([], $this->urls);
        $this->assertSame('processing', FakeWoo::order(self::ORDER)->status);
    }

    public function testEachAttemptGetsItsOwnSingleExpiryNote(): void
    {
        $this->renew();
        $this->payments()->closeIfExpired((string) self::ORDER, self::DEADLINE + 20);
        $second = (int) strtotime('2027-01-20T08:00:00Z');
        $this->assertTrue($this->payments()->closeIfExpired((string) self::ORDER, $second));
        $this->assertFalse($this->payments()->closeIfExpired((string) self::ORDER, $second + 5));
        $this->assertCount(2, $this->notesLike('payment window closed'));
        $this->assertSame('pending', FakeWoo::order(self::ORDER)->status);
    }

    public function testOpenWindowRendersAddressQrAndDeadline(): void
    {
        $html = $this->payments()->html(FakeWoo::order(self::ORDER), true, self::DEADLINE - 60, new \DateTimeZone('UTC'));
        $this->assertStringContainsString(self::OLD_ADDRESS, $html);
        $this->assertStringContainsString('data:image/png;base64,OLD', $html);
        $this->assertStringContainsString('Pay before:', $html);
        $text = $this->payments()->text(FakeWoo::order(self::ORDER), self::DEADLINE - 60, new \DateTimeZone('UTC'));
        $this->assertStringContainsString(self::OLD_ADDRESS, $text);
        $this->assertStringContainsString('Pay before:', $text);
    }

    public function testExpiredUnpaidOrderRendersTheClosedWindowWithoutAddressOrQr(): void
    {
        $now = self::DEADLINE + 30;
        $html = $this->payments()->html(FakeWoo::order(self::ORDER), true, $now, new \DateTimeZone('UTC'));
        $text = $this->payments()->text(FakeWoo::order(self::ORDER), $now, new \DateTimeZone('UTC'));
        foreach ([$html, $text] as $output) {
            $this->assertStringNotContainsString(self::OLD_ADDRESS, $output);
            $this->assertStringNotContainsString('data:image', $output);
            $this->assertStringContainsString('payment window closed', $output);
            $this->assertStringContainsString('order 55', $output);
        }
        $this->assertStringNotContainsString('<img', $html);
        $this->assertSame(0, $this->qrCalls);
        $this->assertSame('pending', FakeWoo::order(self::ORDER)->status);
        $this->assertCount(1, $this->notesLike('payment window closed'));
    }

    public function testExpiredPaidOrderRendersPaidWithoutAddressOrQr(): void
    {
        $this->confirmed(self::OLD_NONCE, self::OLD_ADDRESS, '70000000-0000-0000-0000-000000000001');
        $now = self::DEADLINE + 30;
        $html = $this->payments()->html(FakeWoo::order(self::ORDER), true, $now, new \DateTimeZone('UTC'));
        $text = $this->payments()->text(FakeWoo::order(self::ORDER), $now, new \DateTimeZone('UTC'));
        foreach ([$html, $text] as $output) {
            $this->assertStringContainsString('Payment received', $output);
            $this->assertStringNotContainsString(self::OLD_ADDRESS, $output);
            $this->assertStringNotContainsString('data:image', $output);
        }
        $this->assertSame(0, $this->qrCalls);
    }

    public function testRenewedOrderRendersTheNewAddressAndAFreshQr(): void
    {
        $this->renew();
        $html = $this->payments()->html(FakeWoo::order(self::ORDER), true, self::DEADLINE + 60, new \DateTimeZone('UTC'));
        $this->assertStringContainsString(self::NEW_ADDRESS, $html);
        $this->assertStringNotContainsString(self::OLD_ADDRESS, $html);
        $this->assertStringContainsString('QR' . self::NEW_ADDRESS, $html);
        $this->assertSame(1, $this->qrCalls);
    }

    public function testOrderMetaKeysAreProtected(): void
    {
        $this->renew();
        foreach (array_keys(FakeWoo::order(self::ORDER)->meta) as $key) {
            $this->assertStringStartsWith('_', $key);
        }
    }
}
