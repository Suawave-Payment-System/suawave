<?php

declare(strict_types=1);

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once __DIR__ . '/src/autoload.php';

use Suawave\AdminOrderView;
use Suawave\GatewayException;
use Suawave\InstructionsView;
use Suawave\Networks;
use Suawave\PaymentRecord;
use Suawave\PaymentWindow;
use Suawave\PrestashopRuntime;
use Suawave\Schema;
use PrestaShop\PrestaShop\Core\Payment\PaymentOption;

class Suawave extends PaymentModule
{
    public function __construct()
    {
        $this->name = 'suawave';
        $this->tab = 'payments_gateways';
        $this->version = '1.1.1';
        $this->author = 'Suawave';
        $this->need_instance = 0;
        $this->bootstrap = true;
        $this->ps_versions_compliancy = ['min' => '1.7.7.0', 'max' => _PS_VERSION_];
        parent::__construct();
        $this->displayName = $this->trans('Suawave', [], 'Modules.Suawave.Admin');
        $this->description = $this->trans('Accept USDT and USDC payments straight to your own wallet. Enter your wallet address, nothing else to set up.', [], 'Modules.Suawave.Admin');
    }

    public function install(): bool
    {
        return parent::install()
            && $this->registerHook('paymentOptions')
            && $this->registerHook('paymentReturn')
            && $this->registerHook('displayOrderDetail')
            && $this->registerHook('actionCronJob')
            && $this->registerHook('displayAdminOrderSide')
            && $this->createTables()
            && $this->createAwaitingState();
    }

    public function enable($force_all = false)
    {
        return parent::enable($force_all) && $this->upgradeTables() && $this->upgradeHooks();
    }

    public function upgradeHooks(): bool
    {
        PrestashopRuntime::migrateLegacy();
        return $this->isRegisteredInHook('displayAdminOrderSide') || $this->registerHook('displayAdminOrderSide');
    }

    public function uninstall(): bool
    {
        foreach (array_merge([
            PrestashopRuntime::TITLE,
            PrestashopRuntime::WALLET_TRON,
            PrestashopRuntime::WALLET_BSC,
            PrestashopRuntime::WALLET_ETH,
            PrestashopRuntime::TEST_MODE,
            PrestashopRuntime::LIVE_KEY,
            PrestashopRuntime::TEST_KEY,
            PrestashopRuntime::LIVE_KEY_CANDIDATE,
            PrestashopRuntime::TEST_KEY_CANDIDATE,
            PrestashopRuntime::SCHEMA,
            PrestashopRuntime::LEGACY_ORIGIN,
        ], PrestashopRuntime::LEGACY) as $name) {
            Configuration::deleteByName($name);
        }
        return parent::uninstall();
    }

    public function hookPaymentOptions(array $params): array
    {
        if (!$this->active || !PrestashopRuntime::isConfigured()) {
            return [];
        }
        $this->sweepExpired();
        if (PrestashopRuntime::keys()->current() === '') {
            return [];
        }
        $coins = PrestashopRuntime::coins();
        $title = PrestashopRuntime::title();
        $logo = Media::getMediaPath(_PS_MODULE_DIR_ . $this->name . '/views/img/checkout.png');
        $options = [];
        foreach ($coins as $ticker => $label) {
            $option = new PaymentOption();
            $option->setModuleName($this->name)
                ->setCallToActionText(count($coins) === 1 ? $title : sprintf('%s: %s (%s)', $title, $label, $this->networkHint($ticker)))
                ->setLogo($logo)
                ->setAction($this->context->link->getModuleLink($this->name, 'validation', ['coin' => $ticker], true));
            $options[] = $option;
        }
        return $options;
    }

    public function hookPaymentReturn(array $params): string
    {
        if (!$this->active || !isset($params['order']) || $params['order']->module !== $this->name) {
            return '';
        }
        return $this->renderInstructions($params['order']);
    }

    public function hookDisplayOrderDetail(array $params): string
    {
        if (!$this->active || !isset($params['order']) || $params['order']->module !== $this->name) {
            return '';
        }
        return $this->renderInstructions($params['order']);
    }

