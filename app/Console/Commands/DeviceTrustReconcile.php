<?php

namespace App\Console\Commands;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Output\OutputInterface;

final class DeviceTrustReconcile extends Command
{
    protected $signature = 'device-trust:reconcile
        {node : Configured pilot node ID}
        {from : Inclusive UTC time, YYYY-MM-DDTHH:MM:SSZ}
        {to : Exclusive UTC time, YYYY-MM-DDTHH:MM:SSZ}';

    protected $description = 'Read raw shadow bytes by account and installation for one pilot node';

    public function handle(): int
    {
        if (config('device_trust.enabled') !== true) {
            return $this->report(['error' => 'pilot_disabled'], 1);
        }
        $node = (string)$this->argument('node');
        $allowed = (array)config('device_trust.nodes', []);
        if (!ctype_digit($node) || (string)(int)$node !== $node || (int)$node < 1
            || !isset($allowed[$node]['token']) || !is_string($allowed[$node]['token']) || strlen($allowed[$node]['token']) < 32) {
            return $this->report(['error' => 'node_not_in_pilot'], 1);
        }

        $from = $this->utc((string)$this->argument('from'));
        $to = $this->utc((string)$this->argument('to'));
        if ($from === null || $to === null || $from >= $to) {
            return $this->report(['error' => 'invalid_utc_window'], 2);
        }

        $window = [
            'node_id' => (int)$node,
            'from_utc' => $this->argument('from'),
            'to_utc_exclusive' => $this->argument('to'),
        ];
        $rows = DB::table('v2_dt_usage_records')
            ->where('node_id', (int)$node)
            ->where('started_at', '<', $to)
            ->where('ended_at', '>', $from);
        $stats = 'COUNT(*) as samples, COALESCE(SUM(bytes_up),0) as bytes_up, COALESCE(SUM(bytes_down),0) as bytes_down';
        $totals = (clone $rows)->selectRaw("'total' as scope, '' as owner, $stats")
            ->selectRaw('COALESCE(SUM(CASE WHEN started_at < ? OR ended_at > ? THEN 1 ELSE 0 END),0) as partial', [$from, $to]);
        $accounts = (clone $rows)->selectRaw("'account' as scope, CAST(account_id AS CHAR) as owner, $stats, 0 as partial")
            ->groupBy('account_id');
        $installs = (clone $rows)->selectRaw("'install' as scope, install_id as owner, $stats, 0 as partial")
            ->groupBy('install_id');

        // One statement gives the three views the same database snapshot, even
        // when batches arrive during the export. Never estimate split bytes.
        $groups = $totals->unionAll($accounts)->unionAll($installs)->orderBy('scope')->orderBy('owner')->get();
        $partial = (int)$groups->firstWhere('scope', 'total')->partial;
        if ($partial > 0) {
            return $this->report(['error' => 'sample_crosses_window', 'partial_samples' => $partial] + $window, 1);
        }

        $out = $window + ['source' => 'shadow', 'accounts' => [], 'installs' => []];
        foreach ($groups as $row) {
            // Decimal strings keep byte sums lossless for JavaScript QA clients.
            $sum = ['samples' => (int)$row->samples, 'bytes_up' => (string)$row->bytes_up, 'bytes_down' => (string)$row->bytes_down];
            if ($row->scope === 'total') {
                $out['totals'] = $sum;
            } elseif ($row->scope === 'account') {
                $out['accounts'][] = ['account_id' => (int)$row->owner] + $sum;
            } else {
                $out['installs'][] = ['install_id' => $row->owner] + $sum;
            }
        }
        return $this->report($out, 0);
    }

    private function utc(string $value): ?int
    {
        $format = 'Y-m-d\TH:i:s\Z';
        $date = DateTimeImmutable::createFromFormat('!' . $format, $value, new DateTimeZone('UTC'));
        return $date && $date->format($format) === $value ? $date->getTimestamp() : null;
    }

    private function report(array $payload, int $status): int
    {
        $this->output->writeln(json_encode($payload, JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
        return $status;
    }
}
