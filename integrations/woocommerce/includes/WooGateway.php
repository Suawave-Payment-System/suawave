<?php

declare(strict_types=1);

namespace Suawave;

if (!defined('ABSPATH')) {
    exit;
}

final class WooGateway extends \WC_Payment_Gateway
{
    public const SUPPORTS = ['products'];

    public const LOGO = 'assets/suawave-logo.png';
    public const ICON = 'assets/suawave-icon.png';
    public const COIN_FIELD = 'suawave_coin';

    public function __construct()
    {
        $this->id = WooOrderStore::GATEWAY_ID;
        $this->method_title = 'Suawave Payments';
        $this->method_description = 'Accept USDT and USDC from your customers, paid straight to your own wallet.';
        $this->icon = self::assetUrl(self::ICON);
        $this->supports = self::SUPPORTS;
        $this->init_form_fields();
        $this->init_settings();
        $this->title = $this->get_option('title');
        $this->description = $this->get_option('description');
        $this->enabled = $this->get_option('enabled');
        $this->has_fields = count(Config::coins()) > 1;
        add_action('woocommerce_update_options_payment_gateways_' . $this->id, [$this, 'process_admin_options']);
        add_action('woocommerce_thankyou_' . $this->id, [$this, 'renderInstructions']);
        add_action('woocommerce_view_order', [$this, 'renderInstructions'], 5);
        add_action('woocommerce_email_before_order_table', [$this, 'renderEmailInstructions'], 10, 3);
    }

    public static function assetUrl(string $path): string
    {
        return plugins_url($path, dirname(__DIR__) . '/suawave-payment.php');
    }

    public function init_form_fields(): void
    {
        $fields = ['enabled' => ['title' => 'Enable', 'type' => 'checkbox', 'label' => 'Accept crypto payments with Suawave', 'default' => 'no']];
        $first = true;
        foreach (Networks::ALL as $network => $spec) {
            $fields[$spec['field']] = [
                'title' => Networks::walletLabel($network),
                'type' => 'text',
                'description' => $first ? 'Paste the address of your own wallet. Each payment goes straight to it. Fill one or more networks; customers choose among the coins you accept.' : '',
                'placeholder' => $network === 'tron' ? 'T...' : '0x...',
                'default' => '',
                'css' => 'min-width:420px;font-family:monospace;',
                'custom_attributes' => ['autocomplete' => 'off', 'spellcheck' => 'false'],
            ];
            $first = false;
        }
        $fields['title'] = ['title' => 'Title', 'type' => 'text', 'description' => 'The name of the payment method at checkout.', 'default' => Config::DEFAULT_TITLE];
        $fields['description'] = ['title' => 'Description', 'type' => 'textarea', 'description' => 'Shown under the title at checkout.', 'default' => Config::DEFAULT_DESCRIPTION];
        $fields['test_mode'] = ['title' => 'Test mode', 'type' => 'checkbox', 'label' => 'Try the checkout with test coins, no real money', 'default' => 'no'];
        $this->form_fields = $fields;
    }

    public function validate_wallet_tron_field($key, $value): string
    {
        return $this->validWallet('tron', (string) $key, $value);
    }

    public function validate_wallet_bsc_field($key, $value): string
    {
        return $this->validWallet('bsc', (string) $key, $value);
    }

    public function validate_wallet_eth_field($key, $value): string
    {
        return $this->validWallet('eth', (string) $key, $value);
    }

    private function validWallet(string $network, string $key, $value): string
    {
        $address = trim(sanitize_text_field(wp_unslash((string) $value)));
        if ($address === '' || Networks::isValidAddress($network, $address)) {
            return $address;
        }
        \WC_Admin_Settings::add_error(sprintf('The %s is not a valid address. Copy it again from your wallet. %s', Networks::walletLabel($network), Networks::addressHint($network)));
        return (string) $this->get_option($key);
    }

