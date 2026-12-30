<?php

declare(strict_types=1);

namespace Suawave;

if (!defined('ABSPATH')) {
    exit;
}

final class InstructionsView
{
    public static function html(array $meta, bool $paid, int $now, \DateTimeZone $zone, string $orderNumber, ?callable $qr, bool $forEmail = false): string
    {
        $address = (string) ($meta['address'] ?? '');
        $amount = (string) ($meta['amount'] ?? '');
        if ($address === '' || $amount === '') {
            return '';
        }
        $ticker = (string) ($meta['ticker'] ?? '');
        $symbol = strtoupper(substr($ticker, (int) strpos($ticker, '/') + 1));
        $amount = self::shownAmount($meta);
        $minimum = self::rounded((string) ($meta['minimum'] ?? ''), $ticker);
        $received = (string) ($meta['received'] ?? '');
        $expiresAt = PaymentWindow::fromMeta($meta['expires_at'] ?? null);
        $html = '<section class="suawave-payment-instructions"><h2>' . esc_html(__('Suawave payment', 'suawave-payments')) . '</h2>';
        if ($paid) {
            return $html . '<p>' . esc_html(__('Payment received. Thank you.', 'suawave-payments')) . '</p></section>';
        }
        if (self::isConfirming($meta, $now)) {
            return $html . '<p role="status">' . esc_html(Networks::confirmingMessage($meta['confirming_ticker'])) . '</p></section>';
        }
        if (PaymentWindow::isClosed($expiresAt, $now)) {
            return $html . '<p>' . esc_html(sprintf(
                /* translators: 1: Payment window closing date and time, 2: Order number. */
                __('The payment window closed on %1$s. Do not send funds to this address. Please contact the shop and quote order %2$s.', 'suawave-payments'),
                PaymentWindow::format((int) $expiresAt, $zone),
                $orderNumber
            )) . '</p></section>';
        }
        $instruction = self::instruction($meta);
        if ($amount === '') {
            return $html . '<p>' . esc_html($instruction) . '</p><p>' . esc_html(__('Received so far:', 'suawave-payments')) . ' ' . esc_html(self::exact($received) . ' ' . $symbol) . '</p></section>';
        }
        $html .= '<ul>';
        $html .= '<li>' . esc_html($instruction) . ' <strong>' . esc_html($amount . ' ' . $symbol) . '</strong></li>';
        $html .= '<li>' . esc_html(__('To address:', 'suawave-payments')) . ' <strong style="word-break:break-all">' . esc_html($address) . '</strong></li>';
        $html .= '<li>' . esc_html(__('Network:', 'suawave-payments')) . ' ' . esc_html(Networks::coinLabel($ticker)) . '</li>';
        $html .= '<li>' . esc_html(__('Minimum deposit:', 'suawave-payments')) . ' ' . esc_html($minimum . ' ' . $symbol) . '</li>';
        if ($expiresAt !== null) {
            $html .= '<li>' . esc_html(__('Pay before:', 'suawave-payments')) . ' <strong>' . esc_html(PaymentWindow::format($expiresAt, $zone)) . '</strong></li>';
        }
        if ($received !== '' && $received !== '0') {
            $html .= '<li>' . esc_html(__('Received so far:', 'suawave-payments')) . ' ' . esc_html(self::exact($received) . ' ' . $symbol) . '</li>';
        }
        $html .= '</ul>';
        $image = $qr === null ? null : $qr();
        if ($image !== null) {
            $html .= '<p><img alt="' . esc_attr(__('Payment QR code', 'suawave-payments')) . '" width="256" height="256" src="' . esc_attr($image) . '"></p>';
        }
        if ($forEmail) {
            return $html . '</section>';
        }
        return $html . '<p>' . esc_html(__('The order is marked paid once the gateway confirms your deposit.', 'suawave-payments')) . '</p></section>';
    }

