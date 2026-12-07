<?php

declare(strict_types=1);

namespace App\Services\DeviceTrust;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Reuses immutable node evidence for completed site days. Never stores a tier or an authorization. */
final class ClosedDayEvidenceCache
{
    private string $signingKey;
    private string $scope;
    private int $pendingBytes = 0;

    public function __construct(string $installId)
    {
        $this->signingKey = (string)config('app.key');
        $db = DB::connection();
        $this->scope = hash_hmac('sha256', json_encode(['day-v1', $db->getName(), $db->getConfig('host'),
            $db->getConfig('port'), $db->getDatabaseName(), $db->getTablePrefix(), config('app.timezone'), $installId],
            JSON_THROW_ON_ERROR), $this->signingKey);
    }

    /** Each range uses the existing (install_id, started_at) index, including 23/25-hour days. */
    public function read(string $installId, array $days): array
    {
        if (!$days || !$this->signingKey || !config('device_trust.daily_cache')) {
            return [];
        }
        $query = null;
        foreach ($days as $day) {
            $range = DB::table('v2_dt_usage_records')->where('install_id', $installId)
                ->whereBetween('started_at', [$day->timestamp, $day->addDay()->startOfDay()->timestamp - 1])
                ->selectRaw('? AS day_start, COUNT(*) AS samples, MAX(id) AS max_id', [$day->timestamp]);
            $query = $query === null ? $range : $query->unionAll($range);
        }
        $plans = $keys = [];
        foreach ($query->get() as $row) {
            $start = (int)$row->day_start;
            $count = (int)$row->samples;
            $max = (int)$row->max_id;
            $key = 'dt:day:' . $this->scope . ':' . $start . ':' . $count . ':' . $max;
            $plans[$start] = ['key' => $key, 'samples' => $count, 'max_id' => $max];
            if ($count) {
                $keys[$start] = $key;
            }
        }
        if (!$keys) {
            return $plans;
        }
        try {
            $cached = Cache::many(array_values($keys));
            foreach ($keys as $start => $key) {
                $value = $cached[$key] ?? null;
                if (!is_string($value) || strlen($value) <= 64) {
                    continue;
                }
                $json = substr($value, 64);
                if (hash_equals(substr($value, 0, 64), hash_hmac('sha256', $key . $json, $this->signingKey))) {
                    $plans[$start]['evidence'] = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
                }
            }
        } catch (Throwable $ignored) {
            // A lost cache or unreadable object falls back to this transaction's raw observations.
        }
        return $plans;
    }

    public function storeAfterCommit(array $plan, array $evidence): void
    {
        // The count also detects a smaller auto-increment ID committed after an earlier high ID.
        // Under READ COMMITTED a scan can race its watermark. Never publish that scan under the old key.
        if ($plan['samples'] !== $evidence['samples'] || $plan['max_id'] !== $evidence['max_id']) {
            return;
        }
        $json = json_encode($evidence, JSON_THROW_ON_ERROR);
        $size = strlen($json);
        // Large service sets still score in full. Bound memory retained by after-commit callbacks.
        if ($size > 131072 || $this->pendingBytes + $size > 4194304) {
            return;
        }
        $this->pendingBytes += $size;
        $key = $plan['key'];
        $value = hash_hmac('sha256', $key . $json, $this->signingKey) . $json;
        DB::afterCommit(static function () use ($key, $value) {
            try {
                Cache::put($key, $value, 7 * 86400);
            } catch (Throwable $ignored) {
                // Persistence of this optimization is optional; node evidence stays in the database.
            }
        });
    }
}