    public function admin_options(): void
    {
        if (Config::coins() === []) {
            echo '<div class="notice notice-info inline"><p>' . esc_html('Paste at least one wallet address below. The payment method stays hidden at checkout until you do.') . '</p></div>';
        }
        foreach (Config::invalidWallets() as $network) {
            echo '<div class="notice notice-error inline"><p>' . esc_html(sprintf('The saved %s is not a valid address, so its coins are not offered at checkout. Paste it again from your wallet. %s', Networks::walletLabel($network), Networks::addressHint($network))) . '</p></div>';
        }
        $keys = Config::keys();
        if ($keys->ensure() === '') {
            echo '<div class="notice notice-error inline"><p><strong>' . esc_html('Suawave could not be reached.') . '</strong> ' . esc_html(self::keyMissingText(Config::baseUrl(), $keys->secondsUntilRetry())) . '</p></div>';
        }
        if (Config::testMode()) {
            echo '<div class="notice notice-warning inline"><p><strong>' . esc_html('Suawave test mode is on.') . '</strong> ' . esc_html('Orders use test coins and no real money. Turn test mode off before taking real payments.') . '</p></div>';
        }
        parent::admin_options();
    }

    public static function keyMissingText(string $baseUrl, int $secondsUntilRetry): string
    {
        $minutes = max(1, (int) ceil($secondsUntilRetry / 60));
        $retry = $secondsUntilRetry > 0
            ? sprintf('The next try is in %d %s; reload this page then.', $minutes, $minutes === 1 ? 'minute' : 'minutes')
            : 'Reload this page to try again.';
        return 'The plugin downloads the Suawave signing key from ' . $baseUrl . '/pubkey/ and could not get it. Checkout stays off until it works. Make sure your server can open outgoing HTTPS connections. ' . $retry;
    }

    public function get_icon(): string
    {
        return '<img src="' . esc_url(self::assetUrl(self::LOGO)) . '" alt="' . esc_attr('Suawave') . '" style="max-height:24px;width:auto;" />';
    }

    public function is_available(): bool
    {
        return parent::is_available()
            && extension_loaded('bcmath')
            && extension_loaded('openssl')
            && Config::coins() !== []
            && Config::keys()->ensure() !== '';
    }

    public function payment_fields(): void
    {
        $description = (string) $this->get_description();
        if ($description !== '') {
            echo wp_kses_post(wpautop(wptexturize($description)));
        }
        $coins = Config::coins();
        $payOrder = self::payOrder();
        $kept = $payOrder === null ? '' : self::orderTicker($payOrder);
        if ($kept !== '') {
            $text = array_key_exists($kept, $coins)
                ? 'Pay with: ' . Networks::coinLabel($kept)
                : self::coinGoneMessage($kept);
            echo '<p>' . esc_html($text) . '</p>';
            return;
        }
        if (count($coins) < 2) {
            return;
        }
        $chosen = $this->postedCoin();
        echo '<p class="form-row form-row-wide"><label for="' . esc_attr(self::COIN_FIELD) . '">' . esc_html__('Pay with', 'suawave-payments') . '</label><select id="' . esc_attr(self::COIN_FIELD) . '" name="' . esc_attr(self::COIN_FIELD) . '">';
        foreach ($coins as $ticker => $label) {
            echo '<option value="' . esc_attr($ticker) . '"' . selected($chosen, $ticker, false) . '>' . esc_html(Networks::checkoutLabel($ticker, $label)) . '</option>';
        }
        echo '</select></p>';
    }

    public function validate_fields(): bool
    {
        if (self::payOrder() !== null && self::orderTicker(self::payOrder()) !== '') {
            return true;
        }
        if ($this->chosenTicker() === null) {
            wc_add_notice(__('Please choose the coin you want to pay with.', 'suawave-payments'), 'error');
            return false;
        }
        return true;
    }

    public static function pickTicker(array $coins, string $posted): ?string
    {
        if (count($coins) === 1) {
            return (string) array_key_first($coins);
        }
        return array_key_exists($posted, $coins) ? $posted : null;
    }

    public static function renewalTicker(string $orderTicker, array $coins, string $posted): ?string
    {
        if ($orderTicker !== '') {
            return array_key_exists($orderTicker, $coins) ? $orderTicker : null;
        }
        return self::pickTicker($coins, $posted);
    }

    public static function coinGoneMessage(string $ticker): string
    {
        return sprintf('This order is paid with %s, which the shop no longer accepts. Please contact the shop to complete the payment.', Networks::coinLabel($ticker));
    }

