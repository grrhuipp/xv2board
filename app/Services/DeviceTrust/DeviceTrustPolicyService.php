<?php

declare(strict_types=1);

namespace App\Services\DeviceTrust;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;

class DeviceTrustPolicyService
{
    private const STATE = 'v2_dt_policy';
    private const RULES = 'v2_dt_policy_rules';

    public function adminSettings(): array
    {
        // Installations with the original pilot migration still serve their original L0 endpoints.
        $row = Schema::hasTable(self::STATE) ? DB::table(self::STATE)->where('id', 1)->first() : null;
        return $this->snapshot($row);
    }

    public function current(): array
    {
        $snapshot = $this->adminSettings();
        return $snapshot['settings'] + [
            'revision' => $snapshot['revision'],
            'rule_version' => $snapshot['rule_version'],
        ];
    }

    public function save(array $settings, int $expectedRevision): array
    {
        if (!$this->ready()) {
            throw new HttpException(503, '请先安装试点评级数据库迁移');
        }
        $settings = (new DeviceTrustPolicyInput())->normalize($settings);
        return DB::transaction(function () use ($settings, $expectedRevision) {
            DB::table(self::STATE)->insertOrIgnore(['id' => 1]);
            $state = DB::table(self::STATE)->where('id', 1);
            $row = (clone $state)->lockForUpdate()->first();
            $old = $this->snapshot($row);
            if ($old['revision'] !== $expectedRevision) {
                throw new HttpException(409, '设置已被其他管理员更新，请重新读取后再保存');
            }
            if ($settings['enabled'] || $settings['entries'] !== $old['settings']['entries']) {
                (new LegacyIngressExposure())->check($settings['entries']);
            }
            if ($old['settings'] === $settings) {
                return $old;
            }
            $ruleVersion = $old['rule_version'];
            $secret = $row->encrypted_site_key;
            $classification = $this->classification($settings);
            if ($classification !== $this->classification($old['settings'])) {
                $secret = $secret ?: Crypt::encryptString(base64_encode(random_bytes(32)));
                $now = Carbon::now()->timestamp;
                DB::table(self::RULES)->where('rule_version', $ruleVersion)->update(['effective_until' => $now]);
                $ruleVersion++;
                $key = $this->decodeKey($secret);
                $weights = [];
                foreach ($settings['groups'] as $group) {
                    $weights[$this->groupId($key, $group['key'])] = $group['weight_percent'];
                }
                DB::table(self::RULES)->insert([
                    'rule_version' => $ruleVersion,
                    'effective_from' => $now,
                    'settings_json' => json_encode([
                        'scorable' => $settings['enabled'],
                        'weight_percent_by_service' => $weights,
                        'reading_grace_seconds' => $settings['reading_grace_seconds'],
                        'daily_active_cap_seconds' => $settings['daily_active_cap_seconds'],
                        'groups' => $classification['groups'],
                    ], JSON_THROW_ON_ERROR),
                ]);
            }
            $revision = $old['revision'] + 1;
            $state->update([
                'revision' => $revision,
                'rule_version' => $ruleVersion,
                'settings_json' => json_encode($settings, JSON_THROW_ON_ERROR),
                'encrypted_site_key' => $secret,
            ]);
            return ['settings' => $settings, 'revision' => $revision, 'rule_version' => $ruleVersion];
        }, 3);
    }

    public function version(int $ruleVersion): ?array
    {
        // Early v1 nodes had no verified classification contract. Their raw traffic stays reconcilable.
        if ($ruleVersion === 1) {
            return [
                'rule_version' => 1, 'scorable' => false, 'effective_from' => 0, 'effective_until' => null,
                'weight_percent_by_service' => [], 'reading_grace_seconds' => 0, 'daily_active_cap_seconds' => 0,
            ];
        }
        if (!Schema::hasTable(self::RULES)) {
            return null;
        }
        $row = DB::table(self::RULES)->where('rule_version', $ruleVersion)->first();
        if (!$row) {
            return null;
        }
        $rules = json_decode($row->settings_json, true, 16, JSON_THROW_ON_ERROR);
        // Only classification inputs and weights for this version are immutable. The interval
        // closes when the next rule becomes effective, so a delayed valid sample still works.
        return $rules + [
            'rule_version' => $ruleVersion,
            'effective_from' => (int)$row->effective_from,
            'effective_until' => $row->effective_until === null ? null : (int)$row->effective_until,
        ];
    }

