<?php

namespace Wenprise\LicenseClient\v2;

/**
 * 插件授权客户端配置对象（v2 命名空间，完全兼容 v1 的 option 键名与配置参数）。
 */
class Config
{
    public const DEFAULT_API_BASE = 'https://www.wpzhiku.com/wp-json/wpzhiku/v1/licenses';
    public const DEFAULT_ACCOUNT_URL = 'https://www.wpzhiku.com/my-account/licenses/';
    public const DEFAULT_REFRESH_INTERVAL = 86400;
    public const DEFAULT_GRACE_PERIOD = 259200;

    /** @var string */
    private $product_slug;

    /** @var string */
    private $product_name;

    /** @var string */
    private $option_prefix;

    /** @var string */
    private $api_base;

    /** @var string */
    private $account_url;

    /** @var string */
    private $settings_page_slug;

    /** @var string */
    private $license_tab_url;

    /** @var string */
    private $bypass_constant;

    /** @var string */
    private $capability;

    /** @var bool */
    private $allow_trial;

    /** @var bool */
    private $allow_telemetry;

    /** @var bool */
    private $telemetry_default;

    /** @var string */
    private $plugin_version;

    /** @var int */
    private $refresh_interval;

    /** @var int */
    private $grace_period;

    /**
     * 初始化配置。
     *
     * @param array $args 配置项数组。
     */
    public function __construct(array $args)
    {
        $slug = trim((string) ($args['product_slug'] ?? ''));

        if ($slug === '') {
            throw new \InvalidArgumentException('product_slug is required for Wenprise LicenseClient.');
        }

        $safe_slug = (string) preg_replace('/[^a-z0-9_]+/', '_', strtolower($slug));

        $this->product_slug = $slug;
        $this->product_name = trim((string) ($args['product_name'] ?? $slug));
        $this->option_prefix = isset($args['option_prefix']) && trim((string) $args['option_prefix']) !== ''
            ? (string) $args['option_prefix']
            : 'wpzhiku_lic_' . trim($safe_slug, '_') . '_';
        $this->api_base = rtrim(trim((string) ($args['api_base'] ?? self::DEFAULT_API_BASE)), '/');
        $this->account_url = trim((string) ($args['account_url'] ?? self::DEFAULT_ACCOUNT_URL));
        $this->settings_page_slug = trim((string) ($args['settings_page_slug'] ?? ''));
        $this->license_tab_url = trim((string) ($args['license_tab_url'] ?? ''));
        $this->bypass_constant = trim((string) ($args['bypass_constant'] ?? ''));
        $this->capability = trim((string) ($args['capability'] ?? 'manage_options'));
        $this->allow_trial = array_key_exists('allow_trial', $args) ? (bool) $args['allow_trial'] : true;
        $this->allow_telemetry = array_key_exists('allow_telemetry', $args) ? (bool) $args['allow_telemetry'] : true;
        $this->telemetry_default = array_key_exists('telemetry_default', $args) ? (bool) $args['telemetry_default'] : false;
        $this->plugin_version = trim((string) ($args['plugin_version'] ?? ''));
        $this->refresh_interval = isset($args['refresh_interval'])
            ? max(300, (int) $args['refresh_interval'])
            : self::DEFAULT_REFRESH_INTERVAL;
        $this->grace_period = isset($args['grace_period'])
            ? max(0, (int) $args['grace_period'])
            : self::DEFAULT_GRACE_PERIOD;
    }

    /**
     * 获取产品 Slug。
     *
     * @return string
     */
    public function product_slug(): string
    {
        return $this->product_slug;
    }

    /**
     * 获取产品名称。
     *
     * @return string
     */
    public function product_name(): string
    {
        return $this->product_name;
    }

    /**
     * 获取保存 License Key 的 wp_options 键名。
     *
     * @return string
     */
    public function key_option_name(): string
    {
        return $this->option_prefix . 'license_key';
    }

    /**
     * 获取保存授权状态的 wp_options 键名。
     *
     * @return string
     */
    public function status_option_name(): string
    {
        return $this->option_prefix . 'license_status';
    }

