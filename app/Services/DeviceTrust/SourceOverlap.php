<?php

declare(strict_types=1);

namespace App\Services\DeviceTrust;

final class SourceOverlap
{
    /** Input ordered by tag/start/end. Merge all overlapping reports for the same source across nodes. */
    public static function find(iterable $events, int $floor, int $minimum): ?array
    {
        $byTag = [];
        foreach ($events as $event) {
            $from = max($floor, (int)$event->started_at);
            $until = (int)$event->ended_at;
            $tag = $event->source_tag;
            if (!isset($byTag[$tag])) {
                $byTag[$tag] = ['region' => $event->region, 'ranges' => []];
            }
            if ($byTag[$tag]['region'] !== $event->region) {
                // Conflicting geography for one opaque source is unusable evidence.
                $byTag[$tag]['region'] = null;
                continue;
            }
            $ranges = &$byTag[$tag]['ranges'];
            $last = count($ranges) - 1;
            if ($last >= 0 && $ranges[$last][1] >= $from) {
                $ranges[$last][1] = max($ranges[$last][1], $until);
            } else {
                $ranges[] = [$from, $until];
            }
            unset($ranges);
        }

        $eligible = [];
        foreach ($byTag as $source) {
            if ($source['region'] === null) {
                continue;
            }
            foreach ($source['ranges'] as [$from, $until]) {
                if ($until - $from >= $minimum) {
                    $eligible[] = [$from, $until, $source['region']];
                }
            }
        }
        sort($eligible);
        $latestEnd = [];
        foreach ($eligible as [$from, $until, $region]) {
            // Ranges are ordered by start. The latest prior end in a different region
            // suffices, and belongs to a different tag because each tag has exactly one region.
            foreach ($latestEnd as $otherRegion => $otherEnd) {
                $overlap = min($otherEnd, $until) - $from;
                if ($otherRegion !== $region && $overlap >= $minimum) {
                    return ['started_at' => $from, 'overlap_seconds' => $overlap,
                        'region_a' => $otherRegion, 'region_b' => $region];
                }
            }
            $latestEnd[$region] = max($latestEnd[$region] ?? 0, $until);
        }
        return null;
    }
}
