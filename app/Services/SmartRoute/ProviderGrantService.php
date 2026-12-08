<?php

declare(strict_types=1);

namespace App\Services\SmartRoute;

use App\Models\SmartRoute\SrProviderGrant;
use App\Models\SmartRoute\SrProviderPackage;
use App\Services\DeviceTrust\LegacyIngressExposure;
use App\Services\SmartRoute\SmartRouteMetricsService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Yaml\Yaml;

/**
 * Provider Grant 服务
 * 管理 provider 授权的创建、校验、拉取
 */
final class ProviderGrantService
{
    /**
     * 校验并消费一次 grant
     *
     * @return array{success: bool, error?: string, grant?: SrProviderGrant, is_retry?: bool}
     */
    public function consumeGrant(string $grantId, int $userId, string $deviceId): array
    {
        return DB::transaction(function () use ($grantId, $userId, $deviceId) {
            /** @var SrProviderGrant|null $grant */
            $grant = SrProviderGrant::where('grant_id', $grantId)->lockForUpdate()->first();

            if (!$grant) {
                return ['success' => false, 'error' => 'grant_not_found'];
            }

            if ((int)$grant->user_id !== $userId || (string)$grant->device_id !== $deviceId) {
                return ['success' => false, 'error' => 'grant_ownership_mismatch'];
            }

            // 幂等重试检查：30 秒内同一 grant 同一设备再次请求，不扣次数。
            if ($grant->last_fetched_at && (time() - (int)$grant->last_fetched_at) < 30 && (int)$grant->fetched_count > 0) {
                return ['success' => true, 'grant' => $grant, 'is_retry' => true];
            }

            if (!$grant->isUsable()) {
                return ['success' => false, 'error' => $this->unusableReason($grant)];
            }

            $grant->recordFetch();
            $grant->refresh();

            return ['success' => true, 'grant' => $grant, 'is_retry' => false];
        }, 3);
    }

    /**
     * 构建 provider 响应 payload
     */
    public function buildPayload(SrProviderGrant $grant): array
    {
        $providerCfg = config('smartroute.provider', []);
        $encoding = $providerCfg['payload_encoding'] ?? 'gzip+base64';

        // 若 grant 显式指定了单个包，沿用旧逻辑（定向下发）；否则按 tier 合并全部 enabled 包。
        if ($grant->provider_package_id) {
            $package = SrProviderPackage::find($grant->provider_package_id);
            if (!$package) {
                return $this->emptyPayload($grant);
            }
            // Historical targeted grants can carry proxy rows. The tier merger only emits rules.
            $raw = $this->filterProxyPackage((string)$package->payload, LegacyIngressExposure::active());
            $sha256 = hash('sha256', $raw);
            $providerId = 'prov_' . $package->id;
            $providerType = $package->provider_type;
        } else {
            $merged = SrProviderPackage::mergedForTier($grant->exposure_tier);
            if (!$merged) {
                return $this->emptyPayload($grant);
            }
            $raw = $merged['payload'];
            $sha256 = $merged['sha256'];
            $providerId = 'prov_merged_' . implode('_', $merged['package_ids']);
            $providerType = 'mihomo_proxy_provider';
        }

        // 规则变更新增 generation；合并、定向及过滤后的实际内容分别按摘要缓存编码。
        $generation = (new SmartRouteMetricsService())->manifestGeneration();
        $cacheKey = "sr:provider:payload:{$generation}:{$encoding}:{$sha256}";
        $ttl = (int)($providerCfg['package_cache_ttl_seconds'] ?? 300);

        $encoded = null;
        if ($ttl > 0) {
            try {
                $encoded = Cache::get($cacheKey);
            } catch (\Throwable $e) {
                $encoded = null;
            }
        }

        if (!is_string($encoded)) {
            $encoded = $this->encodePayload($raw, $encoding);
            if ($ttl > 0) {
                try {
                    Cache::put($cacheKey, $encoded, $ttl);
                } catch (\Throwable $e) {
                }
            }
        }

        return [
            'provider_id' => $providerId,
            'provider_type' => $providerType,
            'encoding' => $encoding,
            'payload' => $encoded,
            'sha256' => $sha256,
            'expires_at' => date('c', $grant->expires_at),
        ];
    }

    /** A last-good response can predate both pilot protection and content-keyed encoding caches. */
    public function filterCachedPayload(array $payload): array
    {
        $guard = LegacyIngressExposure::active();
        if (!$guard->hasProtectedEndpoints()) {
            return $payload;
        }
        $encoding = $payload['encoding'];
        $raw = $payload['payload'];
        if ($encoding === 'base64' || $encoding === 'gzip+base64') {
            $raw = base64_decode($raw, true);
            if ($raw !== false && $encoding === 'gzip+base64') {
                $raw = gzdecode($raw);
            }
        } elseif ($encoding !== 'plain') {
            throw new \UnexpectedValueException('provider_encoding_unavailable');
        }
        if (!is_string($raw) || !hash_equals($payload['sha256'], hash('sha256', $raw))) {
            throw new \UnexpectedValueException('provider_digest_mismatch');
        }
        $filtered = $this->filterProxyPackage($raw, $guard);
        if ($filtered !== $raw) {
            $payload['payload'] = $this->encodePayload($filtered, $encoding);
            $payload['sha256'] = hash('sha256', $filtered);
        }
        return $payload;
    }

    private function filterProxyPackage(string $raw, LegacyIngressExposure $guard): string
    {
        if ($raw === '' || !$guard->hasProtectedEndpoints()) {
            return $raw;
        }
        try {
            $doc = Yaml::parse($raw);
            // Rule and proxy provider documents have known endpoint-bearing sections. A legacy
            // scalar, URI subscription or other opaque format cannot be checked as a provider.
            if (!is_array($doc) || array_diff(array_keys($doc), ['proxies', 'proxy-providers', 'rules', 'rule-providers'])) {
                throw new \UnexpectedValueException();
            }
            $filtered = $guard->filterClashDocument($doc);
            return $filtered === $doc ? $raw : Yaml::dump($filtered, 6, 2, Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE);
        } catch (\Throwable $e) {
            // Parser messages can quote a proxy line; keep them out of HTTP responses and logs.
            throw new \UnexpectedValueException('provider_routes_unavailable');
        }
    }

    private function emptyPayload(SrProviderGrant $grant): array
    {
        return [
            'provider_id' => null,
            'provider_type' => 'mihomo_proxy_provider',
            'encoding' => 'plain',
            'payload' => '',
            'sha256' => hash('sha256', ''),
            'expires_at' => date('c', $grant->expires_at),
        ];
    }

    private function encodePayload(string $raw, string $encoding): string
    {
        if ($encoding === 'gzip+base64') {
            return base64_encode(gzencode($raw, 9));
        }
        if ($encoding === 'base64') {
            return base64_encode($raw);
        }
        return $raw;
    }

    private function unusableReason(SrProviderGrant $grant): string
    {
        if ($grant->status !== 'active') {
            return 'grant_status_' . $grant->status;
        }
        if ((int)$grant->expires_at <= time()) {
            return 'grant_expired';
        }
        if ((int)$grant->fetched_count >= (int)$grant->max_fetch_count) {
            return 'grant_exhausted';
        }
        return 'grant_unusable';
    }
}
