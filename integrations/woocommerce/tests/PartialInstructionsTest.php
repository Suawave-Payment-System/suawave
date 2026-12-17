<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Suawave\InstructionsView;

final class PartialInstructionsTest extends TestCase
{
    public function testAllPaymentStatesInHtmlAndText(): void
    {
        foreach ([
            ['0', false, 1, 'Send exactly:', '25.000001', true],
            ['10', false, 1, 'Still to pay:', '15.000001', true],
            ['20', false, 1, '5.000001 USDT is still missing, but a transfer below 10.000001 USDT is not added to your order.', '10.000001', true],
            ['25.000000000000000001', false, 1, 'Do not send more funds.', '', false],
            ['30', false, 1, 'Do not send more funds.', '', false],
            ['10', true, 1, 'Payment received. Thank you.', '', false],
            ['10', false, 100, 'payment window closed', '', false],
        ] as [$received, $paid, $now, $message, $amount, $hasQr]) {
            $meta = ['address' => 'TA', 'ticker' => 'bep20/usdt', 'amount' => '25.000000000000000001', 'minimum' => '10.000000000000000001', 'received' => $received, 'expires_at' => '100'];
            $calls = 0;
            $html = InstructionsView::html($meta, $paid, $now, new DateTimeZone('UTC'), '42', function () use (&$calls): string {
                $calls++;
                return 'data:image/png;base64,AAAA';
            });
            $text = InstructionsView::text($meta, $paid, $now, new DateTimeZone('UTC'), '42');
            foreach ([$html, $text] as $output) {
                self::assertStringContainsString($message, $output);
                if ($amount !== '') {
                    self::assertStringContainsString($amount . ' USDT', $output);
                } else {
                    self::assertStringNotContainsString('Send exactly:', $output);
                    self::assertStringNotContainsString('Still to pay:', $output);
                }
            }
            self::assertSame($hasQr ? 1 : 0, $calls);
        }
    }
}
