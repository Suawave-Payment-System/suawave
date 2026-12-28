<?php

namespace Opencart\Catalog\Controller\Extension\Suawave\Payment;

require_once DIR_EXTENSION . 'suawave/system/library/suawave/autoload.php';

use Suawave\CallbackProcessor;
use Suawave\CallbackRequest;
use Suawave\CheckoutService;
use Suawave\CurlTransport;
use Suawave\GatewayClient;
use Suawave\HttpTransport;
use Suawave\KeyStorage;
use Suawave\Networks;
use Suawave\OpenCartKeyStorage;
use Suawave\OpenCartOrderGateway;
use Suawave\OpenCartSettings;
use Suawave\ShopUrl;
use Suawave\ExpiryNotifier;
use Suawave\OpenCartPaymentStore;
use Suawave\PaymentPage;
use Suawave\PaymentStore;
use Suawave\PaymentRecord;
use Throwable;

class Suawave extends \Opencart\System\Engine\Controller
{
    public function index(): string
    {
        $this->load->language('extension/suawave/payment/suawave');
        if ($this->ensureSchema()) {
            $this->sweepExpired();
        }
        $data['confirm'] = $this->url->link('extension/suawave/payment/suawave.confirm', 'language=' . $this->config->get('config_language'));
        $data['status'] = $this->url->link('extension/suawave/payment/suawave.status', 'language=' . $this->config->get('config_language'));
        $data['success'] = $this->url->link('checkout/success', 'language=' . $this->config->get('config_language'));
        $ticker = $this->settings()->tickerForOrder((string) ($this->session->data['payment_method']['code'] ?? ''), $this->previousTicker((int) ($this->session->data['order_id'] ?? 0)));
        $data['coin'] = $ticker === '' ? '' : Networks::coinLabel($ticker);
        $data['title'] = $this->settings()->title();
        $this->load->model('extension/suawave/payment/suawave');
        $data['logo'] = $this->model_extension_suawave_payment_suawave->logoUrl();
        $data['qr_script'] = 'extension/suawave/catalog/view/javascript/qrcode.js';
        return $this->load->view('extension/suawave/payment/suawave', $data);
    }

    public function confirm(): void
    {
        $this->load->language('extension/suawave/payment/suawave');
        $json = [];

        $orderId = (int) ($this->session->data['order_id'] ?? 0);
        $method = (string) ($this->session->data['payment_method']['code'] ?? '');
        $this->load->model('extension/suawave/payment/suawave');
        $amounts = $orderId > 0 ? $this->model_extension_suawave_payment_suawave->getOrderAmounts($orderId) : null;
        $ticker = '';

        if (!$this->ensureSchema()) {
            $json['error'] = $this->language->get('error_gateway');
        } elseif ($amounts === null) {
            $json['error'] = $this->language->get('error_order');
        } elseif (!str_starts_with($method, 'suawave.')) {
            $json['error'] = $this->language->get('error_method');
        } else {
            $previous = $this->previousTicker($orderId);
            $ticker = $this->settings()->tickerForOrder($method, $previous);
            if ($ticker === '' && $previous !== null) {
                $json['error'] = sprintf($this->language->get('error_coin_removed'), Networks::coinLabel($previous));
            } elseif ($ticker === '') {
                $json['error'] = $this->language->get('error_coin');
            }
        }

        if (!$json) {
            try {
                $quote = OpenCartOrderGateway::quoteFor($amounts);
                $page = $this->paymentPage();
                $record = $this->checkoutService($ticker)->begin(
                    $orderId,
                    $quote,
                    fn (PaymentRecord $attempt, bool $replaced) => $this->recordAttemptHistory($orderId, $attempt, $replaced, $page)
                );
                $json = $page->confirmPayload($record, time());
            } catch (\RuntimeException | \InvalidArgumentException $failure) {
                $this->log->write('suawave: ' . $failure->getMessage());
                $json['error'] = $this->language->get('error_gateway');
            }
        }

        $this->response->addHeader('Content-Type: application/json');
        $this->response->setOutput(json_encode($json));
    }

    public function status(): void
    {
        $orderId = (int) ($this->session->data['order_id'] ?? 0);
        $record = null;
        if ($orderId > 0 && $this->ensureSchema()) {
            $this->sweepExpired();
            $store = $this->paymentStore();
            $record = $store->findPaidByOrderId($orderId) ?? $store->findByOrderId($orderId);
            if ($record !== null && $record->isOverdue(time())) {
                $this->expiryNotifier()->noteIfDue($record, time());
            }
        }
        $json = $this->paymentPage()->statusPayload($record, time());
        $this->response->addHeader('Content-Type: application/json');
        $this->response->setOutput(json_encode($json));
    }

