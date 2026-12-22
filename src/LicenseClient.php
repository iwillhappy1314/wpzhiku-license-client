<?php

namespace Wenprise\LicenseClient\v1;

/**
 * WPZhiku 通用插件/主题授权客户端。
 *
 * 负责与 wpzhiku-license-manager REST API 通信（激活、解绑、一次性免费试用），
 * 管理本地状态与到期判断，并为 Plugin Update Checker 注入授权查询参数。
 */
class LicenseClient
{
    /** @var Config */
    private $config;

    /** @var callable|null */
    private $http_post;

    /** @var callable|null */
    private $clock;

    /**
     * 初始化授权客户端。
     *
     * @param Config        $config    插件授权配置。
     * @param callable|null $http_post 可选 HTTP POST 回调（测试注入）。
     * @param callable|null $clock     可选时钟回调，返回当前 Unix 时间戳。
     */
    public function __construct(Config $config, ?callable $http_post = null, ?callable $clock = null)
    {
        $this->config = $config;
        $this->http_post = $http_post;
        $this->clock = $clock;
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
        return strtoupper(trim((string) get_option($this->config->key_option_name(), '')));
    }

    /**
     * 获取当前站点域名。
     *
     * @return string
     */
    public function get_site_domain(): string
    {
        $host = wp_parse_url(home_url(), PHP_URL_HOST);

        return is_string($host) ? strtolower(trim($host)) : '';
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
     * @return bool
     */
    public function is_active(): bool
    {
        $bypass = $this->config->bypass_constant();

        if ($bypass !== '' && defined($bypass) && constant($bypass)) {
            return true;
        }

        $status = $this->get_status();

        if ($this->get_license_key() === '' || (($status['status'] ?? '') !== 'active')) {
            return false;
        }

        return !$this->is_expired();
    }

    /**
     * 判断当前授权（含试用授权）是否已过期。
     *
     * @return bool
     */
    public function is_expired(): bool
    {
        $status = $this->get_status();
        $expires_at = $status['expires_at'] ?? null;

        if ($expires_at === null || $expires_at === '') {
            return false;
        }

        $expiry_timestamp = strtotime((string) $expires_at . ' UTC');

        return $expiry_timestamp !== false && $expiry_timestamp < $this->now();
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
     * 获取剩余有效天数（永久有效返回 null，已过期返回 0）。
     *
     * @return int|null
     */
    public function get_remaining_days(): ?int
    {
        $status = $this->get_status();
        $expires_at = $status['expires_at'] ?? null;

        if ($expires_at === null || $expires_at === '') {
            return null;
        }

        $expiry_timestamp = strtotime((string) $expires_at . ' UTC');
        if ($expiry_timestamp === false) {
            return null;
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
     * 向商城服务器激活授权码并绑定当前站点域名。
     *
     * @param string $license_key 用户输入的授权码。
     * @return array
     */
    public function activate(string $license_key): array
    {
        $normalized_key = strtoupper(trim($license_key));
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

        update_option($this->config->key_option_name(), $normalized_key);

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
            update_option($this->config->status_option_name(), [
                'status'               => 'active',
                'is_trial'             => !empty($license['is_trial']) || strpos($normalized_key, 'TRIAL-') === 0,
                'code'                 => (string) ($body['code'] ?? 'activated'),
                'message'              => (string) ($body['message'] ?? '授权激活成功。'),
                'domain'               => (string) ($license['domain'] ?? $domain),
                'activation_limit'     => (int) ($license['activation_limit'] ?? 1),
                'active_domains_count' => (int) ($license['active_domains_count'] ?? 1),
                'expires_at'           => $license['expires_at'] ?? null,
                'updated_at'           => gmdate('Y-m-d H:i:s', $this->now()),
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
        update_option($this->config->status_option_name(), [
            'status'     => 'inactive',
            'code'       => (string) ($body['code'] ?? 'invalid'),
            'message'    => $error_message,
            'domain'     => $domain,
            'updated_at' => gmdate('Y-m-d H:i:s', $this->now()),
        ]);

        return [
            'success' => false,
            'code'    => (string) ($body['code'] ?? 'invalid'),
            'message' => $error_message,
        ];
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
            $trial_key = strtoupper(trim((string) $body['license_key']));
            update_option($this->config->key_option_name(), $trial_key);
            update_option($this->config->status_option_name(), [
                'status'               => 'active',
                'is_trial'             => true,
                'code'                 => (string) ($body['code'] ?? 'trial_started'),
                'message'              => (string) ($body['message'] ?? '免费试用已开启。'),
                'domain'               => (string) ($license['domain'] ?? $domain),
                'activation_limit'     => (int) ($license['activation_limit'] ?? 1),
                'active_domains_count' => (int) ($license['active_domains_count'] ?? 1),
                'expires_at'           => $license['expires_at'] ?? null,
                'updated_at'           => gmdate('Y-m-d H:i:s', $this->now()),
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
     * 向商城服务器解绑当前站点域名。
     *
     * @return array
     */
    public function deactivate(): array
    {
        $license_key = $this->get_license_key();
        $domain = $this->get_site_domain();

        if ($license_key === '' || $domain === '') {
            delete_option($this->config->status_option_name());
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
            update_option($this->config->status_option_name(), [
                'status'     => 'inactive',
                'code'       => 'deactivated',
                'message'    => '当前站点已解绑。',
                'domain'     => $domain,
                'updated_at' => gmdate('Y-m-d H:i:s', $this->now()),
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
     * 为 Plugin Update Checker 的更新检查请求追加 domain 与 license_key 参数。
     *
     * @param array $query_args 现有查询参数。
     * @return array
     */
    public function append_update_query_args(array $query_args): array
    {
        $domain = $this->get_site_domain();
        $license_key = $this->get_license_key();

        if ($domain !== '') {
            $query_args['domain'] = $domain;
        }

        if ($license_key !== '') {
            $query_args['license_key'] = $license_key;
        }

        return $query_args;
    }

    /**
     * 将本客户端直接挂载到 Plugin Update Checker 实例上。
     *
     * @param object $update_checker PUC 更新检查器实例（需提供 addQueryArgFilter 方法）。
     * @return void
     */
    public function attach_to_update_checker($update_checker): void
    {
        if (is_object($update_checker) && method_exists($update_checker, 'addQueryArgFilter')) {
            $update_checker->addQueryArgFilter([$this, 'append_update_query_args']);
        }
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
        $url = $this->config->api_base() . $path;
        $args = [
            'headers' => [
                'Content-Type' => 'application/json',
                'Accept'       => 'application/json',
            ],
            'body'    => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'timeout' => 15,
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
