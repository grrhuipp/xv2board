<?php

declare(strict_types=1);

namespace App\Services\DeviceTrust;

use Symfony\Component\HttpKernel\Exception\HttpException;

final class DeviceTrustPolicyInput
{
    private const TIERS = ['L1', 'L2', 'L3'];
    private const MAX_BYTES = 9007199254740991; // Exact integer in browser JSON.

    public static function defaults(): array
    {
        return [
            'enabled' => false,
            'window_days' => 90,
            'tiers' => array_fill_keys(self::TIERS, [
                'enabled' => false, 'days' => 1, 'services' => 0, 'bytes' => 0, 'active_seconds' => 0,
            ]),
            'groups' => [],
            'reading_grace_seconds' => 0,
            'daily_active_cap_seconds' => 0,
            'entries' => [],
        ];
    }

    public function normalize(array $input): array
    {
        $this->fields($input, array_keys(self::defaults()), '设置');
        $this->fields($input['tiers'], self::TIERS, '等级');
        $tiers = [];
        foreach (self::TIERS as $tier) {
            $limits = $input['tiers'][$tier];
            $this->fields($limits, ['enabled', 'days', 'services', 'bytes', 'active_seconds'], $tier);
            $tiers[$tier] = [
                'enabled' => $this->boolean($limits['enabled'], $tier . ' 启用'),
                'days' => $this->integer($limits['days'], 0, 366, $tier . ' 使用日'),
                'services' => $this->integer($limits['services'], 0, 1000000, $tier . ' 服务数'),
                'bytes' => $this->integer($limits['bytes'], 0, self::MAX_BYTES, $tier . ' 流量'),
                'active_seconds' => $this->integer($limits['active_seconds'], 0, 366 * 86400, $tier . ' 活跃秒数'),
            ];
            if ($limits['enabled'] && max($limits['days'], $limits['services'], $limits['bytes'], $limits['active_seconds']) === 0) {
                throw new HttpException(422, $tier . ' 至少需要一个大于零的门槛');
            }
        }
        return [
            'enabled' => $this->boolean($input['enabled'], '启用评级'),
            'window_days' => $this->integer($input['window_days'], 1, 366, '回看天数'),
            'tiers' => $tiers,
            'groups' => $this->groups($input['groups']),
            'reading_grace_seconds' => $this->integer($input['reading_grace_seconds'], 0, 86400, '阅读宽限'),
            'daily_active_cap_seconds' => $this->integer($input['daily_active_cap_seconds'], 0, 86400, '单日活跃上限'),
            'entries' => $this->entries($input['entries']),
        ];
    }

    /** Immediate precedence pairs also describe longer chains without repeating every ancestor. */
    public function groupPrecedence($draftGroups): array
    {
        $rules = [];
        foreach ($this->groups($draftGroups) as $group) {
            foreach ($group['domains'] as $domain) {
                $rules[$domain] = ['domain' => $domain, 'group' => $group['name'],
                    'weight_percent' => $group['weight_percent']];
            }
        }
        ksort($rules, SORT_STRING);
        $overlaps = [];
        foreach ($rules as $domain => $rule) {
            $parent = $domain;
            while (($dot = strpos($parent, '.')) !== false) {
                $parent = substr($parent, $dot + 1);
                if (isset($rules[$parent])) {
                    $overlaps[] = ['first' => $rule, 'then' => $rules[$parent]];
                    break;
                }
            }
        }
        return $overlaps;
    }

    private function groups($value): array
    {
        $groups = [];
        $domainOwners = [];
        $ipOwners = [];
        foreach ($this->items($value, 256, '服务分组') as $group) {
            $this->fields($group, ['key', 'name', 'weight_percent', 'domains', 'ips'], '服务分组');
            $key = $group['key'];
            if (!is_string($key) || !preg_match('/\A[a-z][a-z0-9_-]{0,63}\z/', $key) || isset($groups[$key])) {
                throw new HttpException(422, '分组标识须唯一，以小写字母开头，仅限字母、数字、下划线和短横线');
            }
            $name = is_string($group['name']) ? trim($group['name']) : '';
            if ($name === '' || mb_strlen($name) > 100 || preg_match('/[\x00-\x1F\x7F]/', $name)) {
                throw new HttpException(422, '服务名称应为 1 至 100 个可见字符');
            }
            $domains = [];
            foreach ($this->items($group['domains'], 256, '域名列表') as $target) {
                $domain = $this->domain($target, '域名规则');
                if (isset($domainOwners[$domain])) {
                    throw new HttpException(422, '同一个域名规则只能配置一次');
                }
                $domains[] = $domain;
                $domainOwners[$domain] = true;
            }
            $ips = [];
            foreach ($this->items($group['ips'], 256, 'IP 列表') as $target) {
                $comparisonIp = is_string($target) ? self::canonicalIp($target) : null;
                if ($comparisonIp === null) {
                    throw new HttpException(422, 'IP 规则需填写一个完整的 IPv4 或 IPv6 地址');
                }
                if (isset($ipOwners[$comparisonIp])) {
                    throw new HttpException(422, '同一个 IP 规则只能配置一次');
                }
                // Preserve the stored/wire representation so old policies keep their rule version.
                $ips[] = inet_ntop(inet_pton($target));
                $ipOwners[$comparisonIp] = true;
            }
            if (!$domains && !$ips) {
                throw new HttpException(422, '每个分组至少需要一个域名或 IP');
            }
            if (count($domainOwners) + count($ipOwners) > 2048) {
                throw new HttpException(422, '每站最多可配置 2048 个手动域名与 IP');
            }
            sort($domains, SORT_STRING);
            sort($ips, SORT_STRING);
            $groups[$key] = [
                'key' => $key, 'name' => $name,
                'weight_percent' => $this->integer($group['weight_percent'], 0, 100, '计分权重'),
                'domains' => $domains, 'ips' => $ips,
            ];
        }
        ksort($groups, SORT_STRING);
        return array_values($groups);
    }

