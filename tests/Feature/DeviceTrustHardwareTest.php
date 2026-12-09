<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\UserDevice;
use App\Services\AppClient\AppClientSettings;
use App\Services\DeviceTrust\DeviceHardwareIdentityService;
use App\Services\DeviceTrust\NodeCredentialService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** The issuer is a synthetic stand-in for a separately operated hardware attestor. No hardware claims are inferred here. */
final class DeviceTrustHardwareTest extends TestCase
{
    /** Public test key: bytes 0x00..0x1f. Never deploy it. */
    private const FIXTURE_KEY = 'AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8=';
    /** The Android subject fixture from android-ssaid-recovery.md (site fixture.example, identifier 102a). */
    private const ANDROID_SUBJECT = '0d1544ffa1b2539d9fa5f92966ac0b7409bb039090a74a4b088cb0e4416a1f3f';

    private string $issuer;
    private string $url;
    private string $subject;

    protected function setUp(): void
    {
        parent::setUp();
        $this->issuer = sodium_crypto_sign_keypair();
        $this->subject = hash('sha256', 'synthetic-attested-device');
        Carbon::setTestNow(Carbon::createFromTimestamp(1800000000));
        config([
            'database.default' => 'hardware_test',
            'database.connections.hardware_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'app.key' => 'base64:' . base64_encode(random_bytes(32)),
            'cache.default' => 'array', 'device_trust.enabled' => true,
            'device_trust.test_user_ids' => [1,2,3],
            'device_trust.nodes' => [7 => ['token' => str_repeat('x',32), 'l0_host'=>'127.0.0.1', 'l0_port'=>10789]],
            'device_trust_hardware.enabled' => true, 'device_trust_hardware.site_id' => 'fixture.example',
            'device_trust_hardware.id_key' => base64_encode(random_bytes(32)),
            'device_trust_hardware.providers' => ['fixture' => $this->pub($this->issuer)],
        ]);
        require_once database_path('migrations/2026_12_07_000001_create_device_trust_pilot.php');
        require_once database_path('migrations/2026_12_07_000006_create_device_trust_hardware.php');
        require_once database_path('migrations/2026_12_07_000009_create_device_trust_hardware_takeovers.php');
        (new \CreateDeviceTrustPilot())->up();
        (new \CreateDeviceTrustHardware())->up();
        (new \CreateDeviceTrustHardwareTakeovers())->up();
        Schema::create('v2_user', function (Blueprint $t) {
            $t->integer('id')->primary(); $t->string('token'); $t->string('email'); $t->string('uuid');
            foreach (['u','d','banned','speed_limit'] as $field) $t->integer($field)->default(0);
            $t->integer('transfer_enable')->default(2000); $t->integer('group_id')->default(9);
            $t->integer('device_limit')->default(1); $t->integer('expired_at')->nullable();
        });
        Schema::create('v2_user_devices', function (Blueprint $t) {
            $t->increments('id'); $t->integer('user_id'); $t->string('device_id'); $t->integer('status');
            $t->integer('updated_at')->nullable();
        });
        Schema::create('v2_server_v2node', function (Blueprint $t) {
            $t->integer('id')->primary(); $t->string('protocol'); $t->string('group_id'); $t->string('network'); $t->integer('tls');
        });
        DB::table('v2_server_v2node')->insert(['id'=>7,'protocol'=>'vless','group_id'=>'[9]','network'=>'tcp','tls'=>0]);
        foreach ([1,2,3,4] as $id) {
            DB::table('v2_user')->insert(['id'=>$id,'token'=>"token-$id",'uuid'=>"uuid-$id",'email'=>"$id@test.invalid"]);
        }
        $this->url = '/api/v1/' . AppClientSettings::path() . '/device-trust/';
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        DB::purge('hardware_test');
        parent::tearDown();
    }

    private function pub(string $pair): string { return base64_encode(sodium_crypto_sign_publickey($pair)); }
    private function fingerprint(string $pair): string { return hash('sha256', sodium_crypto_sign_publickey($pair)); }
    private function sign(string $pair, string $message): string
    {
        return base64_encode(sodium_crypto_sign_detached($message, sodium_crypto_sign_secretkey($pair)));
    }

