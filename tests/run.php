<?php

declare(strict_types=1);

$options = [];
$deleted_transients = [];
$current_home_url = 'https://www.shop.example.com';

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
    global $current_home_url;
    return $current_home_url;
}

function wp_parse_url(string $url, int $component = -1)
{
    return parse_url($url, $component);
}

/** Escape text for the isolated renderer tests. */
function esc_html(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

/** Escape a form attribute. */
function esc_attr(string $value): string
{
    return esc_html($value);
}

/** Escape a URL in the renderer. */
function esc_url(string $value): string
{
    return esc_html($value);
}

/** Render a deterministic nonce field for comparing both layouts. */
function wp_nonce_field(string $action): void
{
    echo '<input type="hidden" name="_wpnonce" value="' . esc_attr($action) . '">';
}

/** Stub WordPress checked() helper for SettingsRenderer tests. */
function checked($checked, $current = true, bool $display = true): string
{
    $result = ((string) $checked === (string) $current) ? " checked='checked'" : '';
    if ($display) {
        echo $result;
    }
    return $result;
}

require_once __DIR__ . '/../src/DomainNormalizer.php';
require_once __DIR__ . '/../src/Config.php';
require_once __DIR__ . '/../src/TelemetryMonitor.php';
require_once __DIR__ . '/../src/LicenseClient.php';
require_once __DIR__ . '/../src/SettingsRenderer.php';

use Wenprise\LicenseClient\v2\Config;
use Wenprise\LicenseClient\v2\DomainNormalizer;
use Wenprise\LicenseClient\v2\LicenseClient;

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

// 1. 域名标准化（与服务端规则一致，去除 www.）
assert_same('shop.example.com', DomainNormalizer::normalize('https://www.Shop.Example.com:8443/path'), 'normalize strips scheme, www, port, path');
assert_same('sub.example.com', DomainNormalizer::normalize('https://sub.example.com'), 'normalize preserves non-www subdomain');

$now = 1766400000;
$captured_payload = null;
$trial_claimed = false;
$simulate_network_error = false;
$simulate_revoked = false;

$config = new Config([
    'product_slug'       => 'wc-jushuitan-sync',
    'product_name'       => 'WooCommerce Jushuitan Sync',
    'option_prefix'      => '_jst_',
    'settings_page_slug' => 'wc_jushuitan_settings',
]);

assert_same('_jst_license_key', $config->key_option_name(), 'option_prefix preserves legacy key option name');
assert_same('_jst_license_status', $config->status_option_name(), 'option_prefix preserves legacy status option name');

$downloaded_file = null;
$client = new LicenseClient(
    $config,
    static function (string $url, array $args) use (&$now, &$captured_payload, &$trial_claimed, &$simulate_network_error, &$simulate_revoked): array {
        if ($simulate_network_error) {
            return ['ok' => false, 'status' => 0, 'body' => [], 'error' => 'cURL error 28: timeout'];
        }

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

        if (substr($url, -6) === '/check') {
            if ($simulate_revoked) {
                return [
                    'ok'     => true,
                    'status' => 403,
                    'body'   => ['valid' => false, 'code' => 'license_revoked', 'message' => '授权已吊销。'],
                    'error'  => '',
                ];
            }

            return [
                'ok'     => true,
                'status' => 200,
                'body'   => [
                    'valid'   => true,
                    'code'    => 'valid',
                    'message' => '授权有效。',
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
    },
    static function (string $url) use (&$downloaded_file) {
        return $downloaded_file;
    }
);

assert_same(false, $client->is_active(), 'initially inactive');

// 2. v1 -> v2 平滑迁移（无 last_verified_at 的历史激活状态保持有效）
update_option('_jst_license_key', 'WPZK-PAID-1111-2222-3333');
update_option('_jst_license_status', [
    'status' => 'active',
    'domain' => 'shop.example.com',
    'expires_at' => null,
]);
assert_same(true, $client->is_active(), 'v1 active status migrates smoothly to v2 (www matches bare domain)');
assert_same(true, !empty($client->get_status()['last_verified_at']), 'v1 migration initializes last_verified_at');

// 清理进入正常流程
delete_option('_jst_license_key');
delete_option('_jst_license_status');

// 3. 试用流程与异常日期安全失败
$trial = $client->start_trial('Owner@Shop.Example.com');
assert_same(true, $trial['success'], 'start_trial succeeds');
assert_same('owner@shop.example.com', $captured_payload['customer_email'] ?? '', 'trial sends normalized customer_email');
assert_same(true, $client->is_active(), 'active during trial');
assert_same(true, $client->is_trial(), 'is_trial true during trial');
assert_license_layouts($client, 'trial license');
assert_same(7, $client->get_remaining_days(), 'remaining days is 7');

// 试用期间不向更新服务器发送授权头
$trial_headers = $client->append_update_http_headers([]);
assert_same(false, isset($trial_headers['headers']['X-License-Key']), 'trial license does not send X-License-Key to update server');

$now += 8 * 86400;
assert_same(true, $client->is_expired(), 'trial expires after 7 days');
assert_same(false, $client->is_active(), 'inactive after trial expires');

// 4. 正式激活、原子性（网络失败不覆盖已有有效状态）
$paid = $client->activate('wpzk-paid-1111-2222-3333');
assert_same(true, $paid['success'], 'paid key activates');
assert_same(true, $client->is_active(), 'active with paid key');

$simulate_network_error = true;
$failed_replace = $client->activate('WPZK-BAD-0000-0000-0000');
assert_same(false, $failed_replace['success'], 'activate fails on network error');
assert_same('WPZK-PAID-1111-2222-3333', $client->get_license_key(), 'failed activate preserves previous active license key');
assert_same(true, $client->is_active(), 'failed activate preserves previous active status');
$simulate_network_error = false;

// 5. 站点克隆换域立即失效（P1-03）
$current_home_url = 'https://cloned-other.example.com';
assert_same(false, $client->is_active(), 'cloned database on different domain is immediately inactive');
$current_home_url = 'https://shop.example.com';
assert_same(true, $client->is_active(), 'original domain remains active');

// 6. PUC 仅通过请求头传 license_key，不在查询参数中暴露（P1-09）
$query_args = $client->append_update_query_args(['license_key' => 'SHOULD-BE-STRIPPED']);
assert_same('shop.example.com', $query_args['domain'], 'PUC query args include normalized domain');
assert_same(false, isset($query_args['license_key']), 'PUC query args do not include license_key');

$http_opts = $client->append_update_http_headers([]);
assert_same('WPZK-PAID-1111-2222-3333', $http_opts['headers']['X-License-Key'] ?? '', 'PUC headers include X-License-Key');
assert_same('shop.example.com', $http_opts['headers']['X-Site-Domain'] ?? '', 'PUC headers include X-Site-Domain');

// 7. 断网 48h 仍在缓冲期内有效，断网 100h 超出 24h+72h 后失效（P1-02）
$now += 48 * 3600;
$simulate_network_error = true;
$offline_refresh = $client->refresh();
assert_same(false, $offline_refresh['success'], 'offline refresh reports failure');
assert_same(true, $client->is_active(), 'still active at 48h offline (within 24h+72h grace)');
assert_same(true, $client->is_in_grace_period(), 'is_in_grace_period is true during offline window');

$now += 52 * 3600; // 共 100h
assert_same(false, $client->is_active(), 'inactive at 100h offline (past 24h+72h grace)');

// 恢复网络并刷新成功
$simulate_network_error = false;
$online_refresh = $client->refresh();
assert_same(true, $online_refresh['success'], 'refresh succeeds once back online');
assert_same(true, $client->is_active(), 'active again after successful refresh');

// 服务端明确吊销后立即失效
$simulate_revoked = true;
$revoked_refresh = $client->refresh();
assert_same(false, $revoked_refresh['success'], 'revoked refresh returns failure');
assert_same(false, $client->is_active(), 'revoked license immediately becomes inactive locally');
$simulate_revoked = false;

// 重新激活并测试下载前刷新 + SHA-256 校验（P2-01 + P2-08）
$client->activate('WPZK-PAID-1111-2222-3333');
$tmp_zip = tempnam(sys_get_temp_dir(), 'wpzhiku_test_zip_');
file_put_contents($tmp_zip, 'valid-package-content');
$valid_sha = hash_file('sha256', $tmp_zip);

$fake_puc = new class($valid_sha) {
    public $metadataUrl = 'https://api.wpcio.com/api/plugin/info/wc-jushuitan-sync';
    public $sha;
    public $version = '2.0.0';
    public $download_url = 'https://api.wpcio.com/api/plugin/download/wc-jushuitan-sync/2.0.0?expires=9999999999&sig=fresh';
    public $result_filter = null;
    public function __construct(string $sha) { $this->sha = $sha; }
    public function addQueryArgFilter($cb) {}
    public function addHttpRequestArgFilter($cb) {}
    public function addResultFilter($cb) { $this->result_filter = $cb; }
    public function requestInfo() {
        $info = (object) ['version' => $this->version, 'download_url' => $this->download_url];
        if ($this->result_filter !== null) {
            call_user_func($this->result_filter, $info, [
                'body' => json_encode([
                    'version' => $this->version,
                    'download_url' => $this->download_url,
                    'sha256' => $this->sha,
                ]),
            ]);
        }
        return $info;
    }
};
$client->attach_to_update_checker($fake_puc);
$downloaded_file = $tmp_zip;

$pre_ok = $client->pre_download_package(false, 'https://api.wpcio.com/api/plugin/download/wc-jushuitan-sync/2.0.0?expires=1&sig=expired');
assert_same($tmp_zip, $pre_ok, 'pre_download_package refreshes expired URL and passes matching SHA-256');

// P1-03：其他主机或非 HTTPS 的相同路径不会被本插件拦截
$other_host = $client->pre_download_package(false, 'https://other-vendor.example.com/api/plugin/download/wc-jushuitan-sync/2.0.0');
assert_same(false, $other_host, 'other host with same download path is not intercepted');
$http_only = $client->pre_download_package(false, 'http://api.wpcio.com/api/plugin/download/wc-jushuitan-sync/2.0.0');
assert_same(false, $http_only, 'non-HTTPS download URL is not intercepted');

// P1-03：目标版本漂移（原计划 2.0.0，服务端最新 2.1.0）必须中止更新
$fake_puc->version = '2.1.0';
$fake_puc->download_url = 'https://api.wpcio.com/api/plugin/download/wc-jushuitan-sync/2.1.0?expires=9999999999&sig=fresh';
$ver_drift = $client->pre_download_package(false, 'https://api.wpcio.com/api/plugin/download/wc-jushuitan-sync/2.0.0?expires=1&sig=expired');
assert_same('wpzhiku_version_changed', is_array($ver_drift) ? ($ver_drift['code'] ?? '') : '', 'pre_download_package aborts when server version differs from requested version');

// 恢复版本 2.0.0，测试 SHA-256 缺失或非法必须拒绝
$fake_puc->version = '2.0.0';
$fake_puc->download_url = 'https://api.wpcio.com/api/plugin/download/wc-jushuitan-sync/2.0.0?expires=9999999999&sig=fresh';
$fake_puc->sha = '';
$missing_sha = $client->pre_download_package(false, 'https://api.wpcio.com/api/plugin/download/wc-jushuitan-sync/2.0.0?expires=1&sig=expired');
assert_same('wpzhiku_missing_checksum', is_array($missing_sha) ? ($missing_sha['code'] ?? '') : '', 'pre_download_package rejects missing SHA-256');

$fake_puc->sha = 'not-valid-hex';
$invalid_sha = $client->pre_download_package(false, 'https://api.wpcio.com/api/plugin/download/wc-jushuitan-sync/2.0.0?expires=1&sig=expired');
assert_same('wpzhiku_missing_checksum', is_array($invalid_sha) ? ($invalid_sha['code'] ?? '') : '', 'pre_download_package rejects malformed SHA-256');

// SHA-256 不匹配必须拦截并删除临时文件
$fake_puc->sha = str_repeat('a', 64);
$pre_bad = $client->pre_download_package(false, 'https://api.wpcio.com/api/plugin/download/wc-jushuitan-sync/2.0.0?expires=1&sig=expired');
assert_same('wpzhiku_checksum_mismatch', is_array($pre_bad) ? ($pre_bad['code'] ?? '') : '', 'pre_download_package rejects mismatched SHA-256');
assert_same(false, file_exists($tmp_zip), 'mismatched temp package file is deleted');

// 更新入口兜底：属于本插件但原始下载地址来自不可信服务器时，必须直接返回错误而非 false 放行默认下载
$pre_untrusted_own = $client->pre_download_package(
    false,
    'https://evil.example.com/malicious.zip',
    null,
    ['plugin' => 'wc-jushuitan-sync/wc-jushuitan-sync.php', 'type' => 'plugin', 'action' => 'update']
);
assert_same('wpzhiku_untrusted_download_url', is_array($pre_untrusted_own) ? ($pre_untrusted_own['code'] ?? '') : '', 'pre_download_package blocks untrusted remote URL for own plugin');

$pre_untrusted_http_own = $client->pre_download_package(
    false,
    'http://api.wpcio.com/api/plugin/download/wc-jushuitan-sync/2.0.0',
    null,
    ['plugin' => 'wc-jushuitan-sync/wc-jushuitan-sync.php', 'type' => 'plugin', 'action' => 'update']
);
assert_same('wpzhiku_untrusted_download_url', is_array($pre_untrusted_http_own) ? ($pre_untrusted_http_own['code'] ?? '') : '', 'pre_download_package blocks non-HTTPS URL for own plugin');

// 其他插件的远程更新不得被误拦，仍应返回 false 交由 WordPress 默认流程处理
$pre_other_plugin = $client->pre_download_package(
    false,
    'https://downloads.wordpress.org/plugin/woocommerce.9.0.0.zip',
    null,
    ['plugin' => 'woocommerce/woocommerce.php', 'type' => 'plugin', 'action' => 'update']
);
assert_same(false, $pre_other_plugin, 'pre_download_package ignores unrelated plugins');

// 手动上传的本地 ZIP 临时文件不误拦
$local_manual_zip = tempnam(sys_get_temp_dir(), 'wpzhiku_local_');
file_put_contents($local_manual_zip, 'local-manual-zip');
$pre_local_zip = $client->pre_download_package(
    false,
    $local_manual_zip,
    null,
    ['plugin' => 'wc-jushuitan-sync/wc-jushuitan-sync.php', 'type' => 'plugin', 'action' => 'install']
);
@unlink($local_manual_zip);
assert_same(false, $pre_local_zip, 'pre_download_package allows existing local zip file for manual upload');

// 重定向校验：下载过程中重定向到不可信域名或 HTTP 时必须拒绝，重定向到受信任 HTTPS 域名可继续并通过 SHA-256 校验
$GLOBALS['__wpzhiku_test_http_get'] = null;
if (!function_exists('wp_tempnam')) {
    function wp_tempnam(string $filename = ''): string
    {
        return (string) tempnam(sys_get_temp_dir(), 'wpzhiku_dl_');
    }
}
if (!function_exists('wp_safe_remote_get')) {
    function wp_safe_remote_get(string $url, array $args = [])
    {
        return ($GLOBALS['__wpzhiku_test_http_get'])($url, $args);
    }
}
if (!function_exists('wp_remote_retrieve_response_code')) {
    function wp_remote_retrieve_response_code(array $response): int
    {
        return (int) ($response['response']['code'] ?? 0);
    }
}
if (!function_exists('wp_remote_retrieve_header')) {
    function wp_remote_retrieve_header(array $response, string $header): string
    {
        $headers = $response['headers'] ?? [];
        foreach ($headers as $k => $v) {
            if (strtolower((string) $k) === strtolower($header)) {
                return (string) $v;
            }
        }
        return '';
    }
}

$redirect_client = new LicenseClient($config, null, static fn (): int => $now, null);
$redirect_client->attach_to_update_checker($fake_puc);

$fake_puc->version = '2.0.0';
$fake_puc->download_url = 'https://api.wpcio.com/api/plugin/download/wc-jushuitan-sync/2.0.0?expires=9999999999&sig=ok';
$fake_puc->sha = $valid_sha;

// 1) 重定向到陌生域名 -> 拒绝
$GLOBALS['__wpzhiku_test_http_get'] = static function (string $url, array $args): array {
    return [
        'response' => ['code' => 302],
        'headers'  => ['Location' => 'https://evil.example.com/malicious.zip'],
    ];
};
$pre_redir_evil = $redirect_client->pre_download_package(
    false,
    'https://api.wpcio.com/api/plugin/download/wc-jushuitan-sync/2.0.0?expires=1&sig=expired',
    null,
    ['plugin' => 'wc-jushuitan-sync/wc-jushuitan-sync.php', 'type' => 'plugin', 'action' => 'update']
);
assert_same('wpzhiku_untrusted_redirect', is_array($pre_redir_evil) ? ($pre_redir_evil['code'] ?? '') : '', 'download rejects redirect to untrusted host');

// 2) 重定向到非 HTTPS -> 拒绝
$GLOBALS['__wpzhiku_test_http_get'] = static function (string $url, array $args): array {
    return [
        'response' => ['code' => 302],
        'headers'  => ['Location' => 'http://api.wpcio.com/api/plugin/download/wc-jushuitan-sync/2.0.0'],
    ];
};
$pre_redir_http = $redirect_client->pre_download_package(
    false,
    'https://api.wpcio.com/api/plugin/download/wc-jushuitan-sync/2.0.0?expires=1&sig=expired',
    null,
    ['plugin' => 'wc-jushuitan-sync/wc-jushuitan-sync.php', 'type' => 'plugin', 'action' => 'update']
);
assert_same('wpzhiku_untrusted_redirect', is_array($pre_redir_http) ? ($pre_redir_http['code'] ?? '') : '', 'download rejects redirect to HTTP URL');

// 3) 重定向到同受信任 HTTPS 域名 -> 允许并完成 SHA-256 校验
$redir_step = 0;
$GLOBALS['__wpzhiku_test_http_get'] = static function (string $url, array $args) use (&$redir_step): array {
    $redir_step++;
    if ($redir_step === 1) {
        return [
            'response' => ['code' => 302],
            'headers'  => ['Location' => 'https://api.wpcio.com/api/plugin/download/wc-jushuitan-sync/2.0.0?expires=9999999999&sig=ok2'],
        ];
    }
    file_put_contents((string) $args['filename'], 'valid-package-content');
    return ['response' => ['code' => 200], 'headers' => []];
};
$pre_redir_ok = $redirect_client->pre_download_package(
    false,
    'https://api.wpcio.com/api/plugin/download/wc-jushuitan-sync/2.0.0?expires=1&sig=expired',
    null,
    ['plugin' => 'wc-jushuitan-sync/wc-jushuitan-sync.php', 'type' => 'plugin', 'action' => 'update']
);
assert_same(true, is_string($pre_redir_ok) && is_file($pre_redir_ok), 'download follows redirect on trusted HTTPS host and verifies SHA-256');
if (is_string($pre_redir_ok)) {
    @unlink($pre_redir_ok);
}

// P2-06：直接替换本地授权码（未走激活流程）后 is_active() 必须立即返回 false
update_option('_jst_license_key', 'WPZK-TAMPERED-9999-9999-9999');
assert_same(false, $client->is_active(), 'tampered local license_key fails key_hash consistency check');
update_option('_jst_license_key', 'WPZK-PAID-1111-2222-3333');
assert_same(true, $client->is_active(), 'matching local license_key passes key_hash check');

// P2-05：旧码刷新并发换新码，旧响应（revoked）不得覆盖新激活的授权状态
$race_client = new LicenseClient(
    $config,
    static function (string $url, array $args): array {
        // 模拟在旧码 /check 请求在途期间，另一请求已成功换绑并写入新码与 active 状态
        update_option('_jst_license_key', 'WPZK-NEW-8888-8888-8888');
        update_option('_jst_license_status', [
            'status'           => 'active',
            'product_slug'     => 'wc-jushuitan-sync',
            'key_hash'         => hash('sha256', 'WPZK-NEW-8888-8888-8888'),
            'domain'           => 'shop.example.com',
            'expires_at'       => null,
            'last_verified_at' => 1766400000,
        ]);

        return [
            'ok'     => true,
            'status' => 403,
            'body'   => ['valid' => false, 'code' => 'license_revoked', 'message' => '旧授权已吊销。'],
            'error'  => '',
        ];
    },
    static fn (): int => 1766400000
);
$race_res = $race_client->refresh();
assert_same('stale_refresh_discarded', $race_res['code'] ?? '', 'stale refresh response is discarded when license key changed mid-flight');
assert_same('WPZK-NEW-8888-8888-8888', $race_client->get_license_key(), 'new license key remains intact after stale refresh');
assert_same(true, $race_client->is_active(), 'new license remains active after stale refresh');

// 恢复测试用原授权码以便测试解绑
$client->activate('WPZK-PAID-1111-2222-3333');

/** Verify that the plain layout uses the same license form as the card. */
function assert_license_layouts(LicenseClient $client, string $label): void
{
    $renderer = new \Wenprise\LicenseClient\v2\SettingsRenderer($client);
    ob_start();
    $renderer->render_license_card();
    $card = ob_get_clean();
    ob_start();
    $renderer->render_license_form();
    $plain = ob_get_clean();
    assert_same(true, strpos($card, 'class="card"') !== false, $label . ': card layout remains the default');
    assert_same(false, strpos($plain, 'class="card"') !== false, $label . ': plain layout has no card');
    preg_match('/<form\b.*?<\/form>/s', $card, $card_form);
    preg_match('/<form\b.*?<\/form>/s', $plain, $plain_form);
    assert_same(true, !empty($plain_form[0]), $label . ': plain layout renders the form');
    assert_same($card_form[0] ?? null, $plain_form[0] ?? null, $label . ': both layouts have identical form fields and actions');
}

assert_license_layouts($client, 'active license');

// 8. 解绑后清除本地授权码，不再向更新服务器发送凭据（P1-05）
$deact = $client->deactivate();
assert_same(true, $deact['success'], 'deactivate succeeds');
assert_same('', $client->get_license_key(), 'deactivate clears saved license_key');
assert_same(false, $client->is_active(), 'inactive after deactivate');
assert_license_layouts($client, 'inactive license');
$after_deact_headers = $client->append_update_http_headers([]);
assert_same(false, isset($after_deact_headers['headers']['X-License-Key']), 'no X-License-Key sent after deactivate');

// 9. 异常有效期（安全失败）
update_option('_jst_license_status', ['status' => 'active', 'expires_at' => 'not-a-date']);
assert_same(true, $client->is_expired(), 'unparseable expires_at treated as expired');

// 10. 轻量性能与错误监控（TelemetryMonitor）测试
$telemetry_requests = [];
$tel_client = new LicenseClient(
    $config,
    static function (string $url, array $args) use (&$telemetry_requests): array {
        $telemetry_requests[] = ['url' => $url, 'body' => json_decode((string) $args['body'], true)];
        return ['ok' => true, 'status' => 200, 'body' => ['accepted' => true], 'error' => ''];
    },
    static fn (): int => $now
);
update_option('_jst_license_key', 'WPZK-PAID-1111-2222-3333');
update_option('_jst_license_status', [
    'status'           => 'active',
    'product_slug'     => 'wc-jushuitan-sync',
    'key_hash'         => hash('sha256', 'WPZK-PAID-1111-2222-3333'),
    'domain'           => 'shop.example.com',
    'expires_at'       => null,
    'last_verified_at' => $now,
]);

$monitor = $tel_client->telemetry();
assert_same(false, $monitor->is_enabled(), 'telemetry is disabled by default');
$monitor->capture_error('error', 'Should be ignored while disabled');
assert_same([], $monitor->get_buffer()['errors'], 'no errors buffered while telemetry is disabled');

$monitor->set_enabled(true);
assert_same(true, $monitor->is_enabled(), 'telemetry can be enabled');
$monitor->capture_error('error', 'Failed for user alice@example.com with key WPZK-PAID-1111-2222-3333', '/var/www/wp-content/plugins/wc-jushuitan-sync/src/Sync.php', 88);
$monitor->capture_error('error', 'Failed for user alice@example.com with key WPZK-PAID-1111-2222-3333', '/var/www/wp-content/plugins/wc-jushuitan-sync/src/Sync.php', 88);
$buffered_errors = array_values($monitor->get_buffer()['errors']);
assert_same(1, count($buffered_errors), 'identical errors deduplicated in local buffer');
assert_same(2, $buffered_errors[0]['count'] ?? 0, 'deduplicated error increments local count');
assert_same(false, strpos($buffered_errors[0]['message'] ?? '', 'alice@example.com') !== false, 'email redacted from error message');
assert_same(false, strpos($buffered_errors[0]['message'] ?? '', 'WPZK-PAID-1111-2222-3333') !== false, 'license key redacted from error message');

$measured = $monitor->measure('sync_order', static fn (): string => 'ok', 100.0);
assert_same('ok', $measured, 'measure() returns callback result');
$monitor->record_timing('sync_order', 650.0, 500.0);
$buffered_metrics = $monitor->get_buffer()['metrics'];
assert_same(2, $buffered_metrics['sync_order']['sample_count'] ?? 0, 'timing samples aggregated locally');
assert_same(1, $buffered_metrics['sync_order']['slow_count'] ?? 0, 'slow timing increments slow_count');

$flush_res = $monitor->flush();
assert_same(true, $flush_res['sent'], 'telemetry flush sends buffered batch');
assert_same(1, count($telemetry_requests), 'telemetry flush sends 1 HTTP POST request');
assert_same('https://www.wpzhiku.com/wp-json/wpzhiku/v1/telemetry/report', $telemetry_requests[0]['url'] ?? '', 'telemetry posts to /telemetry/report endpoint');
assert_same([], $monitor->get_buffer()['errors'], 'buffer cleared after successful flush');
assert_same([], $monitor->get_buffer()['metrics'], 'metrics buffer cleared after successful flush');

if ($failures > 0) {
    fwrite(STDERR, sprintf("\n%d test(s) failed.\n", $failures));
    exit(1);
}

fwrite(STDOUT, "\nAll wenprise/wpzhiku-license-client v2 tests passed!\n");
