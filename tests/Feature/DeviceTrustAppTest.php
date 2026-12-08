<?php

namespace Tests\Feature;

use App\Models\ServerV2node;
use App\Services\AppClient\AppClientSettings;
use App\Services\DeviceTrust\NodeCredentialService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class DeviceTrustAppTest extends TestCase
{
    private const ACCOUNT_UUID = [101 => '53A356F6-9669-46E4-A920-3B318B743962', 102 => '64a270c7-b75b-42db-a2c0-56fcc9a7b37a'];
    private string $key;
    private string $pub;
    private string $install;
    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'device_app_test',
            'database.connections.device_app_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'app.key' => 'base64:' . base64_encode(random_bytes(32)),
            'device_trust.enabled' => true,
            'device_trust.test_user_ids' => [101, 102],
            'device_trust.nodes' => [6 => ['l0_host' => 'public.example.test', 'l0_port' => 8888]],
        ]);
        require_once database_path('migrations/2026_12_07_000001_create_device_trust_pilot.php');
        (new \CreateDeviceTrustPilot())->up();
        Schema::create('v2_user', function (Blueprint $t) {
            $t->integer('id')->primary();
            $t->string('token');
            $t->string('uuid');
            foreach (['u', 'd', 'banned'] as $name) $t->integer($name)->default(0);
            $t->integer('transfer_enable')->default(1000);
            $t->integer('expired_at')->nullable();
        });
        Schema::create('v2_user_devices', function (Blueprint $t) {
            $t->string('device_id');
            $t->integer('user_id');
            $t->integer('status');
            $t->unique(['user_id', 'device_id']);
        });
        $pair = sodium_crypto_sign_keypair();
        $this->key = sodium_crypto_sign_secretkey($pair);
        $pk = sodium_crypto_sign_publickey($pair);
        $this->pub = base64_encode($pk);
        $this->install = hash('sha256', $pk);
        $this->base = '/api/v1/' . AppClientSettings::path() . '/device-trust/';
        foreach ([101, 102] as $account) {
            DB::table('v2_user')->insert(['id' => $account, 'token' => "test-$account", 'uuid' => self::ACCOUNT_UUID[$account]]);
            DB::table('v2_user_devices')->insert(['user_id' => $account, 'status' => 1, 'device_id' => $this->install]);
        }
    }

    private function send(string $endpoint, array $body, int $account = 101)
    {
        return $this->postJson($this->base . $endpoint, $body, ['Authorization' => "test-$account"]);
    }

    private function proof(int $account = 101): array
    {
        $challenge = $this->send('challenge', ['public_key' => $this->pub], $account)->assertOk()->json('data');
        self::assertSame($this->install, $challenge['install_id']);
        return [
            'public_key' => $this->pub,
            'challenge_id' => $challenge['challenge_id'],
            'signature' => base64_encode(sodium_crypto_sign_detached($challenge['message'], $this->key)),
        ];
    }

    private function assertPrivateAdmission(TestResponse $response): void
    {
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertContains('authorization', array_map('strtolower', $response->getVary()));
    }

    private function assertAdmissionState(int $account, string $state, array $payload = []): void
    {
        $connection = DB::connection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();
        try {
            $response = $this->send('admission', $payload, $account)->assertOk()
                ->assertExactJson(['code' => 'ok', 'data' => ['account_id' => (string) $account, 'state' => $state,
                    'account_uuid_sha256' => hash('sha256', strtolower(self::ACCOUNT_UUID[$account]))]]);
            $this->assertPrivateAdmission($response);
            foreach ($connection->getQueryLog() as $query) {
                self::assertMatchesRegularExpression('/^\s*(select|pragma)\b/i', $query['query']);
            }
        } finally {
            $connection->disableQueryLog();
        }
    }

    public function testAdmissionReadsOnlyTheAuthenticatedAccountsMembershipAndIssuanceHistory(): void
    {
        config(['device_trust.test_user_ids' => [101]]);
        $spoofed = ['account_id' => '101', 'user' => ['id' => 101, 'uuid' => self::ACCOUNT_UUID[101]],
            'account_uuid_sha256' => hash('sha256', strtolower(self::ACCOUNT_UUID[101])), 'device_id' => $this->install];
        $this->assertAdmissionState(101, 'device_required');
        $this->assertAdmissionState(102, 'not_enrolled', $spoofed);
        self::assertSame(0, DB::table('v2_dt_credentials')->count());
        self::assertSame(0, DB::table('v2_dt_challenges')->count());

        $this->send('config', $this->proof())->assertStatus(202);
        $challengesAfterConfig = DB::table('v2_dt_challenges')->count();
        config(['device_trust.test_user_ids' => []]);
        $this->assertAdmissionState(101, 'withdrawn');
        $this->assertAdmissionState(102, 'not_enrolled', $spoofed);
        DB::table('v2_dt_credentials')->where('user_id', 101)->update(['revoked_at' => time()]);
        $this->assertAdmissionState(101, 'withdrawn');
        config(['device_trust.test_user_ids' => ['101']]);
        $this->assertAdmissionState(101, 'device_required');
        self::assertSame(2, DB::table('v2_user_devices')->count());
        self::assertSame(1, DB::table('v2_dt_credentials')->count());
        self::assertSame($challengesAfterConfig, DB::table('v2_dt_challenges')->count());
    }

    public function testAdmissionReadsIssuanceOnTheCurrentSiteWhenAccountIdsOverlap(): void
    {
        $this->send('config', $this->proof())->assertStatus(202);
        config(['device_trust.test_user_ids' => []]);
        $this->assertAdmissionState(101, 'withdrawn');

        config(['database.connections.admission_site_b' => config('database.connections.device_app_test')]);
        DB::setDefaultConnection('admission_site_b');
        (new \CreateDeviceTrustPilot())->up();
        Schema::create('v2_user', static function (Blueprint $table) {
            $table->integer('id')->primary();
            $table->string('token');
            $table->string('uuid');
            $table->integer('banned');
        });
        DB::table('v2_user')->insert(['id' => 101, 'token' => 'test-101', 'banned' => 0, 'uuid' => self::ACCOUNT_UUID[101]]);
        $this->assertAdmissionState(101, 'not_enrolled');
        DB::setDefaultConnection('device_app_test');
        $this->assertAdmissionState(101, 'withdrawn');
    }

    public function testAdmissionErrorsArePrivateAndNeverAuthorizeLegacyFallback(): void
    {
        $path = $this->base . 'admission';
        $missing = $this->postJson($path, ['user' => ['id' => 101]])->assertStatus(403)->assertJsonPath('code', 'auth.missing_token');
        $invalid = $this->send('admission', [], 999)->assertStatus(403)->assertJsonPath('code', 'auth.invalid_token');
        DB::table('v2_user')->where('id', 102)->update(['banned' => 1]);
        $banned = $this->send('admission', [], 102)->assertStatus(403)->assertJsonPath('code', 'auth.banned');
        DB::table('v2_user')->where('id', 101)->update(['uuid' => '']);
        $noAccountIdentity = $this->send('admission', [])->assertStatus(503)->assertExactJson(['code' => 'admission_unavailable']);
        DB::table('v2_user')->where('id', 101)->update(['uuid' => self::ACCOUNT_UUID[101]]);
        config(['device_trust.enabled' => false]);
        $off = $this->send('admission', [])->assertStatus(404)->assertExactJson(['code' => 'not_found']);

        config(['device_trust.enabled' => true, 'device_trust.test_user_ids' => []]);
        Schema::drop('v2_dt_credentials');
        $unavailable = $this->send('admission', [])->assertStatus(503)->assertExactJson(['code' => 'admission_unavailable']);
        foreach ([$missing, $invalid, $banned, $noAccountIdentity, $off, $unavailable] as $error) {
            $this->assertPrivateAdmission($error);
            self::assertArrayNotHasKey('data', $error->json());
        }
    }

    public function testProofIsAccountBoundSingleUseAndPendingContainsNoSecret(): void
    {
        $proof = $this->proof();
        $this->send('config', $proof, 102)->assertStatus(403)->assertJsonPath('code', 'invalid_device_proof');
        $pending = $this->send('config', $proof + ['user' => ['id' => 102]])->assertStatus(202)
            ->assertJsonPath('code', 'node_pending');
        self::assertArrayNotHasKey('proxies', $pending->json('data'));
        $this->send('config', $proof)->assertStatus(409);
        $this->send('config', $this->proof(102), 102)->assertStatus(202);
        $credentials = DB::table('v2_dt_credentials')->orderBy('user_id')->get();
        self::assertSame([101, 102], $credentials->pluck('user_id')->all());
        self::assertSame([$this->install, $this->install], $credentials->pluck('install_id')->all());
        self::assertNotSame(decrypt($credentials[0]->protocol_secret, false), decrypt($credentials[1]->protocol_secret, false));
    }

    public function testReturningAnAllowedProxyNeverExposesTheStoredOrigin(): void
    {
        $this->send('config', $this->proof())->assertStatus(202);
        $node = new ServerV2node();
        $node->forceFill(['id' => 6, 'host' => 'origin.private', 'port' => 1212, 'pilot_lease_until' => 1800000120,
            'protocol' => 'vless', 'network' => 'tcp', 'tls' => 1]);
        $this->mock(NodeCredentialService::class)->shouldReceive('readyNodes')->once()->andReturn([$node]);
        $result = $this->send('config', $this->proof())->assertOk()
            ->assertJsonPath('data.proxies.0.server', 'public.example.test')
            ->assertJsonPath('data.proxies.0.udp', false)
            ->assertJsonPath('data.proxies.0.port', 8888)->assertJsonPath('data.tier', 'L0')
            ->assertJsonPath('data.valid_until', 1800000120);
        self::assertStringNotContainsString('origin.private', $result->getContent());
        self::assertStringContainsString('no-store', $result->headers->get('Cache-Control'));
        self::assertSame(decrypt(DB::table('v2_dt_credentials')->value('protocol_secret'), false),
            $result->json('data.proxies.0.uuid'));
    }

    public function testBindingAndSubscriptionAreRecheckedWhenTheChallengeIsRedeemed(): void
    {
        $proof = $this->proof();
        DB::table('v2_user_devices')->where('user_id', 101)->update(['status' => 0]);
        $this->send('config', $proof)->assertStatus(403)->assertJsonPath('code', 'installation_not_bound');
        DB::table('v2_user')->where('id', 102)->update(['d' => 1000]);
        $this->send('challenge', ['public_key' => $this->pub], 102)->assertStatus(403)
            ->assertJsonPath('code', 'subscription_unavailable');
        self::assertSame(0, DB::table('v2_dt_credentials')->count());
    }

    public function testKnowingTheDeviceIdAndAccountTokenCannotConferTheOldKey(): void
    {
        $challenge = $this->send('challenge', ['public_key' => $this->pub])->assertOk()->json('data');
        $differentKey = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
        $this->send('config', [
            'public_key' => $this->pub, 'device_id' => $this->install,
            'challenge_id' => $challenge['challenge_id'],
            'signature' => base64_encode(sodium_crypto_sign_detached($challenge['message'], $differentKey)),
        ])->assertStatus(403)->assertJsonPath('code', 'invalid_device_proof');
        self::assertSame(0, DB::table('v2_dt_credentials')->count());
    }

    public function testUnsupportedTransportAndCleartextRemoteNeverAdvertiseAProxy(): void
    {
        $this->send('config', $this->proof())->assertStatus(202);
        $node = new ServerV2node();
        $node->forceFill(['id' => 6, 'host' => 'origin.private', 'port' => 1212,
            'protocol' => 'vless', 'network' => 'tcp', 'tls' => 0]);
        $reality = clone $node;
        $reality->tls = 2;
        $this->mock(NodeCredentialService::class)->shouldReceive('readyNodes')->once()->andReturn([$node, $reality]);
        $result = $this->send('config', $this->proof())->assertStatus(202);
        self::assertArrayNotHasKey('proxies', $result->json('data'));
        self::assertStringNotContainsString('origin.private', $result->getContent());
    }

    public function testScopeEncodingExpiryAndRevocationFailClosed(): void
    {
        $this->send('challenge', ['public_key' => []])->assertStatus(422);
        $unboundKey = base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair()));
        $this->send('challenge', ['public_key' => $unboundKey, 'device_id' => $this->install])
            ->assertStatus(403)->assertJsonPath('code', 'installation_not_bound');
        $proof = $this->proof();
        DB::table('v2_dt_challenges')->where('id', $proof['challenge_id'])->update(['expires_at' => time() - 1]);
        $this->send('config', $proof)->assertStatus(409);
        $this->send('config', $this->proof())->assertStatus(202);
        DB::table('v2_dt_credentials')->update(['revoked_at' => time()]);
        $this->send('config', $this->proof())->assertStatus(403)->assertJsonPath('code', 'credential_revoked');
        config(['device_trust.test_user_ids' => [102]]);
        $this->send('challenge', ['public_key' => $this->pub])->assertStatus(404);
        config(['device_trust.enabled' => false]);
        $this->send('challenge', ['public_key' => $this->pub], 102)->assertStatus(404);
    }
}