    private function send(string $path, array $body, int $user = 1)
    {
        return $this->postJson($this->url . $path, $body, ['Authorization' => "token-$user"]);
    }

    private function seat(int $user, string $pair): void
    {
        DB::table('v2_user_devices')->insert(['user_id'=>$user, 'device_id'=>$this->fingerprint($pair), 'status'=>1]);
    }

    private function proof(string $pair, int $user = 1, ?string $subject = null, string $provider = 'fixture', bool $withAttestor = true): array
    {
        $base = ['public_key' => $this->pub($pair),'provider'=>$provider];
        $challenge = $this->send('hardware/challenge', $base, $user)->assertOk()->json('data');
        self::assertSame(implode("\n", ['XV2B-DVE-BIND-V1','fixture.example',$provider,(string)$user,$this->fingerprint($pair),
            $challenge['challenge_id'],(string)$challenge['expires_at']]), $challenge['message']);
        $subject = $subject ?? $this->subject;
        $signed = $challenge['message'] . "\n" . $subject;
        $proof = $base + ['subject' => $subject, 'challenge_id' => $challenge['challenge_id'], 'signature' => $this->sign($pair, $signed)];
        if ($withAttestor) {
            $proof['attestor_signature'] = $this->sign($this->issuer, $signed);
        }
        return $proof;
    }

    private function androidProof(string $pair, int $user = 1, ?string $subject = null): array
    {
        return $this->proof($pair, $user, $subject, 'android_ssaid_v1', false);
    }

    private function windowsProof(string $pair, int $user = 1, ?string $subject = null): array
    {
        return $this->proof($pair, $user, $subject, 'windows_hwid_v1', false);
    }

    private function windowsFixture(): array
    {
        return json_decode((string)file_get_contents(base_path('tests/Fixtures/windows-hwid-v1.json')), true, 8, JSON_THROW_ON_ERROR);
    }

    /** Pinned with the service code before the Windows provider existed. Stored Android DVEs must stay byte-identical. */
    public function test_existing_android_dve_value_is_unchanged(): void
    {
        config(['device_trust_hardware.android_ssaid_recovery' => true, 'device_trust_hardware.id_key' => self::FIXTURE_KEY]);
        $pair = sodium_crypto_sign_keypair();
        $this->seat(1, $pair);
        $this->send('hardware/bind', $this->androidProof($pair, 1, self::ANDROID_SUBJECT))->assertOk()
            ->assertJsonPath('data.device_id', 'DVE_1f93991337cc65a113735cacd92c477efc3948b05c8d8dc8a0c3a0dd3b2ac2a8');
    }

    public function test_android_claim_verifies_the_install_signature_and_stays_separate_from_attested_identities(): void
    {
        $pair = sodium_crypto_sign_keypair();
        $provider = 'android_ssaid_v1';
        $key = ['public_key' => $this->pub($pair), 'provider' => $provider];
        $this->seat(1, $pair);
        self::assertFalse(config('device_trust_hardware.android_ssaid_recovery'));
        $this->send('hardware/challenge', $key)->assertStatus(422);
        config(['device_trust_hardware.android_ssaid_recovery' => true]);
        $proof = $this->androidProof($pair);
        $this->send('hardware/bind', array_replace($proof, ['subject' => hash('sha256', 'changed after signing')]))->assertForbidden();
        $this->send('hardware/bind', $this->androidProof($pair, 1, 'DVE_' . $this->subject))->assertStatus(422);
        $this->send('hardware/bind', $proof, 2)->assertStatus(409);
        $this->send('hardware/bind', $proof + ['attestor_signature' => $proof['signature']])->assertStatus(422);
        config(['device_trust_hardware.android_ssaid_recovery' => false]);
        $this->send('hardware/bind', $proof)->assertStatus(422);
        self::assertSame(0, DB::table('v2_dt_hw_devices')->count());
        config(['device_trust_hardware.android_ssaid_recovery' => true]);
        $weak = $this->send('hardware/bind', $proof)->assertOk()->assertJsonPath('data.state', 'registered')->json('data.device_id');
        $this->send('hardware/bind', $proof)->assertStatus(409);
        $secret = base64_decode(config('device_trust_hardware.id_key'), true);
        self::assertSame('DVE_' . hash_hmac('sha256', "XV2B-DVE-ANDROID-SSAID-V1\nfixture.example\n$provider\n" . $this->subject, $secret), $weak);

        $strongInstall = sodium_crypto_sign_keypair();
        $this->seat(2, $strongInstall);
        config(['device_trust_hardware.providers' => [$provider => $this->pub($this->issuer)]]);
        $strongProof = $this->proof($strongInstall, 2, null, $provider);
        $singleSignature = $strongProof;
        unset($singleSignature['attestor_signature']);
        $this->send('hardware/bind', $singleSignature, 2)->assertStatus(422);
        $strong = $this->send('hardware/bind', $strongProof, 2)->assertOk()->assertJsonPath('data.state', 'registered')->json('data.device_id');
        self::assertNotSame($strong, $weak);
        config(['device_trust_hardware.providers' => []]);
        $this->send('hardware/bind', $this->androidProof($strongInstall, 2), 2)->assertStatus(409);
        self::assertSame(2, DB::table('v2_dt_hw_devices')->count());
    }

