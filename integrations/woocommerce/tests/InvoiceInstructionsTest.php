<?php

declare(strict_types=1);

namespace Suawave\Tests;

use PHPUnit\Framework\TestCase;
use Suawave\CallbackProcessor;
use Suawave\Invoices;
use Suawave\Networks;
use Suawave\PaymentStatus;
use Suawave\Tests\Support\FakeDb;
use Suawave\WpInvoiceStore;
use Suawave\WpLedger;
use Suawave\WpOrderLock;

final class InvoiceInstructionsTest extends TestCase
{
    public function testClosedInvoiceChangesItsRevisionAndStopsPolling(): void
    {
        $reference = 'invoice-closed';
        $deadline = time() - 10;
        $invoice = [
            'nonce' => 'closed-invoice-secret', 'address_in' => '0xDeposit', 'coin' => 'erc20_usdc',
            'ticker' => 'erc20/usdc', 'amount' => '25.00', 'minimum' => '1', 'received' => '0',
            'paid' => false, 'expires_at' => (string) $deadline,
        ];

        WpInvoiceStore::create($reference, $invoice);
        self::assertNotSame(Invoices::revision($invoice, $deadline - 1), Invoices::revision($invoice, $deadline));
        $closed = Invoices::instructions($reference);
        self::assertStringContainsString('Please contact the shop', $closed);
        self::assertStringNotContainsString('0xDeposit', $closed);
        self::assertStringNotContainsString('data-suawave-status=', $closed);
    }

    public function testConfirmingInvoiceKeepsPollingThroughGraceAndThenCloses(): void
    {
        $reference = 'invoice-lapsed';
        $deadline = time() - 10;
        $invoice = [
            'nonce' => 'lapsed-invoice-secret', 'address_in' => '0xDeposit', 'coin' => 'erc20_usdc',
            'ticker' => 'erc20/usdc', 'amount' => '25.00', 'minimum' => '1', 'received' => '0',
            'paid' => false, 'expires_at' => (string) $deadline, 'pending_deposits' => ['detected'],
        ];
        WpInvoiceStore::create($reference, $invoice);
        $html = Invoices::instructions($reference);
        self::assertStringContainsString('confirming on Ethereum', $html);
        self::assertStringContainsString('data-suawave-status=', $html);
        self::assertSame(Invoices::revision($invoice, $deadline - 1), Invoices::revision($invoice, $deadline));
        self::assertNotSame(Invoices::revision($invoice, $deadline + 86399), Invoices::revision($invoice, $deadline + 86400));

        $invoice['expires_at'] = (string) ($deadline - 86400);
        update_option('suawave_invoice_' . $reference, $invoice, false);
        $html = Invoices::instructions($reference);
        self::assertStringContainsString('Please contact the shop', $html);
        self::assertStringNotContainsString('data-suawave-status=', $html);
    }

    public function testPaymentStatusSanitizesQueryStringsAndRejectsArrayParameters(): void
    {
        $reference = 'Case-Sensitive-Invoice';
        $secret = 'invoice-secret';
        $invoice = [
            'nonce' => $secret, 'address_in' => '0xDeposit', 'ticker' => 'erc20/usdc',
            'amount' => '25.00', 'received' => '0', 'paid' => false,
        ];
        WpInvoiceStore::create($reference, $invoice);
        $token = hash_hmac('sha256', 'wp:' . $reference . ':' . $secret, wp_salt('auth'));
        $query = $_GET;
        try {
            $_GET = ['source' => ' WP!', 'reference' => '<b>' . $reference . '</b>', 'token' => ' ' . $token . ' '];
            PaymentStatus::respond();
            self::assertSame([['revision' => Invoices::revision($invoice, time())], 200], $GLOBALS['suawave_test_json']);

            $_GET['token'] = [$token];
            PaymentStatus::respond();
            self::assertSame([['revision' => null], 404], $GLOBALS['suawave_test_json']);
        } finally {
            $_GET = $query;
        }
    }

    public function testCheckoutNetworkHintUsesTheExistingEnglishLabel(): void
    {
        self::assertSame('USDC (15–20 minutes, often higher network fees)', Networks::checkoutLabel('erc20/usdc', 'USDC'));
    }

    public function testPendingInvoiceRendersConfirmingAndTheFinalCallbackCountsOnce(): void
    {
        $reference = 'invoice-confirming';
        $nonce = 'invoice-specific-secret';
        $address = '0xDeposit';
        $GLOBALS['suawave_test_options']['suawave_invoice_' . $reference] = [
            'nonce' => $nonce,
            'address_in' => $address,
            'coin' => 'erc20_usdc',
            'ticker' => 'erc20/usdc',
            'amount' => '25.00',
            'minimum' => '1',
            'received' => '0',
            'paid' => false,
        ];
        $GLOBALS['suawave_test_actions'] = [];
        $db = new FakeDb();
        $processor = new CallbackProcessor(new WpInvoiceStore(), new WpLedger($db), new WpOrderLock($db));
        $query = ['order' => $reference, 'nonce' => $nonce, 'src' => 'wp'];
        $fields = ['address_in' => $address, 'coin' => 'erc20_usdc', 'txid_in' => 'same-tx', 'value_coin' => '25.00'];
        $pending = $fields + ['pending' => '1', 'uuid' => 'f0000000-0000-0000-0000-000000000001'];
        $confirmed = $fields + ['pending' => '0', 'uuid' => 'f0000000-0000-0000-0000-000000000002'];

        self::assertSame(200, $processor->process($query, $pending)->status);
        self::assertSame(200, $processor->process($query, $pending)->status);
        self::assertSame('0', WpInvoiceStore::read($reference)['received']);
        self::assertFalse(Invoices::isPaid($reference));
        $html = Invoices::instructions($reference);
        self::assertStringContainsString('confirming on Ethereum, usually 15–20 minutes', $html);
        self::assertStringNotContainsString($address, $html);
        self::assertStringNotContainsString('Send exactly', $html);
        self::assertStringNotContainsString($nonce, $html);
        self::assertStringContainsString('data-suawave-status=', $html);
        preg_match('/token=([a-f0-9]+)/', $html, $token);
        $before = PaymentStatus::lookup('wp', $reference, $token[1]);
        self::assertNotNull($before);
        self::assertNull(PaymentStatus::lookup('wp', $reference, 'wrong-token'));

        self::assertSame(200, $processor->process($query, $confirmed)->status);
        self::assertSame(200, $processor->process($query, $confirmed)->status);
        self::assertTrue(Invoices::isPaid($reference));
        self::assertSame('25.00', WpInvoiceStore::read($reference)['received']);
        self::assertNotSame($before, PaymentStatus::lookup('wp', $reference, $token[1]));
        $paid = Invoices::instructions($reference);
        self::assertStringContainsString('Payment received. Thank you.', $paid);
        self::assertStringNotContainsString('data-suawave-status=', $paid);
        self::assertSame(['suawave_invoice_detected', 'suawave_invoice_paid'], array_column($GLOBALS['suawave_test_actions'], 0));
    }
}
