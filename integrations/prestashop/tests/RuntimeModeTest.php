<?php

declare(strict_types=1);

namespace Suawave\Tests;

use PHPUnit\Framework\TestCase;

final class RuntimeModeTest extends TestCase
{
    private const TRON = 'TBGHBoMgSxw5vqEJnHCNtkwwjeuUvAR7RK';
    private const BSC = '0xd633124153b8a87ce7eb583841da8f696f1a001d';

    public function testLiveModeIsTheDefaultWithTheProductionBaseUrlAndTheLiveKey(): void
    {
        $mode = $this->modeFor(['SUAWAVE_TEST_MODE' => '0', 'SUAWAVE_API_URL' => 'https://gateway.example']);

        $this->assertFalse($mode['test']);
        $this->assertSame('https://api.suawave.com', $mode['base']);
        $this->assertSame('SUAWAVE_PUBKEY', $mode['key']);
    }

    public function testTestModeUsesTheTestHostAndTheTestKey(): void
    {
        $mode = $this->modeFor(['SUAWAVE_TEST_MODE' => '1']);

        $this->assertTrue($mode['test']);
        $this->assertSame('https://testapi.suawave.com', $mode['base']);
        $this->assertSame('SUAWAVE_TEST_PUBKEY', $mode['key']);
    }

    public function testNoWalletMeansNotConfiguredAndNoCoins(): void
    {
        $mode = $this->modeFor(['SUAWAVE_WALLET_TRON' => 'Tnotanaddress']);

        $this->assertFalse($mode['configured']);
        $this->assertSame([], $mode['coins']);
        $this->assertSame('Pay with crypto', $mode['title']);
    }

    public function testOneTronWalletGivesOneCoin(): void
    {
        $mode = $this->modeFor(['SUAWAVE_WALLET_TRON' => ' ' . self::TRON . ' ', 'SUAWAVE_TITLE' => 'Crypto']);

        $this->assertTrue($mode['configured']);
        $this->assertSame(['trc20/usdt' => 'USDT on TRON (TRC20)'], $mode['coins']);
        $this->assertSame(['trc20/usdt' => self::TRON], $mode['payouts']);
        $this->assertSame('Crypto', $mode['title']);
    }

    public function testTronAndBscWalletsGiveThreeCoinsEachPaidToItsOwnWallet(): void
    {
        $mode = $this->modeFor(['SUAWAVE_WALLET_TRON' => self::TRON, 'SUAWAVE_WALLET_BSC' => self::BSC]);

        $this->assertSame([
            'trc20/usdt' => 'USDT on TRON (TRC20)',
            'bep20/usdt' => 'USDT on BNB Smart Chain (BEP20)',
            'bep20/usdc' => 'USDC on BNB Smart Chain (BEP20)',
        ], $mode['coins']);
        $this->assertSame(['trc20/usdt' => self::TRON, 'bep20/usdt' => self::BSC, 'bep20/usdc' => self::BSC], $mode['payouts']);
    }

    private function modeFor(array $settings): array
    {
        $root = dirname(__DIR__);
        $script = <<<'PHP'
$GLOBALS['settings'] = json_decode($argv[2], true);
class Configuration { public static function get($name) { return $GLOBALS['settings'][$name] ?? false; } }
require $argv[1] . '/suawave/src/autoload.php';
echo json_encode([
    'test' => \Suawave\PrestashopRuntime::isTestMode(),
    'base' => \Suawave\PrestashopRuntime::apiBaseUrl(),
    'key' => \Suawave\PrestashopRuntime::keySetting(),
    'configured' => \Suawave\PrestashopRuntime::isConfigured(),
    'coins' => \Suawave\PrestashopRuntime::coins(),
    'payouts' => \Suawave\PrestashopRuntime::payouts(),
    'title' => \Suawave\PrestashopRuntime::title(),
]);
PHP;
        $process = proc_open([PHP_BINARY, '-r', $script, '--', $root, json_encode($settings)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        $result = json_decode((string) $output, true);
        $this->assertIsArray($result, $output . $errors);
        return $result;
    }
}
