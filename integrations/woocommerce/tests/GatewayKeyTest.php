<?php

declare(strict_types=1);

require_once __DIR__ . '/Support/BlocksStubs.php';

use PHPUnit\Framework\TestCase;
use Suawave\WooGateway;

final class WC_Admin_Settings
{
    public static array $errors = [];

    public static function add_error($message): void
    {
        self::$errors[] = $message;
    }
}

final class GatewayKeyTest extends TestCase
{
    public function testBothKeyFieldsNormalizePastedKeysAndRejectInvalidAndWeakKeys(): void
    {
        $gateway = (new ReflectionClass(WooGateway::class))->newInstanceWithoutConstructor();
        $key = openssl_pkey_get_details(openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]))['key'];
        $weak = openssl_pkey_get_details(openssl_pkey_new(['private_key_bits' => 1024, 'private_key_type' => OPENSSL_KEYTYPE_RSA]))['key'];
        $ec = openssl_pkey_get_details(openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]))['key'];
        foreach (['callback_public_key', 'test_callback_public_key'] as $field) {
            $GLOBALS['suawave_test_options']['woocommerce_suawave_settings'][$field] = 'previous';
            $method = 'validate_' . $field . '_field';
            foreach ([$key, str_replace("\n", '\\n', $key), '"' . str_replace("\n", '\\r\\n', $key) . '"'] as $pasted) {
                WC_Admin_Settings::$errors = [];
                self::assertSame(trim($key), $gateway->$method($field, addslashes($pasted)));
                self::assertSame([], WC_Admin_Settings::$errors);
            }
            foreach (['invalid key', $weak, $ec] as $invalid) {
                WC_Admin_Settings::$errors = [];
                self::assertSame('previous', $gateway->$method($field, addslashes($invalid)));
                self::assertStringContainsString('not a valid RSA public key of at least 2048 bits', WC_Admin_Settings::$errors[0]);
            }
        }
        unset($GLOBALS['suawave_test_options']['woocommerce_suawave_settings']);
    }
}
