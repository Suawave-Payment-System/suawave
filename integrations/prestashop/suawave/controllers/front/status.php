<?php

declare(strict_types=1);

if (!defined('_PS_VERSION_')) {
    exit;
}

use Suawave\PrestashopRuntime;

class SuawaveStatusModuleFrontController extends ModuleFrontController
{
    public $auth = false;
    public $ajax = true;

    public function displayAjax(): void
    {
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: private, no-store');
        $orderId = (int) Tools::getValue('id_order');
        $key = Tools::getValue('key');
        $order = new Order($orderId);
        if (!is_string($key) || $key === '' || !Validate::isLoadedObject($order)
            || $order->module !== $this->module->name || !hash_equals((string) $order->secure_key, $key)
        ) {
            http_response_code(404);
            echo '{}';
            return;
        }
        $record = PrestashopRuntime::store()->findForDisplay($orderId);
        if ($record === null) {
            http_response_code(404);
            echo '{}';
            return;
        }
        echo json_encode(['revision' => $record->revision(time())]);
    }
}