    public function nodePolicy(): ?array
    {
        if (!$this->ready()) {
            return null;
        }
        // A single joined snapshot keeps version, rules, and secret coherent across concurrent admin saves.
        $row = DB::table(self::STATE . ' as p')->join(self::RULES . ' as r', 'r.rule_version', '=', 'p.rule_version')
            ->where('p.id', 1)->first(['p.encrypted_site_key', 'r.rule_version', 'r.effective_from', 'r.settings_json']);
        if (!$row) {
            return null;
        }
        $rules = json_decode($row->settings_json, true, 16, JSON_THROW_ON_ERROR);
        if (!$rules['scorable']) {
            return null;
        }
        $key = $this->decodeKey($row->encrypted_site_key);
        $groups = [];
        foreach ($rules['groups'] as $group) {
            $groups[] = [
                'service_id' => $this->groupId($key, $group['key']),
                'domains' => $group['domains'],
                'ips' => $group['ips'],
            ];
        }
        return [
            'rule_version' => (int)$row->rule_version,
            'effective_from' => (int)$row->effective_from,
            'timezone' => config('app.timezone', 'UTC'),
            'hmac_key' => base64_encode($key),
            'groups' => $groups,
        ];
    }

    public function entry(int $nodeId, string $tier): ?array
    {
        $node = config('device_trust.nodes.' . $nodeId);
        if (!is_array($node)) {
            return null;
        }
        $settings = $this->current();
        if ($tier === 'L0' || ($settings['enabled'] && !empty($settings['tiers'][$tier]['enabled']))) {
            foreach ($settings['entries'] as $entry) {
                if ($entry['node_id'] === $nodeId && $entry['tier'] === $tier) {
                    return ['host' => $entry['host'], 'port' => $entry['port'], 'sni' => $entry['sni']];
                }
            }
        }
        if ($tier === 'L0' && isset($node['l0_host'], $node['l0_port'])) {
            return ['host' => $node['l0_host'], 'port' => $node['l0_port'], 'sni' => $node['l0_sni'] ?? null];
        }
        return null;
    }

    private function snapshot($row): array
    {
        return [
            'settings' => $row && $row->settings_json !== null
                ? json_decode($row->settings_json, true, 16, JSON_THROW_ON_ERROR) : DeviceTrustPolicyInput::defaults(),
            'revision' => $row ? (int)$row->revision : 0,
            'rule_version' => $row ? (int)$row->rule_version : 1,
        ];
    }

    private function ready(): bool
    {
        return Schema::hasTable(self::STATE) && Schema::hasTable(self::RULES) && Schema::hasTable('v2_dt_node_rule_grants');
    }

    private function classification(array $settings): array
    {
        // A display name is editable without changing the identity of the service or its evidence.
        return [
            'enabled' => $settings['enabled'],
            'reading_grace_seconds' => $settings['reading_grace_seconds'],
            'daily_active_cap_seconds' => $settings['daily_active_cap_seconds'],
            'groups' => array_map(static function ($group) {
                unset($group['name']);
                return $group;
            }, $settings['groups']),
        ];
    }

    private function groupId(string $key, string $group): string
    {
        return hash_hmac('sha256', 'group:' . $group, $key);
    }

    private function decodeKey(string $encrypted): string
    {
        $key = base64_decode(Crypt::decryptString($encrypted), true);
        if (!is_string($key) || strlen($key) !== 32) {
            throw new \UnexpectedValueException('invalid_device_trust_site_key');
        }
        return $key;
    }
}
