<?php

declare(strict_types=1);

namespace App\Services\DeviceTrust;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class InstallCredentialService
{
    private const CHALLENGE_TTL = 120;

    public function __construct(private NodeCredentialService $nodes, private LegacyMigrationService $migration,
        private DeviceTrustPolicyService $policy, private InstallRatingService $ratings)
    {
    }

    public function challenge(int $userId, $encodedPublicKey, $legacyId = null): array
    {
        $key = $this->decode($encodedPublicKey, 32);
        $install = hash('sha256', $key);

        $this->validateLegacyId($legacyId);
        return DB::transaction(function () use ($userId, $install, $legacyId) {
            [$user, , $anchor] = $this->lockBinding($userId, $install, $legacyId);
            $now = Carbon::now()->timestamp;
            $challenges = DB::table('v2_dt_challenges')->where('user_id', $userId);
            (clone $challenges)->where('expires_at', '<=', $now)->delete();
            if ($challenges->count() >= 64) {
                throw new HttpException(429, 'too_many_challenges');
            }
            $id = bin2hex(random_bytes(32));
            $expires = $now + self::CHALLENGE_TTL;
            DB::table('v2_dt_challenges')->insert([
                'id' => $id, 'user_id' => $userId, 'install_id' => $this->challengeScope($install, $legacyId, $anchor), 'expires_at' => $expires,
            ]);
            return [
                'install_id' => $install, 'challenge_id' => $id,
                'message' => $this->message($userId, $install, $id, $legacyId), 'expires_at' => $expires,
            ] + ($legacyId === null ? [] : ['account_id' => (string)$userId,
                'account_uuid_sha256' => hash('sha256', strtolower((string)$user->uuid)), 'email' => (string)$user->email]);
        }, 3);
    }

    public function config(int $userId, $encodedPublicKey, $id, $encodedSignature, $legacyId = null,
        $encodedLegacySignature = null, bool $supportsTiers = false): array
    {
        $key = $this->decode($encodedPublicKey, 32);
        $signature = $this->decode($encodedSignature, 64);
        $install = hash('sha256', $key);
        if (!is_string($id) || !preg_match('/^[0-9a-f]{64}$/D', $id)) {
            throw new HttpException(422, 'invalid_challenge_id');
        }
        $this->validateLegacyId($legacyId);
        $legacySignature = $legacyId === null ? null : $this->decode($encodedLegacySignature, 64);
        $message = $this->message($userId, $install, $id, $legacyId);
        if (!sodium_crypto_sign_verify_detached($signature, $message, $key)) {
            throw new HttpException(403, 'invalid_device_proof');
        }

        return DB::transaction(function () use ($userId, $install, $id, $legacyId, $legacySignature, $message, $supportsTiers) {
            [, $binding, $anchor, $credential, $owner] = $this->lockBinding($userId, $install, $legacyId);
            if ($legacyId !== null && !sodium_crypto_sign_verify_detached($legacySignature, $message, base64_decode($anchor->public_key, true))) {
                throw new HttpException(403, 'invalid_legacy_device_proof');
            }
            // A conditional delete is the atomic, single-use claim. A new challenge is
            // required even when credentials have to wait for a node's first ACK.
            $used = DB::table('v2_dt_challenges')->where('id', $id)->where('user_id', $userId)
                ->where('install_id', $this->challengeScope($install, $legacyId, $anchor))
                ->where('expires_at', '>', Carbon::now()->timestamp)->delete();
            if ($used !== 1) {
                throw new HttpException(409, 'challenge_unavailable');
            }
            if (!$credential) {
                if ($legacyId !== null && DB::table('v2_dt_credentials')->where('user_id', $userId)
                    ->where('binding_device_id', $binding)->exists()) {
                    throw new HttpException(409, 'legacy_binding_already_claimed');
                }
                $now = Carbon::now()->timestamp;
                DB::table('v2_dt_credentials')->insert([
                    'user_id' => $userId, 'install_id' => $owner, 'generation' => 1,
                    'binding_device_id' => $binding,
                    'protocol_secret' => Crypt::encryptString((string)Str::uuid()),
                    'created_at' => $now, 'updated_at' => $now,
                ]);
                // Commit the pending credential so node sync can discover it.
                return $this->pending($install);
            }
            if ($credential->revoked_at !== null || $credential->binding_device_id !== $binding) {
                throw new HttpException(403, 'credential_revoked');
            }

            $policy = $supportsTiers ? $this->policy->current() : null;
            $tier = $policy === null ? 'L0' : $this->ratings->evaluate($owner, $policy)['tier'];
            // Computing the rating can cross an ACK expiry. Check grants after measuring usage.
            $ready = $this->nodes->readyNodes((int)$credential->id, (int)$credential->generation);
            if (!$ready) {
                return $this->pending($install);
            }
            $entries = $this->policy->entriesForTier($policy ?? $this->policy->current(), $tier);
            $proxies = [];
            $leases = [];
            foreach ($ready as $node) {
                $proxy = $this->publicProxy($node, $entries[$node->id] ?? null);
                if ($proxy !== null) {
                    $proxies[] = $proxy;
                    $leases[] = (int)$node->pilot_lease_until;
                }
            }
            if (!$proxies) {
                return $this->pending($install);
            }
            // The standard UUID belongs to this account and install only. Internal
            // hosts, account UUIDs and secrets for other credentials never leave here.
            $secret = Crypt::decryptString($credential->protocol_secret);
            foreach ($proxies as &$proxy) {
                $proxy['uuid'] = $secret;
            }
            unset($proxy);
            return ['code' => 'ok', 'data' => [
                'install_id' => $install, 'tier' => $tier, 'credential_id' => (string)$credential->id,
                'generation' => (int)$credential->generation, 'valid_until' => min($leases), 'proxies' => $proxies,
            ]];
        }, 3);
    }

