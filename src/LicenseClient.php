<?php

namespace Wenprise\LicenseClient\v2;

/**
 * WPZhiku 通用插件/主题授权客户端 v2。
 *
 * 相比 v1 增强：
 * - 与服务端一致的域名标准化及本地域名绑定一致性校验；
 * - 每日定时 + 后台惰性只读刷新（/check），带 72 小时网络故障缓冲期与 v1 平滑迁移；
 * - 激活原子更新、解绑清除本地授权码；
 * - PUC 改用 HTTP 请求头传递凭据（仅在已激活时发送）；
 * - 下载安装前通过 upgrader_pre_download 刷新签名链接并校验 SHA-256。
 */
class LicenseClient
{
    /** @var string[] 服务端明确表示授权已失效的业务错误码 */
    private const DEFINITIVE_FAILURE_CODES = [
        'license_revoked',
        'license_suspended',
        'expired',
        'invalid_key',
        'wrong_product',
        'domain_not_activated',
        'trial_domain_mismatch',
    ];

    /** @var Config */
    private $config;

    /** @var callable|null */
    private $http_post;

    /** @var callable|null */
    private $clock;

    /** @var callable|null */
    private $downloader;

    /** @var object|null */
    private $update_checker;

    /** @var array */
    private $last_update_metadata = [];

    /** @var TelemetryMonitor|null */
    private $telemetry;

    /**
     * 初始化授权客户端。
     *
     * @param Config        $config     插件授权配置。
     * @param callable|null $http_post  可选 HTTP POST 回调（测试注入）。
     * @param callable|null $clock      可选时钟回调，返回当前 Unix 时间戳。
     * @param callable|null $downloader 可选下载回调（测试注入）。
     */
    public function __construct(
        Config $config,
        ?callable $http_post = null,
        ?callable $clock = null,
        ?callable $downloader = null
    ) {
        $this->config = $config;
        $this->http_post = $http_post;
        $this->clock = $clock;
        $this->downloader = $downloader;
    }

    /**
     * 获取本插件的轻量性能与错误监控器实例。
     *
     * @return TelemetryMonitor
     */
    public function telemetry(): TelemetryMonitor
    {
        if ($this->telemetry === null) {
            $this->telemetry = new TelemetryMonitor($this);
        }

        return $this->telemetry;
    }

    /**
     * 获取配置对象。
     *
     * @return Config
     */
    public function config(): Config
    {
        return $this->config;
    }

    /**
     * 获取当前保存的授权码。
     *
     * @return string
     */
    public function get_license_key(): string
    {
        return DomainNormalizer::normalize_key((string) get_option($this->config->key_option_name(), ''));
    }

    /**
     * 获取当前站点标准化域名（去除协议、端口、路径及前导 www.）。
     *
     * @return string
     */
    public function get_site_domain(): string
    {
        return DomainNormalizer::normalize((string) home_url());
    }

    /**
     * 获取本地缓存的授权状态信息。
     *
     * @return array
     */
    public function get_status(): array
    {
        $status = get_option($this->config->status_option_name(), []);

        return is_array($status) ? $status : [];
    }

    /**
     * 判断当前站点是否已处于有效激活（或有效试用）状态。
     *
     * 校验：授权码非空、状态为 active、未过期、绑定域名与当前站点一致、且未超过验证缓冲期。
     * 从 v1 升级、缺少 last_verified_at 的历史激活状态会自动平滑补齐起点并触发后台刷新。
     *
     * @return bool
     */
    public function is_active(): bool
    {
        $bypass = $this->config->bypass_constant();

        if ($bypass !== '' && defined($bypass) && constant($bypass)) {
            return true;
        }

        $license_key = $this->get_license_key();
        $status = $this->get_status();

        if ($license_key === '' || (($status['status'] ?? '') !== 'active')) {
            return false;
        }

        if ($this->is_expired()) {
            return false;
        }

        $current_domain = $this->get_site_domain();
        $bound_domain = isset($status['domain']) ? DomainNormalizer::normalize((string) $status['domain']) : '';

        if ($bound_domain !== '' && $current_domain !== '' && $bound_domain !== $current_domain) {
            return false;
        }

        $bound_slug = isset($status['product_slug']) ? trim((string) $status['product_slug']) : '';
        if ($bound_slug !== '' && $bound_slug !== $this->config->product_slug()) {
            return false;
        }

        $key_hash = isset($status['key_hash']) ? trim((string) $status['key_hash']) : '';
        $expected_key_hash = hash('sha256', $license_key);
        if ($key_hash !== '' && !hash_equals($key_hash, $expected_key_hash)) {
            return false;
        }

        $last_verified_at = isset($status['last_verified_at']) ? (int) $status['last_verified_at'] : 0;
        $now = $this->now();
        $needs_migration_save = false;

        if ($last_verified_at <= 0) {
            // 兼容 v1 平滑迁移：将首次运行 v2 视为刚满一个刷新周期，保持有效并立即安排后台刷新
            $migrated_at = max(1, $now - $this->config->refresh_interval());
            $status['last_verified_at'] = $migrated_at;
            if ($bound_domain === '' && $current_domain !== '') {
                $status['domain'] = $current_domain;
            }
            $last_verified_at = $migrated_at;
            $needs_migration_save = true;
        }

        if ($key_hash === '') {
            $status['key_hash'] = $expected_key_hash;
            $needs_migration_save = true;
        }

        if ($bound_slug === '') {
            $status['product_slug'] = $this->config->product_slug();
            $needs_migration_save = true;
        }

        if ($needs_migration_save) {
            update_option($this->config->status_option_name(), $status);
        }

        $max_age = $this->config->refresh_interval() + $this->config->grace_period();

        return ($now - $last_verified_at) <= $max_age;
    }