    public function test_same_android_subject_on_a_new_account_after_reinstall_requires_that_accounts_own_seat(): void
    {
        config(['device_trust_hardware.android_ssaid_recovery' => true]);
        $old = sodium_crypto_sign_keypair();
        $new = sodium_crypto_sign_keypair();
        $this->seat(1, $old);
        $device = $this->send('hardware/bind', $this->androidProof($old))->assertOk()->json('data.device_id');
        $this->requestConfig($old)->assertStatus(202);
        $this->ack();
        $this->send('hardware/bind', $this->androidProof($new, 2), 2)->assertStatus(409)->assertJsonPath('code', 'hardware_new_seat_required');
        self::assertSame(1, DB::table('v2_user_devices')->count());
        $this->requestConfig($old)->assertOk()->assertJsonPath('data.generation', 1);

        $this->seat(2, $new);
        $this->send('hardware/bind', $this->androidProof($new, 2), 2)->assertOk()->assertJsonPath('data.device_id', $device)->assertJsonPath('data.state', 'recovered');
        $this->requestConfig($new, 2)->assertStatus(202);
        $this->ack();
        $this->requestConfig($new)->assertOk()->assertJsonPath('data.generation', 2);
        $this->requestConfig($new, 2)->assertOk()->assertJsonPath('data.generation', 1);
        self::assertCount(1, DB::table('v2_dt_credentials')->distinct()->pluck('install_id'));
        self::assertTrue(UserDevice::unbindDevice(1, $this->fingerprint($old)));
        $later = sodium_crypto_sign_keypair();
        $this->send('hardware/bind', $this->androidProof($later))->assertForbidden();
        $this->send('hardware/bind', $this->androidProof($later, 2), 2)->assertOk()->assertJsonPath('data.device_id', $device);
        $this->send('challenge', ['public_key' => $this->pub($later)])->assertForbidden();
        self::assertSame(1, DB::table('v2_user_devices')->where('status', 1)->count());
    }

    private function configProof(string $pair, int $user = 1): array
    {
        $base = ['public_key' => $this->pub($pair)];
        $challenge = $this->send('challenge', $base, $user)->assertOk()->json('data');
        return $base + ['challenge_id'=>$challenge['challenge_id'], 'signature'=>$this->sign($pair, $challenge['message'])];
    }

    private function requestConfig(string $pair, int $user = 1)
    {
        return $this->send('config', $this->configProof($pair, $user), $user);
    }

    private function ack(): array
    {
        $node = app(NodeCredentialService::class);
        $sync = $node->sync(7);
        $node->acknowledge(7, ['revision'=>$sync['revision'],'digest'=>$sync['digest'],'loaded_count'=>count($sync['credentials'])]);
        return $sync['credentials'];
    }