    private function lockBinding(int $userId, string $install, ?string $legacyId): array
    {
        // All paths serialize on the owning account before inspecting its seats.
        // The first migration targets a frozen canonical seat. Later renewals may
        // discover the same seat from the credential already bound to this key.
        $user = User::where('id', $userId)->where('banned', 0)
            ->whereRaw('u + d < transfer_enable')
            ->where(function ($q) {
                $q->whereNull('expired_at')->orWhere('expired_at', '>', Carbon::now()->timestamp);
            })->lockForUpdate()->first($legacyId === null ? ['id'] : ['id', 'uuid', 'email']);
        if (!$user) {
            throw new HttpException(403, 'subscription_unavailable');
        }
        $hardwareOwner = DeviceHardwareIdentityService::lockedOwner($install);
        $owner = $hardwareOwner ?? $install;
        $credential = DB::table('v2_dt_credentials')->where('user_id', $userId)->where('install_id', $owner)
            ->lockForUpdate()->first();
        if ($hardwareOwner !== null && $credential && $credential->revoked_at !== null) {
            throw new HttpException(403, 'credential_revoked');
        }
        $boundId = $legacyId ?? $credential->binding_device_id ?? ($hardwareOwner === null
            ? $install : DeviceHardwareIdentityService::seatId($userId, $owner, $install));
        if ($credential && $credential->binding_device_id !== $boundId) {
            throw new HttpException(403, 'credential_revoked');
        }
        if ($boundId !== $owner && ($hardwareOwner === null || LegacyMigrationService::validId($boundId))) {
            $anchor = $this->migration->lockAnchor($userId, $boundId);
            if ($hardwareOwner !== null) {
                $rowId = DB::table('v2_user_devices')->where('user_id', $userId)->where('device_id', $boundId)->value('id');
                DeviceHardwareIdentityService::pinSeat($userId, $owner, (int)$rowId);
            }
            return [$user, $boundId, $anchor, $credential, $owner];
        }
        $binding = DB::table('v2_user_devices')->where('user_id', $userId)->where('device_id', $boundId)
            ->where('status', 1)->lockForUpdate()->first($hardwareOwner === null ? ['device_id'] : ['id', 'device_id']);
        if (!$binding || !hash_equals($boundId, (string)$binding->device_id)) {
            throw new HttpException(403, 'installation_not_bound');
        }
        if ($hardwareOwner !== null) {
            DeviceHardwareIdentityService::pinSeat($userId, $owner, (int)$binding->id);
        }
        return [$user, $boundId, null, $credential, $owner];
    }

    private function validateLegacyId($legacyId): void
    {
        if ($legacyId !== null && (!is_string($legacyId) || !LegacyMigrationService::validId($legacyId))) {
            throw new HttpException(422, 'invalid_legacy_device');
        }
    }

    private function challengeScope(string $install, ?string $legacyId, ?object $anchor): string
    {
        // Domain-separate nonce ownership while retaining the original 64-hex storage format.
        return $legacyId === null ? $install : hash('sha256', implode("\n", ['migration', $install, $legacyId, $anchor->public_key]));
    }

    private function message(int $userId, string $install, string $id, ?string $legacyId): string
    {
        if ($legacyId !== null) {
            return implode("\n", ['XV2B-DEVICE-MIGRATE-V1', (string)$userId, $legacyId, $install, $id]);
        }
        return implode("\n", ['XV2B-DEVICE-CONFIG-V1', (string)$userId, $install, $id]);
    }

    private function decode($value, int $size): string
    {
        if (!is_string($value) || strlen($value) !== 4 * (int)ceil($size / 3)) {
            throw new HttpException(422, 'invalid_proof_encoding');
        }
        $raw = base64_decode($value, true);
        if ($raw === false || strlen($raw) !== $size || base64_encode($raw) !== $value) {
            throw new HttpException(422, 'invalid_proof_encoding');
        }
        return $raw;
    }

    private function pending(string $install): array
    {
        return ['code' => 'node_pending', 'data' => [
            'install_id' => $install, 'tier' => 'L0', 'retry_after_seconds' => 3,
        ]];
    }

    private function publicProxy($node, ?array $entry): ?array
    {
        $host = $entry['host'] ?? null;
        $port = filter_var($entry['port'] ?? null, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 65535],
        ]);
        if (!is_string($host) || !$this->validHost($host) || $port === false || $node->protocol !== 'vless'
            || $node->network !== 'tcp' || !in_array($node->tls, [0, '0', 1, '1'], true)
            || !empty($node->flow) || !in_array($node->encryption, [null, '', 'none'], true)
            || !empty($node->encryption_settings) || !empty($node->tls_settings['ech'])
            || !in_array($node->network_settings['header']['type'] ?? 'none', ['none', ''], true)) {
            return null;
        }
        $proxy = [
            'type' => 'vless', 'name' => 'V2Node ' . (int)$node->id, 'server' => $host,
            'port' => $port, 'network' => 'tcp', 'udp' => false,
        ];
        if ((int)$node->tls === 1) {
            $sni = $entry['sni'] ?? $host;
            if (!is_string($sni) || !$this->validHost($sni)) {
                return null;
            }
            $proxy['tls'] = true;
            $proxy['servername'] = $sni;
            $proxy['skip-cert-verify'] = false;
        } elseif (!in_array($host, ['127.0.0.1', '::1'], true)) {
            // Cleartext TCP is only a loopback integration fixture.
            return null;
        }
        return $proxy;
    }

    private function validHost(string $host): bool
    {
        return filter_var($host, FILTER_VALIDATE_IP) !== false
            || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
    }
}
