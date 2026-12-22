<?php

namespace Wenprise\LicenseClient\v1;

/**
 * 插件授权客户端配置对象。
 */
class Config
{
    public const DEFAULT_API_BASE = 'https://www.wpzhiku.com/wp-json/wpzhiku/v1/licenses';
    public const DEFAULT_ACCOUNT_URL = 'https://www.wpzhiku.com/my-account/licenses/';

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

    /**
     * 初始化配置。
     *
     * @param array $args {
     *     @type string $product_slug       必填：插件或主题发布 slug（需与 wpzhiku.com 和 api.wpcio.com 一致）。
     *     @type string $product_name       可选：插件显示名称（用于后台提示文案）。
     *     @type string $option_prefix      可选：wp_options 键名前缀（默认 wpzhiku_lic_{slug}_）。
     *     @type string $api_base           可选：授权 REST API 基础地址。
     *     @type string $account_url        可选：客户自助管理授权页面地址。
     *     @type string $settings_page_slug 可选：插件设置页的 page 参数值。
     *     @type string $license_tab_url    可选：授权 Tab 的完整后台地址（默认按 settings_page_slug 拼接）。
     *     @type string $bypass_constant    可选：本地调试豁免常量名。
     *     @type string $capability         可选：管理授权所需权限（默认 manage_options）。
     *     @type bool   $allow_trial        可选：是否显示一键免费试用按钮（默认 true）。
     * }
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
}
