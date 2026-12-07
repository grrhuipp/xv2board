<?php

declare(strict_types=1);

namespace App\Services\DeviceTrust;

use JsonException;
use stdClass;

final class SourceActivityReport
{
    public const MAX_SPAN = 30;

    public static function decode(string $json): array
    {
        abort_if(strlen($json) > 65536, 413, 'source_batch_too_large');
        try {
            $payload = json_decode($json, false, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            abort(422, 'invalid_json');
        }
        $request = self::fields($payload, ['schema_version', 'records']);
        $records = $request['records'];
        abort_unless($request['schema_version'] === 1 && is_array($records)
            && count($records) > 0 && count($records) <= 64, 422, 'invalid_source_batch');

        $result = [];
        foreach ($records as $data) {
            $row = self::fields($data, ['sample_id', 'credential_id', 'generation', 'started_at',
                'ended_at', 'source_tag', 'region']);
            $id = $row['credential_id'];
            abort_unless(is_string($row['sample_id']) && preg_match(
                '/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $row['sample_id'])
                && is_string($id) && ctype_digit($id) && (string)(int)$id === $id && (int)$id > 0
                && is_int($row['generation']) && $row['generation'] > 0 && $row['generation'] <= 2147483647,
                422, 'invalid_source_identity');
            $start = $row['started_at'];
            $end = $row['ended_at'];
            abort_unless(is_int($start) && is_int($end) && $start > 0 && $end > $start
                && $end <= 253402300799 && $end - $start <= self::MAX_SPAN, 422, 'invalid_source_interval');
            abort_unless(is_string($row['source_tag']) && preg_match('/\A[0-9a-f]{64}\z/', $row['source_tag'])
                && ($row['region'] === null || (is_string($row['region'])
                && preg_match('/\A[A-Z]{2}-[A-Z0-9]{1,12}\z/', $row['region']))), 422, 'invalid_source_evidence');
            abort_if(isset($result[$row['sample_id']]), 422, 'source_sample_repeated_in_batch');
            $result[$row['sample_id']] = $row;
        }
        return array_values($result);
    }

    private static function fields($value, array $keys): array
    {
        abort_unless($value instanceof stdClass, 422, 'object_required');
        $data = get_object_vars($value);
        abort_unless(count($data) === count($keys) && !array_diff($keys, array_keys($data)),
            422, 'unrecognized_or_missing_fields');
        return array_replace(array_fill_keys($keys, null), $data);
    }
}
