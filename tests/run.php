<?php

declare(strict_types=1);

$options = [];
$deleted_transients = [];

function get_option(string $key, $default = false)
{
    global $options;
    return array_key_exists($key, $options) ? $options[$key] : $default;
}

function update_option(string $key, $value): bool
{
    global $options;
    $options[$key] = $value;
    return true;
}

function delete_option(string $key): bool
{
    global $options;
    unset($options[$key]);
    return true;
}

function delete_site_transient(string $key): bool
{
    global $deleted_transients;
    $deleted_transients[] = $key;
    return true;
}

function home_url(): string
{
    return 'https://shop.example.com';
}

function wp_parse_url(string $url, int $component = -1)
{
    return parse_url($url, $component);
}

require_once __DIR__ . '/../src/Config.php';
require_once __DIR__ . '/../src/LicenseClient.php';
require_once __DIR__ . '/../src/SettingsRenderer.php';

use Wenprise\LicenseClient\v1\Config;
use Wenprise\LicenseClient\v1\LicenseClient;

$failures = 0;

function assert_same($expected, $actual, string $label): void
{
    global $failures;

    if ($expected !== $actual) {
        $failures++;
        fwrite(STDERR, sprintf("[FAIL] %s\n  Expected: %s\n  Actual:   %s\n", $label, var_export($expected, true), var_export($actual, true)));
        return;
    }

    fwrite(STDOUT, sprintf("[PASS] %s\n", $label));
}

$now = 1766400000;
$captured_payload = null;
$trial_claimed = false;

$config = new Config([
    'product_slug'       => 'wc-jushuitan-sync',
    'product_name'       => 'WooCommerce Jushuitan Sync',
    'option_prefix'      => '_jst_',
    'settings_page_slug' => 'wc_jushuitan_settings',
]);

assert_same('_jst_license_key', $config->key_option_name(), 'option_prefix preserves legacy key option name');
assert_same('_jst_license_status', $config->status_option_name(), 'option_prefix preserves legacy status option name');

$client = new LicenseClient(
    $config,
    static function (string $url, array $args) use (&$now, &$captured_payload, &$trial_claimed): array {
        $payload = json_decode((string) $args['body'], true);
        $captured_payload = $payload;

        if (substr($url, -6) === '/trial') {
            if ($trial_claimed) {
                return [
                    'ok'     => true,
                    'status' => 403,
                    'body'   => ['valid' => false, 'code' => 'trial_already_used', 'message' => '已试用过。'],
                    'error'  => '',
                ];
            }

            $trial_claimed = true;
            return [
                'ok'     => true,
                'status' => 200,
                'body'   => [
                    'valid'       => true,
                    'code'        => 'trial_started',
                    'message'     => '已开启 7 天免费试用。',
                    'license_key' => 'TRIAL-1111-2222-3333-4444',
                    'license'     => [
                        'domain'               => 'shop.example.com',
                        'is_trial'             => true,
                        'activation_limit'     => 1,
                        'active_domains_count' => 1,
                        'expires_at'           => gmdate('Y-m-d H:i:s', $now + 7 * 86400),
                    ],
                ],
                'error'  => '',
            ];
        }

        if (substr($url, -9) === '/activate' && ($payload['license_key'] ?? '') === 'WPZK-PAID-1111-2222-3333') {
            return [
                'ok'     => true,
                'status' => 200,
                'body'   => [
                    'valid'   => true,
                    'code'    => 'activated',
                    'message' => '授权激活成功。',
                    'license' => [
                        'domain'               => 'shop.example.com',
                        'is_trial'             => false,
                        'activation_limit'     => 2,
                        'active_domains_count' => 1,
                        'expires_at'           => null,
                    ],
                ],
                'error'  => '',
            ];
        }

        if (substr($url, -11) === '/deactivate') {
            return [
                'ok'     => true,
                'status' => 200,
                'body'   => ['valid' => true, 'code' => 'deactivated', 'message' => '域名已解绑。'],
                'error'  => '',
            ];
        }

        return [
            'ok'     => true,
            'status' => 403,
            'body'   => ['valid' => false, 'code' => 'invalid_key', 'message' => '授权码无效。'],
            'error'  => '',
        ];
    },
    static function () use (&$now): int {
        return $now;
    }
);

assert_same(false, $client->is_active(), 'initially inactive');

// 试用并携带邮箱
$trial = $client->start_trial('Owner@Shop.Example.com');
assert_same(true, $trial['success'], 'start_trial succeeds');
assert_same('owner@shop.example.com', $captured_payload['customer_email'] ?? '', 'trial sends normalized customer_email');
assert_same(true, $client->is_active(), 'active during trial');
assert_same(true, $client->is_trial(), 'is_trial true during trial');
assert_same(7, $client->get_remaining_days(), 'remaining days is 7');

// 试用过期
$now += 8 * 86400;
assert_same(true, $client->is_expired(), 'trial expires after 7 days');
assert_same(false, $client->is_active(), 'inactive after trial expires');

// 再次试用被拒
$trial2 = $client->start_trial('owner@shop.example.com');
assert_same(false, $trial2['success'], 'second trial rejected');

// 正式激活
$paid = $client->activate('wpzk-paid-1111-2222-3333');
assert_same(true, $paid['success'], 'paid key activates');
assert_same(true, $client->is_active(), 'active with paid key');
assert_same(false, $client->is_trial(), 'is_trial false with paid key');

// PUC 注入
$args = $client->append_update_query_args([]);
assert_same('shop.example.com', $args['domain'], 'PUC query args include domain');
assert_same('WPZK-PAID-1111-2222-3333', $args['license_key'], 'PUC query args include license_key');

// 解绑
$deact = $client->deactivate();
assert_same(true, $deact['success'], 'deactivate succeeds');
assert_same(false, $client->is_active(), 'inactive after deactivate');

if ($failures > 0) {
    fwrite(STDERR, sprintf("\n%d test(s) failed.\n", $failures));
    exit(1);
}

fwrite(STDOUT, "\nAll wenprise/wpzhiku-license-client tests passed!\n");
