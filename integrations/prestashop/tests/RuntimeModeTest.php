<?php

declare(strict_types=1);

namespace Suawave\Tests;

use PHPUnit\Framework\TestCase;

final class RuntimeModeTest extends TestCase
{
    public function testLiveModeUsesTheConfiguredBaseUrlAndTheLiveKey(): void
    {
        $this->assertSame(
            ['test' => false, 'base' => 'https://gateway.example', 'key' => 'SUAWAVE_PUBKEY'],
            $this->modeFor(['SUAWAVE_API_URL' => 'https://gateway.example'])
        );
    }

    public function testLiveModeIsTheDefaultWithTheProductionBaseUrl(): void
    {
        $this->assertSame(
            ['test' => false, 'base' => 'https://api.suawave.com', 'key' => 'SUAWAVE_PUBKEY'],
            $this->modeFor(['SUAWAVE_TEST_MODE' => '0'])
        );
    }

    public function testTestModeUsesTheTestHostAndTheTestKeyWhateverTheConfiguredBaseUrl(): void
    {
        $this->assertSame(
            ['test' => true, 'base' => 'https://testapi.suawave.com', 'key' => 'SUAWAVE_TEST_PUBKEY'],
            $this->modeFor(['SUAWAVE_API_URL' => 'https://gateway.example', 'SUAWAVE_TEST_MODE' => '1'])
        );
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
