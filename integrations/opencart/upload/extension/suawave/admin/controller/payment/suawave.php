<?php

namespace Opencart\Admin\Controller\Extension\Suawave\Payment;

require_once DIR_EXTENSION . 'suawave/system/library/suawave/autoload.php';

use Suawave\CurlTransport;
use Suawave\Decimal;
use Suawave\HttpTransport;
use Suawave\KeyStorage;
use Suawave\Networks;
use Suawave\OpenCartKeyStorage;
use Suawave\OpenCartPaymentStore;
use Suawave\OpenCartSettings;
use Suawave\PaymentRecord;
use Suawave\PaymentStore;
use Suawave\PaymentWindow;
use Suawave\Schema;

class Suawave extends \Opencart\System\Engine\Controller
{
    private const KEPT_KEYS = ['pending_status_id', 'paid_status_id', 'sort_order'];

    public function index(): void
    {
        $this->load->language('extension/suawave/payment/suawave');
        $this->document->setTitle($this->language->get('heading_title'));
        $this->ensureSchema();
        $token = 'user_token=' . $this->session->data['user_token'];

        $data['breadcrumbs'] = [
            ['text' => $this->language->get('text_home'), 'href' => $this->url->link('common/dashboard', $token)],
            ['text' => $this->language->get('text_extension'), 'href' => $this->url->link('marketplace/extension', $token . '&type=payment')],
            ['text' => $this->language->get('heading_title'), 'href' => $this->url->link('extension/suawave/payment/suawave', $token)],
        ];
        $data['save'] = $this->url->link('extension/suawave/payment/suawave.save', $token);
        $data['back'] = $this->url->link('marketplace/extension', $token . '&type=payment');
        $data['logo'] = '../extension/suawave/admin/view/image/suawave.png';

        $stored = [];
        foreach (['status', 'title', 'test_mode', 'payout_address', 'ticker'] as $key) {
            $stored['payment_suawave_' . $key] = $this->config->get('payment_suawave_' . $key);
        }
        foreach (Networks::ALL as $spec) {
            $stored['payment_suawave_' . $spec['field']] = $this->config->get('payment_suawave_' . $spec['field']);
        }
        $stored = OpenCartSettings::migrateLegacy($stored);
        $settings = new OpenCartSettings(static fn (string $key): mixed => $stored['payment_suawave_' . $key] ?? null);

        $data['payment_suawave_status'] = (bool) $stored['payment_suawave_status'];
        $data['payment_suawave_title'] = $settings->title();
        $data['payment_suawave_test_mode'] = $settings->testMode();
        $data['wallets'] = [];
        foreach (Networks::ALL as $network => $spec) {
            $data['wallets'][] = [
                'name' => 'payment_suawave_' . $spec['field'],
                'id' => str_replace('_', '-', $spec['field']),
                'label' => Networks::walletLabel($network),
                'value' => (string) ($stored['payment_suawave_' . $spec['field']] ?? ''),
                'placeholder' => $network === 'tron' ? 'T...' : '0x...',
            ];
        }
        $data['test_mode_notice'] = $settings->testMode() ? $this->language->get('text_test_mode_notice') : '';
        $data['key_notice'] = '';
        if ($settings->coins() !== []) {
            $data['key_notice'] = $this->keyNotice($settings);
        }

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
            $json['error']['warning'] = $this->language->get('error_permission');
        }

        $post = $this->request->post;
        $values = [
            'payment_suawave_status' => (string) ($post['payment_suawave_status'] ?? '0') === '1' ? '1' : '0',
            'payment_suawave_title' => trim((string) ($post['payment_suawave_title'] ?? '')),
            'payment_suawave_test_mode' => (string) ($post['payment_suawave_test_mode'] ?? '0') === '1' ? '1' : '0',
        ];
        if ($values['payment_suawave_title'] === '') {
            $values['payment_suawave_title'] = OpenCartSettings::DEFAULT_TITLE;
        }
        $any = false;
        foreach (Networks::ALL as $network => $spec) {
            $address = trim((string) ($post['payment_suawave_' . $spec['field']] ?? ''));
            $values['payment_suawave_' . $spec['field']] = $address;
            if ($address === '') {
                continue;
            }
            if (!Networks::isValidAddress($network, $address)) {
                $json['error'][$spec['field']] = $this->language->get('error_wallet_' . $network);
            }
            $any = true;
        }
        if (!$json && !$any) {
            $json['error']['warning'] = $this->language->get('error_no_wallet');
        }
        if (isset($json['error']) && !isset($json['error']['warning'])) {
            $json['error']['warning'] = $this->language->get('error_warning');
        }

        if (!$json) {
            $this->load->model('extension/suawave/payment/suawave');
            $this->model_extension_suawave_payment_suawave->install();
            $values[Schema::MARKER] = Schema::VERSION;
            $settings = new OpenCartSettings(static fn (string $key): mixed => $values['payment_suawave_' . $key] ?? null);
            $keys = $this->keysFor($settings);
            $keys->adopt((string) $this->config->get($settings->testMode() ? 'payment_suawave_test_public_key' : 'payment_suawave_public_key'));
            foreach (self::KEPT_KEYS as $key) {
                $values['payment_suawave_' . $key] = (string) $this->config->get('payment_suawave_' . $key);
            }
            foreach ($this->statusDefaults() as $key => $value) {
                if (trim($values['payment_suawave_' . $key]) === '') {
                    $values['payment_suawave_' . $key] = $value;
                }
            }
            $this->load->model('setting/setting');
            $this->model_setting_setting->editSetting('payment_suawave', $values);
            if ($keys->ensure() === '') {
                $json['error']['warning'] = sprintf($this->language->get('error_key_fetch'), self::minutes($keys->retryIn()));
            } else {
                $json['success'] = $this->language->get('text_success');
            }
        }