    /**
     * 判断当前授权是否处于网络故障缓冲期内（已超过刷新周期但仍在缓冲期内）。
     *
     * @return bool
     */
    public function is_in_grace_period(): bool
    {
        $status = $this->get_status();
        if (($status['status'] ?? '') !== 'active' || empty($status['last_error'])) {
            return false;
        }

        $last_verified_at = (int) ($status['last_verified_at'] ?? 0);
        if ($last_verified_at <= 0) {
            return false;
        }

        $elapsed = $this->now() - $last_verified_at;
        $interval = $this->config->refresh_interval();
        $max_age = $interval + $this->config->grace_period();

        return $elapsed > $interval && $elapsed <= $max_age;
    }

    /**
     * 获取网络故障缓冲期剩余小时数。
     *
     * @return int
     */
    public function get_grace_remaining_hours(): int
    {
        $status = $this->get_status();
        $last_verified_at = (int) ($status['last_verified_at'] ?? 0);
        if ($last_verified_at <= 0) {
            return 0;
        }

        $deadline = $last_verified_at + $this->config->refresh_interval() + $this->config->grace_period();
        $remaining = $deadline - $this->now();

        return $remaining <= 0 ? 0 : (int) ceil($remaining / 3600);
    }

    /**
     * 判断当前授权（含试用授权）是否已过期（安全失败：非空但无法解析的日期视为已过期）。
     *
     * @return bool
     */
    public function is_expired(): bool
    {
        $status = $this->get_status();
        $expires_at = $status['expires_at'] ?? null;

        if ($expires_at === null) {
            return false;
        }

        $trimmed = trim((string) $expires_at);
        if ($trimmed === '') {
            return false;
        }

        if (strpos($trimmed, '0000-00-00') === 0) {
            return true;
        }

        $expiry_timestamp = strtotime($trimmed . ' UTC');

        if ($expiry_timestamp === false || $expiry_timestamp <= 0) {
            return true;
        }

        return $expiry_timestamp < $this->now();
    }

    /**
     * 判断当前保存的是否为试用授权码。
     *
     * @return bool
     */
    public function is_trial(): bool
    {
        $status = $this->get_status();

        if (!empty($status['is_trial'])) {
            return true;
        }

        return strpos($this->get_license_key(), 'TRIAL-') === 0;
    }

    /**
     * 获取剩余有效天数（永久有效返回 null，已过期或无效日期返回 0）。
     *
     * @return int|null
     */
    public function get_remaining_days(): ?int
    {
        $status = $this->get_status();
        $expires_at = $status['expires_at'] ?? null;

        if ($expires_at === null || trim((string) $expires_at) === '') {
            return null;
        }

        $trimmed = trim((string) $expires_at);
        if (strpos($trimmed, '0000-00-00') === 0) {
            return 0;
        }

        $expiry_timestamp = strtotime($trimmed . ' UTC');
        if ($expiry_timestamp === false || $expiry_timestamp <= 0) {
            return 0;
        }

        $remaining_seconds = $expiry_timestamp - $this->now();

        return $remaining_seconds <= 0 ? 0 : (int) ceil($remaining_seconds / 86400);
    }

    /**
     * 解析试用通知邮箱（优先使用用户填写值，其次当前登录管理员邮箱，最后站点 admin_email）。
     *
     * @param string $customer_email 传入邮箱。
     * @return string
     */
    public function resolve_trial_email(string $customer_email = ''): string
    {
        $candidate = trim($customer_email);

        if ($candidate === '' && function_exists('wp_get_current_user')) {
            $user = wp_get_current_user();
            if (is_object($user) && !empty($user->user_email)) {
                $candidate = trim((string) $user->user_email);
            }
        }

        if ($candidate === '') {
            $candidate = trim((string) get_option('admin_email', ''));
        }

        if ($candidate !== '' && filter_var($candidate, FILTER_VALIDATE_EMAIL) === false) {
            return '';
        }

        return strtolower($candidate);
    }

    /**
     * 向商城服务器激活授权码并绑定当前站点域名（仅在服务端确认成功后原子写入本地授权码和状态）。
     *
     * @param string $license_key 用户输入的授权码。
     * @return array
     */
    public function activate(string $license_key): array
    {
        $normalized_key = DomainNormalizer::normalize_key($license_key);
        $domain = $this->get_site_domain();

        if ($normalized_key === '') {
            return [
                'success' => false,
                'code'    => 'empty_license_key',
                'message' => '请输入授权码。',
            ];
        }

        if ($domain === '') {
            return [
                'success' => false,
                'code'    => 'empty_domain',
                'message' => '无法识别当前站点域名。',
            ];
        }

        $response = $this->post('/activate', [
            'license_key'  => $normalized_key,
            'product_slug' => $this->config->product_slug(),
            'domain'       => $domain,
        ]);

        if (!$response['ok']) {
            return [
                'success' => false,
                'code'    => 'request_failed',
                'message' => $response['error'],
            ];
        }

        $body = $response['body'];
        $valid = ($response['status'] === 200) && !empty($body['valid']);
        $license = is_array($body['license'] ?? null) ? $body['license'] : [];

        if ($valid) {
            $now = $this->now();
            $bound_domain = DomainNormalizer::normalize((string) ($license['domain'] ?? $domain));

            update_option($this->config->key_option_name(), $normalized_key);
            update_option($this->config->status_option_name(), [
                'status'               => 'active',
                'is_trial'             => !empty($license['is_trial']) || strpos($normalized_key, 'TRIAL-') === 0,
                'code'                 => (string) ($body['code'] ?? 'activated'),
                'message'              => (string) ($body['message'] ?? '授权激活成功。'),
                'product_slug'         => $this->config->product_slug(),
                'key_hash'             => hash('sha256', $normalized_key),
                'domain'               => $bound_domain !== '' ? $bound_domain : $domain,
                'activation_limit'     => (int) ($license['activation_limit'] ?? 1),
                'active_domains_count' => (int) ($license['active_domains_count'] ?? 1),
                'expires_at'           => $license['expires_at'] ?? null,
                'last_verified_at'     => $now,
                'last_error'           => '',
                'last_error_at'        => 0,
                'updated_at'           => gmdate('Y-m-d H:i:s', $now),
            ]);
            $this->flush_update_cache();

            return [
                'success' => true,
                'code'    => (string) ($body['code'] ?? 'activated'),
                'message' => (string) ($body['message'] ?? '授权激活成功。'),
                'license' => $license,
            ];
        }

        $error_message = (string) ($body['message'] ?? '授权激活失败，请检查授权码是否正确。');

        return [
            'success' => false,
            'code'    => (string) ($body['code'] ?? 'invalid'),
            'message' => $error_message,
        ];
    }

