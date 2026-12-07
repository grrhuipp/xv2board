<?php

declare(strict_types=1);

namespace App\Services\DeviceTrust;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class DeviceCredentialRotation
{
    /** Atomically retires one generation. Its original usage up to the cutoff can still arrive late. */
    public function rotate(int $credentialId, int $expectedGeneration): int
    {
        return DB::transaction(function () use ($credentialId, $expectedGeneration) {
            $credentials = DB::table('v2_dt_credentials')->where('id', $credentialId);
            $row = (clone $credentials)->lockForUpdate()->first(['generation', 'revoked_at']);
            abort_if(!$row || $row->revoked_at !== null, 403, 'credential_revoked');
            abort_if((int)$row->generation !== $expectedGeneration || $expectedGeneration >= 2147483647,
                409, 'credential_generation_changed');

            $now = now()->timestamp;
            DB::table('v2_dt_node_grants')->where('credential_id', $credentialId)
                ->where('generation', $expectedGeneration)->where('lease_until', '>', $now)
                ->update(['lease_until' => $now]);
            $credentials->update(['generation' => $expectedGeneration + 1,
                'protocol_secret' => Crypt::encryptString((string)Str::uuid()), 'updated_at' => $now]);
            return $expectedGeneration + 1;
        }, 3);
    }
}
