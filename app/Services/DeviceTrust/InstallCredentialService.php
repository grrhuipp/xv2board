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

    public function __construct(private NodeCredentialService $nodes)
    {
    }

    public function challenge(int $userId, $encodedPublicKey): array
    {
        $key = $this->decode($encodedPublicKey, 32);
        $install = hash('sha256', $key);

        return DB::transaction(function () use ($userId, $install) {
            $this->lockBinding($userId, $install);
            $now = Carbon::now()->timestamp;
            $challenges = DB::table('v2_dt_challenges')->where('user_id', $userId);
            (clone $challenges)->where('expires_at', '<=', $now)->delete();
            if ($challenges->count() >= 64) {
                throw new HttpException(429, 'too_many_challenges');
            }
            $id = bin2hex(random_bytes(32));
            $expires = $now + self::CHALLENGE_TTL;
            DB::table('v2_dt_challenges')->insert([
                'id' => $id, 'user_id' => $userId, 'install_id' => $install, 'expires_at' => $expires,
            ]);
            return [
                'install_id' => $install, 'challenge_id' => $id,
                'message' => $this->message($userId, $install, $id), 'expires_at' => $expires,
            ];
        }, 3);
    }

    public function config(int $userId, $encodedPublicKey, $id, $encodedSignature): array
    {
        $key = $this->decode($encodedPublicKey, 32);
        $signature = $this->decode($encodedSignature, 64);
        $install = hash('sha256', $key);
        if (!is_string($id) || !preg_match('/^[0-9a-f]{64}$/D', $id)) {
            throw new HttpException(422, 'invalid_challenge_id');
        }
        if (!sodium_crypto_sign_verify_detached($signature, $this->message($userId, $install, $id), $key)) {
            throw new HttpException(403, 'invalid_device_proof');
        }

        return DB::transaction(function () use ($userId, $install, $id) {
            $this->lockBinding($userId, $install);
            // A conditional delete is the atomic, single-use claim. A new challenge is
            // required even when credentials have to wait for a node's first ACK.
            $used = DB::table('v2_dt_challenges')->where('id', $id)->where('user_id', $userId)
                ->where('install_id', $install)->where('expires_at', '>', Carbon::now()->timestamp)->delete();
            if ($used !== 1) {
                throw new HttpException(409, 'challenge_unavailable');
            }
            $credentials = DB::table('v2_dt_credentials')
                ->where('user_id', $userId)->where('install_id', $install);
            $credential = (clone $credentials)->lockForUpdate()->first();
            if (!$credential) {
                $now = Carbon::now()->timestamp;
                $credentials->insert([
                    'user_id' => $userId, 'install_id' => $install, 'generation' => 1,
                    'binding_device_id' => $install,
                    'protocol_secret' => Crypt::encryptString((string)Str::uuid()),
                    'created_at' => $now, 'updated_at' => $now,
                ]);
                // Commit the pending credential so node sync can discover it.
                return $this->pending($install);
            }
            if ($credential->revoked_at !== null || $credential->binding_device_id !== $install) {
                throw new HttpException(403, 'credential_revoked');
            }

            $proxies = [];
            $leases = [];
            foreach ($this->nodes->readyNodes((int)$credential->id, (int)$credential->generation) as $node) {
                $proxy = $this->publicProxy($node);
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
                'install_id' => $install, 'tier' => 'L0', 'credential_id' => (string)$credential->id,
                'generation' => (int)$credential->generation, 'valid_until' => min($leases), 'proxies' => $proxies,
            ]];
        }, 3);
    }

    private function lockBinding(int $userId, string $install): void
    {
        // Pilot clients bind this fingerprint through the ordinary authenticated login
        // and its slot limit. Never create a slot, revive an unbound one or overwrite
        // an existing installation key from this signing endpoint.
        $user = User::where('id', $userId)->where('banned', 0)
            ->whereRaw('u + d < transfer_enable')
            ->where(function ($q) {
                $q->whereNull('expired_at')->orWhere('expired_at', '>', Carbon::now()->timestamp);
            })->lockForUpdate()->first(['id']);
        if (!$user) {
            throw new HttpException(403, 'subscription_unavailable');
        }
        $binding = DB::table('v2_user_devices')->where('user_id', $userId)->where('device_id', $install)
            ->where('status', 1)->lockForUpdate()->first(['device_id']);
        if (!$binding || !hash_equals($install, (string)$binding->device_id)) {
            throw new HttpException(403, 'installation_not_bound');
        }
    }

    private function message(int $userId, string $install, string $id): string
    {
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

    private function publicProxy($node): ?array
    {
        $cfg = config('device_trust.nodes.' . (int)$node->id, []);
        $host = $cfg['l0_host'] ?? null;
        $port = filter_var($cfg['l0_port'] ?? null, FILTER_VALIDATE_INT, [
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
            $sni = $cfg['l0_sni'] ?? $host;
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
