<?php

declare(strict_types=1);

namespace App\Services\DeviceTrust;

use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class InstallRatingService
{
    private DeviceTrustPolicyService $policies;
    private LegacyEvidenceService $legacy;
    private InstallRestrictionService $restrictions;

    public function __construct(DeviceTrustPolicyService $policies, LegacyEvidenceService $legacy, InstallRestrictionService $restrictions)
    {
        $this->policies = $policies;
        $this->legacy = $legacy;
        $this->restrictions = $restrictions;
    }

    /** Read-only rating of one proved installation across all its accounts and nodes. */
    public function evaluate(string $installId, ?array $currentPolicy = null): array
    {
        return DB::transaction(function () use ($installId, $currentPolicy) {
            $current = $currentPolicy ?? $this->policies->current();
            return $this->evaluatePolicies($installId, ['current' => $current], true)['current'];
        });
    }

    public function preview(string $installId, array $settings, int $expectedRevision): array
    {
        return DB::transaction(function () use ($installId, $settings, $expectedRevision) {
            $policies = $this->policies->policiesForPreview($settings, $expectedRevision);
            return ['revision' => $expectedRevision] + $this->evaluatePolicies($installId, $policies, false);
        });
    }

    /** Compare drafts using the same clock, restrictions and historical rule weights as actual ratings. */
    private function evaluatePolicies(string $installId, array $policies, bool $warmDayCache): array
    {
        $now = CarbonImmutable::instance(now(config('app.timezone')));
        $lastAction = $this->restrictions->latest($installId);
        $manualHold = $lastAction && $lastAction['restricted'] && ($lastAction['until'] === null || $lastAction['until'] > $now->timestamp);
        $sourceHold = app(DeviceSourceRiskService::class)->activeHold($installId);
        $legacyRestriction = null;
        $windows = [];
        $ratings = [];
        foreach ($policies as $label => $current) {
            $first = $now->subDays($current['window_days'] - 1)->startOfDay();
            $metrics = ['days' => 0, 'services' => 0, 'bytes' => 0, 'active_seconds' => 0];
            $hasEffectiveUsage = false;
            $days = $history = [];
            if ($current['enabled']) {
                $legacyRestriction ??= $this->manuallyRestricted($installId, $now->timestamp);
                if (!isset($windows[$first->timestamp])) {
                    $measurement = $this->measure($installId, $first, $now, $warmDayCache);
                    $measurement[] = $this->legacy->creditedDays($installId, $first->timestamp, $now->timestamp);
                    $windows[$first->timestamp] = $measurement;
                }
                [$metrics, $hasEffectiveUsage, $days, $history] = $windows[$first->timestamp];
            }
            $restricted = $manualHold || ($current['enabled'] && $legacyRestriction);

            $tier = 'L0';
            $levels = [];
            $legacyDays = [];
            foreach (['L1', 'L2', 'L3'] as $name) {
                $rule = $current['tiers'][$name];
                $thresholds = array_intersect_key($rule, $metrics);
                $legacyDays[$name] = count(array_diff_key($history[$name] ?? [], $days));
                $observed = $metrics;
                $observed['days'] += $legacyDays[$name];
                $missing = [];
                foreach ($thresholds as $key => $threshold) {
                    if ($observed[$key] < $threshold) {
                        $missing[$key] = $threshold - $observed[$key];
                    }
                }
                $reasons = [];
                if (!$current['enabled']) {
                    $reasons[] = 'rating_disabled';
                }
                if (!$rule['enabled']) {
                    $reasons[] = 'level_disabled';
                }
                // A proved, frozen use day is evidence only up to that device's historical tier.
                if (!$hasEffectiveUsage && empty($history[$name])) {
                    $reasons[] = 'no_effective_usage';
                }
                if ($restricted) {
                    $reasons[] = 'manual_device_restriction';
                }
                if ($sourceHold !== null) {
                    $reasons[] = 'repeated_credential_sharing';
                }
                if ($missing) {
                    $reasons[] = 'thresholds_not_met';
                }
                if (!$reasons) {
                    $tier = $name;
                }
                $levels[$name] = ['enabled' => $rule['enabled'], 'eligible' => !$reasons,
                    'credited_days' => $observed['days'], 'thresholds' => $thresholds,
                    'shortfall' => $missing, 'reasons' => $reasons];
            }
            $ratings[$label] = ['tier' => $tier, 'enabled' => $current['enabled'], 'install_id' => $installId,
                'manual_restriction' => $manualHold ? $lastAction : null, 'restriction_revision' => $lastAction['revision'] ?? 0,
                'source_restriction' => $sourceHold,
                'metrics' => $metrics, 'legacy_days' => $legacyDays, 'levels' => $levels, 'revision' => $current['revision'],
                'rule_version' => $current['rule_version'], 'window_days' => $current['window_days'],
                'window_from' => $first->timestamp, 'evaluated_at' => $now->timestamp];
        }
        return $ratings;
    }

    /** Only an exact proven seat can carry an old operator restriction into this installation. */
    private function manuallyRestricted(string $installId, int $now): bool
    {
        if (!Schema::hasColumn('v2_sr_device_profiles', 'trust_level')) {
            return false;
        }
        $profiles = DB::table('v2_dt_credentials as c')
            ->join('v2_sr_device_profiles as sr', function ($join) {
                $join->on('sr.user_id', '=', 'c.user_id')->on('sr.device_id', '=', DeviceIdentitySql::column('c.binding_device_id'));
            })->where('c.install_id', $installId);
        if (Schema::hasColumn('v2_sr_device_profiles', 'manual_ban_until')) {
            // Automatic probe penalties and expired operator restrictions do not carry over.
            $profiles->where('sr.manual_ban_until', '>', $now);
        } else {
            // Older schemas cannot distinguish an unresolved blacklist from an operator hold.
            $profiles->where('sr.trust_level', 'blacklisted');
        }
        $withAnchors = Schema::hasTable('v2_dt_legacy_anchors');
        return $profiles->where(function ($query) use ($withAnchors) {
            $query->whereColumn('c.binding_device_id', '=', DeviceIdentitySql::column('c.install_id'));
            if ($withAnchors) {
                $query->orWhereExists(function ($anchor) {
                    $anchor->selectRaw('1')->from('v2_dt_legacy_anchors as a')
                        ->whereColumn('a.user_id', 'sr.user_id')->whereColumn('a.device_id', '=', DeviceIdentitySql::column('sr.device_id'))
                        ->whereColumn('a.profile_row', 'sr.id')->whereColumn('a.public_key', '=', DeviceIdentitySql::column('sr.public_key'));
                });
            }
        })->exists();
    }

    private function measure(string $installId, CarbonImmutable $first, CarbonImmutable $now, bool $warmDayCache): array
    {
        $versions = [];
        $services = [];
        $days = [];
        $bytes = $fraction = $timeUnits = 0;
        $hasEffectiveUsage = false;
        $cache = new ClosedDayEvidenceCache($installId);
        $today = $now->startOfDay();
        $closed = [];
        for ($day = $first; $day->lt($today); $day = $day->addDay()->startOfDay()) {
            $closed[] = $day;
        }
        // Keep cached payloads and SQL bind counts bounded even for a 366-day window.
        $chunks = array_chunk($closed, 24);
        $chunks[] = [$today];
        foreach ($chunks as $chunk) {
            $plans = $chunk[0]->eq($today) ? [] : $cache->read($installId, $chunk);
            foreach ($chunk as $day) {
                $plan = $plans[$day->timestamp] ?? null;
                if ($plan && !$plan['samples']) {
                    continue;
                }
                $evidence = $plan['evidence'] ?? null;
                if ($evidence === null) {
                    $end = min($day->addDay()->startOfDay()->timestamp, $now->timestamp);
                    $evidence = $this->measureDay($installId, $day->timestamp, $end, $versions);
                    if ($plan && $warmDayCache) {
                        $cache->storeAfterCommit($plan, $evidence);
                    }
                }
                if ($evidence['used']) {
                    $days[$day->toDateString()] = true;
                }
                $hasEffectiveUsage = $hasEffectiveUsage || $evidence['effective'];
                foreach ($evidence['services'] as $id) {
                    $services[$id] = true;
                }
                $fraction += $evidence['fraction'];
                $bytes += min(PHP_INT_MAX - $bytes, $evidence['bytes']);
                $bytes += min(PHP_INT_MAX - $bytes, intdiv($fraction, 100));
                $fraction %= 100;
                $timeUnits += $evidence['time_units'];
            }
        }
        return [['days' => count($days), 'services' => count($services), 'bytes' => $bytes,
            'active_seconds' => intdiv($timeUnits, 100)], $hasEffectiveUsage, $days];
    }

    private function measureDay(string $installId, int $startOfDay, int $end, array &$versions): array
    {
        $services = $events = [];
        $bytes = $fraction = $samples = $maxId = 0;
        $used = $effective = false;
        foreach ($this->samples($installId, $startOfDay, $end) as $sample) {
            ++$samples;
            $maxId = max($maxId, (int)$sample->id);
            $version = (int)$sample->rule_version;
            if (!array_key_exists($version, $versions)) {
                $versions[$version] = $this->policies->version($version);
            }
            $policy = $versions[$version];
            $start = (int)$sample->started_at;
            if (!$policy || !$policy['scorable'] || $start < $policy['effective_from']
                || ($policy['effective_until'] !== null && $sample->ended_at > $policy['effective_until'])) {
                continue;
            }
            $observations = json_decode($sample->observations, true, 16, JSON_THROW_ON_ERROR);
            if (!$observations) {
                continue;
            }

            $used = true;
            // Each version covers a disjoint time range. Do not extend a reading grace
            // beyond that range, this site's local midnight or the evaluation time.
            $limit = min($end, $policy['effective_until'] ?? PHP_INT_MAX);
            foreach ($observations as $item) {
                $service = $item['service_id'];
                $weight = $service === null ? 100 : ($policy['weight_percent_by_service'][$service] ?? 100);
                if ($weight === 0) {
                    continue;
                }

                $effective = true;
                if ($service !== null) {
                    $services[$service] = true;
                }
                // Carry fractional bytes across samples so chunking cannot change a rating.
                $weighted = ($item['bytes_up'] + $item['bytes_down']) * $weight + $fraction;
                $fraction = $weighted % 100;
                $increment = intdiv($weighted, 100);
                $bytes += min(PHP_INT_MAX - $bytes, $increment);

                foreach ($item['active'] as [$from, $until]) {
                    $until = min($until + $policy['reading_grace_seconds'], $limit);
                    $events[$version][$from][$weight] = ($events[$version][$from][$weight] ?? 0) + 1;
                    $events[$version][$until][$weight] = ($events[$version][$until][$weight] ?? 0) - 1;
                }
            }
        }
        return ['used' => $used, 'effective' => $effective, 'services' => array_keys($services),
            'bytes' => $bytes, 'fraction' => $fraction, 'time_units' => $this->dailyTime($events, $versions),
            'samples' => $samples, 'max_id' => $maxId];
    }

    /** Weighted union in hundredths of a second. Concurrent services count at the highest active weight. */
    private function dailyTime(array $events, array $versions): int
    {
        $credited = 0;
        foreach ($events as $version => $timeline) {
            ksort($timeline, SORT_NUMERIC);
            $open = [];
            $previous = $highest = $units = 0;
            foreach ($timeline as $timestamp => $changes) {
                $units += ($timestamp - $previous) * $highest;
                foreach ($changes as $weight => $change) {
                    $open[$weight] = ($open[$weight] ?? 0) + $change;
                    if ($open[$weight] === 0) {
                        unset($open[$weight]);
                    }
                }
                $highest = $open ? max(array_keys($open)) : 0;
                $previous = $timestamp;
            }
            // A new same-day policy shares the already consumed daily allowance.
            $cap = $versions[$version]['daily_active_cap_seconds'];
            $credited += $cap > 0 ? min($units, max(0, $cap * 100 - $credited)) : $units;
        }
        return $credited;
    }

    /** Read in event-time order, keeping at most one day of interval endpoints in memory. */
    private function samples(string $installId, int $first, int $now): Generator
    {
        $lastStart = $first;
        $lastId = 0;
        do {
            $rows = DB::table('v2_dt_usage_records')->where('install_id', $installId)
                ->whereBetween('started_at', [$lastStart, $now - 1])->where('ended_at', '<=', $now)
                ->where(function ($query) use ($lastStart, $lastId) {
                    $query->where('started_at', '>', $lastStart)->orWhere('id', '>', $lastId);
                })
                ->orderBy('started_at')->orderBy('id')->limit(256)
                ->get(['id', 'started_at', 'ended_at', 'observations', 'rule_version']);
            foreach ($rows as $row) {
                $lastStart = (int)$row->started_at;
                $lastId = (int)$row->id;
                yield $row;
            }
        } while ($rows->count() === 256);
    }
}
