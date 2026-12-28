<?php

declare(strict_types=1);

namespace Suawave\Payment\Observer;

use Suawave\Payment\Model\Config;
use Magento\Framework\Event\Observer;
use Magento\Payment\Observer\AbstractDataAssignObserver;
use Magento\Quote\Api\Data\PaymentInterface;

class AssignCoin extends AbstractDataAssignObserver
{
    public const FIELD = 'suawave_ticker';

    public function execute(Observer $observer)
    {
        $additional = $this->readDataArgument($observer)->getData(PaymentInterface::KEY_ADDITIONAL_DATA);
        $chosen = is_array($additional) && is_string($additional[self::FIELD] ?? null)
            ? substr(strtolower(trim($additional[self::FIELD])), 0, 32)
            : '';
        $this->readPaymentModelArgument($observer)->setAdditionalInformation(Config::COIN_CHOICE_KEY, $chosen);
    }
}
