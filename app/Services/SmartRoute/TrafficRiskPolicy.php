<?php

declare(strict_types=1);

namespace App\Services\SmartRoute;

use App\Models\SmartRoute\SrClientSession;
use App\Models\StatUser;

/**
 * Read-only account comparison. StatUserJob stores raw counters per rate.
 * Traffic from other clients can increase those counters, so only excess
 * client bytes are actionable. The result does not identify a guilty device.
 */
class TrafficRiskPolicy
{
    public function assess(SrClientSession $session, ?int $now = null): array
    {
        $now = $now ?? time();
        $threshold = (float)config('smartroute.telemetry.suspicious_deviation_threshold', 0.5);
        $result = [
            'state' => 'disabled', 'retry_at' => null,
            'first_day' => null, 'end_exclusive' => null,
            'threshold' => $threshold, 'session_count' => 0,
            'client_bytes' => 0, 'server_bytes' => 0,
        ];
        if (!(int)config('smartroute.telemetry.cross_validate_with_server', 1)) {
            return $result;
        }

        $result['state'] = 'invalid';
        $raw = $session->getAttributes();
        $start = filter_var($raw['started_at'] ?? null, FILTER_VALIDATE_INT);
        $end = filter_var($raw['ended_at'] ?? null, FILTER_VALIDATE_INT);
        $userId = (int)$session->user_id;
        if (!$start || !$end || $userId <= 0 || $end < $start || $end > $now + 300
            || $start < strtotime('-45 days', $now)
            || $session->effective_bytes_up < 0 || $session->effective_bytes_down < 0) {
            return $result;
        }

        // Use server-local calendar dates, including on days with a clock change.
        // A connection ending exactly at midnight belongs to the preceding day.
        $first = strtotime('today', $start);
        $until = strtotime('tomorrow', max($start, $end - 1));
        $result['first_day'] = $first;
        $result['end_exclusive'] = $until;
        if (!$session->effective_bytes_up && !$session->effective_bytes_down) {
            $result['state'] = 'within';
            return $result;
        }

        // session_id is unique. Retransmissions replace a row. Do not apportion
        // bytes from a session straddling either boundary without evidence.
        $client = SrClientSession::where('user_id', $userId)
            ->where('started_at', '>=', $first)
            ->where('started_at', '<', $until)
            ->whereColumn('ended_at', '>=', 'started_at')
            ->where('ended_at', '<=', min($until, $now + 300))
            ->where('effective_bytes_up', '>=', 0)
            ->where('effective_bytes_down', '>=', 0)
            ->where(function ($q) {
                $q->where('effective_bytes_up', '>', 0)->orWhere('effective_bytes_down', '>', 0);
            })
            ->selectRaw('COUNT(*) AS n, SUM(effective_bytes_up) AS u, SUM(effective_bytes_down) AS d')
            ->first();
        $result['session_count'] = (int)$client->n;
        $result['client_bytes'] = (int)$client->u + (int)$client->d;
        if (!$result['session_count']) {
            return $result;
        }

        $days = [];
        for ($day = $first; $day < $until; $day = strtotime('tomorrow', $day)) {
            $days[] = $day;
        }
        $server = StatUser::where('user_id', $userId)
            ->where('record_type', 'd')
            ->whereIn('record_at', $days)
            ->where('u', '>=', 0)->where('d', '>=', 0)
            ->selectRaw('COUNT(DISTINCT record_at) AS n, SUM(u) AS u, SUM(d) AS d')
            ->first();
        $serverBytes = (int)$server->u + (int)$server->d;
        $result['server_bytes'] = $serverBytes;

        // Even incomplete statistics can already cover the client's usage.
        // Compare the excess ratio to avoid rounding (e.g. 100 * 1.15 < 115).
        if ($serverBytes > 0 && ($result['client_bytes'] - $serverBytes) / $serverBytes <= $threshold) {
            $result['state'] = 'within';
        } elseif ($now < $until + 3600) {
            $result['state'] = 'pending';
            $result['retry_at'] = $until + 3600;
        } elseif ($serverBytes <= 0 || (int)$server->n !== count($days)) {
            $result['state'] = 'insufficient';
        } else {
            $result['state'] = 'over';
        }
        return $result;
    }
}
