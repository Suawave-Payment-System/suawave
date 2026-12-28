<?php

declare(strict_types=1);

namespace Suawave\Payment\Test\Unit;

use Suawave\Payment\Core\Keccak;
use Suawave\Payment\Core\Networks;
use PHPUnit\Framework\TestCase;

final class NetworksTest extends TestCase
{
    public function testTronAddressNeedsTheBase58CheckChecksum(): void
    {
        self::assertTrue(Networks::isValidAddress('tron', ShopConfig::TRON));
        self::assertFalse(Networks::isValidAddress('tron', 'TBGHBoMgSxw5vqEJnHCNtkwwjeuUvAR7RL'));
        self::assertFalse(Networks::isValidAddress('tron', substr(ShopConfig::TRON, 0, 33)));
        self::assertFalse(Networks::isValidAddress('tron', 'A' . substr(ShopConfig::TRON, 1)));
        self::assertFalse(Networks::isValidAddress('tron', 'TBGHBoMgSxw5vqEJnHCNtkwwjeuUvAR7R0'));
        self::assertFalse(Networks::isValidAddress('tron', ShopConfig::EVM));
        self::assertFalse(Networks::isValidAddress('tron', ''));
    }

    public function testEvmAddressIsZeroXAndFortyHexCharacters(): void
    {
        foreach (['bsc', 'eth'] as $network) {
            self::assertTrue(Networks::isValidAddress($network, ShopConfig::EVM));
            self::assertTrue(Networks::isValidAddress($network, strtolower(ShopConfig::EVM)));
            self::assertFalse(Networks::isValidAddress($network, substr(ShopConfig::EVM, 0, 41)));
            self::assertFalse(Networks::isValidAddress($network, ShopConfig::EVM . 'a'));
            self::assertFalse(Networks::isValidAddress($network, '0x' . str_repeat('g', 40)));
            self::assertFalse(Networks::isValidAddress($network, substr(ShopConfig::EVM, 2)));
            self::assertFalse(Networks::isValidAddress($network, ShopConfig::TRON));
        }
        self::assertFalse(Networks::isValidAddress('solana', ShopConfig::EVM));
    }

    public function testMixedCaseEvmAddressMustCarryTheEip55Checksum(): void
    {
        foreach ([
            '0x5aAeb6053F3E94C9b9A09f33669435E7Ef1BeAed',
            '0xfB6916095ca1df60bB79Ce92cE3Ea74c37c5d359',
            '0xdbF03B407c01E7cD3CBea99509d93f8DDDC8C6FB',
            '0xD1220A0cf47c7B9Be7A2E6BA89F429762e7b9aDb',
        ] as $checksummed) {
            self::assertTrue(Networks::isValidAddress('bsc', $checksummed), $checksummed);
            self::assertTrue(Networks::isValidAddress('eth', strtolower($checksummed)));
            self::assertTrue(Networks::isValidAddress('eth', '0x' . strtoupper(substr($checksummed, 2))));
        }
        self::assertFalse(Networks::isValidAddress('bsc', '0x5aAeb6053F3E94C9b9A09f33669435E7Ef1BeAeD'));
        self::assertFalse(Networks::isValidAddress('eth', '0xd633a8a2B6D0C9e44aA8fA9A1E3C1bBdA2b4001d'));
    }

    public function testKeccakMatchesKnownDigests(): void
    {
        self::assertSame('c5d2460186f7233c927e7db2dcc703c0e500b653ca82273b7bfad8045d85a470', Keccak::hash256(''));
        self::assertSame('4d741b6f1eb29cb2a9b9911c82f56fa8d73b04959d3d9d222895df6c0b28aa15', Keccak::hash256('The quick brown fox jumps over the lazy dog'));
        self::assertSame(64, strlen(Keccak::hash256(str_repeat('a', 135))));
        self::assertNotSame(Keccak::hash256(str_repeat('a', 135)), Keccak::hash256(str_repeat('a', 136)));
    }

    public function testEveryValidWalletOffersItsCoinsAndInvalidOnesNone(): void
    {
        self::assertSame([], Networks::coins([]));
        self::assertSame(['trc20/usdt' => 'USDT on TRON (TRC20)'], Networks::coins(['wallet_tron' => ' ' . ShopConfig::TRON . ' ']));
        self::assertSame([
            'bep20/usdt' => 'USDT on BNB Smart Chain (BEP20)',
            'bep20/usdc' => 'USDC on BNB Smart Chain (BEP20)',
        ], Networks::coins(['wallet_bsc' => ShopConfig::EVM, 'wallet_tron' => 'Tbroken']));
        self::assertSame(
            ['trc20/usdt', 'bep20/usdt', 'bep20/usdc', 'erc20/usdt', 'erc20/usdc'],
            array_keys(Networks::coins(['wallet_tron' => ShopConfig::TRON, 'wallet_bsc' => ShopConfig::EVM, 'wallet_eth' => ShopConfig::EVM]))
        );
    }

    public function testAChoiceIsKeptOnlyWhenOfferedAndNeverReplacedByAnotherCoin(): void
    {
        $wallets = ['wallet_tron' => ShopConfig::TRON, 'wallet_bsc' => ShopConfig::EVM];
        self::assertSame('bep20/usdc', Networks::pick($wallets, 'bep20/usdc'));
        self::assertNull(Networks::pick($wallets, 'erc20/usdt'));
        self::assertSame('trc20/usdt', Networks::pick($wallets, ''));
        self::assertSame('bep20/usdt', Networks::pick(['wallet_bsc' => ShopConfig::EVM], ''));
        self::assertNull(Networks::pick(['wallet_bsc' => ShopConfig::EVM], 'trc20/usdt'));
        self::assertNull(Networks::pick([], 'trc20/usdt'));
        self::assertNull(Networks::pick([], ''));
    }

    public function testWalletForTheChosenCoinsNetwork(): void
    {
        $wallets = ['wallet_tron' => ShopConfig::TRON, 'wallet_eth' => ShopConfig::EVM, 'wallet_bsc' => 'nonsense'];
        self::assertSame(ShopConfig::TRON, Networks::walletFor($wallets, 'trc20/usdt'));
        self::assertSame(ShopConfig::EVM, Networks::walletFor($wallets, 'erc20/usdc'));
        self::assertSame('', Networks::walletFor($wallets, 'bep20/usdt'));
        self::assertSame('', Networks::walletFor($wallets, 'trx'));
    }

    public function testLabels(): void
    {
        self::assertSame('TRON wallet (USDT TRC20)', Networks::walletLabel('tron'));
        self::assertSame('BNB Smart Chain wallet (USDT/USDC BEP20)', Networks::walletLabel('bsc'));
        self::assertSame('Ethereum wallet (USDT/USDC ERC20)', Networks::walletLabel('eth'));
        self::assertSame('USDC on Ethereum (ERC20)', Networks::coinLabel('erc20/usdc'));
        self::assertSame('USDT', Networks::symbol('trc20/usdt'));
        self::assertSame(['wallet_tron', 'wallet_bsc', 'wallet_eth'], Networks::fields());
        self::assertSame('eth', Networks::forField('wallet_eth'));
        self::assertNull(Networks::forField('payout_address'));
    }
}
