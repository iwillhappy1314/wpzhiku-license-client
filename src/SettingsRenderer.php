<?php

namespace Wenprise\LicenseClient\v2;

/**
 * 可复用的 WordPress 后台授权设置表单处理与渲染器（v2）。
 *
 * 支持激活、免费试用、解绑、立即重新验证，以及最后验证时间与网络故障缓冲期提示。
 */
class SettingsRenderer
{
    /** @var LicenseClient */
    private $client;

    /**
     * 初始化渲染器。
     *
     * @param LicenseClient $client 授权客户端实例。
     */
    public function __construct(LicenseClient $client)
    {
        $this->client = $client;
    }

    /**
     * 注册表单处理与未激活后台提醒钩子。
     *
     * @return void
     */
    public function register_hooks(): void
    {
        add_action('admin_init', [$this, 'handle_action']);
        add_action('admin_notices', [$this, 'render_inactive_admin_notice']);
    }

    /**
     * 处理授权激活、刷新验证、开启试用与解绑表单提交。
     *
     * @return void
     */
    public function handle_action(): void
    {
        $config = $this->client->config();
        $op_field = $this->op_field_name();

        if (
            !is_admin()
            || !current_user_can($config->capability())
            || strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST'
            || empty($_POST[$op_field])
        ) {
            return;
        }

        $nonce = isset($_POST['_wpnonce']) ? sanitize_text_field(wp_unslash((string) $_POST['_wpnonce'])) : '';
        if (!wp_verify_nonce($nonce, $this->nonce_action())) {
            wp_die('安全校验失败，请刷新页面后重试。');
        }

        $op = sanitize_key((string) $_POST[$op_field]);

        if ($op === 'activate') {
            $key_field = $this->key_field_name();
            $license_key = isset($_POST[$key_field])
                ? sanitize_text_field(wp_unslash((string) $_POST[$key_field]))
                : '';
            $result = $this->client->activate($license_key);
        } elseif ($op === 'refresh') {
            $result = $this->client->refresh();
        } elseif ($op === 'start_trial' && $config->allow_trial()) {
            $email_field = $this->trial_email_field_name();
            $trial_email = isset($_POST[$email_field])
                ? sanitize_email(wp_unslash((string) $_POST[$email_field]))
                : '';
            $result = $this->client->start_trial($trial_email);
        } elseif ($op === 'deactivate') {
            $result = $this->client->deactivate();
        } elseif ($op === 'save_telemetry' && $config->allow_telemetry()) {
            $telemetry_field = $this->telemetry_field_name();
            $enabled = !empty($_POST[$telemetry_field]);
            $this->client->telemetry()->set_enabled($enabled);
            $result = [
                'success' => true,
                'message' => $enabled ? '已开启匿名性能与错误诊断上报。' : '已关闭匿名性能与错误诊断上报。',
            ];
        } else {
            return;
        }

        set_transient(
            $this->notice_transient_key(),
            [
                'type'    => !empty($result['success']) ? 'success' : 'error',
                'message' => (string) ($result['message'] ?? ''),
            ],
            60
        );

        $redirect_url = $config->license_tab_url();
        if ($redirect_url === '') {
            $redirect_url = wp_get_referer() ?: admin_url();
        }

        wp_safe_redirect($redirect_url);
        exit;
    }

    /**
     * 在其他后台页面渲染未激活或试用到期的提醒横幅。
     *
     * @return void
     */
    public function render_inactive_admin_notice(): void
    {
        $config = $this->client->config();

        if (!current_user_can($config->capability())) {
            return;
        }

        $current_page = isset($_GET['page']) ? sanitize_key((string) $_GET['page']) : '';
        if ($config->settings_page_slug() !== '' && $current_page === $config->settings_page_slug()) {
            return;
        }

        if ($this->client->is_active()) {
            return;
        }

        $license_url = $config->license_tab_url();
        $message = $this->client->is_expired()
            ? sprintf('%s 授权/试用已到期，核心功能已暂停。', $config->product_name())
            : sprintf('%s 尚未激活授权，核心功能已暂停。', $config->product_name());

        echo '<div class="notice notice-warning"><p>' . esc_html($message);
        if ($license_url !== '') {
            $cta = $config->allow_trial() ? '前往激活或开启免费试用' : '前往激活授权';
            echo ' <a href="' . esc_url($license_url) . '">' . esc_html($cta) . '</a>';
        }
        echo '</p></div>';
    }

