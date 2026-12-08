<?php

declare(strict_types=1);

namespace App\Services\DeviceTrust;

use Illuminate\Support\Facades\DB;

final class AccountAdmission
{
    public const DEVICE_REQUIRED = 'device_required';
    public const NOT_ENROLLED = 'not_enrolled';
    public const WITHDRAWN = 'withdrawn';

    public static function isAllowlisted(int $userId): bool
    {
        return in_array($userId, array_map('intval', config('device_trust.test_user_ids', [])), true);
    }

    public static function state(int $userId): string
    {
        if (self::isAllowlisted($userId)) {
            return self::DEVICE_REQUIRED;
        }
        // A lagging replica could miss a pending or retired credential and reopen the legacy path.
        $previouslyIssued = DB::table('v2_dt_credentials')->useWritePdo()->where('user_id', $userId)->exists();
        return $previouslyIssued ? self::WITHDRAWN : self::NOT_ENROLLED;
    }
}