    public function callback(): void
    {
        $request = CallbackRequest::fromServer($_SERVER, (string) file_get_contents('php://input'));
        if (!$this->ensureSchema()) {
            $this->respond(503, 'schema_unavailable');
            return;
        }
        $keys = $this->settings()->keys($this->httpTransport(), $this->keyStorage());
        try {
            $this->settings()->adoptLegacyKey($keys);
            $keys->ensure();
        } catch (Throwable $failure) {
            $this->log->write('suawave: callback key unavailable: ' . $failure->getMessage());
            $this->respond(503, 'no_public_key');
            return;
        }
        $this->load->model('checkout/order');
        $processor = new CallbackProcessor(
            $keys,
            ShopUrl::origin($this->shopUrl()),
            $this->paymentStore(),
            $this->orderGateway(),
            $this->testMode(),
            rtrim($this->settings()->value('external_origin'), '/')
        );
        $outcome = $processor->process($request);
        if ($outcome->httpStatus !== 200) {
            $this->log->write('suawave: callback refused: ' . $outcome->reason);
        }
        $this->respond($outcome->httpStatus, $outcome->body);
    }

    private function previousTicker(int $orderId): ?string
    {
        if ($orderId <= 0) {
            return null;
        }
        try {
            $store = $this->paymentStore();
            $record = $store->findPaidByOrderId($orderId) ?? $store->findByOrderId($orderId);
        } catch (Throwable $failure) {
            $this->log->write('suawave: ' . $failure->getMessage());
            return null;
        }
        return $record?->ticker;
    }

    private function recordAttemptHistory(int $orderId, PaymentRecord $attempt, bool $replaced, PaymentPage $page): void
    {
        if ($attempt->status === PaymentRecord::PAID) {
            return;
        }
        $this->load->model('extension/suawave/payment/suawave');
        $order = $this->model_extension_suawave_payment_suawave->getOrderAmounts($orderId);
        if ($order === null || $order['order_status_id'] === (int) $this->config->get('payment_suawave_paid_status_id')) {
            return;
        }
        $comment = $page->historyComment($attempt);
        if ($this->testMode()) {
            $comment = trim($this->language->get('text_test_order') . ' ' . $comment);
        }
        $this->load->model('checkout/order');
        if ($order['order_status_id'] === 0) {
            $this->model_checkout_order->addHistory($orderId, (int) $this->config->get('payment_suawave_pending_status_id'), $comment, $comment !== '');
        } elseif ($replaced && $comment !== '') {
            $this->model_checkout_order->addHistory($orderId, $order['order_status_id'], $comment, true);
        }
    }

    private function paymentPage(): PaymentPage
    {
        $this->load->language('extension/suawave/payment/suawave');
        $texts = [];
        foreach (['text_pay_before', 'text_closed', 'text_instruction', 'text_remaining', 'text_below_minimum', 'text_covered'] as $key) {
            $texts[$key] = $this->language->get($key);
        }
        $zone = (string) $this->config->get('config_timezone');
        try {
            $timezone = new \DateTimeZone($zone !== '' ? $zone : 'UTC');
        } catch (\Exception) {
            $timezone = new \DateTimeZone('UTC');
        }
        return new PaymentPage($texts, $timezone);
    }

    private function expiryNotifier(): ExpiryNotifier
    {
        $page = $this->paymentPage();
        return new ExpiryNotifier(
            $this->paymentStore(),
            $this->orderGateway(),
            fn (PaymentRecord $record): string => $page->closedText($record)
        );
    }

    private function sweepExpired(): void
    {
        try {
            $this->expiryNotifier()->sweep(time());
        } catch (\Throwable $failure) {
            $this->log->write('suawave: expiry sweep failed: ' . $failure->getMessage());
        }
    }

    private function respond(int $httpStatus, string $body): void
    {
        http_response_code($httpStatus);
        $this->response->addHeader('Content-Type: text/plain; charset=utf-8');
        $this->response->setOutput($body);
    }

    private function testMode(): bool
    {
        return $this->settings()->testMode();
    }

    private function settings(): OpenCartSettings
    {
        return OpenCartSettings::fromConfig($this->config);
    }

    private function orderGateway(): OpenCartOrderGateway
    {
        $this->load->model('checkout/order');
        return new OpenCartOrderGateway(
            $this->model_checkout_order,
            (int) $this->config->get('payment_suawave_paid_status_id'),
            $this->db,
            DB_PREFIX
        );
    }

    protected function ensureSchema(): bool
    {
        $this->load->model('extension/suawave/payment/suawave');
        return $this->model_extension_suawave_payment_suawave->ensureSchema();
    }

    protected function shopUrl(): string
    {
        return (string) ($this->config->get('config_url') ?: (defined('HTTP_SERVER') ? HTTP_SERVER : ''));
    }

    protected function keyStorage(): KeyStorage
    {
        return new OpenCartKeyStorage($this->db, DB_PREFIX);
    }

    protected function paymentStore(): PaymentStore
    {
        return new OpenCartPaymentStore($this->db, DB_PREFIX);
    }

    protected function httpTransport(): HttpTransport
    {
        return new CurlTransport();
    }

    private function checkoutService(string $ticker): CheckoutService
    {
        return new CheckoutService(
            new GatewayClient($this->settings()->baseUrl(), $this->httpTransport()),
            $this->paymentStore(),
            $ticker,
            $this->settings()->walletFor($ticker),
            ShopUrl::base($this->shopUrl()) . OpenCartSettings::CALLBACK_ROUTE
        );
    }
}
