<?php

declare(strict_types=1);

namespace Automattic\WooCommerce\Blocks\Payments\Integrations {
    abstract class AbstractPaymentMethodType
    {
        protected $name = '';
        protected $settings = [];

        public function get_name()
        {
            return $this->name;
        }

        protected function get_setting($name, $default = '')
        {
            return $this->settings[$name] ?? $default;
        }
    }
}

namespace {
    if (!class_exists('WC_Payment_Gateway')) {
        abstract class WC_Payment_Gateway
        {
            public $id = '';
            public $supports = [];
            public $form_fields = [];

            public function get_option($key)
            {
                return $GLOBALS['suawave_test_options']['woocommerce_suawave_settings'][$key] ?? '';
            }
        }
    }

    $GLOBALS['suawave_test_options'] = [];
    $GLOBALS['suawave_test_scripts'] = [];

    if (!function_exists('add_option')) {
        function add_option(string $name, $value, string $deprecated = '', string $autoload = 'yes'): bool
        {
            if (array_key_exists($name, $GLOBALS['suawave_test_options'] ?? [])) {
                return false;
            }
            $GLOBALS['suawave_test_options'][$name] = $value;
            return true;
        }
    }

    if (!function_exists('get_option')) {
        function get_option(string $name, $default = false)
        {
            return $GLOBALS['suawave_test_options'][$name] ?? $default;
        }
    }

    if (!function_exists('update_option')) {
        function update_option(string $name, $value, $autoload = null): bool
        {
            $GLOBALS['suawave_test_options'][$name] = $value;
            return true;
        }
    }

    if (!function_exists('wp_parse_url')) {
        function wp_parse_url(string $url, int $component = -1)
        {
            return parse_url($url, $component);
        }
    }

    if (!class_exists('WC_Admin_Settings')) {
        final class WC_Admin_Settings
        {
            public static array $errors = [];

            public static function add_error($message): void
            {
                self::$errors[] = $message;
            }
        }
    }

    if (!function_exists('plugins_url')) {
        function plugins_url(string $path, string $plugin): string
        {
            return 'https://shop.example/wp-content/plugins/suawave-payments/' . $path;
        }
    }

    if (!function_exists('wp_register_script')) {
        function wp_register_script(string $handle, string $src, array $deps, $version, $inFooter): bool
        {
            $GLOBALS['suawave_test_scripts'][$handle] = ['src' => $src, 'deps' => $deps];
            return true;
        }
    }
}
