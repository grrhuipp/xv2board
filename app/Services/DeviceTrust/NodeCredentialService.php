<?php

declare(strict_types=1);

namespace App\Services\DeviceTrust;

use App\Models\ServerV2node;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Pilot-only, full snapshots of the additional per-install VLESS principals. */
class NodeCredentialService
{
    private const STATE = 'v2_dt_node_state';
    private const GRANTS = 'v2_dt_node_grants';
    private const CREDENTIALS = 'v2_dt_credentials';
    private const RULE_GRANTS = 'v2_dt_node_rule_grants';

    public function authenticate(Request $request): int
    {
        if (!config('device_trust.enabled', false)) {
            $this->reject(404, 'disabled');
        }
        $id = (string) $request->header('X-Node-Id', '');
        $provided = $request->bearerToken();
        $nodes = (array) config('device_trust.nodes', []);
        $expected = $nodes[$id]['token'] ?? null;
        if (!ctype_digit($id) || (string)(int)$id !== $id || (int)$id < 1
            || !is_string($expected) || strlen($expected) < 32
            || !is_string($provided) || !hash_equals($expected, $provided)) {
            $this->reject(401, 'invalid_node_credentials');
        }
        // A mistakenly reused token must not grant access to another node's inventory.
        foreach ($nodes as $otherId => $settings) {
            if ((string)$otherId !== $id && ($settings['token'] ?? null) === $expected) {
                $this->reject(401, 'invalid_node_credentials');
            }
        }

        return (int)$id;
    }

    public function sync(int $nodeId, bool $supportsObservations = false): array
    {
        return DB::transaction(function () use ($nodeId, $supportsObservations) {
            DB::table(self::STATE)->insertOrIgnore(['node_id' => $nodeId, 'lease_until' => 0]);
            $state = DB::table(self::STATE)->where('node_id', $nodeId);
            $state->lockForUpdate()->first();
            $entries = $this->eligible($this->node($nodeId))->get();
            $revision = bin2hex(random_bytes(32));
            $policy = $supportsObservations ? app(DeviceTrustPolicyService::class)->nodePolicy() : null;
            $digest = $this->digest($entries->all(), $policy);
            $state->update([
                'offered_revision' => $revision, 'offered_digest' => $digest,
                'offered_at' => Carbon::now()->timestamp,
            ]);

            $snapshot = [
                'revision' => $revision, 'digest' => $digest, 'lease_seconds' => $this->leaseSeconds($nodeId),
                'credentials' => $entries->map(static function ($entry) {
                    return [
                        'credential_id' => (string)$entry->id, 'generation' => (int)$entry->generation,
                        'account_id' => (int)$entry->user_id, 'protocol' => 'vless',
                        'uuid' => Crypt::decryptString($entry->protocol_secret),
                        'account_speed_limit' => $entry->speed_limit === null ? null : (int)$entry->speed_limit,
                        'account_device_limit' => $entry->device_limit === null ? null : (int)$entry->device_limit,
                        'expires_at' => $entry->expired_at === null ? null : (int)$entry->expired_at,
                    ];
                })->values()->all(),
            ];
            if ($policy !== null) {
                $snapshot['observation_policy'] = $policy;
            }
            return $snapshot;
        }, 3);
    }