    public function test_new_enrollment_can_request_normal_admission_but_cannot_claim_a_full_or_revoked_seat(): void
    {
        $first = sodium_crypto_sign_keypair();
        $this->send('hardware/bind', $this->proof($first))->assertStatus(409)->assertJsonPath('code', 'hardware_new_seat_required');
        self::assertSame(0, DB::table('v2_user_devices')->count());
        self::assertSame(0, DB::table('v2_dt_hw_devices')->count());
        $this->seat(1, $first);
        $this->send('hardware/bind', $this->proof($first))->assertOk()->assertJsonPath('data.state', 'registered');

        // A new account on the already enrolled installation still needs its own seat.
        $this->send('hardware/bind', $this->proof($first, 2), 2)->assertStatus(409)->assertJsonPath('code', 'hardware_new_seat_required');
        $this->seat(2, $first);
        $this->send('hardware/bind', $this->proof($first, 2), 2)->assertOk()->assertJsonPath('data.state', 'current');
        $other = sodium_crypto_sign_keypair();
        $this->send('hardware/bind', $this->proof($other, 1, hash('sha256', 'different physical device')))
            ->assertForbidden()->assertJsonPath('code', 'hardware_seat_unavailable');
        DB::table('v2_user_devices')->where('user_id', 1)->delete();
        $this->send('hardware/bind', $this->proof($first))->assertForbidden()->assertJsonPath('code', 'hardware_seat_unavailable');
        self::assertSame(1, DB::table('v2_user_devices')->count());
    }

    public function test_hardware_recovery_reuses_full_seats_rotates_every_account_and_preserves_canonical_attribution(): void
    {
        $old = sodium_crypto_sign_keypair();
        $new = sodium_crypto_sign_keypair();
        $owner = $this->fingerprint($old);
        $this->seat(1,$old);
        $this->seat(2,$old);
        $this->requestConfig($old)->assertStatus(202);
        $this->requestConfig($old,2)->assertStatus(202);
        $previous = $this->ack();
        $this->requestConfig($old)->assertOk();
        $proof = $this->proof($old);
        $registered = $this->send('hardware/bind',$proof)->assertOk()->assertJsonPath('data.state','registered')->json('data');
        self::assertMatchesRegularExpression('/^DVE_[0-9a-f]{64}$/D',$registered['device_id']);
        $siteKey = base64_decode(config('device_trust_hardware.id_key'), true);
        self::assertSame('DVE_' . hash_hmac('sha256', "XV2B-DVE-ID-V1\nfixture.example\nfixture\n" . $this->subject, $siteKey),
            $registered['device_id']);
        $this->send('hardware/bind',$proof)->assertStatus(409);
        $this->send('hardware/bind',$this->proof($old,2),2)->assertOk()
            ->assertJsonPath('data.device_id',$registered['device_id'])->assertJsonPath('data.state','current');

        $late = $this->configProof($old,2);
        Carbon::setTestNow(Carbon::now()->addSeconds(10));
        $this->send('hardware/bind',$this->proof($new))->assertOk()->assertJsonPath('data.state','recovered')
            ->assertJsonPath('data.device_id',$registered['device_id'])->assertJsonPath('data.install_id',$this->fingerprint($new));
        $this->send('config',$late,2)->assertForbidden()->assertJsonPath('code','hardware_holder_superseded');
        $this->requestConfig($new)->assertStatus(202);
        $rows = $this->ack();
        self::assertCount(2,$rows);
        foreach ($rows as $i => $row) {
            self::assertSame(2,$row['generation']);
            self::assertNotSame($previous[$i]['uuid'],$row['uuid']);
        }
        $this->requestConfig($new,2)->assertOk()->assertJsonPath('data.generation',2)
            ->assertJsonPath('data.install_id',$this->fingerprint($new));
        self::assertSame([$owner], DB::table('v2_dt_credentials')->distinct()->pluck('install_id')->all());
        self::assertSame(2,DB::table('v2_user_devices')->where('status',1)->count());
        $node = app(NodeCredentialService::class);
        self::assertSame($owner,$node->resolveUsageCredential(7, (string)$rows[0]['credential_id'], 1, 1800000000, 1800000010)['install_id']);
        self::assertSame(1800000010,(int)DB::table('v2_dt_node_grants')->where('generation',1)->max('lease_until'));

        // A fresh account may already have a legitimate seat for the new holder.
        $this->seat(3,$new);
        $this->requestConfig($new,3)->assertStatus(202);
        self::assertCount(3,$this->ack());
        $this->requestConfig($new,3)->assertOk()->assertJsonPath('data.install_id',$this->fingerprint($new));
        self::assertSame($owner,DB::table('v2_dt_credentials')->where('user_id',3)->value('install_id'));

        config(['device_trust_hardware.enabled'=>false,'device_trust_hardware.providers'=>[]]);
        $this->send('challenge',['public_key'=>$this->pub($old)])->assertForbidden();
        $this->send('challenge',['public_key'=>$this->pub($old),'legacy_device_id'=>'dev_Old'])->assertForbidden();
        $this->requestConfig($new)->assertOk();
        $this->send('hardware/challenge',['public_key'=>$this->pub($old),'provider'=>'fixture'])->assertNotFound();
        self::assertSame($owner,DeviceHardwareIdentityService::identityForDevice($registered['device_id'])['owner_install_id']);
    }

