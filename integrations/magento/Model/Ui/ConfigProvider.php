<?php

declare(strict_types=1);

namespace Suawave\Payment\Model\Ui;

use Suawave\Payment\Model\Config;
use Suawave\Payment\Core\Networks;
use Magento\Checkout\Model\ConfigProviderInterface;
use Magento\Framework\View\Asset\Repository;
use Magento\Store\Model\StoreManagerInterface;

class ConfigProvider implements ConfigProviderInterface
{
    public const LOGO = 'Suawave_Payment::images/suawave-logo.png';

    public function __construct(
        private readonly Config $config,
        private readonly Repository $assets,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    public function getConfig()
    {
        $storeId = (int) $this->storeManager->getStore()->getId();
        $coins = [];
        foreach ($this->config->coins($storeId) as $ticker => $label) {
            $coins[] = ['value' => $ticker, 'label' => Networks::checkoutLabel($ticker, $label)];
        }
        return [
            'payment' => [
                Config::METHOD_CODE => [
                    'coins' => $coins,
                    'logo' => $this->assets->getUrlWithParams(self::LOGO, ['_secure' => true]),
                ],
            ],
        ];
    }
}