    public static function text(array $meta, bool $paid, int $now, \DateTimeZone $zone, string $orderNumber): string
    {
        $address = (string) ($meta['address'] ?? '');
        $amount = (string) ($meta['amount'] ?? '');
        if ($address === '' || $amount === '') {
            return '';
        }
        $ticker = (string) ($meta['ticker'] ?? '');
        $symbol = strtoupper(substr($ticker, (int) strpos($ticker, '/') + 1));
        $amount = self::shownAmount($meta);
        $expiresAt = PaymentWindow::fromMeta($meta['expires_at'] ?? null);
        $lines = [strtoupper(__('Suawave payment', 'suawave-payments'))];
        if ($paid) {
            $lines[] = __('Payment received. Thank you.', 'suawave-payments');
        } elseif (self::isConfirming($meta, $now)) {
            $lines[] = Networks::confirmingMessage($meta['confirming_ticker']);
        } elseif (PaymentWindow::isClosed($expiresAt, $now)) {
            $lines[] = sprintf(
                /* translators: 1: Payment window closing date and time, 2: Order number. */
                __('The payment window closed on %1$s. Do not send funds to this address. Please contact the shop and quote order %2$s.', 'suawave-payments'),
                PaymentWindow::format((int) $expiresAt, $zone),
                $orderNumber
            );
        } elseif ($amount === '') {
            $lines[] = self::instruction($meta);
            $lines[] = __('Received so far:', 'suawave-payments') . ' ' . self::exact((string) $meta['received']) . ' ' . $symbol;
        } else {
            $lines[] = self::instruction($meta) . ' ' . $amount . ' ' . $symbol;
            $lines[] = __('To address:', 'suawave-payments') . ' ' . $address;
            $lines[] = __('Network:', 'suawave-payments') . ' ' . Networks::coinLabel($ticker);
            $lines[] = __('Minimum deposit:', 'suawave-payments') . ' ' . self::rounded((string) ($meta['minimum'] ?? ''), $ticker) . ' ' . $symbol;
            if ($expiresAt !== null) {
                $lines[] = __('Pay before:', 'suawave-payments') . ' ' . PaymentWindow::format($expiresAt, $zone);
            }
            $received = (string) ($meta['received'] ?? '');
            if ($received !== '' && $received !== '0') {
                $lines[] = __('Received so far:', 'suawave-payments') . ' ' . self::exact($received) . ' ' . $symbol;
            }
        }
        return implode("\n", $lines) . "\n\n";
    }

    public static function isClosed(array $meta, int $now): bool
    {
        return !self::isConfirming($meta, $now)
            && PaymentWindow::isClosed(PaymentWindow::fromMeta($meta['expires_at'] ?? null), $now);
    }

    private static function isConfirming(array $meta, int $now): bool
    {
        return !empty($meta['confirming_ticker'])
            && !PaymentWindow::confirmationLapsed(PaymentWindow::fromMeta($meta['expires_at'] ?? null), $now);
    }

    public static function shownAmount(array $meta): string
    {
        $amount = (string) ($meta['amount'] ?? '');
        $received = (string) ($meta['received'] ?? '');
        if (Money::isPositive($received) && Money::isDecimal($amount)) {
            if (Money::compare($received, $amount) >= 0) {
                return '';
            }
            $amount = Money::subtract($amount, $received);
            $minimum = (string) ($meta['minimum'] ?? '');
            if (Money::isPositive($minimum) && Money::compare($amount, $minimum) < 0) {
                $amount = $minimum;
            }
        }
        return self::rounded($amount, (string) ($meta['ticker'] ?? ''));
    }

    private static function instruction(array $meta): string
    {
        $received = (string) ($meta['received'] ?? '');
        $amount = (string) ($meta['amount'] ?? '');
        if (!Money::isPositive($received) || !Money::isDecimal($amount)) {
            return __('Send exactly:', 'suawave-payments');
        }
        if (Money::compare($received, $amount) >= 0) {
            return __('The order amount has been received. Do not send more funds. The payment status is awaiting confirmation; contact the shop if needed.', 'suawave-payments');
        }
        $minimum = (string) ($meta['minimum'] ?? '');
        if (Money::isPositive($minimum) && Money::compare(Money::subtract($amount, $received), $minimum) < 0) {
            $ticker = (string) ($meta['ticker'] ?? '');
            $symbol = strtoupper(substr($ticker, (int) strpos($ticker, '/') + 1));
            return sprintf(
                /* translators: 1: Missing amount with currency, 2: Minimum deposit with currency. */
                __('%1$s is still missing, but a transfer below %2$s is not added to your order. Contact the shop, or send at least:', 'suawave-payments'),
                self::rounded(Money::subtract($amount, $received), $ticker) . ' ' . $symbol,
                self::rounded($minimum, $ticker) . ' ' . $symbol
            );
        }
        return __('Still to pay:', 'suawave-payments');
    }

    private static function rounded(string $value, string $ticker): string
    {
        return Money::isDecimal($value) ? Money::display($value, Money::displayPlaces($ticker)) : $value;
    }

    private static function exact(string $value): string
    {
        return Money::isDecimal($value) ? Money::plain($value) : $value;
    }
}
