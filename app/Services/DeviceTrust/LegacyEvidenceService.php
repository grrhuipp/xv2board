<?php

declare(strict_types=1);

namespace App\Services\DeviceTrust;

use App\Services\SmartRoute\Enums\ExposureTier;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class LegacyEvidenceService
{
    private const TABLE = 'v2_dt_legacy_days';

    /** Called only in the original freeze transaction. Later App reports cannot backfill a frozen account. */
    public function freezeDays(int $userId, string $deviceId, int $profileId, int $frozenAt): void
    {
        if (!Schema::hasTable(self::TABLE) || !Schema::hasTable('v2_sr_client_sessions')
            || !Schema::hasColumn('v2_sr_device_profiles', 'exposure_tier')) {
            return;
        }
        $fields = ['exposure_tier'];
        if (Schema::hasColumn('v2_sr_device_profiles', 'exposure_tier_override')) {
            $fields[] = 'exposure_tier_override';
        }
        $profile = DB::table('v2_sr_device_profiles')->where('id', $profileId)->where('user_id', $userId)
            ->where('device_id', $deviceId)->first($fields);
        if (!$profile) {
            return;
        }
        $tier = ExposureTier::weight(($profile->exposure_tier_override ?? null) ?: (string)$profile->exposure_tier);
        if (!$tier) {
            return;
        }
        $tz = config('app.timezone');
        $firstDay = CarbonImmutable::createFromTimestamp($frozenAt, $tz)->startOfDay()->subDays(89);
        $sessions = DB::table('v2_sr_client_sessions')->where('user_id', $userId)->where('device_id', $deviceId)
            ->whereRaw('device_id = ' . DeviceIdentitySql::parameter(), [$deviceId])
            ->where('started_at', '>=', $firstDay->timestamp)->whereColumn('ended_at', '>', 'started_at')
            ->where('ended_at', '<=', $frozenAt)->where('telemetry_suspicious', 0)
            ->where('effective_bytes_up', '>', 0)->where('effective_bytes_down', '>', 0)
            ->where('effective_connected_seconds', '>', 0)
            ->whereNotIn('session_type', ['probe_only', 'probe_only_session'])
            ->select('started_at', 'ended_at')->cursor();
        $days = [];
        foreach ($sessions as $s) {
            $start = CarbonImmutable::createFromTimestamp((int)$s->started_at, $tz)->startOfDay();
            // Aggregated old sessions have no event timeline. Do not invent which day
            // was active when their interval straddles midnight.
            if ((int)$s->ended_at <= $start->addDay()->timestamp) {
                $days[$start->timestamp] = ['user_id' => $userId, 'device_id' => $deviceId,
                    'day_start' => $start->timestamp, 'frozen_tier' => $tier];
            }
        }
        if ($days) {
            DB::table(self::TABLE)->insert(array_values($days));
        }
    }

    /** Additional distinct local dates available at each tier, never raw traffic, active time or services. */
    public function creditedDays(string $installId, int $from, int $to): array
    {
        $result = ['L1' => [], 'L2' => [], 'L3' => []];
        $limit = min(90, (int)config('device_trust.legacy_history_days', 0));
        $ceiling = min(3, (int)config('device_trust.legacy_history_ceiling', 1));
        if ($limit <= 0 || $ceiling <= 0 || !config('device_trust.enabled') || !config('device_trust.legacy_migration')
            || !Schema::hasTable(self::TABLE)) {
            return $result;
        }
        // Retain only the original, still active seat and frozen key proved during migration.
        $rows = DB::table('v2_dt_credentials as c')->join('v2_dt_legacy_anchors as a', function ($j) {
            $j->on('a.user_id', '=', 'c.user_id')->on('a.device_id', '=', DeviceIdentitySql::column('c.binding_device_id'));
        })->join('v2_user_devices as b','b.id','=','a.binding_row')
            ->join('v2_sr_device_profiles as sr','sr.id','=','a.profile_row')
            ->join(self::TABLE . ' as d', function ($j) {
                $j->on('d.user_id', '=', 'a.user_id')->on('d.device_id', '=', DeviceIdentitySql::column('a.device_id'));
            })->where('c.install_id', $installId)->whereNull('c.revoked_at')->whereNull('a.revoked_at')
            ->whereIn('c.user_id', (array)config('device_trust.test_user_ids', []))
            ->whereColumn('b.user_id','a.user_id')->whereColumn('b.device_id', '=', DeviceIdentitySql::column('a.device_id'))->where('b.status', 1)
            ->whereColumn('sr.user_id','a.user_id')->whereColumn('sr.device_id', '=', DeviceIdentitySql::column('a.device_id'))
            ->whereColumn('sr.public_key', '=', DeviceIdentitySql::column('a.public_key'))->where('sr.status', 1)
            ->whereBetween('d.day_start', [$from, $to])->groupBy('d.day_start')->orderByDesc('d.day_start')
            ->selectRaw('d.day_start, MAX(d.frozen_tier) as tier')->get();
        foreach ($rows as $row) {
            $date = CarbonImmutable::createFromTimestamp((int)$row->day_start, config('app.timezone'))->toDateString();
            for ($level = 1; $level <= min($ceiling, (int)$row->tier); $level++) {
                if (count($result['L' . $level]) < $limit) {
                    $result['L' . $level][$date] = true;
                }
            }
        }
        return $result;
    }
}
