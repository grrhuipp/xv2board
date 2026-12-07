<?php

declare(strict_types=1);

namespace App\Services\DeviceTrust;

use App\Services\SmartRoute\Enums\ExposureTier;
use App\Services\SmartRoute\SettingsService;
use App\Services\SmartRoute\SmartRouteIngressResolver;
use App\Services\SmartRoute\VisibleNodeResolver;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class LegacyIngressExposure
{
    /** Compare configured endpoints at policy-save time, across all subscription groups. */
    public function check(array $entries): void
    {
        $protected = [];
        foreach ($entries as $entry) {
            if ($entry['tier'] !== 'L0') {
                $protected[$entry['host']][$entry['port']] = true;
            }
        }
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

    private function checkPorts(array $protected, $host, $ports): void
    {
        $host = strtolower(rtrim(trim((string)$host), '.'));
        $ip = trim($host, '[]');
        if (filter_var($ip, FILTER_VALIDATE_IP)) {
            $host = inet_ntop(inet_pton($ip));
        } elseif (preg_match('/[^\x00-\x7f]/', $host)) {
            $host = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $host;
        }
        if (!isset($protected[$host])) {
            return;
        }
        foreach (explode(',', (string)$ports) as $range) {
            if (!preg_match('/^\s*(\d+)\s*(?:-\s*(\d+)\s*)?$/D', $range, $match)) {
                continue;
            }
            $min = (int)$match[1];
            $max = (int)($match[2] ?? $match[1]);
            foreach ($protected[$host] as $port => $_) {
                if ($port >= $min && $port <= $max) {
                    throw new HttpException(422, '高级入口与普通订阅或旧 App 的现有入口重复，请更换主机或端口');
                }
            }
        }
    }
}
