<?php

declare(strict_types=1);

namespace Suawave;

final class InstructionsView
{
    private function __construct()
    {
    }

    public static function variables(
        PaymentRecord $record,
        int $orderId,
        string $orderReference,
        string $deadline,
        int $now,
        callable $qr,
        string $retryUrl,
        string $retryKey
    ): array {
        $paid = $record->status === PaymentRecord::PAID;
        $detected = $record->isConfirming($now);
        $closed = !$paid && !$detected && !$record->isOpen($now);
        $shown = !$paid && !$detected && !$closed;
        $amount = Decimal::display($record->amount, Decimal::displayPlaces($record->ticker));
        $partial = Decimal::isPositive($record->received);
        $covered = $partial && Decimal::compare($record->received, $record->amount) >= 0;
        $belowMinimum = false;
        if ($partial && !$covered) {
            $remaining = Decimal::subtract($record->amount, $record->received);
            $belowMinimum = Decimal::compare($remaining, $record->minimum) < 0;
            $amount = Decimal::display($belowMinimum ? $record->minimum : $remaining, Decimal::displayPlaces($record->ticker));
        }
        return [
            'suawave_remaining' => $partial && !$covered ? Decimal::display(
                Decimal::subtract($record->amount, $record->received), Decimal::displayPlaces($record->ticker)
            ) . ' ' . strtoupper($record->ticker) : '',
            'suawave_minimum_label' => $amount . ' ' . strtoupper($record->ticker),
            'suawave_partial' => $partial,
            'suawave_covered' => $covered,
            'suawave_below_minimum' => $belowMinimum,
            'suawave_amount' => $amount,
            'suawave_received' => Decimal::plain($record->received),
            'suawave_ticker' => strtoupper($record->ticker),
            'suawave_coin' => Networks::coinLabel($record->ticker),
            'suawave_address' => $shown ? $record->addressIn : '',
            'suawave_minimum' => Decimal::display($record->minimum, Decimal::displayPlaces($record->ticker)),
            'suawave_paid' => $paid,
            'suawave_detected' => $detected,
            'suawave_network' => Networks::name($record->ticker),
            'suawave_eta' => '',
            'suawave_poll_url' => '',
            'suawave_revision' => $record->revision($now),
            'suawave_closed' => $closed,
            'suawave_deadline' => $deadline,
            'suawave_order_id' => (string) $orderId,
            'suawave_order_reference' => $orderReference,
            'suawave_qr' => $shown && !$covered ? (string) $qr($record, $amount) : '',
            'suawave_retry_url' => $closed ? $retryUrl : '',
            'suawave_retry_key' => $closed ? $retryKey : '',
        ];
    }
}