    public function hookDisplayAdminOrderSide(array $params): string
    {
        $order = new Order((int) ($params['id_order'] ?? 0));
        if (!Validate::isLoadedObject($order) || $order->module !== $this->name) {
            return '';
        }
        $record = PrestashopRuntime::store()->findForDisplay((int) $order->id);
        if ($record === null) {
            return '';
        }
        $this->context->smarty->assign(AdminOrderView::variables($record, $this->deadlineLabel($record->expiresAt), time()));
        return $this->display(__FILE__, 'views/templates/hook/admin_order.tpl');
    }

    public function hookActionCronJob(): void
    {
        $this->sweepExpired();
    }

    public function deadlineLabel(?int $expiresAt): string
    {
        if ($expiresAt === null) {
            return '';
        }
        return PaymentWindow::format($expiresAt, PrestashopRuntime::zone());
    }

    private function renderInstructions(Order $order): string
    {
        $record = PrestashopRuntime::store()->findForDisplay((int) $order->id);
        if ($record === null) {
            return '';
        }
        $now = time();
        if ($record->isOverdue($now)) {
            PrestashopRuntime::expiry($this->expiryNote())->noteIfDue($record, $now);
        }
        $retry = (int) $order->getCurrentState() === (int) PrestashopRuntime::setting(PrestashopRuntime::AWAITING_STATE);
        $vars = InstructionsView::variables(
            $record,
            (int) $order->id,
            (string) $order->reference,
            $this->deadlineLabel($record->expiresAt),
            $now,
            fn (PaymentRecord $shown, string $amount): string => $this->qrFor($shown, $amount),
            $retry ? $this->context->link->getModuleLink($this->name, 'validation', [], true) : '',
            $retry ? (string) $order->secure_key : ''
        );
        $vars['suawave_eta'] = $this->networkEta($record->ticker);
        $vars['suawave_poll_url'] = $vars['suawave_paid'] ? '' : $this->context->link->getModuleLink($this->name, 'status', [
            'id_order' => (int) $order->id,
            'key' => (string) $order->secure_key,
        ], true);
        if ($vars['suawave_poll_url'] !== '') {
            $this->context->controller->registerJavascript(
                'module-suawave-payment-status',
                'modules/' . $this->name . '/views/js/payment-status.js',
                ['position' => 'bottom']
            );
        }
        $this->context->smarty->assign($vars);
        return $this->fetch('module:suawave/views/templates/hook/payment_return.tpl');
    }

    private function networkEta(string $ticker): string
    {
        return match (Networks::forTicker($ticker)) {
            'tron' => $this->trans('about 1 minute', [], 'Modules.Suawave.Shop'),
            'bsc' => $this->trans('under 1 minute', [], 'Modules.Suawave.Shop'),
            'eth' => $this->trans('15–20 minutes', [], 'Modules.Suawave.Shop'),
            default => $this->trans('a few minutes', [], 'Modules.Suawave.Shop'),
        };
    }

    private function networkHint(string $ticker): string
    {
        $fees = match (Networks::forTicker($ticker)) {
            'bsc' => $this->trans('typically low network fees', [], 'Modules.Suawave.Shop'),
            'eth' => $this->trans('often higher network fees', [], 'Modules.Suawave.Shop'),
            default => $this->trans('network fees vary by wallet', [], 'Modules.Suawave.Shop'),
        };
        return $this->networkEta($ticker) . ', ' . $fees;
    }

    private function sweepExpired(): void
    {
        try {
            PrestashopRuntime::expiry($this->expiryNote())->sweep(time());
        } catch (Throwable $failure) {
            PrestaShopLogger::addLog('suawave: expiry sweep failed: ' . $failure->getMessage(), 3);
        }
    }

    private function expiryNote(): string
    {
        return $this->trans('The Suawave payment window closed without a confirmed payment. The deposit address is no longer shown to the customer.', [], 'Modules.Suawave.Shop');
    }

