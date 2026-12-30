<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Suawave\AdminOrderBox;
use Suawave\Tests\Support\FakeDb;
use Suawave\Tests\Support\FakeWoo;
use Suawave\WooOrderStore;

final class AdminOrderBoxTest extends TestCase
{
    private const META = ['address' => 'TDepositAddress', 'amount' => '12.00', 'ticker' => 'trc20/usdt', 'minimum' => '10.000000', 'received' => '0', 'expires_at' => '1900000000'];

    public function testWaitingOrderShowsCoinAmountAddressAndDeadline(): void
    {
        $html = AdminOrderBox::html(self::META, false, true, 1899990000, new DateTimeZone('UTC'));
        self::assertStringContainsString('Waiting for payment', str_replace('<wbr>', '', $html));
        self::assertStringContainsString('USDT on TRON (TRC20)', str_replace('<wbr>', '', $html));
        self::assertStringContainsString('<strong>Amount to pay</strong><br>12.00 USDT</p>', $html);
        self::assertStringContainsString('<strong>Deposit address</strong><br>TDeposit<wbr>Address</p>', $html);
        self::assertStringContainsString('2030-03-17 17:46 (UTC)', str_replace('<wbr>', '', $html));
        self::assertStringContainsString('Test mode, no real funds', str_replace('<wbr>', '', $html));
        self::assertStringNotContainsString('Received so far', $html);
    }

    public function testPartlyPaidOrderShowsWhatIsStillDue(): void
    {
        $html = AdminOrderBox::html(['received' => '5.00'] + self::META, false, false, 1899990000, new DateTimeZone('UTC'));
        self::assertStringContainsString('10.00 USDT', str_replace('<wbr>', '', $html));
        self::assertStringContainsString('<strong>Received so far</strong><br>5.00 USDT</p>', $html);
        self::assertStringNotContainsString('Test mode', $html);
    }

    public function testPaidAndClosedOrders(): void
    {
        $paid = AdminOrderBox::html(['received' => '12.00'] + self::META, true, false, 1899990000, new DateTimeZone('UTC'));
        self::assertStringContainsString('<strong>Status</strong><br>Paid</p>', $paid);
        self::assertStringContainsString('Order amount', $paid);
        self::assertStringNotContainsString('Pay before', $paid);
        self::assertStringNotContainsString('Amount to pay', $paid);
        $closed = AdminOrderBox::html(self::META, false, false, 1900000000, new DateTimeZone('UTC'));
        self::assertStringContainsString('Payment window closed', str_replace('<wbr>', '', $closed));
    }

    public function testAdminOpeningALegacyOrderRecordsTheMissedConfirmationLapse(): void
    {
        $db = new FakeDb();
        FakeWoo::reset($db);
        $nonce = 'legacy-attempt';
        FakeWoo::seed(55, 'on-hold', [
            '_suawave_nonce' => $nonce,
            '_suawave_address' => self::META['address'],
            '_suawave_amount' => self::META['amount'],
            '_suawave_ticker' => self::META['ticker'],
            '_suawave_received' => '0',
            '_suawave_expires_at' => (string) (time() - 86401),
            WooOrderStore::DETECTED => $nonce,
            WooOrderStore::EXPIRY_NOTED => $nonce,
        ]);
        $previousDb = $GLOBALS['wpdb'] ?? null;
        $GLOBALS['wpdb'] = $db;
        ob_start();
        try {
            AdminOrderBox::render(FakeWoo::order(55));
            AdminOrderBox::render(FakeWoo::order(55));
            $html = (string) ob_get_contents();
        } finally {
            ob_end_clean();
            $GLOBALS['wpdb'] = $previousDb;
        }

        $order = FakeWoo::order(55);
        self::assertStringContainsString('Payment window closed', $html);
        self::assertSame('pending', $order->status);
        self::assertCount(1, array_filter($order->notes, static fn (string $note): bool => str_contains($note, 'transfer detected but never confirmed')));
    }

    public function testOrderWithoutAnAttemptSaysSo(): void
    {
        self::assertStringContainsString('No deposit address', AdminOrderBox::html([], false, false, 0, new DateTimeZone('UTC')));
    }
}