    private function entries($value): array
    {
        $entries = [];
        $nodes = (array)config('device_trust.nodes', []);
        $exposed = [];
        foreach ($nodes as $node) {
            if (!isset($node['l0_host'], $node['l0_port']) || !is_string($node['l0_host'])) {
                continue;
            }
            $host = strtolower(rtrim(trim($node['l0_host']), '.'));
            $comparisonHost = self::canonicalIp(trim($host, '[]')) ?? $host;
            $exposed[$comparisonHost . '/' . (int)$node['l0_port']] = 'L0';
        }
        foreach ($this->items($value, 4096, '入口列表') as $entry) {
            $this->fields($entry, ['tier', 'node_id', 'host', 'port', 'sni'], '节点入口');
            $tier = $entry['tier'];
            $nodeId = $entry['node_id'];
            if (!in_array($tier, ['L0', 'L1', 'L2', 'L3'], true) || !is_int($nodeId) || !isset($nodes[$nodeId])) {
                throw new HttpException(422, '入口需选择 L0–L3 和已配置的试点节点 ID');
            }
            $key = $tier . '/' . $nodeId;
            if (isset($entries[$key])) {
                throw new HttpException(422, '一个节点在同一层只能配置一个入口');
            }
            $host = $entry['host'];
            $host = is_string($host) && filter_var($host, FILTER_VALIDATE_IP)
                ? inet_ntop(inet_pton($host)) : $this->domain($host, '入口主机');
            $port = $this->integer($entry['port'], 1, 65535, '入口端口');
            $endpoint = (self::canonicalIp($host) ?? $host) . '/' . $port;
            if (isset($exposed[$endpoint]) && $exposed[$endpoint] !== $tier) {
                throw new HttpException(422, '不同等级不能使用同一主机和端口，请检查节点默认 L0 入口');
            }
            $exposed[$endpoint] = $tier;
            $entries[$key] = [
                'tier' => $tier, 'node_id' => $nodeId, 'host' => $host,
                'port' => $port,
                'sni' => $entry['sni'] === null ? null : $this->domain($entry['sni'], 'TLS SNI'),
            ];
        }
        ksort($entries, SORT_STRING);
        return array_values($entries);
    }

    /** V2Node treats an IPv4-mapped IPv6 literal as the same exact IPv4 address. */
    public static function canonicalIp(string $literal): ?string
    {
        if (!filter_var($literal, FILTER_VALIDATE_IP)) {
            return null;
        }
        $packed = inet_pton($literal);
        if (str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
            $packed = substr($packed, 12);
        }
        return inet_ntop($packed);
    }

    private function domain($value, string $label): string
    {
        $domain = is_string($value) ? strtolower(trim($value)) : '';
        if (substr($domain, -1) === '.') {
            $domain = substr($domain, 0, -1);
        }
        if ($domain === '' || preg_match('/\A[0-9.]+\z/', $domain) ||
            !preg_match('/\A[a-z0-9.-]+\z/', $domain) || str_ends_with($domain, '.') ||
            !filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
            throw new HttpException(422, $label . '需填写 ASCII 域名，国际化域名使用 Punycode');
        }
        return $domain;
    }

    private function fields($value, array $keys, string $label): void
    {
        if (!is_array($value) || count($value) !== count($keys) || array_diff($keys, array_keys($value))) {
            throw new HttpException(422, $label . '包含未知或缺少的字段，请刷新页面');
        }
    }

    private function items($values, int $limit, string $label): array
    {
        if (!is_array($values) || array_values($values) !== $values || count($values) > $limit) {
            throw new HttpException(422, $label . '需为列表，最多 ' . $limit . ' 项');
        }
        return $values;
    }

    private function integer($value, int $min, int $max, string $label): int
    {
        if (!is_int($value) || $value < $min || $value > $max) {
            throw new HttpException(422, $label . '应为 ' . $min . ' 至 ' . $max . ' 的整数');
        }
        return $value;
    }

    private function boolean($value, string $label): bool
    {
        if (!is_bool($value)) {
            throw new HttpException(422, $label . '应为布尔值');
        }
        return $value;
    }
}
