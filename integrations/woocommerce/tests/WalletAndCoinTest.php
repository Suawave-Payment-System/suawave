<?php

declare(strict_types=1);

require_once __DIR__ . '/Support/BlocksStubs.php';

use PHPUnit\Framework\TestCase;
use Suawave\Keccak;
use Suawave\Networks;
use Suawave\Config;
use Suawave\WooGateway;

final class WalletAndCoinTest extends TestCase
{
    private const TRON = 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t';
    private const TRON_SHOP = 'TBGHBoMgSxw5vqEJnHCNtkwwjeuUvAR7RK';
    private const EVM = '0x55d398326f99059fF775485246999027B3197955';

    protected function tearDown(): void
    {
        unset($GLOBALS['suawave_test_options'][Config::OPTION]);
        WC_Admin_Settings::$errors = [];
    }

    public function testTronAddressesNeedBase58CheckWithTheTronPrefix(): void
    {
        self::assertTrue(Networks::isValidAddress('tron', self::TRON));
        self::assertTrue(Networks::isValidAddress('tron', self::TRON_SHOP));
        self::assertFalse(Networks::isValidAddress('tron', substr(self::TRON, 0, -1) . 'u'));
        self::assertFalse(Networks::isValidAddress('tron', substr(self::TRON, 0, -1)));
        self::assertFalse(Networks::isValidAddress('tron', self::TRON . 'a'));
        self::assertFalse(Networks::isValidAddress('tron', 'A' . substr(self::TRON, 1)));
        self::assertFalse(Networks::isValidAddress('tron', 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj0t'));
        self::assertFalse(Networks::isValidAddress('tron', self::EVM));
        self::assertFalse(Networks::isValidAddress('tron', ''));
    }

    public function testEvmAddressesAre0xAndFortyHexDigits(): void
    {
        foreach (['bsc', 'eth'] as $network) {
            self::assertTrue(Networks::isValidAddress($network, self::EVM));
            self::assertTrue(Networks::isValidAddress($network, strtolower(self::EVM)));
            self::assertFalse(Networks::isValidAddress($network, substr(self::EVM, 0, -1)));
            self::assertFalse(Networks::isValidAddress($network, self::EVM . '0'));
            self::assertFalse(Networks::isValidAddress($network, '0x' . str_repeat('g', 40)));
            self::assertFalse(Networks::isValidAddress($network, substr(self::EVM, 2)));
            self::assertFalse(Networks::isValidAddress($network, self::EVM . "\n"));
            self::assertFalse(Networks::isValidAddress($network, self::TRON));
        }
        self::assertFalse(Networks::isValidAddress('btc', self::EVM));
    }

    public function testMixedCaseEvmAddressMustCarryTheEip55Checksum(): void
    {
        foreach ([
            '0x52908400098527886E0F7030069857D2E4169EE7',
            '0x8617E340B3D01FA5F11F306F4090FD50E238070D',
            '0xde709f2102306220921060314715629080e2fb77',
            '0x27b1fdb04752bbc536007a920d24acb045561c26',
            '0x5aAeb6053F3E94C9b9A09f33669435E7Ef1BeAed',
            '0xfB6916095ca1df60bB79Ce92cE3Ea74c37c5d359',
            '0xdbF03B407c01E7cD3CBea99509d93f8DDDC8C6FB',
            '0xD1220A0cf47c7B9Be7A2E6BA89F429762e7b9aDb',
        ] as $checksummed) {
            foreach (['bsc', 'eth'] as $network) {
                self::assertTrue(Networks::isValidAddress($network, $checksummed), $checksummed);
                self::assertTrue(Networks::isValidAddress($network, strtolower($checksummed)), $checksummed);
                self::assertTrue(Networks::isValidAddress($network, '0x' . strtoupper(substr($checksummed, 2))), $checksummed);
            }
        }
        self::assertFalse(Networks::isValidAddress('bsc', '0x5aAeb6053F3E94C9b9A09f33669435E7Ef1BeAeD'));
        self::assertFalse(Networks::isValidAddress('eth', '0x5AAeb6053F3E94C9b9A09f33669435E7Ef1BeAed'));
        self::assertFalse(Networks::isValidAddress('eth', '0xd633a8a2B6D0C9e44aA8fA9A1E3C1bBdA2b4001d'));
        self::assertFalse(Networks::isValidAddress('bsc', '0x55d398326f99059ff775485246999027B3197955'));
        self::assertSame([], Networks::coins(['wallet_bsc' => '0x5aAeb6053F3E94C9b9A09f33669435E7Ef1BeAeD']));
    }

    public function testKeccakIsTheEthereumVariantNotSha3(): void
    {
        self::assertSame('c5d2460186f7233c927e7db2dcc703c0e500b653ca82273b7bfad8045d85a470', Keccak::hash256(''));
        self::assertNotSame(hash('sha3-256', ''), Keccak::hash256(''));
        self::assertSame('4d741b6f1eb29cb2a9b9911c82f56fa8d73b04959d3d9d222895df6c0b28aa15', Keccak::hash256('The quick brown fox jumps over the lazy dog'));
        self::assertSame(64, strlen(Keccak::hash256(str_repeat('a', 135))));
        self::assertNotSame(Keccak::hash256(str_repeat('a', 135)), Keccak::hash256(str_repeat('a', 136)));
        self::assertNotSame(Keccak::hash256(str_repeat('a', 136)), Keccak::hash256(str_repeat('a', 137)));
    }

    public function testSavingAWrongChecksumIsRefusedWithACaseHint(): void
    {
        $gateway = (new ReflectionClass(WooGateway::class))->newInstanceWithoutConstructor();
        $GLOBALS['suawave_test_options'][Config::OPTION] = ['wallet_bsc' => self::EVM, 'wallet_eth' => ''];
        self::assertSame(self::EVM, $gateway->validate_wallet_bsc_field('wallet_bsc', '0x5aAeb6053F3E94C9b9A09f33669435E7Ef1BeAeD'));
        self::assertSame('', $gateway->validate_wallet_eth_field('wallet_eth', '0xd633a8a2B6D0C9e44aA8fA9A1E3C1bBdA2b4001d'));
        self::assertCount(2, WC_Admin_Settings::$errors);
        self::assertStringContainsString('upper and lower case', WC_Admin_Settings::$errors[0]);
        self::assertStringContainsString('EIP-55', WC_Admin_Settings::$errors[1]);
        self::assertSame('0x5aAeb6053F3E94C9b9A09f33669435E7Ef1BeAed', $gateway->validate_wallet_eth_field('wallet_eth', '0x5aAeb6053F3E94C9b9A09f33669435E7Ef1BeAed'));
        self::assertCount(2, WC_Admin_Settings::$errors);
    }

    public function testASavedWalletWithAWrongChecksumIsReported(): void
    {
        $GLOBALS['suawave_test_options'][Config::OPTION] = ['wallet_tron' => self::TRON, 'wallet_bsc' => '0x5aAeb6053F3E94C9b9A09f33669435E7Ef1BeAeD', 'wallet_eth' => strtolower(self::EVM)];
        self::assertSame(['bsc'], Config::invalidWallets());
        self::assertSame(['trc20/usdt', 'erc20/usdt', 'erc20/usdc'], array_keys(Config::coins()));
        $GLOBALS['suawave_test_options'][Config::OPTION] = ['wallet_bsc' => self::EVM];
        self::assertSame([], Config::invalidWallets());
    }

    public function testRenewalKeepsTheOrdersCoinAndNeverSwitches(): void
    {
        $all = Networks::coins(['wallet_tron' => self::TRON, 'wallet_bsc' => self::EVM]);
        self::assertSame('bep20/usdc', WooGateway::renewalTicker('bep20/usdc', $all, 'trc20/usdt'));
        self::assertSame('bep20/usdc', WooGateway::renewalTicker('bep20/usdc', $all, ''));
        $tronOnly = Networks::coins(['wallet_tron' => self::TRON]);
        self::assertNull(WooGateway::renewalTicker('bep20/usdc', $tronOnly, 'trc20/usdt'));
        self::assertNull(WooGateway::renewalTicker('bep20/usdc', $tronOnly, ''));
        self::assertNull(WooGateway::renewalTicker('erc20/usdt', [], ''));
        self::assertSame('trc20/usdt', WooGateway::renewalTicker('', $tronOnly, ''));
        self::assertNull(WooGateway::renewalTicker('', $all, ''));
        self::assertStringContainsString('USDC on BNB Smart Chain (BEP20), which the shop no longer accepts', WooGateway::coinGoneMessage('bep20/usdc'));

        $order = new WC_Order(77);
        self::assertSame('', WooGateway::orderTicker($order));
        $order->meta['_suawave_ticker'] = 'erc20/usdt';
        self::assertSame('erc20/usdt', WooGateway::orderTicker($order));
        $order->meta['_suawave_ticker'] = 'btc/btc';
        self::assertSame('', WooGateway::orderTicker($order));
    }

    public function testWalletFieldsAcceptValidAddressesAndKeepThePreviousValueOtherwise(): void
    {
        $gateway = (new ReflectionClass(WooGateway::class))->newInstanceWithoutConstructor();
        $GLOBALS['suawave_test_options'][Config::OPTION] = ['wallet_tron' => self::TRON_SHOP, 'wallet_bsc' => self::EVM, 'wallet_eth' => ''];
        self::assertSame(self::TRON, $gateway->validate_wallet_tron_field('wallet_tron', '  ' . self::TRON . ' '));
        self::assertSame(self::EVM, $gateway->validate_wallet_bsc_field('wallet_bsc', self::EVM));
        self::assertSame('', $gateway->validate_wallet_eth_field('wallet_eth', ''));
        self::assertSame([], WC_Admin_Settings::$errors);
        self::assertSame(self::TRON_SHOP, $gateway->validate_wallet_tron_field('wallet_tron', self::EVM));
        self::assertStringContainsString('starts with T and has 34 characters', WC_Admin_Settings::$errors[0]);
        self::assertSame(self::EVM, $gateway->validate_wallet_bsc_field('wallet_bsc', '0x123'));
        self::assertSame('', $gateway->validate_wallet_eth_field('wallet_eth', self::TRON));
        self::assertCount(3, WC_Admin_Settings::$errors);
        self::assertStringContainsString('0x followed by 40 hex characters', WC_Admin_Settings::$errors[2]);
    }

    public function testCoinsFollowTheWalletsThatAreSet(): void
    {
        self::assertSame([], Networks::coins([]));
        self::assertSame(['trc20/usdt' => 'USDT on TRON (TRC20)'], Networks::coins(['wallet_tron' => self::TRON]));
        self::assertSame(
            ['bep20/usdt' => 'USDT on BNB Smart Chain (BEP20)', 'bep20/usdc' => 'USDC on BNB Smart Chain (BEP20)'],
            Networks::coins(['wallet_bsc' => self::EVM])
        );
        self::assertSame(
            ['trc20/usdt', 'bep20/usdt', 'bep20/usdc', 'erc20/usdt', 'erc20/usdc'],
            array_keys(Networks::coins(['wallet_tron' => self::TRON, 'wallet_bsc' => self::EVM, 'wallet_eth' => self::EVM]))
        );
        self::assertSame([], Networks::coins(['wallet_tron' => 'Tnope', 'wallet_bsc' => '0x12']));
        self::assertSame(self::EVM, Networks::walletFor(['wallet_eth' => self::EVM], 'erc20/usdc'));
        self::assertSame('', Networks::walletFor(['wallet_eth' => self::EVM], 'bep20/usdc'));
        self::assertSame('', Networks::walletFor(['wallet_tron' => self::TRON], 'btc/btc'));
    }

    public function testWalletLabelsNameTheNetworkAndItsCoins(): void
    {
        self::assertSame('TRON wallet (USDT TRC20)', Networks::walletLabel('tron'));
        self::assertSame('BNB Smart Chain wallet (USDT, USDC BEP20)', Networks::walletLabel('bsc'));
        self::assertSame('Ethereum wallet (USDT, USDC ERC20)', Networks::walletLabel('eth'));
    }

    public function testOneCoinNeedsNoChoiceAndSeveralCoinsNeedAValidChoice(): void
    {
        $one = ['trc20/usdt' => 'USDT on TRON (TRC20)'];
        self::assertSame('trc20/usdt', WooGateway::pickTicker($one, ''));
        self::assertSame('trc20/usdt', WooGateway::pickTicker($one, 'bep20/usdt'));
        $many = Networks::coins(['wallet_tron' => self::TRON, 'wallet_bsc' => self::EVM]);
        self::assertSame('bep20/usdc', WooGateway::pickTicker($many, 'bep20/usdc'));
        self::assertNull(WooGateway::pickTicker($many, ''));
        self::assertNull(WooGateway::pickTicker($many, 'erc20/usdt'));
        self::assertNull(WooGateway::pickTicker([], 'trc20/usdt'));
    }

    public function testTheFormHasOnlyEnableWalletsTitleDescriptionAndTestMode(): void
    {
        $gateway = (new ReflectionClass(WooGateway::class))->newInstanceWithoutConstructor();
        $gateway->init_form_fields();
        self::assertSame(['enabled', 'wallet_tron', 'wallet_bsc', 'wallet_eth', 'title', 'description', 'test_mode'], array_keys($gateway->form_fields));
        self::assertSame(Config::DEFAULT_TITLE, $gateway->form_fields['title']['default']);
    }
}
