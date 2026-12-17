<?php

namespace Opencart\Admin\Controller\Extension\Suawave\Payment;

require_once DIR_EXTENSION . 'suawave/system/library/suawave/autoload.php';

use Suawave\CurlTransport;
use Suawave\GatewayClient;
use Suawave\GatewayException;
use Suawave\HttpTransport;
use Suawave\InvalidPublicKey;
use Suawave\SignatureVerifier;
use Suawave\TestMode;

class Suawave extends \Opencart\System\Engine\Controller
{
    private const SETTING_KEYS = [
        'status',
        'base_url',
        'ticker',
        'payout_address',
        'public_key',
        'external_origin',
        'order_currency',
        'pending_status_id',
        'paid_status_id',
        'sort_order',
        'test_mode',
        'test_public_key',
    ];

    public function index(): void
    {
        $this->load->language('extension/suawave/payment/suawave');
        $this->document->setTitle($this->language->get('heading_title'));
        $token = 'user_token=' . $this->session->data['user_token'];

        $data['breadcrumbs'] = [
            ['text' => $this->language->get('text_home'), 'href' => $this->url->link('common/dashboard', $token)],
            ['text' => $this->language->get('text_extension'), 'href' => $this->url->link('marketplace/extension', $token . '&type=payment')],
            ['text' => $this->language->get('heading_title'), 'href' => $this->url->link('extension/suawave/payment/suawave', $token)],
        ];
        $data['save'] = $this->url->link('extension/suawave/payment/suawave.save', $token);
        $data['back'] = $this->url->link('marketplace/extension', $token . '&type=payment');

        foreach (self::SETTING_KEYS as $key) {
            $data['payment_suawave_' . $key] = $this->config->get('payment_suawave_' . $key);
        }
        $statuses = $this->statusDefaults();
        $data['payment_suawave_pending_status_id'] = $statuses['pending_status_id'];
        $data['payment_suawave_paid_status_id'] = $statuses['paid_status_id'];
        if ($data['payment_suawave_base_url'] === null) {
            $data['payment_suawave_base_url'] = 'https://api.suawave.com';
        }
        if ($data['payment_suawave_ticker'] === null) {
            $data['payment_suawave_ticker'] = 'trc20/usdt';
        }
        if ($data['payment_suawave_order_currency'] === null) {
            $data['payment_suawave_order_currency'] = 'USD';
        }
        $data['payment_suawave_test_mode'] = TestMode::enabled($data['payment_suawave_test_mode']);
        $data['test_mode_notice'] = $data['payment_suawave_test_mode'] ? $this->language->get('text_test_mode_notice') : '';
        $data['callback_url'] = HTTP_CATALOG . 'index.php?route=extension/suawave/payment/suawave.callback';

        $this->load->model('localisation/order_status');
        $data['order_statuses'] = $this->model_localisation_order_status->getOrderStatuses();

        $data['header'] = $this->load->controller('common/header');
        $data['column_left'] = $this->load->controller('common/column_left');
        $data['footer'] = $this->load->controller('common/footer');

        $this->response->setOutput($this->load->view('extension/suawave/payment/suawave', $data));
    }