    /**
     * 调用服务端只读 /check 接口刷新当前站点授权状态（不消耗额度、不自动激活）。
     *
     * @return array
     */
    public function refresh(): array
    {
        $license_key = $this->get_license_key();
        $domain = $this->get_site_domain();

        if ($license_key === '' || $domain === '') {
            return [
                'success' => false,
                'code'    => 'missing_credentials',
                'message' => '尚未配置授权码或无法识别站点域名。',
            ];
        }

        $response = $this->post('/check', [
            'license_key'  => $license_key,
            'product_slug' => $this->config->product_slug(),
            'domain'       => $domain,
        ]);

        // 防止并发换码竞态：写入前重新核对当前已保存的授权码与站点域名是否仍与发起请求时一致
        $latest_key = $this->get_fresh_license_key();
        $latest_domain = $this->get_site_domain();
        if ($latest_key !== $license_key || $latest_domain !== $domain) {
            return [
                'success' => false,
                'code'    => 'stale_refresh_discarded',
                'message' => '授权配置已在刷新期间变更，已忽略旧校验结果。',
            ];
        }

        $now = $this->now();
        $status = $this->get_status();

        if (!$response['ok'] || $response['status'] >= 500) {
            $error = !$response['ok']
                ? (string) $response['error']
                : sprintf('授权服务器暂时不可用（HTTP %d）。', (int) $response['status']);
            $status['last_error'] = $error;
            $status['last_error_at'] = $now;
            update_option($this->config->status_option_name(), $status);

            return [
                'success' => false,
                'code'    => 'request_failed',
                'message' => $error,
            ];
        }

        $body = $response['body'];
        $valid = ($response['status'] === 200) && !empty($body['valid']);
        $code = (string) ($body['code'] ?? ($valid ? 'valid' : 'invalid'));
        $license = is_array($body['license'] ?? null) ? $body['license'] : [];

        if ($valid) {
            $bound_domain = DomainNormalizer::normalize((string) ($license['domain'] ?? $domain));

            update_option($this->config->status_option_name(), [
                'status'               => 'active',
                'is_trial'             => !empty($license['is_trial']) || strpos($license_key, 'TRIAL-') === 0,
                'code'                 => $code,
                'message'              => (string) ($body['message'] ?? '授权有效。'),
                'product_slug'         => $this->config->product_slug(),
                'key_hash'             => hash('sha256', $license_key),
                'domain'               => $bound_domain !== '' ? $bound_domain : $domain,
                'activation_limit'     => (int) ($license['activation_limit'] ?? ($status['activation_limit'] ?? 1)),
                'active_domains_count' => (int) ($license['active_domains_count'] ?? ($status['active_domains_count'] ?? 1)),
                'expires_at'           => array_key_exists('expires_at', $license) ? $license['expires_at'] : ($status['expires_at'] ?? null),
                'last_verified_at'     => $now,
                'last_error'           => '',
                'last_error_at'        => 0,
                'updated_at'           => gmdate('Y-m-d H:i:s', $now),
            ]);

            return [
                'success' => true,
                'code'    => $code,
                'message' => (string) ($body['message'] ?? '授权状态已刷新。'),
                'license' => $license,
            ];
        }

        if (in_array($code, self::DEFINITIVE_FAILURE_CODES, true) || $response['status'] === 403 || $response['status'] === 404) {
            $message = (string) ($body['message'] ?? '授权已失效，请重新激活。');
            update_option($this->config->status_option_name(), [
                'status'           => 'inactive',
                'is_trial'         => strpos($license_key, 'TRIAL-') === 0,
                'code'             => $code,
                'message'          => $message,
                'product_slug'     => $this->config->product_slug(),
                'key_hash'         => hash('sha256', $license_key),
                'domain'           => $domain,
                'expires_at'       => $license['expires_at'] ?? ($status['expires_at'] ?? null),
                'last_verified_at' => $now,
                'last_error'       => '',
                'last_error_at'    => 0,
                'updated_at'       => gmdate('Y-m-d H:i:s', $now),
            ]);
            $this->flush_update_cache();

            return [
                'success' => false,
                'code'    => $code,
                'message' => $message,
            ];
        }

        // 其他非预期状态（如 429 限流）仅记录错误，不立即锁死有效授权
        $message = (string) ($body['message'] ?? '授权刷新暂未成功，请稍后重试。');
        $status['last_error'] = $message;
        $status['last_error_at'] = $now;
        update_option($this->config->status_option_name(), $status);

        return [
            'success' => false,
            'code'    => $code,
            'message' => $message,
        ];
    }

    /**
     * 在 WP-Cron 或后台惰性触发时检查是否需要刷新授权状态（带 transient 防并发锁）。
     *
     * @return void
     */
    public function maybe_refresh_in_background(): void
    {
        if ($this->get_license_key() === '') {
            return;
        }

        $status = $this->get_status();
        if (($status['status'] ?? '') !== 'active') {
            return;
        }

        $last_verified_at = (int) ($status['last_verified_at'] ?? 0);
        if ($last_verified_at > 0 && ($this->now() - $last_verified_at) < $this->config->refresh_interval()) {
            return;
        }

        $lock_key = 'wpzhiku_lic_rlock_' . $this->config->field_prefix();
        if (function_exists('get_transient') && get_transient($lock_key)) {
            return;
        }

        if (function_exists('set_transient')) {
            set_transient($lock_key, 1, 300);
        }

        $this->refresh();
    }

