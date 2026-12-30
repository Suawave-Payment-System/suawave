<?php

declare(strict_types=1);

namespace Suawave;

use DateTimeZone;

final class PaymentPage
{
    public function __construct(
        private readonly array $texts,
        private readonly DateTimeZone $zone
    ) {
    }

    public function deadline(?int $expiresAt): string
    {
        return $expiresAt === null ? '' : PaymentWindow::format($expiresAt, $this->zone);
    }

    public function historyComment(PaymentRecord $record): string
    {
        $deadline = $this->deadline($record->expiresAt);
        return $deadline === '' ? '' : sprintf($this->text('text_pay_before'), $deadline);
    }

    public function closedText(PaymentRecord $record): string
    {
        return sprintf($this->text('text_closed'), (string) $record->orderId, $this->deadline($record->expiresAt));
    }

    public function confirmPayload(PaymentRecord $record, int $now): array
    {
        $state = $this->state($record, $now);
        if ($state['status'] !== 'waiting') {
            return $state;
        }
        $partial = Decimal::isPositive($record->received);
        $covered = $partial && Decimal::compare($record->received, $record->amount) >= 0;
        if ($covered) {
            return $state + ['covered' => true, 'instruction' => $this->text('text_covered')];
        }
        $amount = $record->amount;
        $instruction = $this->text('text_instruction');
        if ($partial) {
            $amount = Decimal::subtract($amount, $record->received);
            $belowMinimum = Decimal::compare($amount, $record->minimum) < 0;
            if ($belowMinimum) {
                $amount = $record->minimum;
            }
            $instruction = $belowMinimum ? sprintf(
                $this->text('text_below_minimum'),
                Decimal::display(Decimal::subtract($record->amount, $record->received), Decimal::displayPlaces($record->ticker)) . ' ' . strtoupper($record->ticker),
                Decimal::display($record->minimum, Decimal::displayPlaces($record->ticker)) . ' ' . strtoupper($record->ticker)
            ) : $this->text('text_remaining');
        }
        return $state + [
            'covered' => false,
            'instruction' => $instruction,
            'deadline' => $this->deadline($record->expiresAt),
            'amount' => Decimal::display($amount, Decimal::displayPlaces($record->ticker)),
            'address' => $record->addressIn,
            'asset' => Networks::coinLabel($record->ticker),
            'qr_text' => $record->addressIn,
        ];
    }

    public function statusPayload(?PaymentRecord $record, int $now): array
    {
        return $record === null ? ['status' => 'unknown', 'window_closed' => false] : $this->confirmPayload($record, $now);
    }

    private function state(PaymentRecord $record, int $now): array
    {
        if ($record->status === PaymentRecord::PAID) {
            return ['status' => 'paid', 'window_closed' => false];
        }
        $closed = $record->isClosed($now);
        if ($record->isConfirming($now)) {
            $network = Networks::forTicker($record->ticker) ?? 'other';
            return [
                'status' => 'detected',
                'window_closed' => $closed,
                'message' => sprintf($this->text('text_detected'), Networks::name($record->ticker), $this->text('text_eta_' . $network)),
            ];
        }
        if ($closed || $record->status === PaymentRecord::SUPERSEDED) {
            return ['status' => 'closed', 'window_closed' => true, 'order_id' => $record->orderId, 'closed_text' => $this->closedText($record)];
        }
        return ['status' => 'waiting', 'window_closed' => false];
    }

    private function text(string $key): string
    {
        return (string) ($this->texts[$key] ?? $key);
    }
}