    public function acknowledge(int $nodeId, array $body): array
    {
        $revision = $body['revision'] ?? null;
        $digest = $body['digest'] ?? null;
        $count = $body['loaded_count'] ?? null;
        if (!is_string($revision) || !preg_match('/^[a-f0-9]{64}$/D', $revision)
            || !is_string($digest) || !preg_match('/^[a-f0-9]{64}$/D', $digest)
            || !is_int($count) || $count < 0) {
            $this->reject(422, 'invalid_acknowledgment');
        }

        return DB::transaction(function () use ($nodeId, $revision, $digest, $count) {
            $state = DB::table(self::STATE)->where('node_id', $nodeId)->lockForUpdate()->first();
            $now = Carbon::now()->timestamp;
            if (!$state || $state->offered_revision !== $revision || !hash_equals((string)$state->offered_digest, $digest)) {
                $this->reject(409, 'snapshot_changed');
            }
            if ($state->applied_revision === $revision && $state->lease_until <= $now) {
                $this->reject(409, 'snapshot_expired');
            }
            $until = (int)$state->offered_at + $this->leaseSeconds($nodeId);
            if ($until <= $now) {
                $this->reject(409, 'snapshot_expired');
            }
            $entries = $this->eligible($this->node($nodeId))->get();
            if ($count !== $entries->count()) {
                $this->reject(409, 'snapshot_changed');
            }
            // Rotation and hardware recovery both take an exclusive credential lock before
            // truncating grants. A concurrent ACK must never reopen a retired generation.
            if ($entries->isNotEmpty()) {
                $current = DB::table(self::CREDENTIALS)->whereIntegerInRaw('id', $entries->pluck('id')->all())
                    ->orderBy('id')->sharedLock()->get(['id', 'generation', 'revoked_at'])->keyBy('id');
                foreach ($entries as $entry) {
                    $live = $current->get($entry->id);
                    if (!$live || $live->revoked_at !== null || (int)$live->generation !== (int)$entry->generation) {
                        $this->reject(409, 'snapshot_changed');
                    }
                }
            }
            $policy = null;
            if (!hash_equals($digest, $this->digest($entries->all()))) {
                $policy = app(DeviceTrustPolicyService::class)->nodePolicy();
                if ($policy === null || !hash_equals($digest, $this->digest($entries->all(), $policy))) {
                    $this->reject(409, 'snapshot_changed');
                }
            }
            if ($state->applied_revision === $revision) {
                return ['revision' => $revision, 'lease_until' => (int)$state->lease_until];
            }

            // Extend continuous coverage. A gap creates a distinct grant for late usage reports.
            $open = DB::table(self::GRANTS)->where('node_id', $nodeId)
                ->where('lease_until', '>=', $now)->lockForUpdate()->get()
                ->keyBy(static fn($g) => $g->credential_id . '/' . $g->generation);
            foreach ($entries as $entry) {
                $grant = $open->pull($entry->id . '/' . $entry->generation);
                $end = $entry->expired_at === null ? $until : min($until, (int)$entry->expired_at);
                if ($grant) {
                    DB::table(self::GRANTS)->where('id', $grant->id)->update(['lease_until' => $end]);
                } else {
                    DB::table(self::GRANTS)->insert([
                        'node_id' => $nodeId, 'credential_id' => $entry->id,
                        'generation' => $entry->generation, 'applied_at' => $now, 'lease_until' => $end,
                    ]);
                }
            }
            if ($open->isNotEmpty()) {
                DB::table(self::GRANTS)->whereIn('id', $open->pluck('id'))->update(['lease_until' => $now]);
            }
            $this->recordRuleLease($nodeId, $policy['rule_version'] ?? null, $now, $until);
            DB::table(self::STATE)->where('node_id', $nodeId)->update([
                'applied_revision' => $revision, 'lease_until' => $until,
            ]);
            return ['revision' => $revision, 'lease_until' => $until];
        }, 3);
    }

    /** @return ServerV2node[] This method never chooses the hostname disclosed to the client. */
    public function readyNodes(int $credentialId, int $generation): array
    {
        if (!config('device_trust.enabled', false)) {
            return [];
        }
        $now = Carbon::now()->timestamp;
        $nodes = (array)config('device_trust.nodes', []);
        $leases = DB::table(self::GRANTS)->where('credential_id', $credentialId)->where('generation', $generation)
            ->where('applied_at', '<=', $now)->where('lease_until', '>', $now)
            ->whereIn('node_id', array_keys($nodes))->orderBy('node_id')->pluck('lease_until', 'node_id');
        if ($leases->isEmpty()) {
            return [];
        }
        $candidates = ServerV2node::where('protocol', 'vless')->whereIntegerInRaw('id', $leases->keys())->orderBy('id')->get();
        $ready = [];
        foreach ($candidates as $node) {
            if ($this->eligible($node)->where('c.id', $credentialId)->where('c.generation', $generation)->exists()) {
                $node->setAttribute('pilot_lease_until', (int)$leases[$node->id]);
                $ready[] = $node;
            }
        }
        return $ready;
    }

    private function recordRuleLease(int $nodeId, ?int $version, int $now, int $until): void
    {
        if ($version === null && !Schema::hasTable(self::RULE_GRANTS)) {
            return; // Original v1 pilot schema.
        }
        // The node-state row is already locked. A gap in coverage must stay visible
        // for delayed reports, even when the same rule version is reloaded.
        $leases = DB::table(self::RULE_GRANTS)->where('node_id', $nodeId);
        $other = (clone $leases)->where('lease_until', '>', $now);
        if ($version !== null) {
            $other->where('rule_version', '!=', $version);
        }
        $other->update(['lease_until' => $now]);
        if ($version === null) {
            return;
        }
        $current = (clone $leases)->where('rule_version', $version)->where('lease_until', '>=', $now)
            ->orderByDesc('id')->first(['id']);
        if ($current) {
            DB::table(self::RULE_GRANTS)->where('id', $current->id)->update(['lease_until' => $until]);
        } else {
            DB::table(self::RULE_GRANTS)->insert([
                'node_id' => $nodeId, 'rule_version' => $version, 'applied_at' => $now, 'lease_until' => $until,
            ]);
        }
    }

    public function hasRuleLease(int $nodeId, int $version, int $from, int $to): bool
    {
        return DB::table(self::RULE_GRANTS)->where('node_id', $nodeId)->where('rule_version', $version)
            ->where('applied_at', '<=', $from)->where('lease_until', '>=', $to)->exists();
    }

