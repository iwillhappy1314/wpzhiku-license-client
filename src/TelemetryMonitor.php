<?php

namespace Wenprise\LicenseClient\v2;

/**
 * 轻量级插件性能与错误监控器（v2）。
 *
 * 设计原则：
 * - 严格按插件目录隔离，仅捕获属于当前插件的致命错误及显式上报的异常/耗时；
 * - 所有数据先脱敏、按指纹去重暂存本地，仅通过 WP-Cron 异步批量上报，绝不阻塞前台请求；
 * - 仅在用户开启诊断开关且当前站点持有有效授权/试用时上报，失败静默退避。
 */
class TelemetryMonitor
{
    private const MAX_BUFFERED_ERRORS = 50;
    private const MAX_BUFFERED_METRICS = 40;
    private const BUFFER_TTL = 86400;

    /** @var LicenseClient */
    private $client;

    /** @var string */
    private $plugin_dir = '';

    /** @var string */
    private $plugin_version = '';

    /** @var bool */
    private $shutdown_registered = false;

    /** @var array|null 离线测试环境（无 WordPress transient）下的内存缓冲 */
    private $memory_buffer = null;

    /**
     * 初始化监控器。
     *
     * @param LicenseClient $client 授权客户端实例。
     */
    public function __construct(LicenseClient $client)
    {
        $this->client = $client;
        $this->plugin_version = $client->config()->plugin_version();
    }

    /**
     * 绑定插件主文件并注册致命错误捕获钩子（仅捕获属于本插件目录内的致命错误）。
     *
     * @param string $plugin_file    插件主文件绝对路径。
     * @param string $plugin_version 可选插件版本号（留空时从 Config 或插件头读取）。
     * @return void
     */
    public function register(string $plugin_file, string $plugin_version = ''): void
    {
        if ($plugin_file !== '') {
            $dir = str_replace('\\', '/', dirname($plugin_file));
            $this->plugin_dir = rtrim($dir, '/') . '/';
        }

        if ($plugin_version !== '') {
            $this->plugin_version = trim($plugin_version);
        } elseif ($this->plugin_version === '' && $plugin_file !== '' && is_file($plugin_file)) {
            $this->plugin_version = $this->read_plugin_header_version($plugin_file);
        }

        if (!$this->shutdown_registered && $this->plugin_dir !== '') {
            $this->shutdown_registered = true;
            register_shutdown_function([$this, 'handle_shutdown']);
        }
    }

    /**
     * 判断当前站点是否启用了匿名性能与错误诊断上报。
     *
     * @return bool
     */
    public function is_enabled(): bool
    {
        $config = $this->client->config();
        if (!$config->allow_telemetry()) {
            return false;
        }

        $default = $config->telemetry_default() ? 'yes' : 'no';
        if (function_exists('get_option')) {
            $stored = get_option($config->telemetry_option_name(), $default);
            return in_array($stored, ['yes', '1', 1, true], true);
        }

        return $config->telemetry_default();
    }

    /**
     * 更新当前站点的诊断开关。
     *
     * @param bool $enabled 是否开启。
     * @return void
     */
    public function set_enabled(bool $enabled): void
    {
        if (function_exists('update_option')) {
            update_option($this->client->config()->telemetry_option_name(), $enabled ? 'yes' : 'no');
        }

        if (!$enabled) {
            $this->clear_buffer();
        }
    }

    /**
     * PHP shutdown 回调：捕获并记录属于本插件目录内的未捕获致命错误。
     *
     * @return void
     */
    public function handle_shutdown(): void
    {
        if (!$this->is_enabled() || $this->plugin_dir === '') {
            return;
        }

        $last = error_get_last();
        if (!is_array($last)) {
            return;
        }

        $fatal_types = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR];
        if (!in_array((int) ($last['type'] ?? 0), $fatal_types, true)) {
            return;
        }

        $file = str_replace('\\', '/', (string) ($last['file'] ?? ''));
        if ($file === '' || strpos($file, $this->plugin_dir) !== 0) {
            return;
        }