    public function test_proof_binds_both_signers_nonce_subject_current_subscription_and_original_site(): void
    {
        $pair = sodium_crypto_sign_keypair();
        $this->seat(1,$pair);
        $proof = $this->proof($pair);
        foreach (['attestor_signature','signature'] as $field) {
            $this->send('hardware/bind',array_replace($proof,[$field=>base64_encode(random_bytes(64))]))->assertForbidden();
        }
        $this->send('hardware/bind',array_replace($proof,['subject'=>hash('sha256','self_reported')]))->assertForbidden();
        foreach ([strtoupper($this->subject), $this->subject . "\n", substr($this->subject, 1), 'DVE_' . $this->subject] as $invalid) {
            $this->send('hardware/bind', array_replace($proof, ['subject' => $invalid]))->assertStatus(422);
        }
        foreach ([rtrim($proof['public_key'], '='), rtrim($proof['public_key']) . "\n", base64_encode(random_bytes(31))] as $invalid) {
            $this->send('hardware/bind', array_replace($proof, ['public_key' => $invalid]))->assertStatus(422);
        }
        $this->send('hardware/bind',$proof,2)->assertStatus(409);
        $this->send('hardware/bind',$proof,4)->assertNotFound();
        $this->send('hardware/bind',$proof+['device_id'=>'DVE_'.str_repeat('a',64)])->assertStatus(422);
        $this->send('hardware/bind',$proof+['user'=>['id'=>2]])->assertStatus(422);
        $this->send('hardware/challenge',['provider'=>'unsupported','public_key'=>$this->pub($pair)])->assertStatus(422);
        config(['device_trust_hardware.site_id'=>'other-site']);
        $this->send('hardware/bind',$proof)->assertStatus(503)->assertJsonPath('code','hardware_identity_scope_changed');
        config(['device_trust_hardware.site_id'=>'fixture.example']);
        Carbon::setTestNow(Carbon::now()->addSeconds(120));
        $this->send('hardware/bind',$proof)->assertStatus(409);
        self::assertSame(0,DB::table('v2_dt_hw_devices')->count());
        $this->send('hardware/bind',$this->proof($pair))->assertOk();
        $this->send('hardware/bind',$this->proof($pair,1,hash('sha256','other-device')))->assertStatus(409);
        self::assertSame(1,DB::table('v2_dt_hw_devices')->count());
    }

    public function test_retired_holder_ineligible_and_revoked_seat_cannot_be_reattached(): void
    {
        $old = sodium_crypto_sign_keypair();
        $new = sodium_crypto_sign_keypair();
        $stale = sodium_crypto_sign_keypair();
        $this->seat(1,$old);
        $this->send('hardware/bind',$this->proof($old))->assertOk();
        $this->requestConfig($old)->assertStatus(202);
        $winningChallenge = $this->proof($new);
        $earlierChallenge = $this->proof($stale);
        $this->send('hardware/bind',$winningChallenge)->assertOk();
        $this->send('hardware/bind',$earlierChallenge)->assertStatus(409);
        $this->send('hardware/bind',$this->proof($old))->assertStatus(409);
        UserDevice::unbindDevice(1,$this->fingerprint($old));
        DB::table('v2_user_devices')->where('user_id',1)->update(['status'=>1]);
        $this->send('hardware/bind',$this->proof($stale))->assertForbidden();
        $this->send('challenge',['public_key'=>$this->pub($new)])->assertForbidden();
        self::assertCount(0,$this->ack());
    }