    public function getContent(): string
    {
        $messages = '';
        if (!$this->upgradeTables() || !$this->upgradeHooks()) {
            $messages .= $this->displayError($this->trans('The Suawave tables could not be upgraded, see the shop log.', [], 'Modules.Suawave.Admin'));
        }
        if (Tools::isSubmit('submitSuawave')) {
            $messages .= $this->saveSettings();
        }
        if (!PrestashopRuntime::isConfigured()) {
            $messages .= $this->displayWarning($this->trans('Enter at least one wallet address. The payment method stays hidden at checkout until then.', [], 'Modules.Suawave.Admin'));
        } else {
            $messages .= $this->keyWarning();
        }
        if (PrestashopRuntime::isTestMode()) {
            $messages .= $this->displayWarning($this->trans('Test mode is on: payments run on the Suawave test environment, no real money moves. Turn it off before taking real payments.', [], 'Modules.Suawave.Admin'));
        }
        return $messages . $this->renderForm();
    }

    private function keyWarning(): string
    {
        $keys = PrestashopRuntime::keys();
        if ($keys->stored() !== '') {
            return '';
        }
        $address = PrestashopRuntime::apiBaseUrl() . '/pubkey/';
        $retry = $keys->retryIn();
        if ($retry > 0) {
            return $this->displayWarning(sprintf(
                $this->trans('The Suawave signing key could not be fetched from %s yet. The payment method stays hidden at checkout until it is fetched. The shop tries again by itself in %d minutes; check that the shop can reach that address.', [], 'Modules.Suawave.Admin'),
                $address,
                (int) ceil($retry / 60)
            ));
        }
        return $this->displayWarning(sprintf($this->trans('The Suawave signing key could not be fetched from %s. The payment method stays hidden at checkout until it is fetched. Check that the shop can reach that address, then save again.', [], 'Modules.Suawave.Admin'), $address));
    }

    private function qrFor(PaymentRecord $record, string $amount): string
    {
        try {
            return PrestashopRuntime::client()->qrCode($record->ticker, $record->addressIn, $amount);
        } catch (GatewayException) {
            return '';
        }
    }

    private function saveSettings(): string
    {
        $wallets = [];
        foreach (array_keys(Networks::ALL) as $network) {
            $value = trim((string) Tools::getValue(PrestashopRuntime::walletSetting($network)));
            if ($value !== '' && !Networks::isValidAddress($network, $value)) {
                return $this->displayError(sprintf(
                    $this->trans('%s: this is not a valid address. %s', [], 'Modules.Suawave.Admin'),
                    Networks::walletLabel($network),
                    $network === 'tron' ? $this->trans('A TRON address starts with T and has 34 characters.', [], 'Modules.Suawave.Admin') : $this->trans('The address starts with 0x followed by 40 hexadecimal characters. Paste it all in lower case, or exactly as your wallet shows it: mixed upper and lower case must match the address checksum (EIP-55).', [], 'Modules.Suawave.Admin')
                ));
            }
            $wallets[$network] = $value;
        }
        if (implode('', $wallets) === '') {
            return $this->displayError($this->trans('Enter at least one wallet address.', [], 'Modules.Suawave.Admin'));
        }
        $title = trim((string) Tools::getValue(PrestashopRuntime::TITLE));
        foreach ($wallets as $network => $value) {
            Configuration::updateValue(PrestashopRuntime::walletSetting($network), $value);
        }
        Configuration::updateValue(PrestashopRuntime::TITLE, $title !== '' ? mb_substr($title, 0, 128) : PrestashopRuntime::DEFAULT_TITLE);
        Configuration::updateValue(PrestashopRuntime::TEST_MODE, (string) Tools::getValue(PrestashopRuntime::TEST_MODE) === '1' ? '1' : '0');
        PrestashopRuntime::keys()->ensure();
        return $this->displayConfirmation($this->trans('Settings saved.', [], 'Modules.Suawave.Admin'));
    }