    public function save(): void
    {
        $this->load->language('extension/suawave/payment/suawave');
        $json = [];

        if (!$this->user->hasPermission('modify', 'extension/suawave/payment/suawave')) {
            $json['error'] = $this->language->get('error_permission');
        }

        $post = $this->request->post;
        $baseUrl = rtrim(trim((string) ($post['payment_suawave_base_url'] ?? '')), '/');
        if (!$json && !preg_match('#^https?://[^\s]+$#', $baseUrl)) {
            $json['error'] = $this->language->get('error_base_url');
        }
        if (!$json && trim((string) ($post['payment_suawave_ticker'] ?? '')) === '') {
            $json['error'] = $this->language->get('error_ticker');
        }
        if (!$json && trim((string) ($post['payment_suawave_payout_address'] ?? '')) === '') {
            $json['error'] = $this->language->get('error_payout_address');
        }
        if (!$json && !preg_match('#^https://[^\s/]+$#', rtrim(trim((string) ($post['payment_suawave_external_origin'] ?? '')), '/'))) {
            $json['error'] = $this->language->get('error_external_origin');
        }

        $publicKey = \Suawave\PublicKey::normalize((string) ($post['payment_suawave_public_key'] ?? ''));
        if (!$json && $publicKey === '') {
            try {
                $publicKey = (new GatewayClient($baseUrl, $this->httpTransport()))->publicKey();
            } catch (GatewayException $failure) {
                $json['error'] = $this->language->get('error_public_key_fetch') . ' ' . $failure->getMessage();
            }
        }
        if (!$json) {
            try {
                new SignatureVerifier($publicKey);
            } catch (InvalidPublicKey $failure) {
                $json['error'] = $this->language->get('error_public_key') . ' ' . $failure->getMessage();
            }
        }

        $testMode = TestMode::enabled($post['payment_suawave_test_mode'] ?? '0');
        $testPublicKey = \Suawave\PublicKey::normalize((string) ($post['payment_suawave_test_public_key'] ?? ''));
        if (!$json && $testMode && $testPublicKey === '') {
            try {
                $testPublicKey = (new GatewayClient(TestMode::BASE_URL, $this->httpTransport()))->publicKey();
            } catch (GatewayException $failure) {
                $json['error'] = $this->language->get('error_test_public_key_fetch') . ' ' . $failure->getMessage();
            }
        }
        if (!$json && $testPublicKey !== '') {
            try {
                new SignatureVerifier($testPublicKey);
            } catch (InvalidPublicKey $failure) {
                $json['error'] = $this->language->get('error_test_public_key') . ' ' . $failure->getMessage();
            }
        }
        if (!$json && $testPublicKey !== '' && trim($testPublicKey) === trim($publicKey)) {
            $json['error'] = $this->language->get('error_test_public_key_same');
        }

        if (!$json) {
            $post['payment_suawave_base_url'] = $baseUrl;
            $post['payment_suawave_public_key'] = $publicKey;
            $post['payment_suawave_test_mode'] = $testMode ? '1' : '0';
            $post['payment_suawave_test_public_key'] = $testPublicKey;
            $post['payment_suawave_external_origin'] = rtrim(trim((string) $post['payment_suawave_external_origin']), '/');
            $this->load->model('extension/suawave/payment/suawave');
            $this->model_extension_suawave_payment_suawave->install();
            foreach ($this->statusDefaults() as $key => $value) {
                if (trim((string) ($post['payment_suawave_' . $key] ?? '')) === '') {
                    $post['payment_suawave_' . $key] = $value;
                }
            }
            $this->load->model('setting/setting');
            $this->model_setting_setting->editSetting('payment_suawave', $post);
            $json['success'] = $this->language->get('text_success');
        }

        $this->response->addHeader('Content-Type: application/json');
        $this->response->setOutput(json_encode($json));
    }

    protected function httpTransport(): HttpTransport
    {
        return new CurlTransport();
    }

    public function install(): void
    {
        if ($this->user->hasPermission('modify', 'extension/payment')) {
            $this->load->model('extension/suawave/payment/suawave');
            $this->model_extension_suawave_payment_suawave->install();
            $this->load->model('setting/setting');
            $stored = $this->model_setting_setting->getSetting('payment_suawave');
            $missing = false;
            foreach ($this->statusDefaults() as $key => $value) {
                if (!isset($stored['payment_suawave_' . $key]) || $stored['payment_suawave_' . $key] === '') {
                    $stored['payment_suawave_' . $key] = $value;
                    $missing = true;
                }
            }
            if ($missing) {
                $this->model_setting_setting->editSetting('payment_suawave', $stored);
            }
        }
    }

    protected function statusDefaults(): array
    {
        $pending = $this->config->get('payment_suawave_pending_status_id');
        $paid = $this->config->get('payment_suawave_paid_status_id');
        if ($pending === null || $pending === '') {
            $pending = $this->config->get('config_order_status_id');
        }
        if ($paid === null || $paid === '') {
            $paid = $this->processingStatusId();
        }
        return [
            'pending_status_id' => $pending === null || $pending === false ? '' : (string) $pending,
            'paid_status_id' => $paid === null || $paid === false ? '' : (string) $paid,
        ];
    }

    protected function processingStatusId(): mixed
    {
        $this->load->model('localisation/order_status');
        $statuses = $this->model_localisation_order_status->getOrderStatuses();
        foreach (is_array($statuses) ? $statuses : [] as $status) {
            if (strcasecmp(trim((string) ($status['name'] ?? '')), 'Processing') === 0) {
                return $status['order_status_id'];
            }
        }
        $processing = $this->config->get('config_processing_status');
        return is_array($processing) ? reset($processing) : $processing;
    }

    public function uninstall(): void
    {
        if ($this->user->hasPermission('modify', 'extension/payment')) {
            $this->load->model('extension/suawave/payment/suawave');
            $this->model_extension_suawave_payment_suawave->uninstall();
        }
    }
}
