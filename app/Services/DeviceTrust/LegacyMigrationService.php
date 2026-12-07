<?php

declare(strict_types=1);

namespace App\Services\DeviceTrust;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class LegacyMigrationService
{
    private const ANCHORS = 'v2_dt_legacy_anchors';
    private const SNAPSHOTS = 'v2_dt_legacy_snapshots';

    public static function enabledFor(int $userId): bool
    {
        return config('device_trust.enabled', false) && config('device_trust.legacy_migration', false)
            && in_array($userId, array_map('intval', (array)config('device_trust.test_user_ids', [])), true);
    }

    /** Capture the pre-cutover canonical device and public key once per enrolled account. */
    public function freeze(int $userId): int
    {
        if (!self::enabledFor($userId)) {
            throw new HttpException(404, 'feature_unavailable');
        }
        return DB::transaction(function () use ($userId) {
            User::whereKey($userId)->lockForUpdate()->firstOrFail();
            $anchors = DB::table(self::ANCHORS)->where('user_id', $userId);
            if (DB::table(self::SNAPSHOTS)->where('user_id', $userId)->lockForUpdate()->exists()) {
                return $anchors->count();
            }
            $rows = DB::table('v2_user_devices as b')->join('v2_sr_device_profiles as sr', function ($j) {
                $j->on('sr.user_id', '=', 'b.user_id')->on('sr.device_id', '=', DeviceIdentitySql::column('b.device_id'));
            })->where('b.user_id', $userId)->where('b.status', 1)->where('sr.status', 1)
                ->orderBy('b.id')->lockForUpdate()
                ->get(['b.device_id','b.id as binding_row','sr.id as profile_row','sr.device_id as sr_device','sr.public_key']);
            $keyCounts = $rows->countBy('public_key');
            $frozenAt = Carbon::now()->timestamp;
            foreach ($rows->groupBy('device_id') as $deviceId => $matches) {
                $row = $matches->first();
                $key = is_string($row->public_key) ? base64_decode($row->public_key, true) : false;
                if ($matches->count() !== 1 || !is_string($deviceId) || !self::validId($deviceId)
                    || $row->sr_device !== $deviceId || $key === false || strlen($key) !== 32
                    || base64_encode($key) !== $row->public_key || $keyCounts[$row->public_key] !== 1) {
                    continue;
                }
                $anchors->insert(['user_id' => $userId, 'device_id' => $deviceId,
                    'binding_row' => $row->binding_row, 'profile_row' => $row->profile_row,
                    'public_key' => $row->public_key]);
                app(LegacyEvidenceService::class)->freezeDays($userId, $deviceId, (int)$row->profile_row, $frozenAt);
            }
            DB::table(self::SNAPSHOTS)->insert(['user_id' => $userId, 'created_at' => $frozenAt]);
            return $anchors->count();
        }, 3);
    }

    public static function validId(string $id): bool
    {
        return preg_match('/^dev_[A-Za-z0-9]{1,60}$/D', $id) === 1;
    }

    /** Called inside the account lock. Never create or replace a binding here. */
    public function lockAnchor(int $userId, string $deviceId): object
    {
        if (!self::enabledFor($userId)) {
            throw new HttpException(404, 'feature_unavailable');
        }
        $anchor = DB::table(self::ANCHORS . ' as a')
            ->join('v2_user_devices as b', 'b.id', '=', 'a.binding_row')
            ->join('v2_sr_device_profiles as sr', 'sr.id', '=', 'a.profile_row')
            ->where('a.user_id', $userId)->where('a.device_id', $deviceId)->whereNull('a.revoked_at')
            ->whereColumn('b.user_id', 'a.user_id')->whereColumn('sr.user_id', 'a.user_id')
            ->where('b.status', 1)->where('sr.status', 1)
            ->lockForUpdate()->first(['a.device_id','a.public_key','b.device_id as bound_id',
                'sr.device_id as sr_id','sr.public_key as current_key']);
        if (!$anchor || $anchor->device_id !== $deviceId || $anchor->bound_id !== $deviceId
            || $anchor->sr_id !== $deviceId || $anchor->current_key !== $anchor->public_key) {
            throw new HttpException(403, 'legacy_binding_unavailable');
        }
        return $anchor;
    }

    public static function revokeMatching(\Illuminate\Database\Eloquent\Builder $devices): void
    {
        if (!Schema::hasTable(self::ANCHORS)) {
            return;
        }
        $anchors = DB::table(self::ANCHORS)->whereNull('revoked_at')
            ->whereIn('binding_row', (clone $devices)->select('id')->toBase())
            ->orderBy('user_id')->orderBy('device_id')->lockForUpdate()->get(['user_id','device_id']);
        foreach ($anchors as $anchor) {
            self::revoke((int)$anchor->user_id, (string)$anchor->device_id);
        }
    }

    /** An ordinary re-registration cannot rotate a key already frozen for this pilot. */
    public static function acceptsRegistration(int $userId, string $deviceId, $publicKey): bool
    {
        if (!self::enabledFor($userId)) {
            return true;
        }
        $frozen = DB::table(self::ANCHORS)->where('user_id', $userId)->where('device_id', $deviceId)
            ->whereNull('revoked_at')->value('public_key');
        return $frozen === null || (is_string($publicKey) && hash_equals($frozen, $publicKey));
    }

    /** Preserve revocation across a later legacy rebind, including a disabled pilot. */
    public static function revoke(int $userId, string $deviceId): void
    {
        if (!self::validId($deviceId) || !Schema::hasTable(self::ANCHORS)) {
            return;
        }
        $now = Carbon::now()->timestamp;
        $updated = DB::table(self::ANCHORS)->where('user_id', $userId)->where('device_id', $deviceId)
            ->whereNull('revoked_at')->update(['revoked_at' => $now]);
        if ($updated) {
            DB::table('v2_dt_credentials')->where('user_id', $userId)->where('binding_device_id', $deviceId)
                ->whereNull('revoked_at')->update(['revoked_at' => $now, 'updated_at' => $now]);
        }
    }
}
