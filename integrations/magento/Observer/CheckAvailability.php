<?php

declare(strict_types=1);

namespace Suawave\Payment\Observer;

use Suawave\Payment\Core\PublicKeyProviderInterface;
use Suawave\Payment\Model\Config;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

class CheckAvailability implements ObserverInterface
{
    public function __construct(
        private readonly Config $config,
        private readonly PublicKeyProviderInterface $keys
    ) {
    }

    public function execute(Observer $observer): void
    {
        $event = $observer->getEvent();
        $method = $event->getMethodInstance();
        $result = $event->getResult();
        if ($method === null || $result === null || $method->getCode() !== Config::METHOD_CODE) {
            return;
        }
        if (!$result->getData('is_available')) {
            return;
        }
        $quote = $event->getQuote();
        $storeId = $quote === null ? null : (int) $quote->getStoreId();
        if ($this->config->coins($storeId) === [] || $this->keys->pinned() === '') {
            $result->setData('is_available', false);
        }
    }
}
