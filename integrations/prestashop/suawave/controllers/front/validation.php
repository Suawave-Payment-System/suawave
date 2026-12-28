<?php

declare(strict_types=1);

if (!defined('_PS_VERSION_')) {
    exit;
}

use Suawave\CoinUnavailable;
use Suawave\GatewayException;
use Suawave\PrestashopOrderGateway;
use Suawave\PrestashopRuntime;
use Suawave\Quote;

class SuawaveValidationModuleFrontController extends ModuleFrontController
{
    public function postProcess(): void
    {
        if (!$this->module->active || !PrestashopRuntime::isConfigured()) {
            Tools::redirect($this->context->link->getPageLink('order', true, null, ['step' => 1]));
        }
        $orderId = (int) Tools::getValue('id_order');
        if ($orderId > 0) {
            $this->resumeOrder(new Order($orderId), (string) Tools::getValue('key'));
            return;
        }
        $cart = $this->context->cart;
        if ($cart->id_customer == 0
            || $cart->id_address_delivery == 0
            || $cart->id_address_invoice == 0
        ) {
            Tools::redirect($this->context->link->getPageLink('order', true, null, ['step' => 1]));
        }
        $currency = new Currency((int) $cart->id_currency);
        $customer = new Customer((int) $cart->id_customer);
        if (!Validate::isLoadedObject($customer)) {
            Tools::redirect($this->context->link->getPageLink('order', true, null, ['step' => 1]));
        }
        $existing = (int) Order::getIdByCartId((int) $cart->id);
        if ($existing > 0) {
            $this->resumeOrder(new Order($existing), (string) $customer->secure_key);
            return;
        }

        $ticker = $this->chosenCoin();
        if ($ticker === '') {
            Tools::redirect($this->context->link->getPageLink('order', true, null, ['step' => 3]));
        }
        $total = $cart->getOrderTotal(true, Cart::BOTH);

        try {
            $record = PrestashopRuntime::checkout()->begin((int) $cart->id, $ticker, Quote::fromAmount((float) $total, (int) $currency->precision, (string) $currency->iso_code));
        } catch (GatewayException $failure) {
            PrestaShopLogger::addLog('suawave: ' . $failure->getMessage(), 3);
            $this->errors[] = $this->trans('The crypto payment could not be started. Please try again or choose another payment method.', [], 'Modules.Suawave.Shop');
            $this->redirectWithNotifications($this->context->link->getPageLink('order', true, null, ['step' => 3]));
            return;
        }

        $this->module->validateOrder(
            (int) $cart->id,
            (int) PrestashopRuntime::setting(PrestashopRuntime::AWAITING_STATE),
            $total,
            PrestashopRuntime::labels()->open($record->expiresAt),
            null,
            [],
            (int) $currency->id,
            false,
            $customer->secure_key
        );
        PrestashopRuntime::checkout()->attachOrder($record, (int) $this->module->currentOrder);

        Tools::redirect($this->confirmationLink((int) $cart->id, (int) $this->module->currentOrder, (string) $customer->secure_key));
    }

    private function chosenCoin(): string
    {
        $coins = PrestashopRuntime::coins();
        $chosen = (string) Tools::getValue('coin');
        if (isset($coins[$chosen])) {
            return $chosen;
        }
        return count($coins) === 1 ? (string) array_key_first($coins) : '';
    }

    private function resumeOrder(Order $order, string $key): void
    {
        if (!Validate::isLoadedObject($order)
            || $order->module !== $this->module->name
            || $key === ''
            || !hash_equals((string) $order->secure_key, $key)
        ) {
            Tools::redirect($this->context->link->getPageLink('index', true));
        }
        $link = $this->confirmationLink((int) $order->id_cart, (int) $order->id, (string) $order->secure_key);
        if ((int) $order->getCurrentState() !== (int) PrestashopRuntime::setting(PrestashopRuntime::AWAITING_STATE)) {
            Tools::redirect($link);
        }
        try {
            $quote = PrestashopOrderGateway::quoteOf($order);
            if ($quote === null) {
                throw new GatewayException('the total of order ' . (int) $order->id . ' cannot be quoted');
            }
            $record = PrestashopRuntime::checkout()->resume((int) $order->id_cart, $quote);
            if ($record !== null && $record->orderId !== (int) $order->id) {
                PrestashopRuntime::checkout()->attachOrder($record, (int) $order->id);
            }
        } catch (CoinUnavailable $failure) {
            PrestaShopLogger::addLog('suawave: order ' . (int) $order->id . ' cannot be renewed: ' . $failure->getMessage(), 3);
            $this->errors[] = $this->trans('The coin chosen for this order is no longer accepted by the shop, so a new payment address cannot be created. Please contact the shop.', [], 'Modules.Suawave.Shop');
            $this->redirectWithNotifications($link);
            return;
        } catch (GatewayException $failure) {
            PrestaShopLogger::addLog('suawave: ' . $failure->getMessage(), 3);
            $this->errors[] = $this->trans('A new payment address could not be created. Please try again later or contact the shop.', [], 'Modules.Suawave.Shop');
            $this->redirectWithNotifications($link);
            return;
        }
        Tools::redirect($link);
    }

    private function confirmationLink(int $cartId, int $orderId, string $key): string
    {
        return $this->context->link->getPageLink('order-confirmation', true, null, [
            'id_cart' => $cartId,
            'id_module' => (int) $this->module->id,
            'id_order' => $orderId,
            'key' => $key,
        ]);
    }
}
