<?php

declare(strict_types=1);

require_once __DIR__ . '/Support/BlocksStubs.php';

use PHPUnit\Framework\TestCase;
use Suawave\Config;
use Suawave\WooBlocks;
use Suawave\WooGateway;

final class WooBlocksTest extends TestCase
{
    private function method(array $settings): WooBlocks
    {
        $GLOBALS['suawave_test_options']['woocommerce_suawave_settings'] = $settings;
        $GLOBALS['suawave_test_scripts'] = [];
        $method = new WooBlocks(dirname(__DIR__) . '/suawave-payment.php');
        $method->initialize();
        return $method;
    }

    public function testIsActiveFollowsEnabledFlag(): void
    {
        self::assertTrue($this->method(['enabled' => 'yes'])->is_active());
        self::assertFalse($this->method(['enabled' => 'no'])->is_active());
        self::assertFalse($this->method([])->is_active());
    }

    public function testNameMatchesGatewayId(): void
    {
        self::assertSame('suawave', $this->method([])->get_name());
    }

    public function testPaymentMethodDataCarriesTitleDescriptionAndSupports(): void
    {
        $data = $this->method(['enabled' => 'yes', 'title' => 'Pay in USDT', 'description' => 'Deposit address follows.'])->get_payment_method_data();
        self::assertSame('Pay in USDT', $data['title']);
        self::assertSame('Deposit address follows.', $data['description']);
        self::assertSame(WooGateway::SUPPORTS, $data['supports']);
        self::assertSame([], $data['coins']);
        self::assertSame('suawave_coin', $data['field']);
        self::assertStringEndsWith('assets/suawave-logo.png', $data['logo']);
    }

    public function testPaymentMethodDataListsTheCoinsOfEveryWalletAndUsesDefaults(): void
    {
        $data = $this->method([
            'enabled' => 'yes',
            'wallet_tron' => 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t',
            'wallet_bsc' => '0x55d398326f99059fF775485246999027B3197955',
            'wallet_eth' => '0x55d398326f99059fF775485246999027B3197955',
        ])->get_payment_method_data();
        self::assertSame([
            ['value' => 'trc20/usdt', 'label' => 'USDT on TRON (TRC20) (about 1 minute, network fees vary by wallet)'],
            ['value' => 'bep20/usdt', 'label' => 'USDT on BNB Smart Chain (BEP20) (under 1 minute, typically low network fees)'],
            ['value' => 'bep20/usdc', 'label' => 'USDC on BNB Smart Chain (BEP20) (under 1 minute, typically low network fees)'],
            ['value' => 'erc20/usdt', 'label' => 'USDT on Ethereum (ERC20) (15–20 minutes, often higher network fees)'],
            ['value' => 'erc20/usdc', 'label' => 'USDC on Ethereum (ERC20) (15–20 minutes, often higher network fees)'],
        ], $data['coins']);
        self::assertSame(Config::DEFAULT_TITLE, $data['title']);
        self::assertSame(Config::DEFAULT_DESCRIPTION, $data['description']);
    }

    public function testLegacySettingsStillOfferTheirCoinBeforeTheUpgradeRuns(): void
    {
        $data = $this->method(['enabled' => 'yes', 'ticker' => 'bep20/usdc', 'payout_address' => '0x55d398326f99059fF775485246999027B3197955'])->get_payment_method_data();
        self::assertSame(['bep20/usdt', 'bep20/usdc'], array_column($data['coins'], 'value'));
    }

    public function testScriptHandleIsRegistered(): void
    {
        $handles = $this->method(['enabled' => 'yes'])->get_payment_method_script_handles();
        self::assertSame([WooBlocks::HANDLE], $handles);
        self::assertArrayHasKey(WooBlocks::HANDLE, $GLOBALS['suawave_test_scripts']);
        self::assertStringEndsWith('assets/blocks.js', $GLOBALS['suawave_test_scripts'][WooBlocks::HANDLE]['src']);
        self::assertContains('wc-blocks-registry', $GLOBALS['suawave_test_scripts'][WooBlocks::HANDLE]['deps']);
    }
}
