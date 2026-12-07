<?php

namespace App\Services\DeviceTrust;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Shadow telemetry only. The legacy account traffic endpoint remains the billing
 * authority. Never dispatch TrafficFetchJob (or update user quotas) from here.
 */
final class UsageService
{
    public function accept(int $nodeId, array $batch, NodeCredentialService $nodes): array
    {
        $now = Carbon::now()->timestamp;
        $size = count($batch['records']);
        $digest = self::digest($batch);
        return DB::transaction(function () use ($nodeId, $batch, $nodes, $now, $size, $digest) {
            $key = ['node_id' => $nodeId, 'batch_id' => $batch['batch_id']];
            $new = DB::table('v2_dt_usage_batches')->insertOrIgnore($key + [
                'payload_sha256' => $digest, 'record_count' => $size, 'received_at' => $now,
            ]);
            // Use a current (locking) read after a conflicting MySQL insert. Under
            // REPEATABLE READ a snapshot read can otherwise miss the winning row.
            $receipt = DB::table('v2_dt_usage_batches')->where($key)->lockForUpdate()->first();
            if (!$receipt) {
                throw new RuntimeException('missing_usage_receipt');
            }
            abort_unless(hash_equals($receipt->payload_sha256, $digest), 409, 'batch_id_conflict');

            $inserted = 0;
            if ($new) {
                foreach ($batch['records'] as $s) {
                    $inserted += $this->insertSample($nodeId, $receipt->id, $s, $nodes, $now);
                }
            }
            return ['accepted' => true, 'duplicate' => !$new, 'records_received' => $size, 'records_inserted' => $inserted];
        }, 3);
    }

    private function insertSample(int $nodeId, int $batchPk, array $s, NodeCredentialService $nodes, int $now): int
    {
        $key = ['node_id' => $nodeId, 'sample_id' => $s['sample_id']];
        $digest = self::digest($s);
        $sample = DB::table('v2_dt_usage_records')->where($key)->first(['sample_sha256']);
        if ($sample) {
            abort_unless(hash_equals($sample->sample_sha256, $digest), 409, 'sample_id_conflict');
            return 0;
        }
        abort_if($s['started_at'] < $now - 90 * 86400 || $s['ended_at'] > $now, 422, 'sample_outside_retention');
        if ($s['rule_version'] !== 1) {
            $policy = app(DeviceTrustPolicyService::class)->version($s['rule_version']);
            abort_unless($policy !== null && $policy['scorable'], 422, 'unknown_rule_version');
            abort_if($s['started_at'] < $policy['effective_from']
                || ($policy['effective_until'] !== null && $s['ended_at'] > $policy['effective_until']),
                422, 'sample_outside_rule_window');
            abort_unless($nodes->hasRuleLease($nodeId, $s['rule_version'], $s['started_at'], $s['ended_at']),
                422, 'node_outside_rule_grant');
        }

        // Validate the acknowledged credential over this sample's entire interval.
        // The node cannot choose an account or an install in its request.
        $owner = $nodes->resolveUsageCredential($nodeId, $s['credential_id'], $s['generation'], $s['started_at'], $s['ended_at']);
        $s['observations'] = json_encode($s['observations'], JSON_THROW_ON_ERROR);
        $new = DB::table('v2_dt_usage_records')->insertOrIgnore($s + [
            'batch_pk' => $batchPk, 'node_id' => $nodeId, 'sample_sha256' => $digest,
            'account_id' => $owner['account_id'], 'install_id' => $owner['install_id'],
        ]);
        if (!$new) {
            $stored = DB::table('v2_dt_usage_records')->where($key)->lockForUpdate()->value('sample_sha256');
            if ($stored === null) {
                throw new RuntimeException('missing_usage_sample');
            }
            abort_unless(hash_equals($stored, $digest), 409, 'sample_id_conflict');
        }
        return (int)$new;
    }

    private static function digest(array $data): string
    {
        return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
    }
}
