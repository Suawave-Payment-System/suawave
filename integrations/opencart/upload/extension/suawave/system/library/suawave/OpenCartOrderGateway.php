<?php

declare(strict_types=1);

namespace Suawave;

final class OpenCartOrderGateway implements OrderGateway
{
    public const DEFAULT_PLACES = 2;

    public function __construct(
        private readonly object $orderModel,
        private readonly int $paidStatusId,
        private readonly object $db,
        private readonly string $prefix
    ) {
    }

    public static function orderQuery(string $prefix, int $orderId): string
    {
        return 'SELECT CAST(o.`total` AS CHAR) AS `total`, CAST(o.`currency_value` AS CHAR) AS `currency_value`, '
            . 'o.`currency_code`, o.`order_status_id`, c.`decimal_place` FROM `' . $prefix . 'order` o '
            . 'LEFT JOIN `' . $prefix . 'currency` c ON c.`code` = o.`currency_code` WHERE o.`order_id` = ' . $orderId;
    }

    public static function places(mixed $decimalPlace): int
    {
        $raw = trim((string) $decimalPlace);
        return ctype_digit($raw) && (int) $raw <= 8 ? (int) $raw : self::DEFAULT_PLACES;
    }

    public static function quoteFor(array $row): Quote
    {
        return new Quote(
            Decimal::fromOrderTotal((string) $row['total'], (string) $row['currency_value'], self::places($row['decimal_place'] ?? null)),
            (string) $row['currency_code']
        );
    }

    public function markPaid(int $orderId, string $comment): void
    {
        $this->orderModel->addHistory($orderId, $this->paidStatusId, $comment, true);
    }

    public function addNote(int $orderId, string $comment): void
    {
        $this->addHistoryKeepingStatus($orderId, $comment, false);
    }

    public function addCustomerNote(int $orderId, string $comment): void
    {
        $this->addHistoryKeepingStatus($orderId, $comment, true);
    }

    private function addHistoryKeepingStatus(int $orderId, string $comment, bool $notify): void
    {
        $row = $this->readOrder($orderId);
        $this->orderModel->addHistory($orderId, $row === null ? 0 : (int) $row['order_status_id'], $comment, $notify);
    }

    public function currentPayable(int $orderId): ?Quote
    {
        $row = $this->readOrder($orderId);
        if ($row === null) {
            return null;
        }
        try {
            return self::quoteFor($row);
        } catch (GatewayException | \InvalidArgumentException) {
            return null;
        }
    }

    private function readOrder(int $orderId): ?array
    {
        $result = $this->db->query(self::orderQuery($this->prefix, $orderId));
        return $result->num_rows > 0 ? $result->row : null;
    }
}
