<?php

declare(strict_types=1);

namespace App\Services\DeviceTrust;

use Illuminate\Database\Query\Expression;
use Illuminate\Support\Facades\DB;

/** Match opaque device IDs and encoded public keys byte-for-byte across legacy table collations. */
final class DeviceIdentitySql
{
    public static function column(string $column): Expression
    {
        $wrapped = DB::connection()->getQueryGrammar()->wrap($column);
        return DB::raw(self::operand($wrapped));
    }

    public static function parameter(): string
    {
        return self::operand('?');
    }

    private static function operand(string $sql): string
    {
        // Leave the lookup column bare for indexed joins. One binary operand makes
        // MySQL compare bytes even if its two text columns use different collations.
        return match (DB::connection()->getDriverName()) {
            'mysql' => "CAST($sql AS BINARY)",
            'sqlite' => "$sql COLLATE BINARY",
            default => $sql,
        };
    }
}
