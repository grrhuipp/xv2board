<?php

declare(strict_types=1);

namespace App\Services\DeviceTrust;

use App\Services\SmartRoute\Enums\ExposureTier;
use App\Services\SmartRoute\SettingsService;
use App\Services\SmartRoute\SmartRouteIngressResolver;
use App\Services\SmartRoute\VisibleNodeResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class LegacyIngressExposure
{
    private array $protected = [];

    /** Compare configured endpoints at policy-save time, across all subscription groups. */
    public function check(array $entries): void
    {
        $protected = $this->protectedPorts($entries);
        if (!$protected) {
            return;
        }

        $resolver = new SmartRouteIngressResolver();
        $hasMap = Schema::hasTable('v2_sr_ingress_map');
        $global = Schema::hasTable('v2_sr_settings')
            ? ((new SettingsService())->adminConfig()['global_ingress'] ?? [])
            : config('smartroute.global_ingress', []);

        foreach (VisibleNodeResolver::SERVER_MODELS as $type => $model) {
            if (!Schema::hasColumns((new $model())->getTable(), ['id', 'show', 'group_id', 'host', 'port'])) {
                continue;
            }
            $model::where('show', 1)->select(['id', 'group_id', 'host', 'port'])->chunkById(100,
                function ($rows) use ($type, $protected, $hasMap, $resolver, $global) {
                    $servers = [];
                    foreach ($rows as $row) {
                        if ($row->group_id) {
                            $servers[$type . '_' . $row->id] = $row;
                            $this->checkPorts($protected, $row->host, $row->port);
                        }
                    }
                    foreach (ExposureTier::ALL as $tier) {
                        $maps = $hasMap ? $resolver->batchResolveIngress(array_keys($servers), $tier) : [];
                        // A zero fallback port denotes the original subscription port or range.
                        $fallback = $resolver->resolveGlobalIngress($tier, 0, $global);
                        foreach ($servers as $key => $row) {
                            $entry = $maps[$key][$tier] ?? $fallback;
                            if ($entry) {
                                $this->checkPorts($protected, $entry['host'], $entry['port'] ?: $row->port);
                            }
                        }
                    }
                });
        }
    }

    /** Read one authoritative snapshot for this legacy response, including both login config formats. */
    public static function active(): self
    {
        $guard = new self();
        if (!config('device_trust.enabled', false)) {
            return $guard;
        }

        try {
            // Both the pilot-schema check and the policy row must see the primary after a rotation.
            $policy = DB::transaction(static fn () => app(DeviceTrustPolicyService::class)->current());
            if ($policy['enabled'] === false) {
                return $guard;
            }
            if ($policy['enabled'] !== true) {
                throw new \UnexpectedValueException();
            }
            $guard->protected = $guard->protectedPorts($policy['entries'], $policy['tiers']);
            return $guard;
        } catch (\Throwable $e) {
            throw new HttpException(503, 'subscription_routes_unavailable');
        }
    }

    public function hasProtectedEndpoints(): bool
    {
        return (bool)$this->protected;
    }

    /** Mihomo accepts both top-level proxies and inline proxy-provider payloads. */
    public function filterClashDocument(array $doc): array
    {
        if (!$this->protected) {
            return $doc;
        }
        try {
            if (isset($doc['proxies'])) {
                $doc['proxies'] = $this->filter($doc['proxies'], 'server', 'port', ['ports', 'mport']);
            }
            foreach (array_keys($doc['proxy-providers'] ?? []) as $key) {
                if (isset($doc['proxy-providers'][$key]['payload'])) {
                    $doc['proxy-providers'][$key]['payload'] = $this->filter(
                        $doc['proxy-providers'][$key]['payload'], 'server', 'port', ['ports', 'mport']);
                }
            }
        } catch (\Throwable $e) {
            throw new HttpException(503, 'subscription_routes_unavailable');
        }
        return $doc;
    }

    public function filter(array $rows, string $hostField = 'host', string $portField = 'port', array $extraPortFields = []): array
    {
        if (!$this->protected || !$rows) {
            return $rows;
        }
        $allowed = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new HttpException(503, 'subscription_routes_unavailable');
            }
            $host = $row[$hostField] ?? '';
            if (!is_scalar($host)) {
                throw new HttpException(503, 'subscription_routes_unavailable');
            }
            if ($this->overlaps($this->protected, $host, $row[$portField] ?? null)) {
                continue;
            }
            foreach ($extraPortFields as $field) {
                if (isset($row[$field]) && $this->overlaps($this->protected, $host, $row[$field])) {
                    continue 2;
                }
            }
            $allowed[] = $row;
        }
        return $allowed;
    }

    private function protectedPorts(array $entries, ?array $tiers = null): array
    {
        $protected = [];
        foreach ($entries as $entry) {
            $tier = $entry['tier'];
            if ($tier === 'L0' || ($tiers !== null && $tiers[$tier]['enabled'] === false)) {
                continue;
            }
            if (($tiers !== null && $tiers[$tier]['enabled'] !== true) ||
                !is_string($entry['host']) || $entry['host'] === '' ||
                !is_int($entry['port']) || $entry['port'] < 1 || $entry['port'] > 65535) {
                throw new \UnexpectedValueException();
            }
            $protected[$this->hostKey($entry['host'])][$entry['port']] = true;
        }
        return $protected;
    }

    private function checkPorts(array $protected, $host, $ports): void
    {
        if ($this->overlaps($protected, $host, $ports)) {
            throw new HttpException(422, '高级入口与普通订阅或旧 App 的现有入口重复，请更换主机或端口');
        }
    }

    private function hostKey(string $host): string
    {
        $host = strtolower(rtrim(trim($host), '.'));
        $ip = DeviceTrustPolicyInput::canonicalIp(trim($host, '[]'));
        if ($ip !== null) {
            return $ip;
        }
        if (preg_match('/[^\x00-\x7f]/', $host)) {
            return idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $host;
        }
        return $host;
    }

    private function overlaps(array $protected, $host, $ports): bool
    {
        $host = $this->hostKey((string)$host);
        if (!isset($protected[$host])) {
            return false;
        }
        $ranges = is_array($ports) ? $ports : explode(',', (string)$ports);
        foreach ($ranges as $range) {
            if (!is_scalar($range)) {
                return true;
            }
            if (!preg_match('/^\s*(\d+)\s*(?:-\s*(\d+)\s*)?$/D', (string)$range, $match)) {
                // Renderers interpret malformed port expressions differently. Keep this host private.
                return true;
            }
            $min = (int)$match[1];
            $max = (int)($match[2] ?? $match[1]);
            if ($min < 1 || $max < $min || $max > 65535) {
                return true;
            }
            foreach ($protected[$host] as $port => $_) {
                if ($port >= $min && $port <= $max) {
                    return true;
                }
            }
        }
        return false;
    }
}
