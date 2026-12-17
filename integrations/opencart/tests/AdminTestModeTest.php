<?php

declare(strict_types=1);

namespace Suawave\Tests;

use PHPUnit\Framework\TestCase;
use Suawave\HttpResponse;
use Suawave\HttpTransport;
use Suawave\TestMode;
use Suawave\Tests\Support\Config;
use Suawave\Tests\Support\Language;
use Suawave\Tests\Support\Loader;
use Suawave\Tests\Support\Registry;
use Suawave\Tests\Support\Response;
use Suawave\Tests\Support\Session;

if (!defined('DIR_EXTENSION')) {
    define('DIR_EXTENSION', dirname(__DIR__) . '/upload/extension/');
}
if (!defined('HTTP_CATALOG')) {
    define('HTTP_CATALOG', 'https://shop.example/');
}
require_once __DIR__ . '/Support/OpenCartStubs.php';
require_once DIR_EXTENSION . 'suawave/admin/controller/payment/suawave.php';

final class AdminTestModeController extends \Opencart\Admin\Controller\Extension\Suawave\Payment\Suawave
{
    public static HttpTransport $transport;

    protected function httpTransport(): HttpTransport
    {
        return self::$transport;
    }
}

final class AdminKeyTransport implements HttpTransport
{
    public array $requested = [];

    public function __construct(private readonly array $keys)
    {
    }

    public function get(string $url): HttpResponse
    {
        $this->requested[] = $url;
        foreach ($this->keys as $prefix => $key) {
            if (str_starts_with($url, $prefix)) {
                return new HttpResponse(200, (string) json_encode(['status' => 'success', 'pubkey' => $key]));
            }
        }
        return new HttpResponse(503, '{}');
    }
}

final class AdminTestModeTest extends TestCase
{
    private string $liveKey;
    private string $testKey;
    private object $settings;
    private Response $response;
    private Loader $loader;

    protected function setUp(): void
    {
        $this->liveKey = TestKeyPair::generate()->publicPem;
        $this->testKey = TestKeyPair::generate()->publicPem;
    }

    public function testSavingNormalizesBothOpenCart4023CleanedJsonKeys(): void
    {
        $this->transport();
        $json = $this->save([
            'payment_suawave_public_key' => trim(htmlspecialchars('"' . str_replace("\n", '\\n', $this->liveKey) . '"', ENT_COMPAT, 'UTF-8')),
            'payment_suawave_test_public_key' => trim(htmlspecialchars('"' . str_replace("\n", '\\r\\n', $this->testKey) . '"', ENT_COMPAT, 'UTF-8')),
        ]);
        $this->assertArrayHasKey('success', $json);
        $this->assertSame(trim($this->liveKey), $this->settings->saved[0]['payment_suawave_public_key']);
        $this->assertSame(trim($this->testKey), $this->settings->saved[0]['payment_suawave_test_public_key']);
    }

    public function testSavingWithTestModeOnFetchesTheTestKeyFromTheTestEnvironment(): void
    {
        $transport = $this->transport();

        $json = $this->save(['payment_suawave_test_mode' => '1', 'payment_suawave_public_key' => $this->liveKey]);

        $this->assertArrayHasKey('success', $json);
        $this->assertSame([TestMode::BASE_URL . '/pubkey/'], $transport->requested);
        $saved = $this->settings->saved[0];
        $this->assertSame('1', $saved['payment_suawave_test_mode']);
        $this->assertSame(trim($this->testKey), trim($saved['payment_suawave_test_public_key']));
        $this->assertSame('https://api.suawave.com', $saved['payment_suawave_base_url']);
        $this->assertSame(trim($this->liveKey), $saved['payment_suawave_public_key']);
    }

    public function testSavingWithTestModeOffKeepsTheTestKeyEmptyAndFetchesNothingFromTheTestEnvironment(): void
    {
        $transport = $this->transport();

        $json = $this->save(['payment_suawave_test_mode' => '0', 'payment_suawave_public_key' => $this->liveKey]);

        $this->assertArrayHasKey('success', $json);
        $this->assertSame([], $transport->requested);
        $this->assertSame('0', $this->settings->saved[0]['payment_suawave_test_mode']);
        $this->assertSame('', $this->settings->saved[0]['payment_suawave_test_public_key']);
    }

    public function testAnUnusableTestKeyIsRefused(): void
    {
        $this->transport();

        $json = $this->save(['payment_suawave_test_mode' => '1', 'payment_suawave_public_key' => $this->liveKey, 'payment_suawave_test_public_key' => 'not a key']);

        $this->assertStringStartsWith('error_test_public_key ', $json['error']);
        $this->assertSame([], $this->settings->saved);
    }

