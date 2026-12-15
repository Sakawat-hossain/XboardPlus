<?php
use App\Support\Setting;

if (!function_exists('admin_setting')) {
    /**
     * 获取或保存配置参数.
     *
     * @param  string|array  $key
     * @param  mixed  $default
     * @return App\Support\Setting|mixed
     */
    function admin_setting($key = null, $default = null)
    {
        $setting = app(Setting::class);

        if ($key === null) {
            return $setting->toArray();
        }

        if (is_array($key)) {
            $setting->save($key);
            return '';
        }

        $default = config('v2board.' . $key) ?? $default;
        return $setting->get($key) ?? $default;
    }
}

if (!function_exists('subscribe_template')) {
    /**
     * Get subscribe template content by protocol name.
     */
    function subscribe_template(string $name): ?string
    {
        return \App\Models\SubscribeTemplate::getContent($name);
    }
}

if (!function_exists('admin_settings_batch')) {
    /**
     * 批量获取配置参数，性能优化版本
     *
     * @param array $keys 配置键名数组
     * @return array 返回键值对数组
     */
    function admin_settings_batch(array $keys): array
    {
        return app(Setting::class)->getBatch($keys);
    }
}

if (!function_exists('safe_return_origin')) {
    /**
     * Resolve a safe return origin restricted to app_url, config('app.url'), or the request host.
     */
    function safe_return_origin(?string $candidate = null): string
    {
        $request = app()->bound('request') ? request() : null;
        $fallback = '';
        foreach ([admin_setting('app_url'), config('app.url'), $request?->getSchemeAndHttpHost()] as $origin) {
            if (!is_string($origin) || trim($origin) === '') {
                continue;
            }
            $parsed = parse_url(trim($origin));
            if (!empty($parsed['scheme']) && !empty($parsed['host']) && in_array(strtolower($parsed['scheme']), ['http', 'https'], true)) {
                $fallback = strtolower($parsed['scheme']) . '://' . strtolower($parsed['host']) . (isset($parsed['port']) ? ':' . $parsed['port'] : '');
                break;
            }
        }

        $allowedHosts = [];
        foreach ([admin_setting('app_url'), config('app.url'), $request?->getSchemeAndHttpHost()] as $origin) {
            if (is_string($origin) && trim($origin) !== '') {
                $host = parse_url(trim($origin), PHP_URL_HOST);
                if (is_string($host) && $host !== '') {
                    $allowedHosts[] = strtolower($host);
                }
            }
        }
        $allowedHosts = array_values(array_unique($allowedHosts));

        $target = $candidate ?? $request?->header('Referer');
        if (is_string($target) && trim($target) !== '') {
            $parsed = parse_url(trim($target));
            $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
            $host = strtolower((string) ($parsed['host'] ?? ''));
            if (in_array($scheme, ['http', 'https'], true) && $host !== '' && in_array($host, $allowedHosts, true)) {
                return $scheme . '://' . $host . (isset($parsed['port']) ? ':' . $parsed['port'] : '');
            }
        }

        return $fallback ?: 'http://localhost';
    }
}

if (!function_exists('source_base_url')) {
    /**
     * Build a return URL constrained to safe configured/request origins.
     */
    function source_base_url(string $path = ''): string
    {
        $baseUrl = rtrim(safe_return_origin(), '/');
        $path = ltrim($path, '/');
        return $path === '' ? $baseUrl . '/' : $baseUrl . '/' . $path;
    }
}
