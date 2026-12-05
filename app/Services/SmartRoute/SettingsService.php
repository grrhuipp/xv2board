<?php

declare(strict_types=1);

namespace App\Services\SmartRoute;

use App\Services\SmartRoute\Enums\ExposureTier;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Config;
use Throwable;

/**
 * SmartRoute 配置服务
 *
 * 统一从 v2_sr_settings 表读写可变配置，保留 config/smartroute.php 作为
 * fallback 默认值。boot 时通过 applyOverrides() 把 DB 值合并回 config()，
 * 所有 `config('smartroute.*')` 读点无需改动。
 */
final class SettingsService
{
    private const CACHE_KEY = 'sr:settings:all';
    private const VERSION_KEY = 'sr:settings:version';
    private const CACHE_TTL = 60;
    private const TABLE = 'v2_sr_settings';

    private static ?array $schemaCache = null;

    /**
     * 校验/sanitize schema 派生自单一真相源 SmartRouteSchema::validationSchema()。
     * 常量无法用方法调用初始化，故用静态缓存；结构与收敛前 self::SCHEMA 逐字段等价。
     */
    private static function schema(): array
    {
        if (self::$schemaCache === null) {
            self::$schemaCache = SmartRouteSchema::validationSchema();
        }
        return self::$schemaCache;
    }

    private static ?int $appliedVersion = null;

    public function getAll(): array
    {
        try {
            $version = $this->version();
            $cacheKey = self::CACHE_KEY . ':' . $version;
            $cached = Cache::remember($cacheKey, self::CACHE_TTL, function () {
                return $this->loadFromDb();
            });
            return is_array($cached) ? $cached : [];
        } catch (Throwable $e) {
            return $this->loadFromDb();
        }
    }

    public function applyOverrides(bool $force = false): void
    {
        try {
            $version = $this->version();
            if (!$force && self::$appliedVersion === $version) {
                return;
            }

            $base = Config::get('smartroute', []);
            if (!is_array($base)) {
                $base = [];
            }
            $overrides = $this->getAll();
            foreach ($overrides as $section => $fields) {
                if (!is_array($fields)) continue;
                if (!isset($base[$section]) || !is_array($base[$section])) {
                    $base[$section] = [];
                }
                foreach ($fields as $k => $v) {
                    $base[$section][$k] = $v;
                }
            }
            Config::set('smartroute', $base);
            self::$appliedVersion = $version;
        } catch (Throwable $e) {
        }
    }

    /** 管理端读取实际库值，不能把配置表读取失败伪装成默认配置。 */
    public function adminConfig(): array
    {
        $config = Config::get('smartroute', []);
        foreach ($this->loadFromDb(true) as $section => $fields) {
            $config[$section] = array_replace($config[$section] ?? [], $fields);
        }
        return $config;
    }

    /** 只写入明确提交的键，保留同组中的其他配置（含品牌自定义字段）。 */
    public function saveSections(array $sections): array
    {
        $normalized = $this->normalizeSections($sections);
        if (empty($normalized)) {
            return [];
        }
        if (!$this->ensureTable()) {
            throw new \RuntimeException('v2_sr_settings 表不存在，请先执行 migrate');
        }

        DB::transaction(function () use ($normalized) {
            if (isset($normalized['environment'])) {
                $environment = array_replace(
                    SmartRouteSchema::configDefaults()['environment'],
                    $this->adminConfig()['environment'] ?? [],
                    $normalized['environment']
                );
                foreach (['desktop' => '桌面端', 'android_wifi' => 'Android Wi-Fi',
                    'ios_wifi' => 'iOS Wi-Fi', 'mobile_cellular' => '手机蜂窝网络'] as $prefix => $label) {
                    $default = $prefix . '_default_tier';
                    $max = $prefix . '_max_tier';
                    if ((isset($normalized['environment'][$default]) || isset($normalized['environment'][$max]))
                        && ExposureTier::isHigherThan($environment[$default], $environment[$max])) {
                        throw new \InvalidArgumentException("{$label}的初始层级不能高于最高层级");
                    }
                }
            }
            $now = time();
            foreach ($normalized as $section => $values) {
                foreach ($values as $key => $value) {
                    $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    if ($json === false) {
                        throw new \InvalidArgumentException("配置 {$section}.{$key} 无法编码为 JSON");
                    }
                    DB::table(self::TABLE)->updateOrInsert(
                        ['section' => $section, 'key_name' => $key],
                        ['value_json' => $json, 'updated_at' => $now]
                    );
                }
            }
        });

        $this->bumpVersion();
        return array_keys($normalized);
    }

    public function setSection(string $section, array $values): void
    {
        $this->saveSections([$section => $values]);
    }

    public function version(): int
    {
        try {
            $value = Cache::get(self::VERSION_KEY);
            if ($value === null) {
                Cache::forever(self::VERSION_KEY, 1);
                return 1;
            }
            return max(1, (int)$value);
        } catch (Throwable $e) {
            return 1;
        }
    }

    public function shouldBumpManifest(array $sections): bool
    {
        $manifestSections = [
            'environment', 'global_ingress', 'cellular_bypass', 'evaluation', 'fast_check',
            'upgrade_public_intl', 'upgrade_domestic_limited', 'upgrade_domestic_sensitive',
            'downgrade', 'first_open', 'provider', 'device', 'security', 'telemetry', 'performance',
        ];
        return count(array_intersect($sections, $manifestSections)) > 0;
    }

    public function allowedSchema(): array
    {
        return self::schema();
    }

