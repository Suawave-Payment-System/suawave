<?php

declare(strict_types=1);

namespace Suawave\Payment\Observer;

use Suawave\Payment\Core\ExpectedPayment;
use Suawave\Payment\Model\AttemptOpener;
use Suawave\Payment\Model\Config;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

class CreatePaymentAddress implements ObserverInterface
{
    public function __construct(
        private readonly AttemptOpener $opener,
        private readonly Config $config
    ) {
    }

    public function execute(Observer $observer): void
    {
        $order = $observer->getEvent()->getOrder();
        $payment = $order->getPayment();
        if ($payment === null || $payment->getMethod() !== Config::METHOD_CODE) {
            return;
        }
        $opened = $this->opener->open($order, (string) $payment->getAdditionalInformation(Config::COIN_CHOICE_KEY));
        foreach (ExpectedPayment::attemptInfo($opened) as $key => $value) {
            $payment->setAdditionalInformation($key, $value);
        }
        if ($this->config->testMode((int) $order->getStoreId())) {
            $payment->setAdditionalInformation(Config::TEST_MODE_INFO_KEY, '1');
            $order->addCommentToStatusHistory((string) __(
                'Suawave test-mode order: created against the test environment %1 on mock chains. No real funds are involved; do not ship goods for it.',
                Config::TEST_BASE_URL
            ));
        }
    }
}