    /**
     * 获取表单字段与 Nonce 前缀。
     *
     * @return string
     */
    public function field_prefix(): string
    {
        return (string) preg_replace('/[^a-z0-9_]+/', '_', strtolower($this->product_slug));
    }

    /**
     * 获取后台定时刷新授权状态的 WP-Cron 钩子名。
     *
     * @return string
     */
    public function cron_hook_name(): string
    {
        return 'wpzhiku_lic_daily_refresh_' . $this->field_prefix();
    }

    /**
     * 获取定期向服务器校验的间隔（秒，默认 24 小时）。
     *
     * @return int
     */
    public function refresh_interval(): int
    {
        return $this->refresh_interval;
    }

    /**
     * 获取网络故障缓冲期（秒，默认 72 小时）。
     *
     * @return int
     */
    public function grace_period(): int
    {
        return $this->grace_period;
    }

    /**
     * 获取授权 REST API 基础地址。
     *
     * @return string
     */
    public function api_base(): string
    {
        $base = $this->api_base;

        if (function_exists('apply_filters')) {
            $filtered = apply_filters('wpzhiku_license_client_api_base', $base, $this->product_slug);
            if (is_string($filtered) && trim($filtered) !== '') {
                $base = rtrim(trim($filtered), '/');
            }
        }

        return $base;
    }

    /**
     * 获取商城「我的授权」地址。
     *
     * @return string
     */
    public function account_url(): string
    {
        return $this->account_url;
    }

    /**
     * 获取设置页 page 参数值。
     *
     * @return string
     */
    public function settings_page_slug(): string
    {
        return $this->settings_page_slug;
    }

    /**
     * 获取授权 Tab 后台完整 URL。
     *
     * @return string
     */
    public function license_tab_url(): string
    {
        if ($this->license_tab_url !== '') {
            return $this->license_tab_url;
        }

        if ($this->settings_page_slug !== '' && function_exists('admin_url')) {
            return admin_url('admin.php?page=' . rawurlencode($this->settings_page_slug) . '&tab=license');
        }

        return '';
    }

    /**
     * 获取本地调试豁免常量名。
     *
     * @return string
     */
    public function bypass_constant(): string
    {
        return $this->bypass_constant;
    }

    /**
     * 获取操作权限要求。
     *
     * @return string
     */
    public function capability(): string
    {
        return $this->capability;
    }

    /**
     * 是否允许展示免费试用入口。
     *
     * @return bool
     */
    public function allow_trial(): bool
    {
        return $this->allow_trial;
    }

    /**
     * 是否允许展示并启用性能与错误诊断功能。
     *
     * @return bool
     */
    public function allow_telemetry(): bool
    {
        return $this->allow_telemetry;
    }

    /**
     * 诊断上报开关的默认状态（默认 false，需客户在后台勾选开启）。
     *
     * @return bool
     */
    public function telemetry_default(): bool
    {
        return $this->telemetry_default;
    }

    /**
     * 获取当前插件版本号（可选配置项）。
     *
     * @return string
     */
    public function plugin_version(): string
    {
        return $this->plugin_version;
    }

    /**
     * 获取保存诊断开关的 wp_options 键名。
     *
     * @return string
     */
    public function telemetry_option_name(): string
    {
        return $this->option_prefix . 'telemetry_enabled';
    }

    /**
     * 获取定时异步上报诊断数据的 WP-Cron 钩子名。
     *
     * @return string
     */
    public function telemetry_cron_hook_name(): string
    {
        return 'wpzhiku_lic_telemetry_flush_' . $this->field_prefix();
    }

    /**
     * 获取诊断上报 REST 接口完整 URL。
     *
     * @return string
     */
    public function telemetry_url(): string
    {
        $base = $this->api_base();
        $url = preg_replace('#/licenses$#', '/telemetry/report', $base);
        if (!is_string($url) || $url === $base) {
            $url = rtrim($base, '/') . '/telemetry/report';
        }

        if (function_exists('apply_filters')) {
            $filtered = apply_filters('wpzhiku_license_client_telemetry_url', $url, $this->product_slug);
            if (is_string($filtered) && trim($filtered) !== '') {
                $url = trim($filtered);
            }
        }

        return $url;
    }
}
