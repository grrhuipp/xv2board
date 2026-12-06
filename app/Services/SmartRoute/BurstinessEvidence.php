<?php

declare(strict_types=1);

namespace App\Services\SmartRoute;

use App\Models\SmartRoute\SrClientSession;

/**
 * Score-only evidence. A short session fits in a single five-minute window
 * and can report 100% concentration even for entirely ordinary usage.
 */
final class BurstinessEvidence
{
    public const ACTIVE_FROM = 0;

    private int $activeFrom;

    public function __construct(int $activeFrom = self::ACTIVE_FROM)
    {
        $this->activeFrom = $activeFrom;
    }

    /** @return array{active: bool, samples: int, ratio: ?float} */
    public function assess(int $userId, string $deviceId, iterable $aggDl): array
    {
        $legacy = ['active' => false, 'samples' => 0, 'ratio' => null];
        $now = time();
        $pairs = [];
        $checkActivation = false;
        foreach ($aggDl as $agg) {
            $device = (string)$agg->device_id;
            $updated = (int)($agg->updated_at ?? 0);
            if ($device === $deviceId && (!$updated || $updated >= $this->activeFrom)) {
                $checkActivation = true;
            }
            $date = (string)$agg->date;
            $start = strtotime($date);
            if (!$start || $start > $now || date('Y-m-d', $start) !== $date) continue;
            $pairs[$date . ':' . $device] = [$device, $start, strtotime('tomorrow', $start)];
        }
        // Do not migrate untouched devices on hourly review. Even when the
        // evidence scope is account-wide, the activation check is device-local.
        if (!$checkActivation) return $legacy;
        // A derived text column could inherit a different connection collation
        // than the stored device ID. Keep byte equality without casting an index.
        $session = new SrClientSession();
        $connection = $session->getConnection();
        $idParam = $connection->getDriverName() === 'mysql' ? 'CAST(? AS BINARY)' : '?';
        if (!SrClientSession::where('user_id', $userId)
            ->whereRaw("device_id = $idParam", [$deviceId])
            ->whereBetween('created_at', [$this->activeFrom, $now])
            ->where('started_at', '>', 0)
            ->whereColumn('ended_at', '>=', 'started_at')
            ->where('ended_at', '<=', $now + 300)
            ->exists()) {
            return $legacy;
        }

        $samples = $days = 0;
        $sum = 0.0;
        $table = $session->getTable();
        // Build small, parameterized device/day ranges. PHP supplies the same
        // midnight boundaries as the aggregate writer, regardless of DB time
        // zone. Never fetch session history or apply a date function to an index.
        foreach (array_chunk($pairs, 128) as $chunk) {
            $ranges = "SELECT $idParam AS dev, ? AS lo, ? AS hi"
                . str_repeat(" UNION ALL SELECT $idParam, ?, ?", count($chunk) - 1);
            $rows = $connection->query()->fromRaw("($ranges) AS ranges", array_merge(...$chunk))
                ->join($table . ' as s', function ($join) {
                    $join->on('s.device_id', '=', 'ranges.dev')
                        ->on('s.started_at', '>=', 'ranges.lo')
                        ->on('s.started_at', '<', 'ranges.hi');
                })
                ->where('s.user_id', $userId)
                ->where('s.ended_at', '<=', $now + 300)
                ->where('s.effective_connected_seconds', '>=', 600)
                ->whereRaw('s.ended_at >= s.started_at + s.effective_connected_seconds')
                ->where('s.bidirectional_active_windows', '>=', 2)
                // At most ceil(wall time / 300) windows. Addition avoids
                // unsigned subtraction errors for reversed timestamps in MySQL.
                ->whereRaw('s.ended_at + 300 > s.started_at + 300 * s.bidirectional_active_windows')
                ->whereColumn('s.effective_bytes_up', '>=', 's.bidirectional_active_windows')
                ->whereColumn('s.effective_bytes_down', '>=', 's.bidirectional_active_windows')
                ->where('s.burstiness_ratio', '>', 0)->where('s.burstiness_ratio', '<=', 1)
                ->groupBy('ranges.dev', 'ranges.lo')
                ->selectRaw('COUNT(*) AS n, AVG(s.burstiness_ratio) AS mean_ratio')
                ->get();
            foreach ($rows as $row) {
                $samples += (int)$row->n;
                $sum += (float)$row->mean_ratio;
                ++$days;
            }
        }
        return ['active' => true, 'samples' => $samples, 'ratio' => $days ? $sum / $days : null];
    }
}