        $this->response->addHeader('Content-Type: application/json');
        $this->response->setOutput(json_encode($json));
    }

    public function order(): string
    {
        $this->load->language('extension/suawave/payment/suawave');
        $orderId = (int) ($this->request->get['order_id'] ?? 0);
        $store = $this->paymentStore();
        try {
            $this->ensureSchema();
            $record = $orderId > 0 ? ($store->findPaidByOrderId($orderId) ?? $store->findByOrderId($orderId)) : null;
        } catch (\Throwable $failure) {
            $this->log->write('suawave: ' . $failure->getMessage());
            $record = null;
        }
        if ($record === null) {
            return $this->load->view('extension/suawave/payment/suawave_order', ['payment' => null, 'text_none' => $this->language->get('text_order_none')]);
        }
        $zone = (string) $this->config->get('config_timezone');
        try {
            $timezone = new \DateTimeZone($zone !== '' ? $zone : 'UTC');
        } catch (\Exception) {
            $timezone = new \DateTimeZone('UTC');
        }
        $places = Decimal::displayPlaces($record->ticker);
        $symbol = Networks::symbol($record->ticker);
        $now = time();
        $state = match (true) {
            $record->status === PaymentRecord::PAID => 'paid',
            $record->status === PaymentRecord::SUPERSEDED => 'superseded',
            $record->status === PaymentRecord::DETECTED => 'detected',
            $record->isClosed($now) => 'closed',
            default => 'waiting',
        };
        $data = [
            'payment' => [
                'state' => $state,
                'state_text' => $this->language->get('text_state_' . $state),
                'coin' => Networks::coinLabel($record->ticker),
                'amount' => Decimal::display($record->amount, $places) . ' ' . $symbol,
                'received' => Decimal::display($record->received, $places) . ' ' . $symbol,
                'address' => $record->addressIn,
                'payout' => $record->payoutAddress,
                'quote' => $record->quote,
                'deadline' => $record->expiresAt === null ? '' : PaymentWindow::format($record->expiresAt, $timezone),
            ],
        ];
        foreach (['text_order_title', 'text_order_state', 'text_order_coin', 'text_order_amount', 'text_order_quote', 'text_order_received', 'text_order_address', 'text_order_deadline', 'text_order_payout'] as $key) {
            $data[$key] = $this->language->get($key);
        }
        $data['logo'] = '../extension/suawave/admin/view/image/suawave.png';
        return $this->load->view('extension/suawave/payment/suawave_order', $data);
    }

    protected function httpTransport(): HttpTransport
    {
        return new CurlTransport();
    }

    protected function keyStorage(): KeyStorage
    {
        return new OpenCartKeyStorage($this->db, DB_PREFIX);
    }

    protected function paymentStore(): PaymentStore
    {
        return new OpenCartPaymentStore($this->db, DB_PREFIX);
    }

    private function ensureSchema(): void
    {
        try {
            $this->load->model('extension/suawave/payment/suawave');
            $this->model_extension_suawave_payment_suawave->ensureSchema($this->config->get(Schema::MARKER));
        } catch (\Throwable $failure) {
            $this->log->write('suawave: schema upgrade failed: ' . $failure->getMessage());
        }
    }

    private function keyNotice(OpenCartSettings $settings): string
    {
        try {
            $keys = $this->keysFor($settings);
            $keys->adopt((string) $this->config->get($settings->testMode() ? 'payment_suawave_test_public_key' : 'payment_suawave_public_key'));
            if ($keys->current() !== '') {
                return '';
            }
            $wait = $keys->retryIn();
        } catch (\Throwable $failure) {
            $this->log->write('suawave: ' . $failure->getMessage());
            return $this->language->get('text_key_missing');
        }
        return $wait > 0 ? sprintf($this->language->get('text_key_retry'), self::minutes($wait)) : $this->language->get('text_key_missing');
    }

    private static function minutes(int $seconds): int
    {
        return max(1, (int) ceil($seconds / 60));
    }

    private function keysFor(OpenCartSettings $settings): \Suawave\CallbackKeys
    {
        return $settings->keys($this->httpTransport(), $this->keyStorage());
    }

    public function install(): void
    {
        if ($this->user->hasPermission('modify', 'extension/payment')) {
            $this->load->model('extension/suawave/payment/suawave');
            $this->model_extension_suawave_payment_suawave->install();
            $this->load->model('setting/setting');
            $stored = $this->model_setting_setting->getSetting('payment_suawave');
            $missing = false;
            foreach ($this->statusDefaults() + ['title' => OpenCartSettings::DEFAULT_TITLE] as $key => $value) {
                if (!isset($stored['payment_suawave_' . $key]) || $stored['payment_suawave_' . $key] === '') {
                    $stored['payment_suawave_' . $key] = $value;
                    $missing = true;
                }
            }
            if (($stored[Schema::MARKER] ?? null) !== Schema::VERSION) {
                $stored[Schema::MARKER] = Schema::VERSION;
                $missing = true;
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