    /** Resolve historical use by the acknowledged lease, even after the account leaves the pilot. */
    public function resolveUsageCredential(int $nodeId, string $credentialId, int $generation, int $from, int $to): array
    {
        if (!ctype_digit($credentialId) || (string)(int)$credentialId !== $credentialId || (int)$credentialId < 1
            || $generation < 1 || $from < 1 || $from >= $to || $to > Carbon::now()->timestamp) {
            $this->reject(422, 'invalid_credential_interval');
        }
        $record = DB::table(self::GRANTS . ' as g')
            ->join(self::CREDENTIALS . ' as c', 'c.id', '=', 'g.credential_id')
            ->where('g.node_id', $nodeId)->where('g.credential_id', $credentialId)->where('g.generation', $generation)
            ->where('g.applied_at', '<=', $from)->where('g.lease_until', '>=', $to)
            ->where('c.created_at', '<=', $from)
            ->where(function ($q) use ($to) { $q->whereNull('c.revoked_at')->orWhere('c.revoked_at', '>=', $to); })
            ->first(['c.user_id', 'c.install_id']);
        if (!$record) {
            $this->reject(422, 'credential_outside_grant');
        }
        return ['account_id' => (int)$record->user_id, 'install_id' => (string)$record->install_id];
    }

    private function node(int $nodeId): ServerV2node
    {
        $node = ServerV2node::where('protocol', 'vless')->find($nodeId);
        if (!$node) {
            $this->reject(409, 'unsupported_node');
        }
        return $node;
    }

    private function eligible(ServerV2node $node): Builder
    {
        $eligible = DB::table(self::CREDENTIALS . ' as c')
            ->join('v2_user as u', 'u.id', '=', 'c.user_id')
            ->join('v2_user_devices as b', function ($join) {
                $join->on('b.user_id', '=', 'c.user_id')->on('b.device_id', '=', DeviceIdentitySql::column('c.binding_device_id'));
            })
            ->where('b.status', 1)->whereNull('c.revoked_at')
            ->whereIn('u.id', (array)config('device_trust.test_user_ids', []))
            ->whereIn('u.group_id', $node->group_id ?? [])->where('u.banned', 0)
            ->whereRaw('u.u + u.d < u.transfer_enable')
            ->where(function ($q) { $q->whereNull('u.expired_at')->orWhere('u.expired_at', '>', Carbon::now()->timestamp); })
            ->orderBy('c.id')
            ->select(['c.id', 'c.generation', 'c.user_id', 'c.install_id', 'c.binding_device_id',
                'c.protocol_secret', 'u.expired_at', 'u.speed_limit', 'u.device_limit']);
        $hardware = Schema::hasTable('v2_dt_hw_seats');
        if ($hardware) {
            $eligible->whereNotExists(function ($q) {
                $q->selectRaw('1')->from('v2_dt_hw_seats as hs')
                    ->whereColumn('hs.user_id', 'c.user_id')->whereColumn('hs.owner_install_id', 'c.install_id')
                    ->where(function ($bad) {
                        $bad->where('hs.revoked', true)->orWhereColumn('hs.binding_row', '<>', 'b.id');
                    });
            });
        }
        return $eligible->where(function ($q) use ($hardware) {
            $q->whereColumn('c.binding_device_id', '=', DeviceIdentitySql::column('c.install_id'));
            if ($hardware) {
                // A separately bound account may hold the physical device's newer key as its ordinary seat.
                $q->orWhereExists(function ($seat) {
                    $seat->selectRaw('1')->from('v2_dt_hw_seats as hs')
                        ->join('v2_dt_hw_devices as hd', 'hd.owner_install_id', '=', 'hs.owner_install_id')
                        ->join('v2_dt_hw_keys as hk', 'hk.device_id', '=', 'hd.device_id')
                        ->whereColumn('hs.user_id', 'c.user_id')->whereColumn('hs.owner_install_id', 'c.install_id')
                        ->whereColumn('hs.binding_row', 'b.id')->where('hs.revoked', false)
                        ->whereColumn('hk.install_id', '=', DeviceIdentitySql::column('c.binding_device_id'));
                });
            }
            if (config('device_trust.legacy_migration', false)) {
                $q->orWhereExists(function ($a) {
                    $a->selectRaw('1')->from('v2_dt_legacy_anchors as a')
                        ->join('v2_sr_device_profiles as sr', 'sr.id', '=', 'a.profile_row')
                        ->whereColumn('a.user_id', 'c.user_id')->whereColumn('a.device_id', '=', DeviceIdentitySql::column('c.binding_device_id'))
                        ->whereColumn('a.binding_row', 'b.id')->whereColumn('sr.user_id', 'a.user_id')
                        ->whereColumn('sr.device_id', '=', DeviceIdentitySql::column('a.device_id'))
                        ->whereColumn('sr.public_key', '=', DeviceIdentitySql::column('a.public_key'))
                        ->where('sr.status', 1)->whereNull('a.revoked_at');
                });
            }
        });
    }

    private function digest(array $entries, ?array $policy = null): string
    {
        // Opaque check of exactly the offered DB rows, including changes to credentials and parent limits.
        $snapshot = $policy === null ? $entries : ['credentials' => $entries, 'observation_policy' => $policy];
        return hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR));
    }

    private function leaseSeconds(int $nodeId): int
    {
        return max(30, min(300, (int)config("device_trust.nodes.$nodeId.lease_seconds", 120)));
    }

    private function reject(int $status, string $code): void
    {
        throw new HttpResponseException(response()->json(['error' => $code], $status)->header('Cache-Control', 'no-store'));
    }
}