    public static function orderTicker(\WC_Order $order): string
    {
        $ticker = (string) $order->get_meta('_suawave_ticker');
        return Networks::forTicker($ticker) === null ? '' : $ticker;
    }

    private static function payOrder(): ?\WC_Order
    {
        if (!function_exists('is_wc_endpoint_url') || !is_wc_endpoint_url('order-pay')) {
            return null;
        }
        $order = wc_get_order(absint(get_query_var('order-pay')));
        return $order instanceof \WC_Order && $order->get_payment_method() === WooOrderStore::GATEWAY_ID ? $order : null;
    }

    private function chosenTicker(): ?string
    {
        return self::pickTicker(Config::coins(), $this->postedCoin());
    }

    private function postedCoin(): string
    {
        if (!function_exists('WC') || WC()->checkout() === null) {
            return '';
        }
        $value = WC()->checkout()->get_value(self::COIN_FIELD);
        return is_string($value) ? strtolower(trim($value)) : '';
    }

    public function process_payment($order_id): array
    {
        $order = wc_get_order($order_id);
        if (!$order instanceof \WC_Order) {
            return $this->fail('Order not found.');
        }
        $kept = self::orderTicker($order);
        $ticker = self::renewalTicker($kept, Config::coins(), $this->postedCoin());
        if ($ticker === null && $kept !== '') {
            $order->add_order_note(sprintf('Suawave could not issue a new payment address: this order is paid with %s, but the shop has no valid wallet for that network any more. The coin of an order is never switched. Add the wallet again in the Suawave settings, or settle the order another way.', Networks::coinLabel($kept)));
            return $this->fail(self::coinGoneMessage($kept));
        }
        if ($ticker === null) {
            return $this->fail(__('Please choose the coin you want to pay with.', 'suawave-payments'));
        }
        try {
            $client = Config::client();
            $amount = Config::amountFor($client, $ticker, WooOrderStore::fiatTotal($order), (string) $order->get_currency());
            $outcome = WooPayments::live()->open($order, $client, $ticker, Config::walletFor($ticker), $amount, Config::testMode());
        } catch (LockUnavailable $busy) {
            return $this->fail('The order is being updated. Please try again in a moment.');
        } catch (GatewayException $failure) {
            return $this->fail('The crypto payment could not be started: ' . $failure->getMessage());
        }
        if ($outcome === WooPayments::ALREADY_PAID) {
            return ['result' => 'success', 'redirect' => $this->get_return_url($order)];
        }
        wc_maybe_reduce_stock_levels($order->get_id());
        if (function_exists('WC') && WC()->cart !== null) {
            WC()->cart->empty_cart();
        }
        return ['result' => 'success', 'redirect' => $this->get_return_url($order)];
    }

    public function renderInstructions($orderId): void
    {
        $order = wc_get_order($orderId);
        if ($order instanceof \WC_Order && $order->get_payment_method() === $this->id) {
            echo wp_kses(WooPayments::live()->html($order, true, time(), wp_timezone(), watch: true), self::allowedHtml(), self::allowedProtocols());
        }
    }

    public function renderEmailInstructions($order, $sentToAdmin, $plainText): void
    {
        if ($sentToAdmin || !$order instanceof \WC_Order || $order->get_payment_method() !== $this->id || !$order->has_status(['pending', 'on-hold', 'processing', 'completed'])) {
            return;
        }
        if ($plainText) {
            echo esc_html(WooPayments::live()->text($order, time(), wp_timezone()));
            return;
        }
        echo wp_kses(WooPayments::live()->html($order, false, time(), wp_timezone(), true), self::allowedHtml(), self::allowedProtocols());
    }

    private static function allowedHtml(): array
    {
        return [
            'section' => ['class' => true, 'data-suawave-status' => true, 'data-suawave-revision' => true],
            'h2' => [],
            'ul' => [],
            'li' => [],
            'p' => ['role' => true],
            'strong' => ['style' => true],
            'img' => ['alt' => true, 'width' => true, 'height' => true, 'src' => true],
        ];
    }

    private static function allowedProtocols(): array
    {
        return array_merge(wp_allowed_protocols(), ['data']);
    }

    private function fail(string $message): array
    {
        wc_add_notice($message, 'error');
        return ['result' => 'failure'];
    }
}
