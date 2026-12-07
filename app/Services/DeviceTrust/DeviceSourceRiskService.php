<?php

declare(strict_types=1);

namespace App\Services\DeviceTrust;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class DeviceSourceRiskService
{
    private const EVENTS = 'v2_dt_source_events';
    private const INCIDENTS = 'v2_dt_source_incidents';
    private const RECENT_SECONDS = 120;
    private const LATE_SECONDS = 600;

    public function parameters(): array
    {
        return app(SourceRiskSettings::class)->current();
    }

    public function accept(int $nodeId, array $records, NodeCredentialService $nodes): array
    {
        abort_unless(config('device_trust.enabled') && config('device_trust_sources.enabled'), 404, 'disabled');
        abort_unless(Schema::hasTable(self::EVENTS) && Schema::hasTable(self::INCIDENTS), 503, 'source_schema_unavailable');

        return DB::transaction(function () use ($nodeId, $records, $nodes) {
            // All reporters for one credential make their decision serially, even across nodes.
            // Acquire all principal locks before any snapshot read under MySQL REPEATABLE READ.
            $ids = array_unique(array_map('intval', array_column($records, 'credential_id')));
            $credentials = DB::table('v2_dt_credentials')->whereIntegerInRaw('id', $ids)->orderBy('id')
                ->lockForUpdate()->get(['id', 'generation', 'install_id', 'revoked_at'])->keyBy('id');
            $now = now()->timestamp;
            $inserted = 0;
            $changed = [];
            $enrolledAccounts = array_map('intval', (array)config('device_trust.test_user_ids', []));
            foreach ($records as $row) {
                $credential = $credentials->get((int)$row['credential_id']);
                abort_unless($credential, 422, 'credential_outside_grant');
                $digest = hash('sha256', json_encode($row, JSON_THROW_ON_ERROR));
                $key = ['node_id' => $nodeId, 'sample_id' => $row['sample_id']];
                $receipt = DB::table(self::EVENTS)->where($key);
                $stored = (clone $receipt)->value('payload_sha256');
                if ($stored !== null) {
                    abort_unless(hash_equals($stored, $digest), 409, 'source_sample_conflict');
                    continue;
                }
                abort_if($row['ended_at'] > $now || $row['started_at'] < $now - self::LATE_SECONDS,
                    422, 'source_outside_window');
                $owner = $nodes->resolveUsageCredential($nodeId, $row['credential_id'], $row['generation'],
                    $row['started_at'], $row['ended_at']);
                $new = DB::table(self::EVENTS)->insertOrIgnore($row + [
                    'node_id' => $nodeId, 'payload_sha256' => $digest, 'received_at' => $now,
                ]);
                if (!$new) {
                    $winner = $receipt->lockForUpdate()->value('payload_sha256');
                    abort_unless(is_string($winner) && hash_equals($winner, $digest), 409, 'source_sample_conflict');
                    continue;
                }
                ++$inserted;
                if (in_array($owner['account_id'], $enrolledAccounts, true)
                    && $credential->revoked_at === null && (int)$credential->generation === $row['generation']
                    && $row['region'] !== null && $row['ended_at'] > $now - self::RECENT_SECONDS) {
                    $changed[$credential->id] = $credential;
                }
            }
            if ($changed) {
                $parameters = $this->parameters();
                foreach ($changed as $credential) {
                    $this->evaluate($credential, $now, $parameters);
                }
            }
            return ['accepted' => true, 'records_received' => count($records), 'records_inserted' => $inserted];
        }, 3);
    }

    private function evaluate(object $credential, int $now, array $parameters): void
    {
        $floor = $now - self::RECENT_SECONDS;
        $generation = (int)$credential->generation;
        $events = DB::table(self::EVENTS)->where('credential_id', $credential->id)->where('generation', $generation)
            ->whereBetween('started_at', [$floor - SourceActivityReport::MAX_SPAN, $now])
            ->where('ended_at', '>', $floor)->whereNotNull('region')
            ->orderBy('source_tag')->orderBy('started_at')->orderBy('ended_at')
            ->select(['source_tag', 'region', 'started_at', 'ended_at'])->cursor();
        $evidence = SourceOverlap::find($events, $floor, $parameters['min_overlap_seconds']);
        if ($evidence === null) {
            return;
        }
        $repeat = DB::table(self::INCIDENTS)->where('credential_id', $credential->id)
            ->where('new_generation', $generation)->where('occurred_at', '>=', $now - $parameters['repeat_window_seconds'])
            ->exists();
        $next = app(DeviceCredentialRotation::class)->rotate((int)$credential->id, $generation);
        DB::table(self::INCIDENTS)->insert($evidence + [
            'install_id' => $credential->install_id, 'credential_id' => $credential->id,
            'generation' => $generation, 'new_generation' => $next, 'occurred_at' => $now,
            'reason' => $repeat ? 'repeated_credential_sharing' : 'credential_rotated',
            'hold_until' => $repeat ? $now + $parameters['hold_seconds'] : null,
        ]);
    }

    public function activeHold(string|array $installId): ?array
    {
        if (!config('device_trust.enabled') || !Schema::hasTable(self::INCIDENTS)) {
            return null;
        }
        $row = DB::table(self::INCIDENTS)->whereIn('install_id', (array)$installId)
            ->where('hold_until', '>', now()->timestamp)->orderByDesc('hold_until')->orderByDesc('id')->first();
        return $row === null ? null : $this->publicIncident($row);
    }

    public function recentIncidents(string|array $installId): array
    {
        if (!config('device_trust.enabled') || !Schema::hasTable(self::INCIDENTS)) {
            return [];
        }
        return DB::table(self::INCIDENTS)->whereIn('install_id', (array)$installId)->orderByDesc('occurred_at')
            ->orderByDesc('id')->limit(20)->get()->map(fn($row) => $this->publicIncident($row))->all();
    }

    private function publicIncident(object $row): array
    {
        return ['reason' => $row->reason, 'occurred_at' => (int)$row->occurred_at, 'install_id' => $row->install_id,
            'credential_id' => (string)$row->credential_id, 'generation' => (int)$row->generation,
            'new_generation' => (int)$row->new_generation, 'region_a' => $row->region_a, 'region_b' => $row->region_b,
            'started_at' => (int)$row->started_at, 'overlap_seconds' => (int)$row->overlap_seconds,
            'until' => $row->hold_until === null ? null : (int)$row->hold_until];
    }

    public function prune(): void
    {
        // Run even after collection is disabled. The longest possible hold or repeat window is 30 days.
        $now = now()->timestamp;
        if (Schema::hasTable(self::EVENTS)) {
            DB::table(self::EVENTS)->where('received_at', '<', $now - 3600)->delete();
        }
        if (Schema::hasTable(self::INCIDENTS)) {
            DB::table(self::INCIDENTS)->where('occurred_at', '<', $now - 90 * 86400)->delete();
        }
    }
}
