<?php

declare(strict_types=1);

namespace App\Services\DeviceTrust;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class SourceRiskSettings
{
    private const TABLE = 'v2_dt_source_settings';
    private const PARAMETERS = [
        'min_overlap_seconds' => [2, 60, 10],
        'repeat_window_seconds' => [60, 2592000, 604800],
        'hold_seconds' => [60, 2592000, 86400],
    ];

    public function current(): array
    {
        return $this->snapshot()['settings'];
    }

    public function snapshot(): array
    {
        $row = Schema::hasTable(self::TABLE) ? DB::table(self::TABLE)->where('id', 1)->first() : null;
        return $this->values($row);
    }

    public function save(array $input, int $expected): array
    {
        if (count($input) !== count(self::PARAMETERS) || array_diff_key(self::PARAMETERS, $input)) {
            throw new HttpException(422, '请提交完整的凭证共享参数');
        }
        foreach (self::PARAMETERS as $key => [$min, $max]) {
            if (!is_int($input[$key]) || $input[$key] < $min || $input[$key] > $max) {
                throw new HttpException(422, '凭证共享参数超出有效范围');
            }
        }
        if (!Schema::hasTable(self::TABLE)) {
            throw new HttpException(503, '请先安装凭证共享设置迁移');
        }
        return DB::transaction(function () use ($input, $expected) {
            DB::table(self::TABLE)->insertOrIgnore(['id' => 1]);
            $query = DB::table(self::TABLE)->where('id', 1);
            $snapshot = $this->values((clone $query)->lockForUpdate()->first());
            if ($snapshot['revision'] !== $expected) {
                throw new HttpException(409, '凭证共享设置已更新，请重新读取');
            }
            if ($input == $snapshot['settings']) {
                return $snapshot;
            }
            $revision = $expected + 1;
            $query->update(['revision' => $revision] + $input);
            return ['revision' => $revision, 'settings' => $input];
        }, 3);
    }

    private function values(?object $row): array
    {
        $settings = [];
        foreach (self::PARAMETERS as $key => [$min, $max, $default]) {
            $value = $row->$key ?? config('device_trust_sources.' . $key, $default);
            $settings[$key] = max($min, min($max, (int)$value));
        }
        return ['revision' => (int)($row->revision ?? 0), 'settings' => $settings];
    }
}