    private function renderForm(): string
    {
        $inputs = [[
            'type' => 'text', 'name' => PrestashopRuntime::TITLE,
            'label' => $this->trans('Title', [], 'Modules.Suawave.Admin'),
            'desc' => $this->trans('The name of the payment method at checkout.', [], 'Modules.Suawave.Admin'),
        ]];
        foreach (array_keys(Networks::ALL) as $network) {
            $inputs[] = [
                'type' => 'text', 'name' => PrestashopRuntime::walletSetting($network),
                'label' => Networks::walletLabel($network),
                'desc' => $this->trans('The wallet that receives the money. Leave empty if you do not accept this network.', [], 'Modules.Suawave.Admin'),
            ];
        }
        $inputs[] = [
            'type' => 'switch', 'name' => PrestashopRuntime::TEST_MODE,
            'label' => $this->trans('Test mode', [], 'Modules.Suawave.Admin'), 'is_bool' => true,
            'desc' => $this->trans('Try the checkout on the Suawave test environment, no real money moves.', [], 'Modules.Suawave.Admin'),
            'values' => [
                ['id' => 'suawave_test_mode_on', 'value' => 1, 'label' => $this->trans('Yes', [], 'Admin.Global')],
                ['id' => 'suawave_test_mode_off', 'value' => 0, 'label' => $this->trans('No', [], 'Admin.Global')],
            ],
        ];
        $form = [
            'form' => [
                'legend' => ['title' => $this->trans('Suawave', [], 'Modules.Suawave.Admin'), 'icon' => 'icon-money'],
                'input' => $inputs,
                'submit' => ['title' => $this->trans('Save', [], 'Admin.Actions')],
            ],
        ];
        $helper = new HelperForm();
        $helper->module = $this;
        $helper->table = $this->table;
        $helper->default_form_language = (int) Configuration::get('PS_LANG_DEFAULT');
        $helper->identifier = $this->identifier;
        $helper->submit_action = 'submitSuawave';
        $helper->currentIndex = $this->context->link->getAdminLink('AdminModules', false)
            . '&configure=' . $this->name . '&tab_module=' . $this->tab . '&module_name=' . $this->name;
        $helper->token = Tools::getAdminTokenLite('AdminModules');
        $values = [
            PrestashopRuntime::TITLE => PrestashopRuntime::title(),
            PrestashopRuntime::TEST_MODE => PrestashopRuntime::isTestMode() ? 1 : 0,
        ];
        foreach (array_keys(Networks::ALL) as $network) {
            $name = PrestashopRuntime::walletSetting($network);
            $values[$name] = Tools::isSubmit('submitSuawave') ? trim((string) Tools::getValue($name)) : PrestashopRuntime::setting($name);
        }
        $helper->fields_value = $values;
        return $helper->generateForm([$form]);
    }

    private function createTables(): bool
    {
        try {
            PrestashopRuntime::schema()->install();
        } catch (Throwable $failure) {
            PrestaShopLogger::addLog('suawave: table creation failed: ' . $failure->getMessage(), 3);
            return false;
        }
        return Configuration::updateValue(PrestashopRuntime::SCHEMA, Schema::VERSION);
    }

    private function upgradeTables(): bool
    {
        try {
            PrestashopRuntime::schema()->upgrade();
        } catch (Throwable $failure) {
            PrestaShopLogger::addLog('suawave: table upgrade failed: ' . $failure->getMessage(), 3);
            return false;
        }
        return Configuration::updateValue(PrestashopRuntime::SCHEMA, Schema::VERSION);
    }

    private function createAwaitingState(): bool
    {
        $existing = new OrderState((int) Configuration::get(PrestashopRuntime::AWAITING_STATE));
        if (Validate::isLoadedObject($existing)) {
            return true;
        }
        $state = new OrderState();
        $state->name = [];
        foreach (Language::getLanguages(false) as $language) {
            $state->name[(int) $language['id_lang']] = 'Awaiting crypto payment';
        }
        $state->color = '#4169E1';
        $state->logable = false;
        $state->paid = false;
        $state->invoice = false;
        $state->hidden = false;
        $state->send_email = false;
        $state->delivery = false;
        $state->unremovable = true;
        $state->module_name = $this->name;
        if (!$state->add()) {
            return false;
        }
        return Configuration::updateValue(PrestashopRuntime::AWAITING_STATE, (int) $state->id);
    }
}
