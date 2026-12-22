<?php

namespace Wenprise\LicenseClient\v2;

/**
 * 客户端域名与授权码标准化工具（与服务端 DomainNormalizer 规则保持一致）。
 */
class DomainNormalizer
{
    /**
     * 将站点 URL 或域名标准化为小写主机名（去除协议、端口、路径及前导 www.）。
     *
     * @param string $input 原始 URL 或域名。
     * @return string
     */
    public static function normalize(string $input): string
    {
        $value = trim($input);

        if ($value === '') {
            return '';
        }

        if (!preg_match('#^https?://#i', $value)) {
            $value = 'https://' . ltrim($value, '/');
        }

        $parsed = function_exists('wp_parse_url') ? wp_parse_url($value) : parse_url($value);
        $host = is_array($parsed) ? (string) ($parsed['host'] ?? '') : '';

        if ($host === '') {
            return '';
        }

        $host = strtolower(trim($host, " .\t\n\r\0\x0B"));

        if (strpos($host, 'www.') === 0 && substr_count($host, '.') >= 2) {
            $host = substr($host, 4);
        }

        if (strlen($host) > 191 || !preg_match('/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)*$/', $host)) {
            return '';
        }

        return $host;
    }

    /**
     * 标准化授权码格式。
     *
     * @param string $license_key 原始授权码。
     * @return string
     */
    public static function normalize_key(string $license_key): string
    {
        return strtoupper(trim($license_key));
    }
}
