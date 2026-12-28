<?php

declare(strict_types=1);

namespace Suawave;

final class AdminOrderView
{
    private function __construct()
    {
    }

    public static function variables(PaymentRecord $record, string $deadline, int $now): array
    {
        $paid = $record->status === PaymentRecord::PAID;
        $waiting = !$paid && $record->isOpen($now);
        $places = Decimal::displayPlaces($record->ticker);
        $symbol = Networks::symbol($record->ticker);
        return [
            'suawave_state' => $paid ? 'paid' : ($waiting ? ($record->status === PaymentRecord::DETECTED ? 'detected' : 'waiting') : 'closed'),
            'suawave_coin' => Networks::coinLabel($record->ticker),
            'suawave_amount' => Decimal::display(Decimal::add($record->amount, '0.00'), $places) . ' ' . $symbol,
            'suawave_received' => Decimal::display(Decimal::add($record->received, '0.00'), $places) . ' ' . $symbol,
            'suawave_quote' => $record->quote,
            'suawave_address' => $record->addressIn,
            'suawave_payout' => $record->payoutAddress,
            'suawave_deadline' => $deadline,
        ];
    }
}
