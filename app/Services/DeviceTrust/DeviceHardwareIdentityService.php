<?php

declare(strict_types=1);

namespace App\Services\DeviceTrust;

use App\Models\User;
use App\Models\UserDevice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class DeviceHardwareIdentityService
{
    /**
     * Client-reported identifiers carry no attestor signature. Each has its own switch and DVE
     * namespace, so it can never select an attested identity or another platform's identity.
     */
    private const CLIENT_REPORTED = [
        'android_ssaid_v1' => ['switch' => 'android_ssaid_recovery', 'domain' => 'XV2B-DVE-ANDROID-SSAID-V1', 'capped' => false],
        'windows_hwid_v1' => ['switch' => 'windows_hwid_recovery', 'domain' => 'XV2B-DVE-WINDOWS-HWID-V1', 'capped' => true],
    ];
    private const DEVICES = 'v2_dt_hw_devices';
    private const TAKEOVERS = 'v2_dt_hw_takeovers';
    private const CONFLICTS = 'v2_dt_hw_conflicts';
    private const KEYS = 'v2_dt_hw_keys';
    private const SEATS = 'v2_dt_hw_seats';
    private const CHALLENGES = 'v2_dt_hw_challenges';
    private const SCOPE = 'v2_dt_hw_scope';

    public function challenge(int $account, array $input): array
    {
        $this->enabled($account);
        $this->fields($input, ['public_key', 'provider']);
        [$site, $secret] = $this->settings($input['provider']);
        $install = hash('sha256', $this->decode($input['public_key'], 32));
        return DB::transaction(function () use ($account, $site, $secret, $input, $install) {
            $this->lockAccount($account);
            $this->checkScope($site, $secret);
            $now = now()->timestamp;
            $challenges = DB::table(self::CHALLENGES)->where('user_id', $account);
            (clone $challenges)->where('expires_at', '<=', $now)->delete();
            if ($challenges->count() >= 32) {
                throw new HttpException(429, 'too_many_challenges');
            }
            $nonce = bin2hex(random_bytes(32));
            $expiry = $now + 120;
            $challenges->insert(['nonce' => $nonce, 'user_id' => $account, 'install_id' => $install,
                'provider' => $input['provider'], 'expires_at' => $expiry]);
            return ['challenge_id' => $nonce, 'install_id' => $install, 'provider' => $input['provider'],
                'message' => $this->message($site, $input['provider'], $account, $install, $nonce, $expiry), 'expires_at' => $expiry];
        }, 3);
    }

    public function bind(int $account, array $input): array
    {
        $this->enabled($account);
        [$site, $secret, $attestor, $client] = $this->settings($input['provider'] ?? null);
        $required = ['public_key', 'provider', 'challenge_id', 'subject', 'signature'];
        if ($attestor !== null) {
            $required[] = 'attestor_signature';
        }
        $this->fields($input, $required);
        $key = $this->decode($input['public_key'], 32);
        $install = hash('sha256', $key);
        foreach (['challenge_id', 'subject'] as $name) {
            if (!is_string($input[$name]) || !preg_match('/^[0-9a-f]{64}$/D', $input[$name])) {
                throw new HttpException(422, 'invalid_hardware_proof');
            }
        }
        $attestation = $attestor === null ? null : $this->decode($input['attestor_signature'], 64);
        $signature = $this->decode($input['signature'], 64);
        $conflict = null;
        try {
            return $this->bindLocked($account, $site, $secret, $attestor, $client, $install, $key, $input, $attestation, $signature, $conflict);
        } catch (HttpException $e) {
            // The refused takeover rolled back. Only the admin-visible conflict mark is kept.
            if ($conflict !== null) {
                self::markConflict($conflict);
            }
            throw $e;
        }
    }

    private function bindLocked(int $account, string $site, string $secret, ?string $attestor, ?array $client, string $install,
        string $key, array $input, ?string $attestation, string $signature, ?string &$conflict): array
    {
        return DB::transaction(function () use ($account, $site, $secret, $attestor, $client, $install, $key, $input, $attestation, $signature, &$conflict) {
            $this->lockAccount($account);
            $this->checkScope($site, $secret, true);
            $requests = DB::table(self::CHALLENGES)->where('nonce', $input['challenge_id'])->where('user_id', $account)
                ->where('provider', $input['provider'])->where('install_id', $install)->where('expires_at', '>', now()->timestamp);
            $request = $requests->lockForUpdate()->first();
            if (!$request) {
                throw new HttpException(409, 'challenge_unavailable');
            }
            $signed = $this->message($site, $request->provider, $account, $install, $request->nonce, (int)$request->expires_at)
                . "\n" . $input['subject'];
            if (!sodium_crypto_sign_verify_detached($signature, $signed, $key)
                || ($attestor !== null && !sodium_crypto_sign_verify_detached($attestation, $signed, $attestor))) {
                throw new HttpException(403, 'invalid_hardware_proof');
            }
            // A client-reported identifier must never select an attested identity or another platform's identity.
            $domain = $client !== null ? $client['domain'] : 'XV2B-DVE-ID-V1';
            $device = 'DVE_' . hash_hmac('sha256', implode("\n", [$domain, $site, $request->provider, $input['subject']]), $secret);
            $holder = self::lockKey($install, true);
            if ($holder->device_id !== null && $holder->device_id !== $device) {
                throw new HttpException(409, 'install_already_associated');
            }
            $created = DB::table(self::DEVICES)->insertOrIgnore(['device_id' => $device, 'owner_install_id' => $install,
                'current_install_id' => $install, 'last_challenge' => $request->seq]);
            $devices = DB::table(self::DEVICES)->where('device_id', $device);
            $row = $devices->lockForUpdate()->first();
            if (!$row) {
                throw new HttpException(409, 'install_already_associated');
            }
            $owner = $row->owner_install_id;
            $replacing = $row->current_install_id !== $install;
            if ($replacing && ($holder->device_id !== null || $request->seq <= $row->last_challenge)) {
                throw new HttpException(409, 'hardware_holder_superseded');
            }
            if ($replacing) {
                $this->assertUnusedInstall($install);
            }
            $this->authorizeSeat($account, $owner, $install, $row->current_install_id, $client !== null ? $device : null);
            if ($replacing && $client !== null && $client['capped']) {
                // The DVE row lock above serializes this count against concurrent takeovers.
                $taken = DB::table(self::TAKEOVERS)->where('device_id', $device)
                    ->where('taken_at', '>', now()->timestamp - self::takeoverWindow());
                if ((clone $taken)->distinct()->count('install_id') >= self::takeoverLimit()) {
                    $conflict = $device;
                    throw new HttpException(409, 'hardware_identity_conflict');
                }
                DB::table(self::TAKEOVERS)->insert(['device_id' => $device, 'install_id' => $install, 'taken_at' => now()->timestamp]);
            }
            // A cutover consumes the authority of all tickets already issued for this identity.
            // A genuinely later recovery must obtain a fresh challenge after this transition.
            if ($created || $replacing) {
                $issuedThrough = max((int)$request->seq, (int)DB::table(self::CHALLENGES)->max('seq'));
                $devices->update(['current_install_id' => $install, 'last_challenge' => $issuedThrough]);
            }
            if ($replacing) {
                $credentials = DB::table('v2_dt_credentials')->where('install_id', $owner)->whereNull('revoked_at')
                    ->orderBy('id')->lockForUpdate()->get(['id','generation']);
                foreach ($credentials as $credential) {
                    app(DeviceCredentialRotation::class)->rotate((int)$credential->id, (int)$credential->generation);
                }
            }
            if ($holder->device_id === null) {
                DB::table(self::KEYS)->where('install_id', $install)->update(['device_id' => $device]);
            }
            if ($requests->delete() !== 1) {
                throw new HttpException(409, 'challenge_unavailable');
            }
            return ['device_id' => $device, 'install_id' => $install, 'state' => $created ? 'registered' : ($replacing ? 'recovered' : 'current')];
        }, 3);
    }

    /** Current and retired key membership can be inspected by authorized admin callers. */
    public static function identityForInstall(string $install): ?array
    {
        if (!preg_match('/^[0-9a-f]{64}$/D', $install) || !Schema::hasTable(self::KEYS)) {
            return null;
        }
        $row = DB::table(self::KEYS . ' as k')->join(self::DEVICES . ' as d', 'd.device_id', '=', 'k.device_id')
            ->where('k.install_id', $install)->first(['d.device_id','d.owner_install_id','d.current_install_id']);
        return $row ? self::withConflict((array)$row) : null;
    }

    /** Takeovers in the current window and any recorded refusal, for admin inspection only. */
    private static function withConflict(array $identity): array
    {
        $conflict = null;
        $takeovers = 0;
        if (Schema::hasTable(self::CONFLICTS) && Schema::hasTable(self::TAKEOVERS)) {
            $row = DB::table(self::CONFLICTS)->where('device_id', $identity['device_id'])->first();
            $conflict = $row ? ['refusal_count' => (int)$row->refusal_count, 'first_refused_at' => (int)$row->first_refused_at,
                'last_refused_at' => (int)$row->last_refused_at] : null;
            $takeovers = DB::table(self::TAKEOVERS)->where('device_id', $identity['device_id'])
                ->where('taken_at', '>', now()->timestamp - self::takeoverWindow())->distinct()->count('install_id');
        }
        return $identity + ['hardware_conflict' => $conflict !== null, 'hardware_conflict_detail' => $conflict,
            'hardware_takeovers' => $takeovers];
    }

    public static function identityForDevice(string $deviceId): ?array
    {
        if (!preg_match('/^DVE_[0-9a-f]{64}$/D', $deviceId) || !Schema::hasTable(self::DEVICES)) {
            return null;
        }
        $row = DB::table(self::DEVICES)->where('device_id', $deviceId)->first(['device_id','owner_install_id','current_install_id']);
        return $row ? self::withConflict((array)$row) : null;
    }

    private static function markConflict(string $device): void
    {
        DB::transaction(function () use ($device) {
            $now = now()->timestamp;
            DB::table(self::CONFLICTS)->insertOrIgnore(['device_id' => $device, 'first_refused_at' => $now,
                'last_refused_at' => $now, 'refusal_count' => 0]);
            DB::table(self::CONFLICTS)->where('device_id', $device)->lockForUpdate()->first();
            DB::table(self::CONFLICTS)->where('device_id', $device)
                ->update(['last_refused_at' => $now, 'refusal_count' => DB::raw('refusal_count + 1')]);
        }, 3);
    }

    /** Called under the account lock by normal pilot challenge/config. The public challenge still signs the presented key. */
    public static function lockedOwner(string $install): ?string
    {
        if (!Schema::hasTable(self::KEYS)) {
            return null;
        }
        $key = self::lockKey($install, config('device_trust_hardware.enabled') === true);
        if (!$key || $key->device_id === null) {
            return null;
        }
        $identity = DB::table(self::DEVICES)->where('device_id', $key->device_id)->lockForUpdate()->first();
        if (!$identity || $identity->current_install_id !== $install) {
            throw new HttpException(403, 'hardware_holder_superseded');
        }
        return $identity->owner_install_id;
    }

    private static function lockKey(string $install, bool $reserve): ?object
    {
        if ($reserve) {
            DB::table(self::KEYS)->insertOrIgnore(['install_id' => $install]);
        }
        return DB::table(self::KEYS)->where('install_id', $install)->lockForUpdate()->first();
    }

    private function authorizeSeat(int $userId, string $owner, string $install, string $previous, ?string $reportedDevice): void
    {
        $credential = DB::table('v2_dt_credentials')->where('user_id', $userId)->where('install_id', $owner)->lockForUpdate()->first();
        if ($credential && $credential->revoked_at !== null) {
            throw new HttpException(403, 'credential_revoked');
        }
        if ($credential && LegacyMigrationService::validId($credential->binding_device_id)) {
            app(LegacyMigrationService::class)->lockAnchor($userId, $credential->binding_device_id);
        }
        $seats = DB::table('v2_user_devices')->where('user_id', $userId);
        if (!$credential && $reportedDevice !== null) {
            // A reinstall can coincide with the first login to another account. Check all
            // earlier installation keys here, including seats explicitly disabled by that account.
            $priorInstalls = DB::table(self::KEYS)->where('device_id', $reportedDevice)->select(DeviceIdentitySql::column('install_id'));
            $seats->where(function ($q) use ($install, $priorInstalls) {
                $q->whereRaw('device_id = ' . DeviceIdentitySql::parameter(), [$install])->orWhereIn('device_id', $priorInstalls);
            });
            $rows = $seats->lockForUpdate()->get(['id','device_id','status']);
        } else {
            $ids = $credential ? [$credential->binding_device_id] : [$owner, $previous, $install];
            $rows = $seats->whereIn('device_id', $ids)->lockForUpdate()->get(['id','device_id','status'])
                ->filter(static fn($s) => in_array($s->device_id, $ids, true));
        }
        if ($rows->isEmpty() && !$credential && ($install === $previous || $reportedDevice !== null)
            && !DB::table(self::SEATS)->where('user_id', $userId)->where('owner_install_id', $owner)->exists()) {
            $limit = (int)User::whereKey($userId)->value('device_limit');
            if ($limit <= 0 || UserDevice::getActiveDeviceCount($userId) < $limit) {
                throw new HttpException(409, 'hardware_new_seat_required');
            }
        }
        if ($rows->count() !== 1 || (int)$rows->first()->status !== 1) {
            throw new HttpException(403, 'hardware_seat_unavailable');
        }
        $seat = $rows->first();
        if ($seat->device_id !== $install && DB::table('v2_user_devices')->where('user_id', $userId)
            ->where('device_id', $install)->where('status', 1)->exists()) {
            throw new HttpException(409, 'hardware_duplicate_seat');
        }
        self::pinSeat($userId, $owner, (int)$seat->id);
    }

    /** Existing bindings are pinned to the original row and cannot revive after removal/recreation. */
    public static function pinSeat(int $userId, string $owner, int $rowId): void
    {
        $key = ['user_id' => $userId, 'owner_install_id' => $owner];
        DB::table(self::SEATS)->insertOrIgnore($key + ['binding_row' => $rowId]);
        $slot = DB::table(self::SEATS)->where($key)->lockForUpdate()->first();
        if (!$slot || $slot->revoked || (int)$slot->binding_row !== $rowId) {
            throw new HttpException(403, 'hardware_seat_unavailable');
        }
    }

    /** Select an existing verified seat when the user rejoins the same hardware with a new signing key. */
    public static function seatId(int $userId, string $owner, string $presented): string
    {
        $pinned = DB::table(self::SEATS)->where('user_id', $userId)->where('owner_install_id', $owner)->lockForUpdate()->first();
        if ($pinned) {
            $seat = DB::table('v2_user_devices')->where('user_id', $userId)->where('id', $pinned->binding_row)
                ->where('status', 1)->lockForUpdate()->first();
            if ($pinned->revoked || !$seat) {
                throw new HttpException(403, 'hardware_seat_unavailable');
            }
            return $seat->device_id;
        }
        return $presented;
    }

    public static function revokeMatching(Builder $devices): void
    {
        if (!Schema::hasTable(self::SEATS)) {
            return;
        }
        DB::table(self::SEATS)->whereIn('binding_row', (clone $devices)->select('id')->toBase())->update(['revoked' => true]);
        // The same physical installation may have pre-enrolment credentials under other accounts.
        // Releasing one of those seats must remain effective across subsequent ordinary re-registration.
        foreach ((clone $devices)->get(['user_id', 'device_id']) as $seat) {
            DB::table('v2_dt_credentials')->where('user_id', $seat->user_id)->where('binding_device_id', $seat->device_id)
                ->whereIn('install_id', DB::table(self::DEVICES)->select('owner_install_id'))
                ->whereNull('revoked_at')->update(['revoked_at' => now()->timestamp, 'updated_at' => now()->timestamp]);
        }
    }

    private function assertUnusedInstall(string $install): void
    {
        foreach (['v2_dt_credentials','v2_dt_usage_records','v2_dt_restriction_events'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->where('install_id', $install)->exists()) {
                throw new HttpException(409, 'install_has_separate_history');
            }
        }
    }

    private function enabled(int $account): void
    {
        if (!config('device_trust.enabled') || !config('device_trust_hardware.enabled')
            || !in_array($account, (array)config('device_trust.test_user_ids'), true)) {
            throw new HttpException(404, 'feature_unavailable');
        }
        foreach ([self::SCOPE,self::DEVICES,self::KEYS,self::CHALLENGES,self::SEATS] as $table) {
            if (!Schema::hasTable($table)) {
                throw new HttpException(503, 'hardware_schema_unavailable');
            }
        }
    }

    private function settings($provider): array
    {
        $site = config('device_trust_hardware.site_id');
        $providers = (array)config('device_trust_hardware.providers');
        if (!is_string($provider) || !preg_match('/^[a-z0-9][a-z0-9._-]{0,63}$/D', $provider)) {
            throw new HttpException(422, 'hardware_provider_unavailable');
        }
        // An explicitly configured attestor retains its signing requirement even if its
        // name happens to match a client-reported provider.
        $client = self::CLIENT_REPORTED[$provider] ?? null;
        if ($client !== null && (array_key_exists($provider, $providers)
            || config('device_trust_hardware.' . $client['switch']) !== true)) {
            $client = null;
        }
        if ($client === null && !is_string($providers[$provider] ?? null)) {
            throw new HttpException(422, 'hardware_provider_unavailable');
        }
        if (!is_string($site) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/D', $site)) {
            throw new HttpException(503, 'hardware_configuration_unavailable');
        }
        $secret = $this->decode(config('device_trust_hardware.id_key'), 32, 503);
        $attestor = $client !== null ? null : $this->decode($providers[$provider], 32, 503);
        if ($client !== null && $client['capped']) {
            if (self::takeoverLimit() < 1 || self::takeoverWindow() < 1) {
                throw new HttpException(503, 'hardware_configuration_unavailable');
            }
            if (!Schema::hasTable(self::TAKEOVERS) || !Schema::hasTable(self::CONFLICTS)) {
                throw new HttpException(503, 'hardware_schema_unavailable');
            }
        }
        return [$site, $secret, $attestor, $client];
    }

    private static function takeoverLimit(): int
    {
        return (int)config('device_trust_hardware.windows_hwid_max_takeovers');
    }

    private static function takeoverWindow(): int
    {
        return (int)config('device_trust_hardware.windows_hwid_takeover_window_days') * 86400;
    }

    private function checkScope(string $site, string $key, bool $binding = false): void
    {
        $check = hash_hmac('sha256', "XV2B-DVE-SCOPE-V1\n" . $site, $key);
        // A bind must see all already-issued tickets before it fences competing recoveries.
        // Ordinary challenges share this lock. Ordinary config and node usage never need it.
        $scope = DB::table(self::SCOPE)->where('id', 1)->lock($binding);
        $stored = (clone $scope)->value('key_check');
        if ($stored === null) {
            DB::table(self::SCOPE)->insertOrIgnore(['id' => 1, 'key_check' => $check]);
            $stored = $scope->value('key_check');
        }
        if (!hash_equals($check, (string)$stored)) {
            throw new HttpException(503, 'hardware_identity_scope_changed');
        }
    }

    private function lockAccount(int $account): void
    {
        $active = User::whereKey($account)->where('banned', 0)->whereRaw('u + d < transfer_enable')
            ->where(function ($q) { $q->whereNull('expired_at')->orWhere('expired_at', '>', now()->timestamp); })
            ->lockForUpdate()->first(['id']);
        if (!$active) {
            throw new HttpException(403, 'subscription_unavailable');
        }
    }

    private function message(string $site, string $provider, int $account, string $install, string $nonce, int $expiry): string
    {
        return implode("\n", ['XV2B-DVE-BIND-V1', $site, $provider, (string)$account, $install, $nonce, (string)$expiry]);
    }

    private function fields(array $input, array $required): void
    {
        if (count($input) !== count($required) || array_diff($required, array_keys($input))) {
            throw new HttpException(422, 'invalid_hardware_fields');
        }
    }

    private function decode($encoded, int $size, int $status = 422): string
    {
        $raw = is_string($encoded) && strlen($encoded) === 4 * (int)ceil($size / 3) ? base64_decode($encoded, true) : false;
        if ($raw === false || strlen($raw) !== $size || base64_encode($raw) !== $encoded) {
            throw new HttpException($status, $status === 503 ? 'hardware_configuration_unavailable' : 'invalid_hardware_encoding');
        }
        return $raw;
    }
}
