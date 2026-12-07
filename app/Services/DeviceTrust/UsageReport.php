<?php

namespace App\Services\DeviceTrust;

use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use stdClass;

/**
 * Wire schema v1. The return value has a deterministic ordering so retry hashes
 * are independent of JSON whitespace, object key order and record order.
 */
final class UsageReport
{
    public static function decode(string $json): array
    {
        abort_if(strlen($json) > 262144, 413, 'batch_too_large');
        try {
            $data = json_decode($json, false, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            abort(422, 'invalid_json');
        }
        $batch = self::fields($data, ['schema_version', 'batch_id', 'records']);
        abort_unless($batch['schema_version'] === 1 && self::uuid($batch['batch_id']), 422, 'invalid_batch');
        $rows = $batch['records'];
        abort_unless(is_array($rows) && count($rows) >= 1 && count($rows) <= 128, 422, 'invalid_records');

        $normalized = [];
        foreach ($rows as $row) {
            $sample = self::sample($row);
            abort_if(isset($normalized[$sample['sample_id']]), 422, 'sample_repeated_in_batch');
            $normalized[$sample['sample_id']] = $sample;
        }
        ksort($normalized, SORT_STRING);
        $batch['records'] = array_values($normalized);
        return $batch;
    }

    private static function sample($row): array
    {
        $s = self::fields($row, ['sample_id', 'credential_id', 'generation', 'protocol',
            'started_at', 'ended_at', 'bytes_up', 'bytes_down', 'rule_version', 'observations']);
        abort_unless(self::uuid($s['sample_id']) && self::credentialId($s['credential_id'])
            && self::integer($s['generation'], 1, 2147483647) && $s['protocol'] === 'vless'
            && self::integer($s['rule_version'], 1, 2147483647), 422, 'invalid_sample_identity');
        $start = $s['started_at'];
        $end = $s['ended_at'];
        abort_unless(self::integer($start, 1, 253402300799) && self::integer($end, 1, 253402300799)
            && $start < $end && $end - $start <= 3600, 422, 'invalid_sample_window');
        $timezone = new DateTimeZone(config('app.timezone', 'UTC'));
        $startDay = (new DateTimeImmutable('@' . $start))->setTimezone($timezone)->format('Y-m-d');
        $endDay = (new DateTimeImmutable('@' . ($end - 1)))->setTimezone($timezone)->format('Y-m-d');
        abort_if($startDay !== $endDay, 422, 'split_at_local_midnight');

        // Allow raw transport bytes without qualifying activity (e.g. keepalives).
        $up = $s['bytes_up'];
        $down = $s['bytes_down'];
        abort_unless(self::integer($up, 0, 4503599627370495) && self::integer($down, 0, 4503599627370495)
            && $up + $down > 0, 422, 'invalid_raw_bytes');
        abort_unless(is_array($s['observations']) && count($s['observations']) <= 64, 422, 'invalid_observations');

        $services = [];
        foreach ($s['observations'] as $item) {
            $o = self::fields($item, ['service_id', 'bytes_up', 'bytes_down', 'active']);
            $service = $o['service_id'];
            abort_unless($service === null || (is_string($service) && preg_match('/^[0-9a-f]{64}$/D', $service)),
                422, 'service_id_must_be_an_opaque_digest');
            abort_if(isset($services[$service ?? '']), 422, 'duplicate_service');
            abort_unless(self::integer($o['bytes_up'], 0, $up) && self::integer($o['bytes_down'], 0, $down)
                && $o['bytes_up'] + $o['bytes_down'] > 0, 422, 'invalid_observed_bytes');
            $up -= $o['bytes_up'];
            $down -= $o['bytes_down'];

            // Keep evidence intervals as half-open Unix seconds. Another service, node
            // or protocol may overlap them; a later reader can compute their union.
            // A v2 node can confirm the first response on a small bidirectional stream
            // without enough evidence to award an active second or reading grace.
            abort_unless(is_array($o['active']) && ($s['rule_version'] >= 2 || count($o['active']) >= 1)
                && count($o['active']) <= 64,
                422, 'invalid_active_intervals');
            $last = $start;
            foreach ($o['active'] as $interval) {
                abort_unless(is_array($interval) && count($interval) === 2
                    && self::integer($interval[0], $last, $end) && self::integer($interval[1], $interval[0] + 1, $end),
                    422, 'invalid_active_interval');
                $last = $interval[1];
            }
            $services[$service ?? ''] = $o;
        }
        ksort($services, SORT_STRING);
        $s['observations'] = array_values($services);
        return $s;
    }

    private static function fields($value, array $keys): array
    {
        abort_unless($value instanceof stdClass, 422, 'object_required');
        $properties = get_object_vars($value);
        abort_unless(count($properties) === count($keys) && !array_diff($keys, array_keys($properties)),
            422, 'unrecognized_or_missing_fields');
        return array_replace(array_fill_keys($keys, null), $properties);
    }

    private static function credentialId($id): bool
    {
        return is_string($id) && preg_match('/^[1-9][0-9]{0,18}$/D', $id)
            && ((string)(int)$id === $id);
    }

    private static function integer($v, int $min, int $max): bool
    {
        return is_int($v) && $v >= $min && $v <= $max;
    }

    private static function uuid($v): bool
    {
        return is_string($v) && preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D', $v);
    }
}