    private function normalizeSections(array $sections): array
    {
        $schema = self::schema();
        $out = [];
        foreach ($sections as $section => $fields) {
            if (!is_string($section) || !isset($schema[$section])) {
                continue;
            }
            if (!is_array($fields)) {
                throw new \InvalidArgumentException("配置 {$section} 必须是对象");
            }
            $sectionOut = [];
            foreach ($schema[$section] as $key => $rule) {
                if (!array_key_exists($key, $fields)) {
                    continue;
                }
                $sectionOut[$key] = $this->normalizeValue($section, $key, $fields[$key], $rule);
            }
            if (!empty($sectionOut)) {
                $out[$section] = $sectionOut;
            }
        }
        return $out;
    }

    private function normalizeValue(string $section, string $key, $value, array $rule)
    {
        $type = $rule[0];
        if ($type !== 'array_string' && $value !== null && !is_scalar($value)) {
            throw new \InvalidArgumentException("配置 {$section}.{$key} 类型不正确");
        }
        switch ($type) {
            case 'bool_int':
                $bool = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($bool === null) {
                    throw new \InvalidArgumentException("配置 {$section}.{$key} 必须是布尔值");
                }
                return $bool ? 1 : 0;
            case 'int':
            case 'float':
                if (!is_numeric($value) || !is_finite((float)$value) || $value < $rule[1] || $value > $rule[2]
                    || ($type === 'int' && (float)$value !== floor((float)$value))) {
                    $kind = $type === 'int' ? '整数' : '数值';
                    throw new \InvalidArgumentException("配置 {$section}.{$key} 必须是 {$rule[1]} 至 {$rule[2]} 之间的{$kind}");
                }
                return $type === 'int' ? (int)$value : (float)$value;
            case 'tier':
                return $this->enumValue($section, $key, (string)$value, ['intl_only', 'public_intl', 'domestic_limited', 'domestic_sensitive']);
            case 'enum':
                return $this->enumValue($section, $key, (string)$value, $rule[1]);
            case 'host':
                $host = trim((string)$value);
                if ($host !== '' && !self::validIngressHost($host)) {
                    throw new \InvalidArgumentException("配置 {$section}.{$key} 需填写域名或 IP，端口请单独填写");
                }
                return $host;
            case 'port':
                if ($value === '' || $value === null) return 0;
                if (filter_var($value, FILTER_VALIDATE_INT) === false) {
                    throw new \InvalidArgumentException("配置 {$section}.{$key} 必须是端口数字");
                }
                $port = (int)$value;
                if ($port < 0 || $port > 65535) {
                    throw new \InvalidArgumentException("配置 {$section}.{$key} 必须在 0-65535 之间");
                }
                return $port;
            case 'string':
                $max = (int)($rule[1] ?? 255);
                $str = (string)$value;
                if (strlen($str) > $max) {
                    throw new \InvalidArgumentException("配置 {$section}.{$key} 长度不能超过 {$max}");
                }
                return $str;
            case 'array_string':
                if (!is_array($value)) {
                    throw new \InvalidArgumentException("配置 {$section}.{$key} 必须是数组");
                }
                $maxItems = (int)($rule[1] ?? 100);
                if (count($value) > $maxItems) {
                    throw new \InvalidArgumentException("配置 {$section}.{$key} 最多 {$maxItems} 项");
                }
                $items = [];
                foreach ($value as $item) {
                    if (!is_string($item) || trim($item) === '') {
                        throw new \InvalidArgumentException("配置 {$section}.{$key} 的每项都需填写");
                    }
                    $item = trim($item);
                    if ($section === 'security' && $key === 'ssl_pins') {
                        $bytes = base64_decode($item, true);
                        if ($bytes === false || strlen($bytes) !== 32 || base64_encode($bytes) !== $item) {
                            throw new \InvalidArgumentException('证书指纹必须是有效的 SHA-256 Base64 值');
                        }
                    }
                    $items[] = $item;
                }
                return $items;
        }
        throw new \InvalidArgumentException("配置 {$section}.{$key} 类型不支持");
    }

    private function enumValue(string $section, string $key, string $value, array $allowed): string
    {
        if (!in_array($value, $allowed, true)) {
            throw new \InvalidArgumentException("配置 {$section}.{$key} 值非法");
        }
        return $value;
    }

    private function bumpVersion(): int
    {
        try {
            $next = $this->version() + 1;
            Cache::forever(self::VERSION_KEY, $next);
            Cache::forget(self::CACHE_KEY);
            Cache::forget(self::CACHE_KEY . ':' . ($next - 1));
            return $next;
        } catch (Throwable $e) {
            return 1;
        }
    }

    public static function validIngressHost(string $host): bool
    {
        return filter_var($host, FILTER_VALIDATE_IP) !== false
            || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
    }

    private function loadFromDb(bool $strict = false): array
    {
        if (!$strict && !$this->ensureTable()) {
            return [];
        }
        try {
            $rows = DB::table(self::TABLE)->get(['section', 'key_name', 'value_json']);
        } catch (Throwable $e) {
            if ($strict) throw $e;
            return [];
        }
        $out = [];
        foreach ($rows as $row) {
            $section = (string) $row->section;
            $key = (string) $row->key_name;
            if ($section === '' || $key === '') continue;
            $decoded = $this->decode((string) ($row->value_json ?? 'null'));
            if (!isset($out[$section]) || !is_array($out[$section])) {
                $out[$section] = [];
            }
            $out[$section][$key] = $decoded;
        }
        return $out;
    }

    private function decode(string $json)
    {
        if ($json === '') return null;
        $decoded = json_decode($json, true);
        if (json_last_error() === JSON_ERROR_NONE) {
            return $decoded;
        }
        return $json;
    }

    private function ensureTable(): bool
    {
        try {
            return Schema::hasTable(self::TABLE);
        } catch (Throwable $e) {
            return false;
        }
    }
}
