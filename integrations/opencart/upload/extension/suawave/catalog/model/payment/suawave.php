<?php

namespace Opencart\Catalog\Model\Extension\Suawave\Payment;

require_once DIR_EXTENSION . 'suawave/system/library/suawave/autoload.php';

use Suawave\CurlTransport;
use Suawave\HttpTransport;
use Suawave\KeyStorage;
use Suawave\Networks;
use Suawave\OpenCartKeyStorage;
use Suawave\OpenCartOrderGateway;
use Suawave\OpenCartSettings;
use Suawave\Schema;

class Suawave extends \Opencart\System\Engine\Model
{
    public function getMethods(array $address = []): array
    {
        $this->load->language('extension/suawave/payment/suawave');

        if (!$this->config->get('payment_suawave_status')) {
            return [];
        }
        $settings = OpenCartSettings::fromConfig($this->config);
        $coins = $settings->coins();
        if ($coins === [] || !$this->ensureSchema() || !$this->hasKey($settings)) {
            return [];
        }

        $title = htmlspecialchars($settings->title(), ENT_QUOTES, 'UTF-8');
        $option = [];
        if (count($coins) === 1) {
            $option['suawave'] = ['code' => 'suawave.suawave', 'name' => $title];
        } else {
            foreach ($coins as $ticker => $label) {
                $code = OpenCartSettings::optionCode($ticker);
                $network = Networks::forTicker($ticker);
                $label = sprintf($this->language->get('text_network_option'), $label, $this->language->get('text_eta_' . $network), $this->language->get('text_fee_' . $network));
                $option[$code] = ['code' => 'suawave.' . $code, 'name' => htmlspecialchars($label, ENT_QUOTES, 'UTF-8')];
            }
        }

        return [
            'code' => 'suawave',
            'name' => '<img src="' . htmlspecialchars($this->logoUrl(), ENT_QUOTES, 'UTF-8') . '" alt="" style="height: 24px; width: 24px; vertical-align: middle; margin-right: 6px;"/>' . $title,
            'option' => $option,
            'sort_order' => $this->config->get('payment_suawave_sort_order'),
        ];
    }

    public function logoUrl(): string
    {
        $base = (string) ($this->config->get('config_url') ?: (defined('HTTP_SERVER') ? HTTP_SERVER : ''));
        return rtrim($base, '/') . '/extension/suawave/catalog/view/image/suawave.png';
    }

    public function getOrderAmounts(int $orderId): ?array
    {
        $query = $this->db->query(OpenCartOrderGateway::orderQuery(DB_PREFIX, $orderId));
        if ($query->num_rows === 0) {
            return null;
        }
        return [
            'total' => (string) $query->row['total'],
            'currency_value' => (string) $query->row['currency_value'],
            'currency_code' => (string) $query->row['currency_code'],
            'order_status_id' => (int) $query->row['order_status_id'],
            'decimal_place' => $query->row['decimal_place'] ?? null,
        ];
    }

    public function ensureSchema(): bool
    {
        try {
            (new Schema($this->db, DB_PREFIX))->ensureCurrent($this->config->get(Schema::MARKER));
            return true;
        } catch (\Throwable $failure) {
            $this->log->write('suawave: schema upgrade failed: ' . $failure->getMessage());
            return false;
        }
    }

    protected function httpTransport(): HttpTransport
    {
        return new CurlTransport();
    }

    protected function keyStorage(): KeyStorage
    {
        return new OpenCartKeyStorage($this->db, DB_PREFIX);
    }

    private function hasKey(OpenCartSettings $settings): bool
    {
        try {
            $keys = $settings->keys($this->httpTransport(), $this->keyStorage());
            $settings->adoptLegacyKey($keys);
            return $keys->ensure() !== '';
        } catch (\Throwable $failure) {
            $this->log->write('suawave: ' . $failure->getMessage());
            return false;
        }
    }
}
