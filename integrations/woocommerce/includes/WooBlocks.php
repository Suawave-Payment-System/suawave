<?php

declare(strict_types=1);

namespace Suawave;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

if (!defined('ABSPATH')) {
    exit;
}

final class WooBlocks extends AbstractPaymentMethodType
{
    public const HANDLE = 'suawave-blocks';

    protected $name = WooOrderStore::GATEWAY_ID;

    private string $pluginFile;

    public function __construct(string $pluginFile)
    {
        $this->pluginFile = $pluginFile;
    }

    public function initialize(): void
    {
        $this->settings = Config::all();
    }

    public function is_active(): bool
    {
        return $this->get_setting('enabled') === 'yes';
    }

    public function get_payment_method_script_handles(): array
    {
        $path = dirname($this->pluginFile) . '/assets/blocks.js';
        wp_register_script(
            self::HANDLE,
            plugins_url('assets/blocks.js', $this->pluginFile),
            ['wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities'],
            is_file($path) ? (string) filemtime($path) : '1.1.2',
            true
        );
        return [self::HANDLE];
    }

    public function get_payment_method_data(): array
    {
        $coins = [];
        foreach (Networks::coins($this->settings) as $ticker => $label) {
            $coins[] = ['value' => $ticker, 'label' => Networks::checkoutLabel($ticker, $label)];
        }
        return [
            'title' => $this->get_setting('title', Config::DEFAULT_TITLE),
            'description' => $this->get_setting('description', Config::DEFAULT_DESCRIPTION),
            'supports' => WooGateway::SUPPORTS,
            'coins' => $coins,
            'field' => WooGateway::COIN_FIELD,
            'logo' => plugins_url(WooGateway::LOGO, $this->pluginFile),
            'chooseLabel' => __('Pay with', 'suawave-payments'),
        ];
    }
}