    /**
     * 注册每日定时刷新、后台惰性刷新及插件停用清理钩子。
     *
     * @param string $plugin_file 可选插件主文件路径，用于注册停用清理钩子。
     * @return void
     */
    public function register_lifecycle_hooks(string $plugin_file = ''): void
    {
        $cron_hook = $this->config->cron_hook_name();

        if (function_exists('add_action')) {
            add_action($cron_hook, [$this, 'maybe_refresh_in_background']);
            add_action('admin_init', [$this, 'maybe_refresh_in_background']);
        }

        if (function_exists('wp_next_scheduled') && function_exists('wp_schedule_event')) {
            if (!wp_next_scheduled($cron_hook)) {
                wp_schedule_event($this->now() + 3600, 'daily', $cron_hook);
            }
        }

        if ($plugin_file !== '' && function_exists('register_deactivation_hook')) {
            register_deactivation_hook($plugin_file, [$this, 'clear_scheduled_refresh']);
        }

        if ($this->config->allow_telemetry()) {
            $telemetry = $this->telemetry();
            $telemetry->register($plugin_file);
            $telemetry_hook = $this->config->telemetry_cron_hook_name();

            if (function_exists('add_action')) {
                add_action($telemetry_hook, [$telemetry, 'flush']);
            }

            if (function_exists('wp_next_scheduled') && function_exists('wp_schedule_event')) {
                if (!wp_next_scheduled($telemetry_hook)) {
                    wp_schedule_event($this->now() + 1800, 'hourly', $telemetry_hook);
                }
            }
        }
    }

    /**
     * 清理本插件注册的授权定时刷新及诊断上报任务。
     *
     * @return void
     */
    public function clear_scheduled_refresh(): void
    {
        if (function_exists('wp_clear_scheduled_hook')) {
            wp_clear_scheduled_hook($this->config->cron_hook_name());
            wp_clear_scheduled_hook($this->config->telemetry_cron_hook_name());
        }
    }

    /**
     * 一键向商城申请当前域名的一次性免费试用（同一域名限 1 次）。
     *
     * @param string $customer_email 用于接收试用到期提醒的邮箱（留空自动回退当前管理员或站点邮箱）。
     * @return array
     */
    public function start_trial(string $customer_email = ''): array
    {
        $domain = $this->get_site_domain();

        if ($domain === '') {
            return [
                'success' => false,
                'code'    => 'empty_domain',
                'message' => '无法识别当前站点域名。',
            ];
        }

        $email = $this->resolve_trial_email($customer_email);

        $response = $this->post('/trial', [
            'product_slug'   => $this->config->product_slug(),
            'domain'         => $domain,
            'customer_email' => $email,
        ]);

        if (!$response['ok']) {
            return [
                'success' => false,
                'code'    => 'request_failed',
                'message' => $response['error'],
            ];
        }

        $body = $response['body'];
        $valid = ($response['status'] === 200) && !empty($body['valid']) && !empty($body['license_key']);
        $license = is_array($body['license'] ?? null) ? $body['license'] : [];

        if ($valid) {
            $now = $this->now();
            $trial_key = DomainNormalizer::normalize_key((string) $body['license_key']);
            $bound_domain = DomainNormalizer::normalize((string) ($license['domain'] ?? $domain));

            update_option($this->config->key_option_name(), $trial_key);
            update_option($this->config->status_option_name(), [
                'status'               => 'active',
                'is_trial'             => true,
                'code'                 => (string) ($body['code'] ?? 'trial_started'),
                'message'              => (string) ($body['message'] ?? '免费试用已开启。'),
                'product_slug'         => $this->config->product_slug(),
                'key_hash'             => hash('sha256', $trial_key),
                'domain'               => $bound_domain !== '' ? $bound_domain : $domain,
                'activation_limit'     => (int) ($license['activation_limit'] ?? 1),
                'active_domains_count' => (int) ($license['active_domains_count'] ?? 1),
                'expires_at'           => $license['expires_at'] ?? null,
                'last_verified_at'     => $now,
                'last_error'           => '',
                'last_error_at'        => 0,
                'updated_at'           => gmdate('Y-m-d H:i:s', $now),
            ]);
            $this->flush_update_cache();

            return [
                'success'     => true,
                'code'        => (string) ($body['code'] ?? 'trial_started'),
                'message'     => (string) ($body['message'] ?? '免费试用已开启。'),
                'license_key' => $trial_key,
                'license'     => $license,
            ];
        }

        return [
            'success' => false,
            'code'    => (string) ($body['code'] ?? 'trial_failed'),
            'message' => (string) ($body['message'] ?? '无法开启免费试用，请购买正式授权。'),
        ];
    }

