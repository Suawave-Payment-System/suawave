<?php

declare(strict_types=1);

namespace Suawave\Tests;

use PHPUnit\Framework\TestCase;
use Suawave\AdminOrderView;
use Suawave\PaymentRecord;

final class AdminOrderViewTest extends TestCase
{
    public function testWaitingOrderShowsCoinAmountAddressAndDeadline(): void
    {
        $record = new PaymentRecord(7, 55, 'n', 'bep20/usdc', '0xdeposit', '0xpayout', '26.705711', '1.000000000000000000', '0', PaymentRecord::AWAITING, 2000, '25.00 EUR');

        $vars = AdminOrderView::variables($record, '2026-12-28 20:00 (UTC)', 1000);

        $this->assertSame('waiting', $vars['suawave_state']);
        $this->assertSame('USDC on BNB Smart Chain (BEP20)', $vars['suawave_coin']);
        $this->assertSame('26.705711 USDC', $vars['suawave_amount']);
        $this->assertSame('0.00 USDC', $vars['suawave_received']);
        $this->assertSame('25.00 EUR', $vars['suawave_quote']);
        $this->assertSame('0xdeposit', $vars['suawave_address']);
        $this->assertSame('2026-12-28 20:00 (UTC)', $vars['suawave_deadline']);
    }

    public function testStatesForDetectedPaidAndClosed(): void
    {
        $base = fn (string $status, ?int $expires, array $deposits = []): PaymentRecord => new PaymentRecord(7, 55, 'n', 'trc20/usdt', 'TA', 'TP', '12.00', '10', '2.00', $status, $expires, depositStates: $deposits);

        $this->assertSame('detected', AdminOrderView::variables($base(PaymentRecord::DETECTED, 2000, ['tx' => true]), '', 1000)['suawave_state']);
        $this->assertSame('waiting', AdminOrderView::variables($base(PaymentRecord::DETECTED, 2000), '', 1000)['suawave_state']);
        $this->assertSame('paid', AdminOrderView::variables($base(PaymentRecord::PAID, 500), '', 1000)['suawave_state']);
        $this->assertSame('closed', AdminOrderView::variables($base(PaymentRecord::AWAITING, 500), '', 1000)['suawave_state']);
        $this->assertSame('closed', AdminOrderView::variables($base(PaymentRecord::SUPERSEDED, 2000), '', 1000)['suawave_state']);
    }
}