    public function test_distinct_preexisting_installation_cannot_be_absorbed_or_lose_its_record(): void
    {
        $a = sodium_crypto_sign_keypair(); $b = sodium_crypto_sign_keypair();
        $this->seat(1,$a); $this->seat(2,$b);
        $this->send('hardware/bind',$this->proof($a))->assertOk();
        $this->requestConfig($b,2)->assertStatus(202);
        $this->send('hardware/bind',$this->proof($b))->assertStatus(409)->assertJsonPath('code','install_has_separate_history');
        self::assertSame($this->fingerprint($b),DB::table('v2_dt_credentials')->where('user_id',2)->value('install_id'));
        self::assertNull(DeviceHardwareIdentityService::identityForInstall($this->fingerprint($b)));
    }

    public function test_windows_fixture_subjects_and_dve_values_match_the_shared_contract(): void
    {
        $fixture = $this->windowsFixture();
        self::assertSame(self::FIXTURE_KEY, $fixture['test_site_key_base64']);
        self::assertSame(['smbios', 'ek'], array_column($fixture['vectors'], 'source'));
        self::assertSame('a6cf9475580544ae4ff6b91fb47768f2e6399dd3e1f8255eb762c2180ba5eff3', $fixture['vectors'][0]['subject']);
        self::assertSame('7e45d86a1ee8658f89a3705930e818df27097ef899c60e99671d7bfb3f63fae4', $fixture['vectors'][1]['subject']);
        config(['device_trust_hardware.windows_hwid_recovery' => true, 'device_trust_hardware.id_key' => self::FIXTURE_KEY]);
        foreach ($fixture['vectors'] as $i => $vector) {
            $value = $vector['source'] === 'smbios' ? strtolower($vector['smbios_uuid'])
                : hash('sha256', $vector['ek_public_blob_utf8']);
            self::assertSame($vector['value'], $value);
            $subject = hash('sha256', implode("\n", ['XV2B-WINDOWS-HWID-V1', $fixture['site_id'], $vector['source'] . ':' . $value]));
            self::assertSame($vector['subject'], $subject);
            $pair = sodium_crypto_sign_keypair();
            $this->seat($i + 1, $pair);
            $this->send('hardware/bind', $this->windowsProof($pair, $i + 1, $subject), $i + 1)->assertOk()
                ->assertJsonPath('data.state', 'registered')->assertJsonPath('data.device_id', $vector['device_id']);
        }
    }
    public function test_windows_provider_is_unavailable_until_its_own_switch_is_enabled(): void
    {
        $pair = sodium_crypto_sign_keypair();
        $this->seat(1, $pair);
        $key = ['public_key' => $this->pub($pair), 'provider' => 'windows_hwid_v1'];
        self::assertFalse(config('device_trust_hardware.windows_hwid_recovery'));
        $this->send('hardware/challenge', $key)->assertStatus(422)->assertJsonPath('code', 'hardware_provider_unavailable');
        config(['device_trust_hardware.android_ssaid_recovery' => true]);
        $this->send('hardware/challenge', $key)->assertStatus(422)->assertJsonPath('code', 'hardware_provider_unavailable');
        config(['device_trust_hardware.windows_hwid_recovery' => true, 'device_trust_hardware.android_ssaid_recovery' => false]);
        $proof = $this->windowsProof($pair);
        $this->send('hardware/challenge', ['provider' => 'android_ssaid_v1'] + $key)->assertStatus(422);
        config(['device_trust_hardware.windows_hwid_recovery' => false]);
        $this->send('hardware/bind', $proof)->assertStatus(422)->assertJsonPath('code', 'hardware_provider_unavailable');
        config(['device_trust_hardware.windows_hwid_recovery' => true, 'device_trust_hardware.enabled' => false]);
        $this->send('hardware/bind', $proof)->assertNotFound();
        self::assertSame(0, DB::table('v2_dt_hw_devices')->count());
        config(['device_trust_hardware.enabled' => true]);
        $this->send('hardware/bind', $proof)->assertOk()->assertJsonPath('data.state', 'registered');
    }
    public function test_windows_identifier_registers_then_recovers_the_full_seat_after_rekey(): void
    {
        config(['device_trust_hardware.windows_hwid_recovery' => true]);
        $old = sodium_crypto_sign_keypair();
        $new = sodium_crypto_sign_keypair();
        $this->send('hardware/bind', $this->windowsProof($old))->assertStatus(409)->assertJsonPath('code', 'hardware_new_seat_required');
        self::assertSame(0, DB::table('v2_dt_hw_devices')->count());
        $this->seat(1, $old);
        $device = $this->send('hardware/bind', $this->windowsProof($old))->assertOk()->assertJsonPath('data.state', 'registered')
            ->json('data.device_id');
        $this->requestConfig($old)->assertStatus(202);
        $before = $this->ack();
        $this->requestConfig($old)->assertOk()->assertJsonPath('data.generation', 1);
        // The account limit is 1 and its only seat belongs to the old install.
        $this->send('hardware/bind', $this->windowsProof($new))->assertOk()->assertJsonPath('data.state', 'recovered')
            ->assertJsonPath('data.device_id', $device)->assertJsonPath('data.install_id', $this->fingerprint($new));
        $this->send('challenge', ['public_key' => $this->pub($old)])->assertForbidden();
        $this->requestConfig($new)->assertStatus(202);
        $after = $this->ack();
        self::assertCount(1, $after);
        self::assertSame(2, $after[0]['generation']);
        self::assertNotSame($before[0]['uuid'], $after[0]['uuid']);
        $this->requestConfig($new)->assertOk()->assertJsonPath('data.generation', 2);
        self::assertSame([$this->fingerprint($old)], DB::table('v2_dt_credentials')->distinct()->pluck('install_id')->all());
        self::assertSame([$this->fingerprint($old)], DB::table('v2_user_devices')->pluck('device_id')->all());
        $identity = DeviceHardwareIdentityService::identityForDevice($device);
        self::assertSame($this->fingerprint($new), $identity['current_install_id']);
        self::assertSame([false, null, 1], [$identity['hardware_conflict'], $identity['hardware_conflict_detail'], $identity['hardware_takeovers']]);
    }
    public function test_android_and_windows_identifiers_with_the_same_subject_stay_in_separate_namespaces(): void
    {
        config(['device_trust_hardware.android_ssaid_recovery' => true, 'device_trust_hardware.windows_hwid_recovery' => true,
            'device_trust_hardware.id_key' => self::FIXTURE_KEY]);
        $subject = $this->windowsFixture()['vectors'][0]['subject'];
        $phone = sodium_crypto_sign_keypair();
        $pc = sodium_crypto_sign_keypair();
        $this->seat(1, $phone);
        $this->seat(2, $pc);
        $android = $this->send('hardware/bind', $this->androidProof($phone, 1, $subject))->assertOk()->json('data.device_id');
        $windows = $this->send('hardware/bind', $this->windowsProof($pc, 2, $subject), 2)->assertOk()
            ->assertJsonPath('data.state', 'registered')->json('data.device_id');
        self::assertSame('DVE_bc542784f55aac172ef2fc1f81a395fb07a2c575cab7bb37857eec25d3ba5018', $android);
        self::assertSame($this->windowsFixture()['vectors'][0]['device_id'], $windows);
        // A Windows claim cannot take over the Android DVE, nor the reverse.
        $this->send('hardware/bind', $this->windowsProof($phone, 1, $subject))->assertStatus(409)->assertJsonPath('code', 'install_already_associated');
        $this->send('hardware/bind', $this->androidProof($pc, 2, $subject), 2)->assertStatus(409)->assertJsonPath('code', 'install_already_associated');
        self::assertSame(0, DB::table('v2_dt_hw_takeovers')->count());
        self::assertSame(2, DB::table('v2_dt_hw_devices')->count());
    }
    public function test_windows_takeover_cap_refuses_without_rotation_and_marks_the_conflict(): void
    {
        config(['device_trust_hardware.windows_hwid_recovery' => true]);
        $old = sodium_crypto_sign_keypair();
        $this->seat(1, $old);
        $device = $this->send('hardware/bind', $this->windowsProof($old))->assertOk()->json('data.device_id');
        $this->requestConfig($old)->assertStatus(202);
        $this->ack();
        $holder = null;
        foreach ([1, 2, 3] as $n) {
            $holder = sodium_crypto_sign_keypair();
            $this->send('hardware/bind', $this->windowsProof($holder))->assertOk()->assertJsonPath('data.state', 'recovered');
            Carbon::setTestNow(Carbon::now()->addHour());
        }
        $state = fn() => json_encode([DB::table('v2_dt_credentials')->orderBy('id')->get(['id', 'generation', 'protocol_secret', 'updated_at']),
            DB::table('v2_dt_hw_devices')->get(), DB::table('v2_dt_hw_keys')->orderBy('install_id')->get(),
            DB::table('v2_dt_hw_seats')->get(), DB::table('v2_dt_node_grants')->orderBy('credential_id')->orderBy('generation')->get()]);
        $before = $state();
        self::assertSame(4, (int)DB::table('v2_dt_credentials')->value('generation'));
        $fourth = sodium_crypto_sign_keypair();
        foreach ([1, 2] as $refusal) {
            $this->send('hardware/bind', $this->windowsProof($fourth))->assertStatus(409)->assertJsonPath('code', 'hardware_identity_conflict');
            self::assertSame($before, $state());
            self::assertSame(3, DB::table('v2_dt_hw_takeovers')->count());
            self::assertSame($refusal, (int)DB::table('v2_dt_hw_conflicts')->where('device_id', $device)->value('refusal_count'));
        }
        self::assertNull(DeviceHardwareIdentityService::identityForInstall($this->fingerprint($fourth)));
        $identity = DeviceHardwareIdentityService::identityForInstall($this->fingerprint($holder));
        self::assertSame([$device, true, 3, 2], [$identity['device_id'], $identity['hardware_conflict'],
            $identity['hardware_takeovers'], $identity['hardware_conflict_detail']['refusal_count']]);
        // The current holder keeps working. The refused install stays free to log in as a new device.
        $this->requestConfig($holder)->assertStatus(202);
        self::assertSame(4, $this->ack()[0]['generation']);
        $this->requestConfig($holder)->assertOk()->assertJsonPath('data.generation', 4);
        // Once the first takeover leaves the trailing window, one more takeover is accepted. The mark stays for review.
        Carbon::setTestNow(Carbon::now()->addDays(7)->subHours(3)->addSecond());
        $this->send('hardware/bind', $this->windowsProof($fourth))->assertOk()->assertJsonPath('data.state', 'recovered');
        $identity = DeviceHardwareIdentityService::identityForDevice($device);
        self::assertSame([true, 3, 2], [$identity['hardware_conflict'], $identity['hardware_takeovers'],
            $identity['hardware_conflict_detail']['refusal_count']]);
        $this->send('hardware/bind', $this->windowsProof(sodium_crypto_sign_keypair()))->assertStatus(409)
            ->assertJsonPath('code', 'hardware_identity_conflict');
    }
    public function test_android_takeovers_are_not_capped_and_a_same_named_attestor_keeps_dual_signatures(): void
    {
        config(['device_trust_hardware.android_ssaid_recovery' => true, 'device_trust_hardware.windows_hwid_recovery' => true]);
        $first = sodium_crypto_sign_keypair();
        $this->seat(1, $first);
        $this->send('hardware/bind', $this->androidProof($first))->assertOk();
        foreach (range(1, 4) as $n) {
            $this->send('hardware/bind', $this->androidProof(sodium_crypto_sign_keypair()))->assertOk()->assertJsonPath('data.state', 'recovered');
        }
        self::assertSame(0, DB::table('v2_dt_hw_takeovers')->count());

        $pc = sodium_crypto_sign_keypair();
        $this->seat(2, $pc);
        config(['device_trust_hardware.providers' => ['windows_hwid_v1' => $this->pub($this->issuer)]]);
        $this->send('hardware/bind', $this->windowsProof($pc, 2), 2)->assertStatus(422)->assertJsonPath('code', 'invalid_hardware_fields');
        $attested = $this->send('hardware/bind', $this->proof($pc, 2, null, 'windows_hwid_v1'), 2)->assertOk()->json('data.device_id');
        $secret = base64_decode(config('device_trust_hardware.id_key'), true);
        self::assertSame('DVE_' . hash_hmac('sha256', "XV2B-DVE-ID-V1\nfixture.example\nwindows_hwid_v1\n" . $this->subject, $secret), $attested);
    }
}