    /**
     * 向商城服务器解绑当前站点域名，并清除本地授权码防止后续更新检查误发旧码。
     *
     * @return array
     */
    public function deactivate(): array
    {
        $license_key = $this->get_license_key();
        $domain = $this->get_site_domain();

        if ($license_key === '' || $domain === '') {
            delete_option($this->config->key_option_name());
            delete_option($this->config->status_option_name());
            $this->flush_update_cache();
            return [
                'success' => true,
                'code'    => 'cleared',
                'message' => '已清除本地授权状态。',
            ];
        }

        $response = $this->post('/deactivate', [
            'license_key'  => $license_key,
            'product_slug' => $this->config->product_slug(),
            'domain'       => $domain,
        ]);

        if (!$response['ok']) {
            return [
                'success' => false,
                'code'    => 'request_failed',
                'message' => $response['error'],
            ];
        }

        $body = $response['body'];
        $code = (string) ($body['code'] ?? '');
        $valid = ($response['status'] === 200 && !empty($body['valid'])) || $code === 'domain_not_activated';

        if ($valid) {
            delete_option($this->config->key_option_name());
            update_option($this->config->status_option_name(), [
                'status'           => 'inactive',
                'code'             => 'deactivated',
                'message'          => '当前站点已解绑。',
                'domain'           => $domain,
                'last_verified_at' => $this->now(),
                'last_error'       => '',
                'last_error_at'    => 0,
                'updated_at'       => gmdate('Y-m-d H:i:s', $this->now()),
            ]);
            $this->flush_update_cache();

            return [
                'success' => true,
                'code'    => 'deactivated',
                'message' => (string) ($body['message'] ?? '当前站点已解绑。'),
            ];
        }

        return [
            'success' => false,
            'code'    => $code !== '' ? $code : 'deactivate_failed',
            'message' => (string) ($body['message'] ?? '解绑失败，请稍后重试。'),
        ];
    }

    /**
     * 为 Plugin Update Checker 的更新检查查询参数仅追加非敏感的 domain（不再在 URL 中传递 license_key）。
     *
     * @param array $query_args 现有查询参数。
     * @return array
     */
    public function append_update_query_args(array $query_args): array
    {
        $domain = $this->get_site_domain();

        if ($domain !== '') {
            $query_args['domain'] = $domain;
        }

        unset($query_args['license_key'], $query_args['key']);

        return $query_args;
    }

    /**
     * 通过 HTTP 请求头向更新服务器传递授权凭据（仅在当前站点有效激活且非试用时发送）。
     *
     * @param array $options wp_remote_get 请求参数。
     * @return array
     */
    public function append_update_http_headers(array $options): array
    {
        if (!$this->is_active() || $this->is_trial()) {
            return $options;
        }

        $headers = isset($options['headers']) && is_array($options['headers']) ? $options['headers'] : [];
        $domain = $this->get_site_domain();
        $license_key = $this->get_license_key();

        if ($domain !== '') {
            $headers['X-Site-Domain'] = $domain;
        }

        if ($license_key !== '') {
            $headers['X-License-Key'] = $license_key;
        }

        $options['headers'] = $headers;

        return $options;
    }

    /**
     * 捕获 PUC 请求到的原始 JSON 元数据（包含 sha256 与最新 download_url）。
     *
     * @param mixed $info   PUC 解析后的 PluginInfo/Theme_Update 对象。
     * @param mixed $result wp_remote_get 返回值。
     * @return mixed
     */
    public function capture_update_metadata($info, $result = null)
    {
        $raw_body = '';

        if (is_array($result) && isset($result['body']) && is_string($result['body'])) {
            $raw_body = $result['body'];
        } elseif (function_exists('wp_remote_retrieve_body') && is_array($result)) {
            $raw_body = (string) wp_remote_retrieve_body($result);
        }

        if ($raw_body !== '') {
            $decoded = json_decode($raw_body, true);
            if (is_array($decoded)) {
                $this->last_update_metadata = [
                    'version'      => (string) ($decoded['version'] ?? ''),
                    'download_url' => (string) ($decoded['download_url'] ?? ''),
                    'sha256'       => strtolower(trim((string) ($decoded['sha256'] ?? ''))),
                ];
            }
        }

        return $info;
    }

    /**
     * 在 WordPress 执行更新包下载前，校验可信来源、重新获取短期签名链接、核验目标版本并强制校验 SHA-256。
     *
     * 挂接 WordPress `upgrader_pre_download` 过滤器。
     *
     * @param bool|string|\WP_Error $reply      过滤器已有返回值。
     * @param string                $package    待下载包 URL。
     * @param mixed                 $upgrader   WP_Upgrader 实例。
     * @param array                 $hook_extra 附加信息。
     * @return bool|string|\WP_Error
     */
    public function pre_download_package($reply, string $package, $upgrader = null, array $hook_extra = [])
    {
        if ($reply !== false) {
            return $reply;
        }

        $is_own_target = $this->is_own_upgrade_target($hook_extra);
        $requested = $this->parse_own_download_package($package);
        if ($requested === null) {
            if ($is_own_target && !$this->is_local_package_file($package)) {
                return $this->make_wp_error(
                    'wpzhiku_untrusted_download_url',
                    '更新包下载地址不受信任或与当前产品不匹配，已中止安装。'
                );
            }

            return $reply;
        }

        if ($this->update_checker === null || !method_exists($this->update_checker, 'requestInfo')) {
            return $this->make_wp_error(
                'wpzhiku_update_checker_unavailable',
                '更新校验组件未就绪，已中止安装。'
            );
        }

        $this->last_update_metadata = [];
        $fresh_info = $this->update_checker->requestInfo();
        $fresh_url = '';

        if (is_object($fresh_info) && !empty($fresh_info->download_url)) {
            $fresh_url = (string) $fresh_info->download_url;
        } elseif (!empty($this->last_update_metadata['download_url'])) {
            $fresh_url = (string) $this->last_update_metadata['download_url'];
        }

        if ($fresh_url === '') {
            return $this->make_wp_error(
                'wpzhiku_update_unauthorized',
                '当前站点授权无效或已过期，无法获取更新包下载地址。'
            );
        }

        $fresh_parsed = $this->parse_own_download_package($fresh_url);
        if (
            $fresh_parsed === null
            || $fresh_parsed['host'] !== $requested['host']
            || $fresh_parsed['type'] !== $requested['type']
        ) {
            return $this->make_wp_error(
                'wpzhiku_untrusted_download_url',
                '刷新后的更新包地址不受信任或与当前产品不匹配，已中止安装。'
            );
        }

        $fresh_version = (string) ($this->last_update_metadata['version'] ?? '');
        if ($fresh_version === '' && is_object($fresh_info) && !empty($fresh_info->version)) {
            $fresh_version = (string) $fresh_info->version;
        }
        if ($fresh_version === '') {
            $fresh_version = $fresh_parsed['version'];
        }

        if ($fresh_version !== $requested['version'] || $fresh_parsed['version'] !== $requested['version']) {
            $this->flush_update_cache();
            return $this->make_wp_error(
                'wpzhiku_version_changed',
                sprintf(
                    '更新服务器已发布新版本 %s（当前计划安装 %s），请刷新更新列表后重新执行更新。',
                    $fresh_version,
                    $requested['version']
                )
            );
        }

        $expected_sha256 = strtolower(trim((string) ($this->last_update_metadata['sha256'] ?? '')));
        if ($expected_sha256 === '' || !preg_match('/^[a-f0-9]{64}$/', $expected_sha256)) {
            return $this->make_wp_error(
                'wpzhiku_missing_checksum',
                '更新元数据缺少有效的 SHA-256 校验值，已中止安装。'
            );
        }

        $tmp_file = $this->download_file($fresh_url);

        if ($this->is_wp_error_value($tmp_file)) {
            return $tmp_file;
        }

        if (!is_string($tmp_file) || $tmp_file === '' || !is_file($tmp_file)) {
            return $this->make_wp_error('wpzhiku_download_failed', '下载更新包失败。');
        }

        $actual_sha256 = hash_file('sha256', $tmp_file);
        if ($actual_sha256 === false || !hash_equals($expected_sha256, strtolower($actual_sha256))) {
            @unlink($tmp_file);
            return $this->make_wp_error(
                'wpzhiku_checksum_mismatch',
                '更新包完整性校验（SHA-256）失败，已中止安装。'
            );
        }

        return $tmp_file;
    }

