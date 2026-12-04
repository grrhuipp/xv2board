<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AddSmartrouteProbeReview extends Migration
{
    private const DEVICES = 'v2_sr_device_profiles';
    private const AUDIT = 'v2_sr_audit_logs';

    public function up()
    {
        if (!Schema::hasTable(self::DEVICES) || !Schema::hasTable(self::AUDIT)) {
            throw new RuntimeException('Install the SmartRoute schema before upgrading device review records.');
        }

        $missing = array_diff(
            ['probe_reviewed_at', 'manual_ban_until'],
            Schema::getColumnListing(self::DEVICES)
        );
        if ($missing && DB::connection()->getDriverName() === 'mysql') {
            $columns = array_map(fn ($name) => "ADD COLUMN `{$name}` INT UNSIGNED NULL", $missing);
            // One rebuild on 5.7. Fail instead of falling back to a blocking table copy.
            DB::statement('ALTER TABLE `v2_sr_device_profiles` ' . implode(', ', $columns)
                . ', ALGORITHM=INPLACE, LOCK=NONE');
        } elseif ($missing) {
            Schema::table(self::DEVICES, function (Blueprint $table) use ($missing) {
                foreach ($missing as $name) {
                    $table->unsignedInteger($name)->nullable();
                }
            });
        }

        // Only visit devices with explicit admin decisions. Never scan telemetry or rewrite trust.
        $now = time();
        $lastId = DB::table(self::AUDIT)->max('id');
        if (!$lastId) {
            return;
        }
        $actions = DB::table(self::AUDIT)->where('operator_type', 'admin')
            ->where('target_type', 'device_profile')
            ->whereIn('action', ['trust.unblacklist', 'trust.admin_adjust']);
        (clone $actions)->where('id', '<=', $lastId)->whereNotNull('target_id')
            ->select('target_id')->distinct()->chunkById(100, function ($targets) use ($actions, $now, $lastId) {
                $profiles = DB::table(self::DEVICES)->whereIn('id', $targets->pluck('target_id'))
                    ->where('status', 1)->where('user_id', '>', 0)
                    ->whereNull('probe_reviewed_at')->whereNull('manual_ban_until')
                    ->get(['id', 'user_id', 'device_id', 'created_at', 'trust_level']);
                foreach ($profiles as $profile) {
                    $this->backfill($profile, clone $actions, $now, $lastId);
                }
            }, 'target_id');
    }

    private function backfill($profile, $actions, $now, $lastId)
    {
        $history = DB::table(self::AUDIT)->where('target_type', 'device_profile')
            ->where('target_id', $profile->id);
        // Historic actions target the numeric profile key, not the user. Never carry a
        // decision across a change of owner, unbind, or account reset. Older
        // sites also logged ordinary registrations; those do not void a review.
        $registration = (clone $history)->where('action', 'device.register')->orderByDesc('id')
            ->first(['id', 'operator_type', 'operator_id']);
        if ($registration && ($registration->operator_type !== 'user'
            || (string)$registration->operator_id !== (string)$profile->user_id)) {
            return;
        }
        $boundary = max(
            (clone $history)->where('action', 'device.register')->where(function ($query) use ($profile) {
                $query->where('operator_id', '<>', $profile->user_id)
                    ->orWhere('reason', 'cross_account_rebind');
            })->max('id') ?? 0,
            (clone $history)->whereIn('action', ['device.user_unbind', 'device.force_unbind'])->max('id') ?? 0,
            DB::table(self::AUDIT)->where('target_type', 'user')->where('target_id', $profile->user_id)
                ->where('action', 'device.reset_account')->max('id') ?? 0
        );

        $values = [];
        $latest = true;
        $rows = $actions->where('target_id', $profile->id)->where('id', '>', $boundary)
            ->orderByDesc('id')->select('id', 'action', 'before_json', 'after_json', 'created_at');
        $cursor = null;
        do {
            $query = clone $rows;
            if ($cursor !== null) {
                $query->where('id', '<', $cursor);
            }
            $page = $query->limit(50)->get();
            foreach ($page as $entry) {
                $at = (int)$entry->created_at;
                if ($entry->id > $lastId || $at > $now || $at <= 0 || $at < (int)$profile->created_at) {
                    break 2;
                }
                $before = json_decode($entry->before_json ?? '', true)['trust_level'] ?? null;
                $after = json_decode($entry->after_json ?? '', true)['trust_level'] ?? null;
                if ($entry->action === 'trust.unblacklist'
                    || ($before === 'blacklisted' && in_array($after, ['untrusted', 'observe', 'basic', 'trusted'], true))) {
                    $values['probe_reviewed_at'] = $at;
                    break 2;
                }
                $until = $at + 30 * 86400;
                if ($latest && $after === 'blacklisted' && $profile->trust_level === 'blacklisted' && $until > $now) {
                    $values['manual_ban_until'] = $until;
                }
                $latest = false;
            }
            if ($page->count() < 50) {
                break;
            }
            $cursor = $page->last()->id;
        } while (true);

        if ($values) {
            DB::table(self::DEVICES)->where('id', $profile->id)->where('user_id', $profile->user_id)
                ->where('device_id', $profile->device_id)->where('created_at', $profile->created_at)
                ->where('status', 1)->where('trust_level', $profile->trust_level)
                ->whereNull('probe_reviewed_at')->whereNull('manual_ban_until')->update($values);
        }
    }

    public function down()
    {
        // Preserve administrator decisions across a code rollback.
    }
}
