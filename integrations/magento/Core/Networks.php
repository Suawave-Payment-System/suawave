<?php

declare(strict_types=1);

namespace Suawave\Payment\Core;

class Networks
{
    public const ALL = [
        'tron' => [
            'field' => 'wallet_tron',
            'name' => 'TRON',
            'standard' => 'TRC20',
            'tickers' => ['trc20/usdt'],
        ],
        'bsc' => [
            'field' => 'wallet_bsc',
            'name' => 'BNB Smart Chain',
            'standard' => 'BEP20',
            'tickers' => ['bep20/usdt', 'bep20/usdc'],
        ],
        'eth' => [
            'field' => 'wallet_eth',
            'name' => 'Ethereum',
            'standard' => 'ERC20',
            'tickers' => ['erc20/usdt', 'erc20/usdc'],
        ],
    ];


    public static function name(string $ticker): string
    {
        return self::ALL[self::forTicker($ticker)]['name'] ?? $ticker;
    }

    private const BASE58 = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';

    public static function forTicker(string $ticker): ?string
    {
        foreach (self::ALL as $network => $spec) {
            if (in_array($ticker, $spec['tickers'], true)) {
                return $network;
            }
        }
        return null;
    }

    public static function confirmingMessage(string $ticker, callable $translate): string
    {
        return (string) $translate('Payment received — confirming on %1, usually %2.', self::name($ticker), self::eta($ticker, $translate));
    }

    public static function checkoutLabel(string $ticker, string $label): string
    {
        $fees = match (self::forTicker($ticker)) {
            'bsc' => __('typically low network fees'),
            'eth' => __('often higher network fees'),
            default => __('network fees vary by wallet'),
        };
        return (string) __('%1 (%2, %3)', $label, self::eta($ticker, '__'), $fees);
    }

    private static function eta(string $ticker, callable $translate): string
    {
        return (string) match (self::forTicker($ticker)) {
            'tron' => $translate('about 1 minute'),
            'bsc' => $translate('under 1 minute'),
            'eth' => $translate('15–20 minutes'),
            default => $translate('a few minutes'),
        };
    }

    public static function forField(string $field): ?string
    {
        foreach (self::ALL as $network => $spec) {
            if ($spec['field'] === $field) {
                return $network;
            }
        }
        return null;
    }

    public static function fields(): array
    {
        return array_column(self::ALL, 'field');
    }

    public static function walletLabel(string $network): string
    {
        $spec = self::ALL[$network];
        $symbols = array_map(static fn (string $ticker): string => self::symbol($ticker), $spec['tickers']);
        return sprintf('%s wallet (%s %s)', $spec['name'], implode('/', $symbols), $spec['standard']);
    }

    public static function coinLabel(string $ticker): string
    {
        $network = self::forTicker($ticker);
        if ($network === null) {
            return strtoupper($ticker);
        }
        $spec = self::ALL[$network];
        return sprintf('%s on %s (%s)', self::symbol($ticker), $spec['name'], $spec['standard']);
    }

    public static function symbol(string $ticker): string
    {
        return strtoupper(substr($ticker, (int) strpos($ticker, '/') + 1));
    }

    public static function coins(array $wallets): array
    {
        $coins = [];
        foreach (self::ALL as $network => $spec) {
            if (self::isValidAddress($network, trim((string) ($wallets[$spec['field']] ?? '')))) {
                foreach ($spec['tickers'] as $ticker) {
                    $coins[$ticker] = self::coinLabel($ticker);
                }
            }
        }
        return $coins;
    }

    public static function pick(array $wallets, string $chosen): ?string
    {
        $coins = self::coins($wallets);
        if (isset($coins[$chosen])) {
            return $chosen;
        }
        if ($chosen !== '') {
            return null;
        }
        $first = array_key_first($coins);
        return $first === null ? null : (string) $first;
    }

    public static function walletFor(array $wallets, string $ticker): string
    {
        $network = self::forTicker($ticker);
        if ($network === null) {
            return '';
        }
        $wallet = trim((string) ($wallets[self::ALL[$network]['field']] ?? ''));
        return self::isValidAddress($network, $wallet) ? $wallet : '';
    }

    public static function isValidAddress(string $network, string $address): bool
    {
        if ($network === 'tron') {
            return self::isTronAddress($address);
        }
        if ($network === 'bsc' || $network === 'eth') {
            return self::isEvmAddress($address);
        }
        return false;
    }

    private static function isEvmAddress(string $address): bool
    {
        if (preg_match('/^0x[0-9a-fA-F]{40}$/D', $address) !== 1) {
            return false;
        }
        $hex = substr($address, 2);
        if ($hex === strtolower($hex) || $hex === strtoupper($hex)) {
            return true;
        }
        $hash = Keccak::hash256(strtolower($hex));
        for ($index = 0; $index < 40; $index++) {
            $char = $hex[$index];
            if (ctype_alpha($char) && ctype_upper($char) !== (hexdec($hash[$index]) >= 8)) {
                return false;
            }
        }
        return true;
    }

    public static function addressHint(string $network): string
    {
        return $network === 'tron'
            ? 'a TRON address starts with T and has 34 letters and digits'
            : 'the address starts with 0x followed by 40 hexadecimal characters, with correct upper and lower case';
    }

    private static function isTronAddress(string $address): bool
    {
        if (preg_match('/^T[1-9A-HJ-NP-Za-km-z]{33}$/D', $address) !== 1) {
            return false;
        }
        $bytes = self::base58Decode($address);
        if ($bytes === null || strlen($bytes) !== 25 || $bytes[0] !== "\x41") {
            return false;
        }
        $payload = substr($bytes, 0, 21);
        return substr(hash('sha256', hash('sha256', $payload, true), true), 0, 4) === substr($bytes, 21, 4);
    }

    private static function base58Decode(string $text): ?string
    {
        $number = '0';
        foreach (str_split($text) as $char) {
            $digit = strpos(self::BASE58, $char);
            if ($digit === false) {
                return null;
            }
            $number = bcadd(bcmul($number, '58'), (string) $digit);
        }
        $bytes = '';
        while (bccomp($number, '0') > 0) {
            $bytes = chr((int) bcmod($number, '256')) . $bytes;
            $number = bcdiv($number, '256', 0);
        }
        return str_repeat("\x00", strspn($text, '1')) . $bytes;
    }
}
