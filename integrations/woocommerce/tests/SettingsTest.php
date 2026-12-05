<?php

declare(strict_types=1);

require_once __DIR__ . '/Support/BlocksStubs.php';

use PHPUnit\Framework\TestCase;
use Suawave\Settings;

final class SettingsTest extends TestCase
{
    private function configure(array $settings): void
    {
        $GLOBALS['suawave_test_options'][Settings::OPTION] = $settings;
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['suawave_test_options'][Settings::OPTION]);
    }

    public function testLiveModeUsesTheConfiguredBaseUrlAndLiveKey(): void
    {
        $this->configure(['api_base_url' => 'https://gw.example', 'callback_public_key' => 'LIVE', 'test_callback_public_key' => 'TEST']);
        self::assertFalse(Settings::testMode());
        self::assertSame('https://gw.example', Settings::baseUrl());
        self::assertSame('LIVE', Settings::callbackPublicKey());
    }

    public function testLiveModeDefaultsToTheProductionApi(): void
    {
        $this->configure([]);
        self::assertSame('https://api.suawave.com', Settings::baseUrl());
    }

    public function testTestModeIgnoresTheConfiguredBaseUrlAndUsesTheTestKey(): void
    {
        $this->configure(['test_mode' => 'yes', 'api_base_url' => 'https://gw.example', 'callback_public_key' => 'LIVE', 'test_callback_public_key' => 'TEST']);
        self::assertTrue(Settings::testMode());
        self::assertSame('https://testapi.suawave.com', Settings::baseUrl());
        self::assertSame('TEST', Settings::callbackPublicKey());
    }

    public function testTestModeWithoutATestKeyNeverFallsBackToTheLiveKey(): void
    {
        $this->configure(['test_mode' => 'yes', 'callback_public_key' => 'LIVE']);
        self::assertSame('', Settings::callbackPublicKey());
    }
}
