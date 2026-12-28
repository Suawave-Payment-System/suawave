<?php

declare(strict_types=1);

namespace Suawave\Tests;

use PHPUnit\Framework\TestCase;
use Suawave\Keccak;
use Suawave\Networks;
use Suawave\ShopUrl;

final class NetworksTest extends TestCase
{
    public function testTronAddressesNeedBase58CheckWithTheTronPrefix(): void
    {
        $this->assertTrue(Networks::isValidAddress('tron', 'TBGHBoMgSxw5vqEJnHCNtkwwjeuUvAR7RK'));
        $this->assertTrue(Networks::isValidAddress('tron', 'TYJPRrdB5APNeRs4R7fYZSwW3TcrTKw2gx'));
        $this->assertFalse(Networks::isValidAddress('tron', 'TBGHBoMgSxw5vqEJnHCNtkwwjeuUvAR7RL'));
        $this->assertFalse(Networks::isValidAddress('tron', 'TBGHBoMgSxw5vqEJnHCNtkwwjeuUvAR7R'));
        $this->assertFalse(Networks::isValidAddress('tron', 'TBGHBoMgSxw5vqEJnHCNtkwwjeuUvAR7R0'));
        $this->assertFalse(Networks::isValidAddress('tron', 'XBGHBoMgSxw5vqEJnHCNtkwwjeuUvAR7RK'));
        $this->assertFalse(Networks::isValidAddress('tron', '0xd633124153b8a87ce7eb583841da8f696f1a001d'));
        $this->assertFalse(Networks::isValidAddress('tron', ''));
    }

    public function testEvmAddressesNeed0xAndFortyHexDigits(): void
    {
        foreach (['bsc', 'eth'] as $network) {
            $this->assertTrue(Networks::isValidAddress($network, '0xd633124153b8a87ce7eb583841da8f696f1a001d'));
            $this->assertTrue(Networks::isValidAddress($network, '0xD633124153B8A87CE7EB583841DA8F696F1A001D'));
            $this->assertFalse(Networks::isValidAddress($network, '0xd633124153b8a87ce7eb583841da8f696f1a001'));
            $this->assertFalse(Networks::isValidAddress($network, '0xd633124153b8a87ce7eb583841da8f696f1a001dd'));
            $this->assertFalse(Networks::isValidAddress($network, 'd633124153b8a87ce7eb583841da8f696f1a001d00'));
            $this->assertFalse(Networks::isValidAddress($network, '0xg633124153b8a87ce7eb583841da8f696f1a001d'));
            $this->assertFalse(Networks::isValidAddress($network, "0xd633124153b8a87ce7eb583841da8f696f1a001d\n"));
            $this->assertFalse(Networks::isValidAddress($network, 'TBGHBoMgSxw5vqEJnHCNtkwwjeuUvAR7RK'));
        }
        $this->assertFalse(Networks::isValidAddress('sol', '0xd633124153b8a87ce7eb583841da8f696f1a001d'));
    }

    public function testMixedCaseEvmAddressMustCarryTheEip55Checksum(): void
    {
        foreach ([
            '0x5aAeb6053F3E94C9b9A09f33669435E7Ef1BeAed',
            '0xfB6916095ca1df60bB79Ce92cE3Ea74c37c5d359',
            '0xdbF03B407c01E7cD3CBea99509d93f8DDDC8C6FB',
            '0xD1220A0cf47c7B9Be7A2E6BA89F429762e7b9aDb',
            '0x52908400098527886E0F7030069857D2E4169EE7',
            '0x8617E340B3D01FA5F11F306F4090FD50E238070D',
            '0xde709f2102306220921060314715629080e2fb77',
            '0x27b1fdb04752bbc536007a920d24acb045561c26',
        ] as $checksummed) {
            foreach (['bsc', 'eth'] as $network) {
                $this->assertTrue(Networks::isValidAddress($network, $checksummed), $checksummed);
                $this->assertTrue(Networks::isValidAddress($network, strtolower($checksummed)));
                $this->assertTrue(Networks::isValidAddress($network, '0x' . strtoupper(substr($checksummed, 2))));
            }
        }
        foreach (['bsc', 'eth'] as $network) {
            $this->assertFalse(Networks::isValidAddress($network, '0x5aAeb6053F3E94C9b9A09f33669435E7Ef1BeAeD'));
            $this->assertFalse(Networks::isValidAddress($network, '0x5AAeb6053F3E94C9b9A09f33669435E7Ef1BeAed'));
            $this->assertFalse(Networks::isValidAddress($network, '0xd633a8a2B6D0C9e44aA8fA9A1E3C1bBdA2b4001d'));
        }
        $this->assertSame([], Networks::coins(['wallet_eth' => '0xfb6916095ca1df60bB79Ce92cE3Ea74c37c5d359']));
        $this->assertSame('', Networks::walletFor(['wallet_bsc' => '0xfb6916095ca1df60bB79Ce92cE3Ea74c37c5d359'], 'bep20/usdt'));
        $this->assertSame('0xfB6916095ca1df60bB79Ce92cE3Ea74c37c5d359', Networks::walletFor(['wallet_bsc' => '0xfB6916095ca1df60bB79Ce92cE3Ea74c37c5d359'], 'bep20/usdt'));
    }

