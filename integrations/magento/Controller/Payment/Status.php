<?php

declare(strict_types=1);

namespace Suawave\Payment\Controller\Payment;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Controller\ResultInterface;
use Suawave\Payment\Core\ExpectedPayment;
use Suawave\Payment\Core\PaymentView;
use Suawave\Payment\Model\OrderResolver;

class Status implements HttpGetActionInterface
{
    public function __construct(
        private readonly RequestInterface $request,
        private readonly JsonFactory $results,
        private readonly OrderResolver $resolver
    ) {
    }

    public function execute(): ResultInterface
    {
        $result = $this->results->create()->setHeader('Cache-Control', 'private, no-store', true);
        $order = $this->resolver->resolve($this->request);
        if ($order === null) {
            return $result->setHttpResponseCode(404)->setData([]);
        }
        $info = $order->getPayment()->getAdditionalInformation();
        $payment = ExpectedPayment::fromInfo((string) $order->getIncrementId(), is_array($info) ? $info : []);
        if ($payment === null) {
            return $result->setHttpResponseCode(404)->setData([]);
        }
        return $result->setData(['revision' => PaymentView::revision($payment, time())]);
    }
}