    /**
     * 将本客户端挂载到 Plugin Update Checker 实例上（使用请求头传参并接管下载前刷新与校验）。
     *
     * @param object $update_checker PUC 更新检查器实例。
     * @return void
     */
    public function attach_to_update_checker($update_checker): void
    {
        if (!is_object($update_checker)) {
            return;
        }

        $this->update_checker = $update_checker;

        if (method_exists($update_checker, 'addQueryArgFilter')) {
            $update_checker->addQueryArgFilter([$this, 'append_update_query_args']);
        }

        if (method_exists($update_checker, 'addHttpRequestArgFilter')) {
            $update_checker->addHttpRequestArgFilter([$this, 'append_update_http_headers']);
        }

        if (method_exists($update_checker, 'addResultFilter')) {
            $update_checker->addResultFilter([$this, 'capture_update_metadata']);
        }

        if (function_exists('add_filter')) {
            add_filter('upgrader_pre_download', [$this, 'pre_download_package'], 10, 4);
        }
    }

    /**
     * 判断 WordPress 当前更新任务（$hook_extra）是否指向本插件或本主题。
     *
     * @param array $hook_extra upgrader_pre_download 传入的 $hook_extra。
     * @return bool
     */
    private function is_own_upgrade_target(array $hook_extra): bool
    {
        $product_slug = strtolower(trim($this->config->product_slug()));
        $expected_type = $this->get_expected_release_type();
        $candidate_slugs = [];

        if ($product_slug !== '') {
            $candidate_slugs[] = $product_slug;
        }

        if (is_object($this->update_checker) && isset($this->update_checker->slug) && is_string($this->update_checker->slug)) {
            $puc_slug = strtolower(trim($this->update_checker->slug));
            if ($puc_slug !== '') {
                $candidate_slugs[] = $puc_slug;
            }
        }

        $candidate_slugs = array_values(array_unique($candidate_slugs));

        if (isset($hook_extra['plugin']) && is_string($hook_extra['plugin']) && trim($hook_extra['plugin']) !== '') {
            if ($expected_type === 'theme') {
                return false;
            }

            $plugin_id = strtolower(ltrim(str_replace('\\', '/', trim($hook_extra['plugin'])), '/'));

            if (is_object($this->update_checker) && isset($this->update_checker->pluginFile) && is_string($this->update_checker->pluginFile)) {
                $raw_file = trim($this->update_checker->pluginFile);
                if ($raw_file !== '') {
                    $normalized_file = strtolower(ltrim(str_replace('\\', '/', $raw_file), '/'));
                    if ($plugin_id === $normalized_file) {
                        return true;
                    }

                    if (function_exists('plugin_basename')) {
                        $basename = strtolower(ltrim(str_replace('\\', '/', (string) plugin_basename($raw_file)), '/'));
                        if ($plugin_id === $basename) {
                            return true;
                        }
                    }
                }
            }

            $plugin_slug = strpos($plugin_id, '/') !== false
                ? (string) strstr($plugin_id, '/', true)
                : (string) pathinfo($plugin_id, PATHINFO_FILENAME);

            return $plugin_slug !== '' && in_array($plugin_slug, $candidate_slugs, true);
        }

        if (isset($hook_extra['theme']) && is_string($hook_extra['theme']) && trim($hook_extra['theme']) !== '') {
            if ($expected_type === 'plugin') {
                return false;
            }

            $theme_slug = strtolower(trim($hook_extra['theme']));

            if (in_array($theme_slug, $candidate_slugs, true)) {
                return true;
            }

            if (is_object($this->update_checker) && isset($this->update_checker->stylesheet) && is_string($this->update_checker->stylesheet)) {
                return strtolower(trim($this->update_checker->stylesheet)) === $theme_slug;
            }

            return false;
        }

        return false;
    }

    /**
     * 判断传入的更新包路径是否为本地已存在的临时文件（如管理员手动上传 ZIP），而非远程 URL。
     *
     * @param string $package 更新包路径或 URL。
     * @return bool
     */
    private function is_local_package_file(string $package): bool
    {
        $trimmed = trim($package);
        if ($trimmed === '') {
            return false;
        }

        if (preg_match('#^[a-z][a-z0-9+\-.]*://#i', $trimmed) || strpos($trimmed, '//') === 0) {
            return false;
        }

        return is_file($trimmed);
    }

