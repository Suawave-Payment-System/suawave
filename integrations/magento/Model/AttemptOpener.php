<?php

declare(strict_types=1);

namespace Suawave\Payment\Model;

use Suawave\Payment\Core\BelowMinimumException;
use Suawave\Payment\Core\Checkout;
use Suawave\Payment\Core\Decimal;
use Suawave\Payment\Core\GatewayException;
use Suawave\Payment\Core\Networks;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;
use Magento\Sales\Model\Order;

class AttemptOpener
{
    public function __construct(
        private readonly Config $config
    ) {
    }

    public function open(Order $order, string $preferredTicker = ''): array
    {
        $storeId = (int) $order->getStoreId();
        $reference = (string) $order->getIncrementId();
        $currency = (string) $order->getOrderCurrencyCode();
        $ticker = $this->config->pickCoin($preferredTicker, $storeId);
        if ($ticker === null && $preferredTicker !== '') {
            throw new LocalizedException(new Phrase(
                '%1 is not accepted by this shop at the moment. Please choose another coin or contact the shop.',
                [Networks::coinLabel($preferredTicker)]
            ));
        }
        if ($ticker === null) {
            throw new LocalizedException(new Phrase(
                'Suawave payments are temporarily unavailable. Please choose another payment method.'
            ));
        }
        try {
            return Checkout::open(
                $this->config->client($storeId),
                $ticker,
                $this->config->walletFor($ticker, $storeId),
                Decimal::fiat(Decimal::fromStorage($order->getGrandTotal()), $currency),
                $currency,
                fn (string $nonce): string => $this->config->callbackBaseUrl($storeId)
                    . '?' . http_build_query(['order' => $reference, 'nonce' => $nonce], '', '&', PHP_QUERY_RFC3986)
            );
        } catch (BelowMinimumException $failure) {
            throw new LocalizedException(new Phrase(
                'This order total is below the minimum amount accepted for crypto payments.'
            ));
        } catch (GatewayException | \InvalidArgumentException $failure) {
            throw new LocalizedException(new Phrase(
                'Suawave payments are temporarily unavailable. Please choose another payment method.'
            ));
        }
    }
}