    /**
     * 渲染并消费最近一次操作结果提示。
     *
     * @return void
     */
    public function render_notice(): void
    {
        $key = $this->notice_transient_key();
        $notice = get_transient($key);

        if ($notice === false) {
            return;
        }

        delete_transient($key);

        if (!is_array($notice) || empty($notice['message'])) {
            return;
        }

        $css_class = ($notice['type'] ?? '') === 'success' ? 'success' : 'error';
        echo '<div class="notice notice-' . esc_attr($css_class) . ' is-dismissible"><p>'
            . esc_html((string) $notice['message'])
            . '</p></div>';
    }

    /**
     * 渲染未激活时的功能锁定提示卡片。
     *
     * @param string $custom_message 可选自定义说明文案。
     * @return void
     */
    public function render_locked_card(string $custom_message = ''): void
    {
        $config = $this->client->config();
        $license_url = $config->license_tab_url();
        $cta = $config->allow_trial() ? '前往激活或开启免费试用' : '前往激活授权';

        if ($custom_message === '') {
            $custom_message = $this->client->is_expired()
                ? sprintf('当前站点的 %s 授权或试用期已到期，核心功能已暂停。', $config->product_name())
                : sprintf('在完成授权激活前，%s 核心功能不可用。', $config->product_name());
        }
        ?>
        <div class="card" style="max-width:800px;margin:0;padding:16px 20px;">
            <h2 style="margin-top:0;">插件尚未激活</h2>
            <p><?php echo esc_html($custom_message); ?></p>
            <?php if ($license_url !== '') : ?>
                <p>
                    <a href="<?php echo esc_url($license_url); ?>" class="button button-primary">
                        <?php echo esc_html($cta); ?>
                    </a>
                </p>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * 渲染「插件授权设置」卡片与表单。
     *
     * @return void
     */
    public function render_license_card(): void
    {
        $this->render_license_settings(true);
    }

    /**
     * 在原生设置页面或 Tab 中渲染授权表单，不输出卡片容器。
     *
     * @return void
     */
    public function render_license_form(): void
    {
        $this->render_license_settings(false);
    }

    /**
     * 统一渲染授权状态和操作表单，并按需输出卡片容器。
     *
     * @param bool $with_card 是否使用卡片容器。
     * @return void
     */
    private function render_license_settings(bool $with_card): void
    {
        $config = $this->client->config();
        $license_key = $this->client->get_license_key();
        $license_status = $this->client->get_status();
        $site_domain = $this->client->get_site_domain();
        $is_active = $this->client->is_active();
        $is_trial = $this->client->is_trial();
        $is_expired = $this->client->is_expired();
        $is_in_grace = $this->client->is_in_grace_period();
        $remaining_days = $this->client->get_remaining_days();
        $last_verified_at = (int) ($license_status['last_verified_at'] ?? 0);
        $key_field = $this->key_field_name();
        $email_field = $this->trial_email_field_name();
        $op_field = $this->op_field_name();
        ?>
        <?php if ($with_card) : ?>
            <div class="card" style="max-width:800px;margin:0;padding:16px 20px;">
        <?php endif; ?>
            <h2<?php if ($with_card) : ?> style="margin-top:0;"<?php endif; ?>>插件授权设置</h2>
            <p>
                状态：
                <?php if ($is_active && $is_trial) : ?>
                    <span style="display:inline-block;padding:2px 8px;border-radius:3px;background:#e8f0fe;color:#1967d2;font-weight:600;">
                        试用中<?php echo $remaining_days !== null ? '（剩余 ' . esc_html((string) $remaining_days) . ' 天）' : ''; ?>
                    </span>
                <?php elseif ($is_active) : ?>
                    <span style="display:inline-block;padding:2px 8px;border-radius:3px;background:#e6f4ea;color:#137333;font-weight:600;">已激活</span>
                <?php elseif ($is_expired) : ?>
                    <span style="display:inline-block;padding:2px 8px;border-radius:3px;background:#fce8e6;color:#c5221f;font-weight:600;">
                        <?php echo $is_trial ? '试用已到期' : '授权已过期'; ?>
                    </span>
                <?php else : ?>
                    <span style="display:inline-block;padding:2px 8px;border-radius:3px;background:#f1f3f4;color:#5f6368;font-weight:600;">未激活</span>
                <?php endif; ?>
                <span style="margin-left:12px;color:#666;">当前站点域名：<code><?php echo esc_html($site_domain); ?></code></span>
            </p>

            <?php if ($is_active) : ?>
                <?php
                $limit = (int) ($license_status['activation_limit'] ?? 1);
                $used = (int) ($license_status['active_domains_count'] ?? 1);
                $limit_text = $limit === 0 ? sprintf('%d / 不限', $used) : sprintf('%d / %d', $used, $limit);
                $expires_at = $license_status['expires_at'] ?? null;
                $expiry_text = ($expires_at === null || $expires_at === '') ? '永久有效' : (string) $expires_at . ' UTC';
                $verified_text = $last_verified_at > 0 ? gmdate('Y-m-d H:i:s', $last_verified_at) . ' UTC' : '待验证';
                ?>
                <p style="color:#555;">
                    绑定额度：<strong><?php echo esc_html($limit_text); ?></strong>
                    <span style="margin-left:16px;">有效期：<strong><?php echo esc_html($expiry_text); ?></strong></span>
                    <span style="margin-left:16px;">最后验证：<strong><?php echo esc_html($verified_text); ?></strong></span>
                </p>
                <?php if ($is_in_grace) : ?>
                    <p style="color:#996800;background:#fcf9e8;border-left:4px solid #dba617;padding:8px 12px;">
                        最近一次连接授权服务器失败，当前处于离线缓冲期（剩余约 <?php echo esc_html((string) $this->client->get_grace_remaining_hours()); ?> 小时）。请检查站点网络后点击「立即重新验证」。
                    </p>
                <?php endif; ?>
            <?php elseif (!empty($license_status['message'])) : ?>
                <p style="color:#b32d2e;"><?php echo esc_html((string) $license_status['message']); ?></p>
            <?php endif; ?>

            <form method="post" action="">
                <?php wp_nonce_field($this->nonce_action()); ?>
                <table class="form-table" role="presentation" style="margin-top:0;">
                    <tr>
                        <th scope="row"><label for="<?php echo esc_attr($key_field); ?>">License Key</label></th>
                        <td>
                            <input
                                type="text"
                                id="<?php echo esc_attr($key_field); ?>"
                                name="<?php echo esc_attr($key_field); ?>"
                                value="<?php echo esc_attr($license_key); ?>"
                                placeholder="WPZK-XXXX-XXXX-XXXX-XXXX"
                                class="regular-text"
                                autocomplete="off"
                            >
                            <p class="description">
                                输入在 <a href="<?php echo esc_url($config->account_url()); ?>" target="_blank" rel="noopener noreferrer">WPZhiku 我的账户 → 我的授权</a> 中获取的授权码，激活后即可使用全部功能并接收自动更新。
                            </p>
                        </td>
                    </tr>
                    <?php if (!$is_active && $config->allow_trial()) : ?>
                        <tr>
                            <th scope="row"><label for="<?php echo esc_attr($email_field); ?>">试用提醒邮箱</label></th>
                            <td>
                                <input
                                    type="email"
                                    id="<?php echo esc_attr($email_field); ?>"
                                    name="<?php echo esc_attr($email_field); ?>"
                                    value="<?php echo esc_attr($this->client->resolve_trial_email()); ?>"
                                    placeholder="you@example.com"
                                    class="regular-text"
                                >
                                <p class="description">
                                    点击「开启免费试用」时将随当前域名一并提交，用于接收试用到期提醒。
                                </p>
                            </td>
                        </tr>
                    <?php endif; ?>
                    <?php if ($config->allow_telemetry()) : ?>
                        <?php $telemetry_field = $this->telemetry_field_name(); ?>
                        <tr>
                            <th scope="row">性能与错误诊断</th>
                            <td>
                                <label for="<?php echo esc_attr($telemetry_field); ?>">
                                    <input
                                        type="checkbox"
                                        id="<?php echo esc_attr($telemetry_field); ?>"
                                        name="<?php echo esc_attr($telemetry_field); ?>"
                                        value="1"
                                        <?php checked($this->client->telemetry()->is_enabled()); ?>
                                    >
                                    允许匿名上报本插件的报错与慢耗时统计，帮助快速定位问题
                                </label>
                                <button
                                    type="submit"
                                    name="<?php echo esc_attr($op_field); ?>"
                                    value="save_telemetry"
                                    class="button button-small"
                                    style="margin-left:8px;"
                                >
                                    保存诊断设置
                                </button>
                                <p class="description">
                                    仅采集脱敏后的本插件错误堆栈与执行耗时，绝不采集订单、客户隐私及其他插件数据，可随时关闭。
                                </p>
                            </td>
                        </tr>
                    <?php endif; ?>
                </table>
                <p class="submit" style="margin-top:0;padding-top:0;">
                    <button type="submit" name="<?php echo esc_attr($op_field); ?>" value="activate" class="button button-primary">
                        <?php echo ($is_active && !$is_trial) ? '更换 / 重新激活' : '激活授权'; ?>
                    </button>
                    <?php if ($is_active) : ?>
                        <button
                            type="submit"
                            name="<?php echo esc_attr($op_field); ?>"
                            value="refresh"
                            class="button"
                            style="margin-left:8px;"
                        >
                            立即重新验证
                        </button>
                    <?php endif; ?>
                    <?php if (!$is_active && $config->allow_trial()) : ?>
                        <button
                            type="submit"
                            name="<?php echo esc_attr($op_field); ?>"
                            value="start_trial"
                            class="button"
                            style="margin-left:8px;"
                        >
                            开启免费试用
                        </button>
                    <?php elseif ($is_active && !$is_trial) : ?>
                        <button
                            type="submit"
                            name="<?php echo esc_attr($op_field); ?>"
                            value="deactivate"
                            class="button"
                            style="margin-left:8px;"
                            onclick="return confirm('确定要解绑当前站点的授权吗？解绑后核心功能将暂停，且无法自动接收更新。');"
                        >
                            解绑当前站点
                        </button>
                    <?php endif; ?>
                </p>
            </form>
        <?php if ($with_card) : ?>
            </div>
        <?php endif; ?>
        <?php
    }

    /**
     * 获取 Nonce 动作名。
     *
     * @return string
     */
    private function nonce_action(): string
    {
        return 'wpzhiku_license_action_' . $this->client->config()->field_prefix();
    }

    /**
     * 获取操作按钮字段名。
     *
     * @return string
     */
    private function op_field_name(): string
    {
        return 'wpzhiku_license_op_' . $this->client->config()->field_prefix();
    }

    /**
     * 获取授权码输入框字段名。
     *
     * @return string
     */
    private function key_field_name(): string
    {
        return 'wpzhiku_license_key_' . $this->client->config()->field_prefix();
    }

    /**
     * 获取试用邮箱输入框字段名。
     *
     * @return string
     */
    private function trial_email_field_name(): string
    {
        return 'wpzhiku_trial_email_' . $this->client->config()->field_prefix();
    }

    /**
     * 获取诊断开关复选框字段名。
     *
     * @return string
     */
    private function telemetry_field_name(): string
    {
        return 'wpzhiku_telemetry_' . $this->client->config()->field_prefix();
    }

    /**
     * 获取当前用户操作提示的 transient 键名。
     *
     * @return string
     */
    private function notice_transient_key(): string
    {
        $user_id = function_exists('get_current_user_id') ? (int) get_current_user_id() : 0;

        return 'wpzhiku_lic_notice_' . md5($this->client->config()->product_slug() . '_' . $user_id);
    }
}