    /**
     * 解析并校验待下载 URL 是否来自受信任的 HTTPS 更新服务器且匹配本产品的发布类型与 Slug。
     *
     * @param string $package_url 下载链接。
     * @return array{host: string, type: string, slug: string, version: string}|null
     */
    private function parse_own_download_package(string $package_url): ?array
    {
        $parsed = function_exists('wp_parse_url')
            ? wp_parse_url($package_url)
            : parse_url($package_url);

        if (!is_array($parsed)) {
            return null;
        }

        $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
        $host = strtolower(trim((string) ($parsed['host'] ?? '')));
        $path = (string) ($parsed['path'] ?? '');

        if ($scheme !== 'https' || $host === '' || $path === '') {
            return null;
        }

        $trusted_hosts = $this->get_trusted_update_hosts();
        if (!in_array($host, $trusted_hosts, true)) {
            return null;
        }

        $slug = preg_quote($this->config->product_slug(), '#');
        if (!preg_match('#^/api/(plugin|theme)/download/' . $slug . '/([^/]+)/?$#', $path, $matches)) {
            return null;
        }

        $type = strtolower($matches[1]);
        $version = rawurldecode($matches[2]);
        $expected_type = $this->get_expected_release_type();

        if ($expected_type !== '' && $type !== $expected_type) {
            return null;
        }

        if ($version === '') {
            return null;
        }

        return [
            'host'    => $host,
            'type'    => $type,
            'slug'    => $this->config->product_slug(),
            'version' => $version,
        ];
    }

    /**
     * 获取受信任的更新服务器主机名列表（优先从 PUC metadataUrl 读取，默认 api.wpcio.com）。
     *
     * @return string[]
     */
    private function get_trusted_update_hosts(): array
    {
        $hosts = [];
        $metadata_url = $this->get_update_metadata_url();

        if ($metadata_url !== '') {
            $parsed_host = function_exists('wp_parse_url')
                ? wp_parse_url($metadata_url, PHP_URL_HOST)
                : parse_url($metadata_url, PHP_URL_HOST);
            if (is_string($parsed_host) && trim($parsed_host) !== '') {
                $hosts[] = strtolower(trim($parsed_host));
            }
        }

        if ($hosts === []) {
            $hosts[] = 'api.wpcio.com';
        }

        if (function_exists('apply_filters')) {
            $filtered = apply_filters('wpzhiku_license_client_trusted_update_hosts', $hosts, $this->config->product_slug());
            if (is_array($filtered)) {
                $hosts = [];
                foreach ($filtered as $item) {
                    $h = strtolower(trim((string) $item));
                    if ($h !== '') {
                        $hosts[] = $h;
                    }
                }
            }
        }

        return array_values(array_unique($hosts));
    }

    /**
     * 从 PUC metadataUrl 推断本客户端对应的发布类型（plugin 或 theme）。
     *
     * @return string
     */
    private function get_expected_release_type(): string
    {
        $metadata_url = $this->get_update_metadata_url();
        if ($metadata_url === '') {
            return '';
        }

        $path = (string) (function_exists('wp_parse_url')
            ? wp_parse_url($metadata_url, PHP_URL_PATH)
            : parse_url($metadata_url, PHP_URL_PATH));

        if (preg_match('#^/api/(plugin|theme)/info/#', $path, $matches)) {
            return strtolower($matches[1]);
        }

        return '';
    }

    /**
     * 读取挂载的 PUC 实例的 metadataUrl。
     *
     * @return string
     */
    private function get_update_metadata_url(): string
    {
        if (!is_object($this->update_checker)) {
            return '';
        }

        if (isset($this->update_checker->metadataUrl) && is_string($this->update_checker->metadataUrl)) {
            return trim($this->update_checker->metadataUrl);
        }

        return '';
    }

    /**
     * 绕过陈旧对象缓存重新读取当前已保存的授权码，用于防止并发换码竞态。
     *
     * @return string
     */
    private function get_fresh_license_key(): string
    {
        if (function_exists('wp_cache_delete')) {
            wp_cache_delete($this->config->key_option_name(), 'options');
            wp_cache_delete('alloptions', 'options');
        }

        return $this->get_license_key();
    }

    /**
     * 下载远程更新包至临时文件，并严格校验所有 HTTP 重定向目标均为受信任的 HTTPS 域名。
     *
     * @param string $url 下载地址。
     * @return string|\WP_Error
     */
    private function download_file(string $url)
    {
        if ($this->downloader !== null) {
            return call_user_func($this->downloader, $url);
        }

        if (
            function_exists('wp_safe_remote_get')
            && function_exists('wp_tempnam')
            && function_exists('wp_remote_retrieve_response_code')
            && function_exists('wp_remote_retrieve_header')
        ) {
            $current_url = $url;
            $max_redirects = 3;

            for ($attempt = 0; $attempt <= $max_redirects; $attempt++) {
                $tmp_file = wp_tempnam($current_url);
                if (!is_string($tmp_file) || $tmp_file === '') {
                    return $this->make_wp_error('wpzhiku_download_failed', '无法创建更新包临时文件。');
                }

                $response = wp_safe_remote_get($current_url, [
                    'timeout'     => 300,
                    'redirection' => 0,
                    'stream'      => true,
                    'filename'    => $tmp_file,
                ]);

                if ($this->is_wp_error_value($response)) {
                    @unlink($tmp_file);
                    return $response;
                }

                $status_code = (int) wp_remote_retrieve_response_code($response);

                if ($status_code >= 300 && $status_code < 400) {
                    @unlink($tmp_file);

                    if ($attempt >= $max_redirects) {
                        return $this->make_wp_error(
                            'wpzhiku_too_many_redirects',
                            '更新包下载重定向次数过多，已中止安装。'
                        );
                    }

                    $location = trim((string) wp_remote_retrieve_header($response, 'location'));
                    $next_url = $this->resolve_trusted_redirect_url($location, $current_url);

                    if ($next_url === null) {
                        return $this->make_wp_error(
                            'wpzhiku_untrusted_redirect',
                            '更新包下载被重定向至不受信任的地址，已中止安装。'
                        );
                    }

                    $current_url = $next_url;
                    continue;
                }

                if ($status_code !== 200) {
                    @unlink($tmp_file);
                    return $this->make_wp_error(
                        'wpzhiku_download_failed',
                        sprintf('下载更新包失败（HTTP %d）。', $status_code)
                    );
                }

                return $tmp_file;
            }
        }

        if (function_exists('download_url')) {
            return download_url($url);
        }

        return $this->make_wp_error('wpzhiku_downloader_unavailable', '当前环境不支持 download_url()。');
    }

