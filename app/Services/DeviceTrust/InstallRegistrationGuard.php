<?php

declare(strict_types=1);

namespace App\Services\DeviceTrust;

use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class InstallRegistrationGuard
{
    private const DOMAIN = 'XV2B-APP-REGISTER-V1';
    private const LIFETIME = 120;
    private const LOCKS = 'v2_dt_registration_locks';
    private const EVENTS = 'v2_dt_registration_events';

    public function challenge(string $email, string $publicKey): array
    {
        $this->activePolicy();
        $key = $this->decode($publicKey, SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES);
        $expires = now()->timestamp + self::LIFETIME;
        $message = $this->message($this->siteKey(), $email, hash('sha256', $key), bin2hex(random_bytes(32)), $expires);

        return ['challenge' => Crypt::encryptString($message), 'message' => $message, 'expires_at' => $expires];
    }

    /** The callback writes a new user on this connection. Failure rolls back both user and receipt. */
    public function run(string $email, array $proof, callable $create): User
    {
        $policy = $this->activePolicy();
        $site = $this->siteKey();
        if (array_diff_key($proof, array_flip(['challenge', 'public_key', 'signature']))) {
            throw $this->invalidProof();
        }
        $key = $this->decode($proof['public_key'] ?? null, SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES);
        $signature = $this->decode($proof['signature'] ?? null, SODIUM_CRYPTO_SIGN_BYTES);
        $install = hash('sha256', $key);
        $challenge = $proof['challenge'] ?? null;
        if (!is_string($challenge) || $challenge === '' || strlen($challenge) > 4096) {
            throw $this->invalidProof();
        }
        try {
            $signed = Crypt::decryptString($challenge);
        } catch (DecryptException $e) {
            throw $this->invalidProof();
        }
        $parts = explode("\n", $signed);
        if (count($parts) !== 6 || !preg_match('/^[0-9a-f]{64}$/D', $parts[4]) || !ctype_digit($parts[5])) {
            throw $this->invalidProof();
        }
        $nonce = $parts[4];
        $expires = (int)$parts[5];
        if ($expires <= now()->timestamp
            || !hash_equals($this->message($site, $email, $install, $nonce, $expires), $signed)
            || !sodium_crypto_sign_verify_detached($signature, $signed, $key)) {
            throw $this->invalidProof();
        }

        $register = function () use ($create, $policy, $site, $install, $nonce, $expires) {
            // This uses the same key-before-device locks as the authenticated hardware bind.
            if (config('device_trust_hardware.enabled') === true
                && (!Schema::hasTable('v2_dt_hw_keys') || !Schema::hasTable('v2_dt_hw_devices'))) {
                throw new HttpException(503, 'registration_unavailable');
            }
            $owner = DeviceHardwareIdentityService::lockedOwner($install);
            $lock = ['site_key' => $site, 'owner_install_id' => $owner ?? $install];
            // Upsert takes an exclusive lock on both new and existing rows, without
            // a shared duplicate-key lock that concurrent registrations must both upgrade.
            DB::table(self::LOCKS)->upsert([$lock], ['site_key', 'owner_install_id'], ['owner_install_id']);
            $now = now()->timestamp;
            if ($expires <= $now) {
                throw $this->invalidProof();
            }
            $events = DB::table(self::EVENTS)->where('site_key', $site);
            if ((clone $events)->where('nonce', $nonce)->lockForUpdate()->first(['nonce'])) {
                throw new HttpException(409, 'registration_replayed');
            }

            // Read the newest N successful accounts under the lock, including events written by
            // a key before it was associated with this hardware identity. Tightening N takes
            // effect immediately, even when there are already more than N events in the window.
            $window = $policy['window_minutes'] * 60;
            $recent = (clone $events)->where('registered_at', '>', $now - $window);
            if ($owner === null) {
                $recent->where('signer_install_id', $install);
            } else {
                $device = DB::table('v2_dt_hw_devices')->where('owner_install_id', $owner)
                    ->lockForUpdate()->value('device_id');
                if (!$device) {
                    throw new HttpException(503, 'registration_unavailable');
                }
                $recent->whereIn('signer_install_id', DB::table('v2_dt_hw_keys')
                    ->select(DeviceIdentitySql::column('install_id'))->where('device_id', $device)->sharedLock());
            }
            $fullAt = $recent->orderByDesc('registered_at')->offset($policy['max_accounts'] - 1)
                ->lockForUpdate()->value('registered_at');
            if ($fullAt !== null) {
                throw new HttpException(429, 'installation_registration_limited', null, [
                    'Retry-After' => (string)max(1, (int)$fullAt + $window - $now),
                ]);
            }
            $user = $create();
            if (!$user instanceof User || !$user->exists || !$user->wasRecentlyCreated || (int)$user->getKey() <= 0) {
                throw new \LogicException('Registration callback did not create a user');
            }
            DB::table(self::EVENTS)->insert(['site_key' => $site, 'nonce' => $nonce, 'signer_install_id' => $install,
                'registered_at' => now()->timestamp, 'user_id' => $user->getKey()]);
            return $user;
        };
        try {
            return DB::transaction($register, 3);
        } catch (\PDOException $e) {
            // A missing ledger or failed commit must not expose registration SQL or bindings.
            Log::warning('[DeviceTrust] Signed registration storage unavailable', ['sqlstate' => $e->errorInfo[0] ?? null]);
            throw new HttpException(503, 'registration_unavailable');
        }
    }

    private function activePolicy(): array
    {
        $policy = RegistrationPolicy::current();
        if ($policy['mode'] === 'off') {
            throw new HttpException(404, 'feature_unavailable');
        }
        return $policy;
    }

    private function siteKey(): string
    {
        $id = config('device_trust_hardware.site_id');
        if (is_string($id) && $id !== '') {
            return hash('sha256', "id\0" . $id);
        }
        $url = config('app.url');
        if (!is_string($url) || $url === '') {
            throw new HttpException(503, 'registration_unavailable');
        }
        return hash('sha256', "url\0" . rtrim($url, '/'));
    }

    private function message(string $site, string $email, string $install, string $nonce, int $expires): string
    {
        return implode("\n", [self::DOMAIN, $site, hash('sha256', $email), $install, $nonce, (string)$expires]);
    }

    private function decode($value, int $length): string
    {
        $bytes = is_string($value) && strlen($value) === 4 * (int)ceil($length / 3)
            ? base64_decode($value, true) : false;
        if (!is_string($bytes) || strlen($bytes) !== $length || base64_encode($bytes) !== $value) {
            throw $this->invalidProof();
        }
        return $bytes;
    }

    private function invalidProof(): HttpException
    {
        return new HttpException(422, 'invalid_registration_proof');
    }
}