    public function testTheLiveKeyPastedAsTheTestKeyIsRefused(): void
    {
        $this->transport();

        $json = $this->save(['payment_suawave_test_mode' => '1', 'payment_suawave_public_key' => $this->liveKey, 'payment_suawave_test_public_key' => $this->liveKey]);

        $this->assertSame('error_test_public_key_same', $json['error']);
        $this->assertSame([], $this->settings->saved);
    }

    public function testAnUnreachableTestEnvironmentIsReportedWhenTheTestKeyIsEmpty(): void
    {
        AdminTestModeController::$transport = new AdminKeyTransport([]);

        $json = $this->save(['payment_suawave_test_mode' => '1', 'payment_suawave_public_key' => $this->liveKey]);

        $this->assertStringStartsWith('error_test_public_key_fetch ', $json['error']);
        $this->assertSame([], $this->settings->saved);
    }

    public function testTheSettingsPageShowsTheNoticeOnlyWhileTestModeIsOn(): void
    {
        $on = $this->index(['payment_suawave_test_mode' => '1']);
        $off = $this->index(['payment_suawave_test_mode' => '0']);
        $unset = $this->index([]);

        $this->assertSame('text_test_mode_notice', $on['test_mode_notice']);
        $this->assertTrue($on['payment_suawave_test_mode']);
        $this->assertSame('', $off['test_mode_notice']);
        $this->assertFalse($off['payment_suawave_test_mode']);
        $this->assertSame('', $unset['test_mode_notice']);
    }

    public function testTheTemplateCarriesTheTestModeFieldsAndNotice(): void
    {
        $template = (string) file_get_contents(DIR_EXTENSION . 'suawave/admin/view/template/payment/suawave.twig');
        $language = (string) file_get_contents(DIR_EXTENSION . 'suawave/admin/language/en-gb/payment/suawave.php');

        $this->assertStringContainsString('name="payment_suawave_test_mode"', $template);
        $this->assertStringContainsString('name="payment_suawave_test_public_key"', $template);
        $this->assertStringContainsString('{% if test_mode_notice %}', $template);
        $this->assertStringContainsString('https://testapi.suawave.com/pubkey/', $language);
    }

    private function transport(): AdminKeyTransport
    {
        $transport = new AdminKeyTransport([TestMode::BASE_URL . '/' => $this->testKey, 'https://api.suawave.com/' => $this->liveKey]);
        AdminTestModeController::$transport = $transport;
        return $transport;
    }

    private function save(array $post): array
    {
        $controller = $this->controller([], $post + [
            'payment_suawave_base_url' => 'https://api.suawave.com',
            'payment_suawave_ticker' => 'trc20/usdt',
            'payment_suawave_payout_address' => 'TPayout',
            'payment_suawave_external_origin' => 'https://shop.example',
            'payment_suawave_pending_status_id' => '1',
            'payment_suawave_paid_status_id' => '2',
        ]);
        $controller->save();
        return json_decode($this->response->output, true);
    }

    private function index(array $config): array
    {
        $this->controller($config, [])->index();
        return $this->loader->views['extension/suawave/payment/suawave'];
    }

    private function controller(array $config, array $post): AdminTestModeController
    {
        $registry = new Registry();
        $this->response = new Response();
        $this->settings = new class {
            public array $saved = [];

            public function editSetting(string $code, array $data): void
            {
                $this->saved[] = $data;
            }
        };
        $this->loader = new Loader($registry, [
            'extension/suawave/payment/suawave' => new class {
                public function install(): void
                {
                }
            },
            'setting/setting' => $this->settings,
            'localisation/order_status' => new class {
                public function getOrderStatuses(): array
                {
                    return [['order_status_id' => '1', 'name' => 'Pending'], ['order_status_id' => '2', 'name' => 'Processing']];
                }
            },
        ]);
        $registry->set('load', $this->loader);
        $registry->set('config', new Config($config));
        $registry->set('language', new Language([]));
        $registry->set('response', $this->response);
        $registry->set('session', new Session(['user_token' => 't']));
        $registry->set('request', (object) ['post' => $post]);
        $registry->set('user', new class {
            public function hasPermission(string $action, string $route): bool
            {
                return true;
            }
        });
        $registry->set('url', new class {
            public function link(string $route, string $args = ''): string
            {
                return $route;
            }
        });
        $registry->set('document', new class {
            public function setTitle(string $title): void
            {
            }
        });
        return new AdminTestModeController($registry);
    }
}