    /**
     * 解析并校验下载重定向目标 URL，仅允许跳转到受信任更新服务器列表内的 HTTPS 地址。
     *
     * @param string $location    HTTP Location 响应头。
     * @param string $current_url 当前请求 URL。
     * @return string|null 合法时返回绝对 HTTPS URL，否则返回 null。
     */
    private function resolve_trusted_redirect_url(string $location, string $current_url): ?string
    {
        $location = trim($location);
        if ($location === '') {
            return null;
        }

        $base = function_exists('wp_parse_url') ? wp_parse_url($current_url) : parse_url($current_url);
        if (!is_array($base) || empty($base['host'])) {
            return null;
        }

        if (strpos($location, '//') === 0) {
            $location = 'https:' . $location;
        } elseif (!preg_match('#^[a-z][a-z0-9+\-.]*://#i', $location)) {
            $base_scheme = strtolower((string) ($base['scheme'] ?? 'https'));
            $base_host = (string) $base['host'];
            $base_port = isset($base['port']) ? ':' . (int) $base['port'] : '';
            if (strpos($location, '/') === 0) {
                $location = $base_scheme . '://' . $base_host . $base_port . $location;
            } else {
                $base_dir = rtrim(dirname((string) ($base['path'] ?? '/')), '/');
                $location = $base_scheme . '://' . $base_host . $base_port . $base_dir . '/' . $location;
            }
        }

        $parsed = function_exists('wp_parse_url') ? wp_parse_url($location) : parse_url($location);
        if (!is_array($parsed)) {
            return null;
        }

        $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
        $host = strtolower(trim((string) ($parsed['host'] ?? '')));

        if ($scheme !== 'https' || $host === '') {
            return null;
        }

        if (!in_array($host, $this->get_trusted_update_hosts(), true)) {
            return null;
        }

        return $location;
    }

    /**
     * 构造 WP_Error（离线单测环境无 WP_Error 时回退为异常数组）。
     *
     * @param string $code    错误码。
     * @param string $message 错误信息。
     * @return mixed
     */
    private function make_wp_error(string $code, string $message)
    {
        if (class_exists('\WP_Error')) {
            return new \WP_Error($code, $message);
        }

        return ['error' => true, 'code' => $code, 'message' => $message];
    }

    /**
     * 判断返回值是否为 WP_Error。
     *
     * @param mixed $value 待检查值。
     * @return bool
     */
    private function is_wp_error_value($value): bool
    {
        if (function_exists('is_wp_error')) {
            return is_wp_error($value);
        }

        return is_array($value) && !empty($value['error']);
    }

    /**
     * 发送 JSON POST 请求到指定完整 URL（供授权接口及诊断上报复用）。
     *
     * @param string $url     完整目标 URL。
     * @param array  $payload JSON 请求体。
     * @param int    $timeout 超时秒数。
     * @return array
     */
    public function post_url(string $url, array $payload, int $timeout = 15): array
    {
        $args = [
            'headers' => [
                'Content-Type' => 'application/json',
                'Accept'       => 'application/json',
            ],
            'body'    => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'timeout' => $timeout,
        ];

        if ($this->http_post !== null) {
            return call_user_func($this->http_post, $url, $args);
        }

        $response = wp_remote_post($url, $args);

        if (is_wp_error($response)) {
            return [
                'ok'     => false,
                'status' => 0,
                'body'   => [],
                'error'  => '无法连接授权服务器：' . $response->get_error_message(),
            ];
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        $decoded = json_decode((string) wp_remote_retrieve_body($response), true);

        if (!is_array($decoded)) {
            return [
                'ok'     => false,
                'status' => $status,
                'body'   => [],
                'error'  => '授权服务器返回了无效响应（HTTP ' . $status . '）。',
            ];
        }

        return [
            'ok'     => true,
            'status' => $status,
            'body'   => $decoded,
            'error'  => '',
        ];
    }

    /**
     * 发送 JSON POST 请求到商城授权接口。
     *
     * @param string $path    相对路径（如 /activate）。
     * @param array  $payload JSON 请求体。
     * @return array
     */
    private function post(string $path, array $payload): array
    {
        return $this->post_url($this->config->api_base() . $path, $payload, 15);
    }

    /**
     * 清理 WordPress 插件更新缓存，使授权变更立即生效。
     *
     * @return void
     */
    private function flush_update_cache(): void
    {
        if (function_exists('delete_site_transient')) {
            delete_site_transient('update_plugins');
            delete_site_transient('update_themes');
        }

        if (function_exists('delete_option')) {
            delete_option('external_updates-' . $this->config->product_slug());
        }
    }

    /**
     * 获取当前 Unix 时间戳。
     *
     * @return int
     */
    private function now(): int
    {
        if ($this->clock !== null) {
            return (int) call_user_func($this->clock);
        }

        return time();
    }
}
