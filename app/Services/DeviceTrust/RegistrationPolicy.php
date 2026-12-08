<?php

declare(strict_types=1);

namespace App\Services\DeviceTrust;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PDOException;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class RegistrationPolicy
{
    private const TABLE = 'v2_dt_registration_settings';
    private const MIGRATION = '2026_12_08_000002_create_device_registration_settings';
    private const DEFAULTS = ['mode' => 'off', 'max_accounts' => 3, 'window_minutes' => 1440];

    public static function current(): array
    {
        try {
            return self::snapshot()['settings'];
        } catch (HttpException $e) {
            throw new HttpException(503, 'registration_unavailable', $e);
        }
    }

    public static function snapshot(): array
    {
        if (config('device_trust.enabled') !== true) {
            return ['revision' => 0, 'settings' => self::DEFAULTS];
        }
        try {
            // The MySQL schema builder may use a replica even for hasTable(). Keep the
            // migration check and the settings row on the primary after an administrator saves.
            return DB::transaction(static function () {
                if (!Schema::hasTable(self::TABLE)) {
                    $migrations = config('database.migrations', 'migrations');
                    if (Schema::hasTable($migrations) && DB::table($migrations)->where('migration', self::MIGRATION)->exists()) {
                        throw new HttpException(503, '设备注册设置表缺失，请检查数据库迁移');
                    }
                    return self::values(null);
                }
                $row = DB::table(self::TABLE)->where('id', 1)
                    ->first(['revision', 'mode', 'max_accounts', 'window_minutes']);
                return self::values($row);
            });
        } catch (PDOException $e) {
            report($e);
            throw new HttpException(503, '暂时无法读取安装注册设置');
        }
    }

    public static function save(array $input, int $expected): array
    {
        $settings = self::validate($input, 422);
        return DB::transaction(function () use ($settings, $expected) {
            if (!Schema::hasTable(self::TABLE)) {
                throw new HttpException(503, '请先安装设备注册设置迁移');
            }
            $created = DB::table(self::TABLE)->insertOrIgnore(['id' => 1] + $settings);
            $query = DB::table(self::TABLE)->where('id', 1);
            $row = (clone $query)->lockForUpdate()->first();
            if (!$row || (int)$row->revision !== $expected) {
                throw new HttpException(409, '安装注册设置已更新，请重新读取');
            }
            // The first save makes the effective environment defaults persistent as well.
            $previous = self::values($created ? null : $row);
            if ($previous['settings'] === $settings) {
                return $previous;
            }
            $revision = $expected + 1;
            $query->update(['revision' => $revision] + $settings);
            return ['revision' => $revision, 'settings' => $settings];
        }, 3);
    }

    private static function values(?object $row): array
    {
        $values = [];
        foreach (self::DEFAULTS as $key => $default) {
            $value = $row ? ($row->$key ?? null) : config('device_trust.registration_' . $key, $default);
            // MySQL may return integers as strings. The JSON write API accepts integer fields only.
            if ($key !== 'mode' && is_string($value)) {
                $value = filter_var($value, FILTER_VALIDATE_INT);
            }
            $values[$key] = $value;
        }
        return ['revision' => (int)($row->revision ?? 0), 'settings' => self::validate($values, 503)];
    }

    private static function validate(array $input, int $status): array
    {
        if (count($input) !== count(self::DEFAULTS) || array_diff_key(self::DEFAULTS, $input) ||
            !in_array($input['mode'], ['off', 'compatible', 'required'], true) ||
            !is_int($input['max_accounts']) || $input['max_accounts'] < 1 || $input['max_accounts'] > 1000 ||
            !is_int($input['window_minutes']) || $input['window_minutes'] < 1 || $input['window_minutes'] > 129600) {
            throw new HttpException($status, '请选择有效的注册模式，在 1–1000 个账号和 1–129600 分钟范围内填写整数');
        }
        return ['mode' => $input['mode'], 'max_accounts' => $input['max_accounts'], 'window_minutes' => $input['window_minutes']];
    }
}