        $this->capture_error(
            'fatal',
            (string) ($last['message'] ?? 'Fatal error'),
            $file,
            (int) ($last['line'] ?? 0),
            ''
        );
    }

    /**
     * 捕获并记录本插件抛出的异常（适合在 try/catch 中显式调用）。
     *
     * @param \Throwable $exception 异常对象。
     * @param string     $context   可选业务场景前缀。
     * @return void
     */
    public function capture_exception(\Throwable $exception, string $context = ''): void
    {
        $prefix = trim($context) !== '' ? '[' . trim($context) . '] ' : '';
        $message = $prefix . get_class($exception) . ': ' . $exception->getMessage();

        $this->capture_error(
            'exception',
            $message,
            $exception->getFile(),
            (int) $exception->getLine(),
            $exception->getTraceAsString()
        );
    }

    /**
     * 记录一条脱敏后的错误事件到本地缓冲（按指纹去重聚合，不立即发网络请求）。
     *
     * @param string $level   级别（fatal / exception / error / warning）。
     * @param string $message 错误消息。
     * @param string $file    文件路径。
     * @param int    $line    行号。
     * @param string $trace   可选调用栈。
     * @return void
     */
    public function capture_error(
        string $level,
        string $message,
        string $file = '',
        int $line = 0,
        string $trace = ''
    ): void {
        if (!$this->is_enabled()) {
            return;
        }

        $normalized_level = strtolower(trim($level));
        if (!in_array($normalized_level, ['fatal', 'exception', 'error', 'warning'], true)) {
            $normalized_level = 'error';
        }

        $clean_message = $this->sanitize_text($message);
        if ($clean_message === '') {
            return;
        }

        $relative_file = $this->relativize_path($file);
        $line_number = max(0, $line);
        $clean_trace = $this->sanitize_text($trace);
        $fingerprint = hash('sha256', $normalized_level . '|' . $relative_file . ':' . $line_number . '|' . $clean_message);

        $buffer = $this->get_buffer();
        $errors = isset($buffer['errors']) && is_array($buffer['errors']) ? $buffer['errors'] : [];

        if (isset($errors[$fingerprint])) {
            $errors[$fingerprint]['count'] = (int) ($errors[$fingerprint]['count'] ?? 1) + 1;
            if ($clean_trace !== '') {
                $errors[$fingerprint]['stack_trace'] = $clean_trace;
            }
        } else {
            if (count($errors) >= self::MAX_BUFFERED_ERRORS) {
                return;
            }

            $errors[$fingerprint] = [
                'fingerprint' => $fingerprint,
                'level'       => $normalized_level,
                'message'     => $clean_message,
                'file_path'   => $relative_file,
                'line_number' => $line_number,
                'stack_trace' => $clean_trace,
                'count'       => 1,
            ];
        }

        $buffer['errors'] = $errors;
        $this->save_buffer($buffer);
    }

    /**
     * 测量一段业务代码的执行耗时；如抛出异常则自动捕获后继续原样抛出。
     *
     * @param string   $metric_name       指标名称（如 sync_order、api_request）。
     * @param callable $callback          待测量回调。
     * @param float    $slow_threshold_ms 慢操作阈值（毫秒，默认 500ms）。
     * @return mixed
     */
    public function measure(string $metric_name, callable $callback, float $slow_threshold_ms = 500.0)
    {
        $start = microtime(true);

        try {
            return $callback();
        } catch (\Throwable $e) {
            $this->capture_exception($e, $metric_name);
            throw $e;
        } finally {
            $elapsed_ms = (microtime(true) - $start) * 1000.0;
            $this->record_timing($metric_name, $elapsed_ms, $slow_threshold_ms);
        }
    }

    /**
     * 记录单次性能耗时到本地聚合缓冲（不立即发网络请求）。
     *
     * @param string $metric_name       指标名称。
     * @param float  $duration_ms       耗时（毫秒）。
     * @param float  $slow_threshold_ms 慢操作阈值（毫秒，默认 500ms）。
     * @return void
     */
    public function record_timing(string $metric_name, float $duration_ms, float $slow_threshold_ms = 500.0): void
    {
        if (!$this->is_enabled()) {
            return;
        }

        $name = trim($metric_name);
        if ($name === '' || !preg_match('/^[a-zA-Z0-9_.:-]{1,128}$/', $name)) {
            return;
        }

        $ms = max(0.0, min(600000.0, $duration_ms));
        $is_slow = $ms >= max(1.0, $slow_threshold_ms);

        $buffer = $this->get_buffer();
        $metrics = isset($buffer['metrics']) && is_array($buffer['metrics']) ? $buffer['metrics'] : [];

        if (isset($metrics[$name])) {
            $metrics[$name]['sample_count'] = (int) ($metrics[$name]['sample_count'] ?? 0) + 1;
            $metrics[$name]['total_ms'] = round((float) ($metrics[$name]['total_ms'] ?? 0.0) + $ms, 2);
            $metrics[$name]['max_ms'] = round(max((float) ($metrics[$name]['max_ms'] ?? 0.0), $ms), 2);
            $metrics[$name]['slow_count'] = (int) ($metrics[$name]['slow_count'] ?? 0) + ($is_slow ? 1 : 0);
        } else {
            if (count($metrics) >= self::MAX_BUFFERED_METRICS) {
                return;
            }

            $metrics[$name] = [
                'metric_name'  => $name,
                'sample_count' => 1,
                'total_ms'     => round($ms, 2),
                'max_ms'       => round($ms, 2),
                'slow_count'   => $is_slow ? 1 : 0,
            ];
        }

        $buffer['metrics'] = $metrics;
        $this->save_buffer($buffer);
    }

    /**
     * 将本地聚合的错误与性能指标批量上报至授权服务器（由 WP-Cron 后台异步调用）。
     *
     * @return array{sent: bool, code: string, errors_count: int, metrics_count: int}
     */
    public function flush(): array
    {
        if (!$this->is_enabled()) {
            return ['sent' => false, 'code' => 'disabled', 'errors_count' => 0, 'metrics_count' => 0];
        }

        if (!$this->client->is_active()) {
            return ['sent' => false, 'code' => 'inactive_license', 'errors_count' => 0, 'metrics_count' => 0];
        }

        $buffer = $this->get_buffer();
        $errors = isset($buffer['errors']) && is_array($buffer['errors']) ? array_values($buffer['errors']) : [];
        $metrics = isset($buffer['metrics']) && is_array($buffer['metrics']) ? array_values($buffer['metrics']) : [];

        if ($errors === [] && $metrics === []) {
            return ['sent' => false, 'code' => 'empty', 'errors_count' => 0, 'metrics_count' => 0];
        }

        $wp_version = isset($GLOBALS['wp_version']) ? (string) $GLOBALS['wp_version'] : '';
        $response = $this->client->post_url(
            $this->client->config()->telemetry_url(),
            [
                'license_key'    => $this->client->get_license_key(),
                'product_slug'   => $this->client->config()->product_slug(),
                'domain'         => $this->client->get_site_domain(),
                'plugin_version' => $this->plugin_version,
                'php_version'    => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION,
                'wp_version'     => $wp_version,
                'errors'         => $errors,
                'metrics'        => $metrics,
            ],
            5
        );

        if (!empty($response['ok']) && (int) ($response['status'] ?? 0) === 200) {
            $this->clear_buffer();

            return [
                'sent'          => true,
                'code'          => 'ok',
                'errors_count'  => count($errors),
                'metrics_count' => count($metrics),
            ];
        }

        return [
            'sent'          => false,
            'code'          => 'http_' . (int) ($response['status'] ?? 0),
            'errors_count'  => count($errors),
            'metrics_count' => count($metrics),
        ];
    }

    /**
     * 读取本地暂存缓冲。
     *
     * @return array{errors: array, metrics: array}
     */
    public function get_buffer(): array
    {
        if (function_exists('get_transient')) {
            $data = get_transient($this->buffer_transient_key());
            if (is_array($data)) {
                return [
                    'errors'  => isset($data['errors']) && is_array($data['errors']) ? $data['errors'] : [],
                    'metrics' => isset($data['metrics']) && is_array($data['metrics']) ? $data['metrics'] : [],
                ];
            }
        } elseif (is_array($this->memory_buffer)) {
            return $this->memory_buffer;
        }

        return ['errors' => [], 'metrics' => []];
    }

    /**
     * 清空本地暂存缓冲。
     *
     * @return void
     */
    public function clear_buffer(): void
    {
        $this->memory_buffer = ['errors' => [], 'metrics' => []];

        if (function_exists('delete_transient')) {
            delete_transient($this->buffer_transient_key());
        }
    }

    /**
     * 写入本地暂存缓冲。
     *
     * @param array $buffer 缓冲数据。
     * @return void
     */
    private function save_buffer(array $buffer): void
    {
        $this->memory_buffer = $buffer;

        if (function_exists('set_transient')) {
            set_transient($this->buffer_transient_key(), $buffer, self::BUFFER_TTL);
        }
    }

    /**
     * 将绝对文件路径转换为相对插件目录的安全路径，避免暴露服务器目录结构。
     *
     * @param string $file 原始文件路径。
     * @return string
     */
    private function relativize_path(string $file): string
    {
        $normalized = str_replace('\\', '/', trim($file));
        if ($normalized === '') {
            return '';
        }

        if ($this->plugin_dir !== '' && strpos($normalized, $this->plugin_dir) === 0) {
            return ltrim(substr($normalized, strlen($this->plugin_dir)), '/');
        }

        if (defined('WP_PLUGIN_DIR')) {
            $plugins_root = rtrim(str_replace('\\', '/', (string) WP_PLUGIN_DIR), '/') . '/';
            if (strpos($normalized, $plugins_root) === 0) {
                return ltrim(substr($normalized, strlen($plugins_root)), '/');
            }
        }

        if (defined('ABSPATH')) {
            $abs = rtrim(str_replace('\\', '/', (string) ABSPATH), '/') . '/';
            if (strpos($normalized, $abs) === 0) {
                return ltrim(substr($normalized, strlen($abs)), '/');
            }
        }

        return basename($normalized);
    }

    /**
     * 对错误消息与调用栈进行脱敏（剥离绝对路径、邮箱、授权码及常见凭据参数，不做长度截断以保留完整排障信息）。
     *
     * @param string $text 原始文本。
     * @return string
     */
    private function sanitize_text(string $text): string
    {
        $clean = trim($text);
        if ($clean === '') {
            return '';
        }

        if ($this->plugin_dir !== '') {
            $clean = str_replace($this->plugin_dir, '', $clean);
        }
        if (defined('ABSPATH')) {
            $clean = str_replace(rtrim(str_replace('\\', '/', (string) ABSPATH), '/') . '/', '', str_replace('\\', '/', $clean));
        }

        // 脱敏授权码、邮箱、Bearer Token
        $clean = (string) preg_replace('/\b(?:WPZK|TRIAL)-[A-Z0-9-]{6,}\b/i', '[REDACTED_KEY]', $clean);
        $clean = (string) preg_replace('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', '[REDACTED_EMAIL]', $clean);
        $clean = (string) preg_replace('/Bearer\s+[A-Za-z0-9._~+\/-]+=*/i', 'Bearer [REDACTED]', $clean);

        return $clean;
    }

    /**
     * 从插件主文件头部注释中提取 Version 字段。
     *
     * @param string $plugin_file 插件主文件路径。
     * @return string
     */
    private function read_plugin_header_version(string $plugin_file): string
    {
        $chunk = @file_get_contents($plugin_file, false, null, 0, 4096);
        if (!is_string($chunk) || $chunk === '') {
            return '';
        }

        if (preg_match('/^[ \t\/*#@]*Version:\s*([^\r\n]+)/mi', $chunk, $matches)) {
            return trim($matches[1]);
        }

        return '';
    }

    /**
     * 获取本地缓冲 transient 键名。
     *
     * @return string
     */
    private function buffer_transient_key(): string
    {
        return 'wpzhiku_lic_tel_' . $this->client->config()->field_prefix();
    }
}
