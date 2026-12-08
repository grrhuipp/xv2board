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
        return $this->ratingSettings($this->adminSettings());
    }

    private function ratingSettings(array $snapshot): array
    {
        return $snapshot['settings'] + [
            'revision' => $snapshot['revision'],
            'rule_version' => $snapshot['rule_version'],
        ];
    }

    private function requirePolicyTables(): void
    {
        if (!$this->ready()) {
            throw new HttpException(503, '请先安装试点评级数据库迁移');
        }
    }

    /** JSON object property order may differ between clients. Values, types and list positions must match. */
    private function sameSetting($input, $stored): bool
    {
        if ($input === $stored) {
            return true;
        }
        if (!is_array($input) || !is_array($stored) || count($input) !== count($stored)) {
            return false;
        }
        foreach ($stored as $key => $value) {
            if (!array_key_exists($key, $input) || !$this->sameSetting($input[$key], $value)) {
                return false;
            }
        }
        return true;
    }

    /** Validate and project a save without creating a policy row, rule version or site key. */
    private function proposedSnapshot(array $old, array $settings, int $expectedRevision): array
    {
        if ($old['revision'] !== $expectedRevision) {
            throw new HttpException(409, '设置已被其他管理员更新，请重新读取后再试');
        }
        // An old site must still be able to turn off rules that newer validators would reject.
        // In this path every retained value comes from the stored snapshot, including on a no-op retry.
        $disabled = array_replace($old['settings'], ['enabled' => false]);
        $settings = ($settings['enabled'] ?? null) === false && $this->sameSetting($settings, $disabled)
            ? $disabled : (new DeviceTrustPolicyInput())->normalize($settings);
        if ($settings['enabled'] || $settings['entries'] !== $old['settings']['entries']) {
            (new LegacyIngressExposure())->check($settings['entries']);
        }
        return [
            'settings' => $settings,
            'revision' => $old['revision'] + (int)($settings !== $old['settings']),
            'rule_version' => $old['rule_version'] + (int)($this->classification($settings) !== $this->classification($old['settings'])),
        ];
    }

    public function policiesForPreview(array $settings, int $expectedRevision): array
    {
        $this->requirePolicyTables();
        $old = $this->adminSettings();
        $proposed = $this->proposedSnapshot($old, $settings, $expectedRevision);
        return ['current' => $this->ratingSettings($old), 'preview' => $this->ratingSettings($proposed)];
    }

    public function save(array $settings, int $expectedRevision): array
    {
        $this->requirePolicyTables();
        return DB::transaction(function () use ($settings, $expectedRevision) {
            DB::table(self::STATE)->insertOrIgnore(['id' => 1]);
            $state = DB::table(self::STATE)->where('id', 1);
            $row = (clone $state)->lockForUpdate()->first();
            $old = $this->snapshot($row);
            $next = $this->proposedSnapshot($old, $settings, $expectedRevision);
            if ($old['revision'] === $next['revision']) {
                return $old;
            }
            $settings = $next['settings'];
            $secret = $row->encrypted_site_key;
            if ($old['rule_version'] !== $next['rule_version']) {
                $secret = $secret ?: Crypt::encryptString(base64_encode(random_bytes(32)));
                $now = Carbon::now()->timestamp;
                DB::table(self::RULES)->where('rule_version', $old['rule_version'])->update(['effective_until' => $now]);
                $key = $this->decodeKey($secret);
                $weights = [];
                foreach ($settings['groups'] as $group) {
                    $weights[$this->groupId($key, $group['key'])] = $group['weight_percent'];
                }
                DB::table(self::RULES)->insert([
                    'rule_version' => $next['rule_version'],
                    'effective_from' => $now,
                    'settings_json' => json_encode([
                        'scorable' => $settings['enabled'],
                        'weight_percent_by_service' => $weights,
                        'reading_grace_seconds' => $settings['reading_grace_seconds'],
                        'daily_active_cap_seconds' => $settings['daily_active_cap_seconds'],
                        'groups' => $this->classification($settings)['groups'],
                    ], JSON_THROW_ON_ERROR),
                ]);
            }
            $state->update([
                'revision' => $next['revision'],
                'rule_version' => $next['rule_version'],
                'settings_json' => json_encode($settings, JSON_THROW_ON_ERROR),
                'encrypted_site_key' => $secret,
            ]);
            return $next;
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
        if (!is_array(config('device_trust.nodes.' . $nodeId))) {
            return null;
        }
        return $this->entriesForTier($this->current(), $tier)[$nodeId] ?? null;
    }

    /** Index public endpoints for one tier of the supplied current policy snapshot. */
    public function entriesForTier(array $settings, string $tier): array
    {
        if ($tier !== 'L0' && (!$settings['enabled'] || empty($settings['tiers'][$tier]['enabled']))) {
            return [];
        }
        $nodes = (array)config('device_trust.nodes', []);
        $entries = [];
        foreach ($settings['entries'] as $entry) {
            $id = $entry['node_id'];
            if ($entry['tier'] === $tier && is_int($id) && is_array($nodes[$id] ?? null)) {
                $entries[$id] ??= ['host' => $entry['host'], 'port' => $entry['port'], 'sni' => $entry['sni']];
            }
        }
        if ($tier === 'L0') {
            foreach ($nodes as $id => $node) {
                if (isset($node['l0_host'], $node['l0_port'])) {
                    $entries[$id] ??= ['host' => $node['l0_host'], 'port' => $node['l0_port'], 'sni' => $node['l0_sni'] ?? null];
                }
            }
        }
        return $entries;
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
