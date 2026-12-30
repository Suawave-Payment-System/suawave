<?php

declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../includes/autoload.php';
require_once __DIR__ . '/Support/MemoryOrders.php';
require_once __DIR__ . '/Support/FakeDb.php';
require_once __DIR__ . '/Support/FakeWoo.php';

if (!function_exists('esc_html')) {
    function esc_html(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('esc_attr')) {
    function esc_attr(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('__')) {
    function __(string $text, string $domain = 'default'): string
    {
        return $text;
    }
}

if (!function_exists('wp_unslash')) {
    function wp_unslash($value)
    {
        return is_array($value) ? array_map('wp_unslash', $value) : stripslashes($value);
    }
}

if (!function_exists('sanitize_text_field')) {
    function sanitize_text_field($value): string
    {
        if (!is_scalar($value)) {
            return '';
        }
        return trim((string) preg_replace(['/[\r\n\t ]+/', '/%[a-f0-9]{2}/i'], [' ', ''], strip_tags((string) $value)));
    }
}

if (!function_exists('esc_url_raw')) {
    function esc_url_raw(string $url): string
    {
        $url = (string) preg_replace('|[^a-z0-9-~+_.?#=!&;,/:%@$\|*\'()\[\]\x80-\xff]|i', '', str_replace(' ', '%20', ltrim($url)));
        return str_ireplace(['%0d', '%0a'], '', $url);
    }
}

function do_action(string $name, ...$args): void
{
    $GLOBALS['suawave_test_actions'][] = [$name, $args];
}

function wp_salt(string $scheme): string
{
    return 'test-salt-' . $scheme;
}

function wp_enqueue_script(string $handle, string $src, array $deps, string $version, bool $footer): void
{
    $GLOBALS['suawave_test_scripts'][$handle] = $src;
}

function admin_url(string $path): string
{
    return 'https://shop.example/wp-admin/' . $path;
}

function add_query_arg(array $args, string $url): string
{
    return $url . '?' . http_build_query($args);
}

function esc_url(string $url): string
{
    return esc_attr($url);
}

function sanitize_key(string $value): string
{
    return (string) preg_replace('/[^a-z0-9_\-]/', '', strtolower($value));
}

function nocache_headers(): void
{
}

function wp_send_json(array $body, int $status): void
{
    $GLOBALS['suawave_test_json'] = [$body, $status];
}

function wp_kses(string $html, array $allowedHtml, array $allowedProtocols = []): string
{
    return strip_tags($html, array_keys($allowedHtml));
}