    public function testTheOrderKeepsItsPreviousCoinOnlyWhileItsWalletExists(): void
    {
        $tronOnly = new \Suawave\OpenCartSettings(static fn (string $key): mixed => ['wallet_tron' => 'TBGHBoMgSxw5vqEJnHCNtkwwjeuUvAR7RK'][$key] ?? null);
        $bscOnly = new \Suawave\OpenCartSettings(static fn (string $key): mixed => ['wallet_bsc' => '0xd633124153b8a87ce7eb583841da8f696f1a001d'][$key] ?? null);

        $this->assertSame('trc20/usdt', $tronOnly->tickerForOrder('suawave.suawave', null));
        $this->assertSame('trc20/usdt', $tronOnly->tickerForOrder('suawave.suawave', 'trc20/usdt'));
        $this->assertSame('', $tronOnly->tickerForOrder('suawave.suawave', 'bep20/usdt'));
        $this->assertSame('bep20/usdc', $bscOnly->tickerForOrder('suawave.suawave', 'bep20/usdc'));
        $this->assertSame('', $bscOnly->tickerForOrder('suawave.suawave', 'trc20/usdt'));
        $this->assertSame('', $bscOnly->tickerForOrder('suawave.bep20_usdt', 'trc20/usdt'));
        $this->assertSame('bep20/usdt', $bscOnly->tickerForOrder('suawave.bep20_usdt', null));
        $this->assertSame('bep20/usdt', $bscOnly->tickerForOrder('suawave.bep20_usdc', 'bep20/usdt'));
        $this->assertSame('trc20/usdt', $tronOnly->tickerForOrder('suawave.bep20_usdt', 'trc20/usdt'));
        $this->assertSame('', $bscOnly->tickerForOrder('suawave.trc20_usdt', 'trc20/usdt'));
    }

    public function testKeccakMatchesKnownDigestsAndIsNotSha3(): void
    {
        $this->assertSame('c5d2460186f7233c927e7db2dcc703c0e500b653ca82273b7bfad8045d85a470', Keccak::hash256(''));
        $this->assertSame('4d741b6f1eb29cb2a9b9911c82f56fa8d73b04959d3d9d222895df6c0b28aa15', Keccak::hash256('The quick brown fox jumps over the lazy dog'));
        $this->assertNotSame(hash('sha3-256', ''), Keccak::hash256(''));
        $this->assertSame(64, strlen(Keccak::hash256(str_repeat('a', 135))));
        $this->assertNotSame(Keccak::hash256(str_repeat('a', 135)), Keccak::hash256(str_repeat('a', 136)));
    }

    public function testCoinSelectionFollowsTheValidWallets(): void
    {
        $this->assertSame([], Networks::coins([]));
        $this->assertSame([], Networks::coins(['wallet_tron' => 'TBGHBoMgSxw5vqEJnHCNtkwwjeuUvAR7RL', 'wallet_bsc' => '0x12']));
        $this->assertSame(['trc20/usdt' => 'USDT on TRON (TRC20)'], Networks::coins(['wallet_tron' => 'TBGHBoMgSxw5vqEJnHCNtkwwjeuUvAR7RK']));
        $this->assertSame([
            'trc20/usdt' => 'USDT on TRON (TRC20)',
            'bep20/usdt' => 'USDT on BNB Smart Chain (BEP20)',
            'bep20/usdc' => 'USDC on BNB Smart Chain (BEP20)',
            'erc20/usdt' => 'USDT on Ethereum (ERC20)',
            'erc20/usdc' => 'USDC on Ethereum (ERC20)',
        ], Networks::coins([
            'wallet_tron' => 'TBGHBoMgSxw5vqEJnHCNtkwwjeuUvAR7RK',
            'wallet_bsc' => '0xd633124153b8a87ce7eb583841da8f696f1a001d',
            'wallet_eth' => '0xd633124153b8a87ce7eb583841da8f696f1a001d',
        ]));
        $this->assertSame('', Networks::walletFor(['wallet_tron' => 'bad'], 'trc20/usdt'));
        $this->assertSame('', Networks::walletFor(['wallet_tron' => 'TBGHBoMgSxw5vqEJnHCNtkwwjeuUvAR7RK'], 'trx'));
    }

    public function testWalletLabelsNameTheNetworkAndTheTokens(): void
    {
        $this->assertSame('TRON wallet (USDT TRC20)', Networks::walletLabel('tron'));
        $this->assertSame('BNB Smart Chain wallet (USDT, USDC BEP20)', Networks::walletLabel('bsc'));
        $this->assertSame('Ethereum wallet (USDT, USDC ERC20)', Networks::walletLabel('eth'));
    }

    public function testShopUrlIsAlwaysHttpsWithTheBasePath(): void
    {
        $this->assertSame('https://shop.example', ShopUrl::origin('http://Shop.Example/'));
        $this->assertSame('https://shop.example/', ShopUrl::base('https://shop.example/'));
        $this->assertSame('https://shop.example:8443/store/', ShopUrl::base('https://shop.example:8443/store'));
        $this->assertSame('', ShopUrl::origin('not a url'));
    }
}
