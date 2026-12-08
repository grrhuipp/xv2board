<?php

namespace Tests\Feature;

use App\Models\SmartRoute\SrDeviceProfile;
use App\Services\AppClient\AppClientSettings;
use App\Services\DeviceTrust\DeviceTrustPolicyService;
use App\Services\SmartRoute\SmartRouteMetricsService;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

final class DeviceTrustLegacyCompatibilityTest extends TestCase
{
    private const DEVICE = 'dev_existing135';
    private const INSTALL = 'existing-installation-135';
    private const UUID = '5e5c0da3-a63d-473a-8241-a6cd6e2da33d';
    private const TOKEN = 'legacy-subscription-test-token';
    private const AES_KEY = 'fixture-key-0000';
    private const AES_IV = 'fixture-iv-00000';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'legacy_compat',
            'database.connections.legacy_compat' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'cache.default' => 'array',
            'app.key' => 'base64:' . base64_encode(random_bytes(32)),
            'smartroute.enabled' => true,
            'smartroute.ingress.legacy_gate_enabled' => true,
            'smartroute.ingress.min_app_version' => '1.2.0',
            'device_trust.test_user_ids' => [7],
            'device_trust.nodes' => [5 => ['l0_host' => 'pilot.example.test', 'l0_port' => 7443]],
            'v2board.app_client_aes_key' => self::AES_KEY,
            'v2board.app_client_aes_iv' => self::AES_IV,
            'v2board.show_subscribe_method' => 0,
            'v2board.user_rule' => '',
        ]);
        $this->createLegacyFixture();
        // Laravel 8 keys the mass-assignment column cache by model class only. Earlier
        // SQLite fixtures for this model have fewer columns; rediscover this schema,
        // then restore the original cache before the next test uses its own connection.
        $columnCache = new \ReflectionProperty(SrDeviceProfile::class, 'guardableColumns');
        $columnCache->setAccessible(true);
        $previous = $columnCache->getValue();
        $columnCache->setValue(null, Arr::except($previous, [SrDeviceProfile::class]));
        $this->beforeApplicationDestroyed(static function () use ($columnCache, $previous) {
            $columnCache->setValue(null, $previous);
        });
        require_once database_path('migrations/2026_12_07_000001_create_device_trust_pilot.php');
        (new \CreateDeviceTrustPilot())->up();
    }

    public function testExistingInstallationKeepsItsSubscriptionAndTierWhenPilotIsEnabled(): void
    {
        $baseline = $this->runLegacyClient(false, false);
        self::assertSame($baseline, $this->runLegacyClient(true, false));
        // Even if an old installation probes the optional route, it can continue its usual flow.
        self::assertSame($baseline, $this->runLegacyClient(true, true));
    }

    public function testLegacyLoginAndSubscriptionsKeepEachPilotDevicesOwnIngress(): void
    {
        config(['device_trust.enabled' => true, 'device_trust.test_user_ids' => [7]]);
        DB::table('v2_user')->where('id', 7)->update(['device_limit' => 2]);
        $newDevice = 'dev_new135';
        $old = $this->legacyLoginAndSubscription(self::DEVICE, self::INSTALL);
        $new = $this->legacyLoginAndSubscription($newDevice, 'new-installation-135');
        $oldAgain = $this->legacyLoginAndSubscription(self::DEVICE, self::INSTALL);

        $thirdParty = $this->get('/api/v1/client/subscribe?token=' . self::TOKEN)->assertOk();
        $uri = trim(base64_decode($thirdParty->getContent(), true));
        self::assertSame('public-sub.example.test', parse_url($uri, PHP_URL_HOST));
        self::assertSame(self::UUID, parse_url($uri, PHP_URL_USER));
        self::assertSame(2, DB::table('v2_user_devices')->where('user_id', 7)->where('status', 1)->count());
        $this->assertDatabaseHas('v2_sr_device_profiles', ['user_id' => 7, 'device_id' => self::DEVICE,
            'trust_level' => 'trusted', 'exposure_tier' => 'domestic_limited']);
        self::assertSame(array_fill(0, 3, 'old-app-tier.example.test'), $old);
        self::assertSame($old, $oldAgain);
        self::assertSame(array_fill(0, 3, 'public-sub.example.test'), $new);
    }

    public function testLegacyLoginAndSubscriptionWithoutDeviceFollowTheAccountsDeviceLimit(): void
    {
        config(['device_trust.enabled' => true, 'device_trust.test_user_ids' => [7]]);
        $base = '/api/v1/' . AppClientSettings::path();
        $headers = ['User-Agent' => 'V2Board/1.3.5'];
        $credentials = ['email' => 'subscriber@example.test', 'password' => 'fixture-password', 'app_version' => '1.3.5'];
        $this->postJson($base . '/login', $credentials, $headers)->assertOk()
            ->assertJsonPath('status', 0)->assertJsonPath('data.need_update', true);
        $this->get($base . '/subscribe?token=' . self::TOKEN, $headers)->assertOk()
            ->assertJsonPath('status', 0)->assertJsonPath('data.need_update', true);

        DB::table('v2_user')->where('id', 7)->update(['device_limit' => 0]);
        self::assertSame(array_fill(0, 3, 'public-sub.example.test'), $this->legacyLoginAndSubscription(null, null));
        self::assertSame(1, DB::table('v2_user_devices')->where('user_id', 7)->count());
    }

    public function testAccountIngressFallbackStaysAvailableOutsideThePilotAndStopsAfterWithdrawal(): void
    {
        DB::table('v2_user')->where('id', 7)->update(['device_limit' => 2]);
        $newDevice = 'dev_second135';
        $newInstall = 'second-installation-135';
        $oldHosts = array_fill(0, 3, 'old-app-tier.example.test');
        $baseHosts = array_fill(0, 3, 'public-sub.example.test');
        config(['device_trust.enabled' => false, 'device_trust.test_user_ids' => [7]]);
        self::assertSame($oldHosts, $this->legacyLoginAndSubscription($newDevice, $newInstall));

        config(['device_trust.enabled' => true, 'device_trust.test_user_ids' => []]);
        self::assertSame($oldHosts, $this->legacyLoginAndSubscription($newDevice, $newInstall));

        DB::table('v2_dt_credentials')->insert(['user_id' => 7, 'install_id' => hash('sha256', 'retired-install'),
            'binding_device_id' => self::DEVICE, 'protocol_secret' => encrypt(self::UUID, false),
            'revoked_at' => time(), 'created_at' => time(), 'updated_at' => time()]);
        self::assertSame($baseHosts, $this->legacyLoginAndSubscription($newDevice, $newInstall));
        self::assertSame($oldHosts, $this->legacyLoginAndSubscription(self::DEVICE, self::INSTALL));
        self::assertSame(2, DB::table('v2_user_devices')->where('user_id', 7)->where('status', 1)->count());
    }

    private function legacyLoginAndSubscription(?string $deviceId, ?string $installId): array
    {
        return array_column($this->legacyRouteLists($deviceId, $installId), 'Fixture VLESS');
    }

    private function legacyRouteLists(?string $deviceId, ?string $installId): array
    {
        $base = '/api/v1/' . AppClientSettings::path();
        $headers = ['User-Agent' => 'V2Board/1.3.5'];
        $identity = array_filter(['device_id' => $deviceId, 'install_id' => $installId]);
        $login = $this->postJson($base . '/login', $identity + [
            'email' => 'subscriber@example.test', 'password' => 'fixture-password',
            'app_version' => '1.3.5', 'os_type' => 'android',
        ], $headers)->assertOk()->assertJsonPath('status', 1)->assertJsonPath('devices.current_device_id', $deviceId);
        $sub = $this->get($base . '/subscribe?' . http_build_query(['token' => $login->json('token')] + $identity), $headers)
            ->assertOk()->assertHeader('X-Encrypted', '1');
        $decode = static fn (string $cipher) => openssl_decrypt($cipher, 'aes-128-cbc', self::AES_KEY, 0, self::AES_IV);
        $nodes = json_decode($decode($login->json('configsNodes')), true, 512, JSON_THROW_ON_ERROR);
        $loginProxies = collect(Yaml::parse($decode($login->json('configs')))['proxies']);
        $subProxies = collect(Yaml::parse($decode($sub->getContent()))['proxies']);
        foreach ($loginProxies->concat($subProxies) as $proxy) {
            self::assertSame(self::UUID, $proxy['uuid']);
        }
        return [$loginProxies->pluck('server', 'name')->all(),
            collect($nodes)->where('type', 'vless')->pluck('server', 'name')->all(),
            $subProxies->pluck('server', 'name')->all()];
    }

    public function testOneNewInstallationBindsThroughPasswordLoginForTwoAccounts(): void
    {
        config(['device_trust.enabled' => true, 'device_trust.test_user_ids' => [8, 9]]);
        $base = '/api/v1/' . AppClientSettings::path();
        $keys = sodium_crypto_sign_keypair();
        $public = sodium_crypto_sign_publickey($keys);
        $install = hash('sha256', $public);
        foreach ([8, 9] as $id) {
            $email = "pilot-$id@example.test";
            $password = "test-account-$id-password";
            DB::table('v2_user')->insert([
                'id' => $id, 'email' => $email, 'password' => password_hash($password, PASSWORD_BCRYPT),
                'token' => "test-account-$id-token", 'plan_id' => 1, 'group_id' => 2,
                'uuid' => (string) \Illuminate\Support\Str::uuid(), 'device_limit' => 1,
                'transfer_enable' => 1024, 'banned' => 0, 'u' => 0, 'd' => 0,
            ]);
            DB::table('v2_invite_code')->insert(['user_id' => $id, 'code' => "test-$id", 'status' => 0]);
            $headers = ['User-Agent' => 'V2Board/1.3.6'];
            $login = $this->postJson($base . '/login', [
                'email' => $email, 'password' => $password, 'device_id' => $install,
                'app_version' => '1.3.6', 'os_type' => 'windows',
            ], $headers)->assertOk()->assertJsonPath('status', 1)->assertJsonPath('devices.count', 1)
                ->assertJsonPath('devices.current_device_id', $install);
            $headers['Authorization'] = $login->json('token');
            $challenge = $this->postJson($base . '/device-trust/challenge', ['public_key' => base64_encode($public)],
                $headers)->assertOk()->assertJsonPath('data.install_id', $install)->json('data');
            $this->postJson($base . '/device-trust/config', [
                'public_key' => base64_encode($public), 'challenge_id' => $challenge['challenge_id'],
                'signature' => base64_encode(sodium_crypto_sign_detached($challenge['message'], sodium_crypto_sign_secretkey($keys))),
            ], $headers)->assertStatus(202)->assertJsonPath('code', 'node_pending')->assertJsonPath('data.install_id', $install);

            $this->assertDatabaseHas('v2_user_devices', ['user_id' => $id, 'device_id' => $install, 'status' => 1]);
        }
        self::assertSame([8, 9], DB::table('v2_user_devices')->where('device_id', $install)
            ->where('status', 1)->orderBy('user_id')->pluck('user_id')->all());
        self::assertSame(0, DB::table('v2_sr_device_profiles')->whereIn('user_id', [8, 9])->count());
        $credentials = DB::table('v2_dt_credentials')->where('install_id', $install)->orderBy('user_id')->get();
        self::assertSame([8, 9], $credentials->pluck('user_id')->all());
        self::assertNotSame(decrypt($credentials[0]->protocol_secret, false), decrypt($credentials[1]->protocol_secret, false));
    }

    public function testRotatedPilotAddressIsPrivateAcrossLegacyConfigurationManifestAndProvider(): void
    {
        require_once database_path('migrations/2026_12_07_000003_create_device_trust_policies.php');
        (new \CreateDeviceTrustPolicies())->up();
        $policies = app(DeviceTrustPolicyService::class);
        $snapshot = $policies->adminSettings();
        $settings = $snapshot['settings'];
        $private = 'rotated-l3.example.test';
        $settings['enabled'] = $settings['tiers']['L3']['enabled'] = true;
        $settings['entries'][] = ['node_id' => 5, 'tier' => 'L3', 'host' => $private, 'port' => 9443, 'sni' => $private];
        $policies->save($settings, $snapshot['revision']);
        self::assertSame($private, $policies->entry(5, 'L3')['host']);
        [$login, $registration, $cipher, , $ordinary] = $this->runLegacyClient(true, false);
        self::assertStringNotContainsString($private, json_encode([$login, $registration, $ordinary]));
        self::assertStringNotContainsString($private, openssl_decrypt($cipher, 'aes-128-cbc', self::AES_KEY, 0, self::AES_IV));

        DB::unprepared('CREATE TABLE v2_sr_provider_packages (id INTEGER PRIMARY KEY, exposure_tier TEXT, enabled INTEGER,
             payload TEXT, updated_at INTEGER);
            ALTER TABLE v2_sr_device_profiles ADD COLUMN exposure_tier_override TEXT;');
        $keys = sodium_crypto_sign_keypair();
        DB::table('v2_sr_device_profiles')->where('device_id', self::DEVICE)->update([
            'public_key' => base64_encode(sodium_crypto_sign_publickey($keys)), 'platform' => 'windows',
            'exposure_tier_override' => 'domestic_limited',
        ]);
        $rule = 'DOMAIN,legacy-rule.example.test,DIRECT';
        DB::table('v2_sr_provider_packages')->insert(['exposure_tier' => 'domestic_limited', 'enabled' => 1,
            'payload' => Yaml::dump(['rules' => [$rule]]), 'updated_at' => time()]);
        Cache::store('array')->flush();
        config(['smartroute.provider.require_device_signature' => 1]);
        $manifest = $this->signedPost('manifest/resolve', ['network_type' => 'wifi', 'app_version' => '1.3.5'], $keys)
            ->assertOk()->assertJsonPath('code', 0)
            ->assertJsonPath('data.visible_nodes.0.ingress_host', 'old-app-tier.example.test');
        self::assertStringNotContainsString($private, $manifest->getContent());
        config(['smartroute.provider.payload_encoding' => 'gzip+base64']);
        $provider = $this->signedPost('provider/fetch', ['grant_id' => $manifest->json('data.provider_grant.grant_id')], $keys)
            ->assertOk()->assertJsonPath('code', 0)
            ->assertJsonPath('data.encoding', 'gzip+base64');
        $decoded = gzdecode(base64_decode($provider->json('data.payload'), true));
        self::assertSame([$rule], Yaml::parse($decoded)['rules']);
        self::assertStringNotContainsString($private, $decoded);
        self::assertStringNotContainsString($private, $provider->getContent());
    }

    public function testLegacyConfigurationAndBothManifestCachesOmitAnIngressThatBecomesProtected(): void
    {
        require_once database_path('migrations/2026_12_07_000003_create_device_trust_policies.php');
        (new \CreateDeviceTrustPolicies())->up();
        $private = 'new-pilot-only.example.test';
        $safe = 'unchanged-legacy.example.test';
        $policies = app(DeviceTrustPolicyService::class);
        $snapshot = $policies->adminSettings();
        $settings = $snapshot['settings'];
        $settings['enabled'] = $settings['tiers']['L3']['enabled'] = true;
        $settings['entries'][] = ['node_id' => 5, 'tier' => 'L3', 'host' => $private, 'port' => 9443, 'sni' => $private];
        $policies->save($settings, $snapshot['revision']);

        $extra = (array) DB::table('v2_server_v2node')->where('id', 5)->first();
        DB::table('v2_server_v2node')->insert(array_replace($extra, ['id' => 6, 'sort' => 2,
            'name' => 'Other VLESS', 'host' => $safe]));
        $oldMap = DB::table('v2_sr_ingress_map')->where('server_type', 'v2node')->where('server_id', 5);
        $oldMap->update(['ingress_host' => $private, 'ingress_port' => 9443]);
        $keys = sodium_crypto_sign_keypair();
        DB::statement('ALTER TABLE v2_sr_device_profiles ADD COLUMN exposure_tier_override TEXT');
        DB::table('v2_sr_device_profiles')->where('device_id', self::DEVICE)->update([
            'public_key' => base64_encode(sodium_crypto_sign_publickey($keys)), 'platform' => 'android',
            'exposure_tier_override' => 'domestic_limited',
        ]);
        config(['device_trust.enabled' => false, 'smartroute.provider.require_device_signature' => 1,
            'smartroute.performance.manifest_cache_enabled' => 1]);
        $manifest = fn () => $this->signedPost('manifest/resolve', ['network_type' => 'wifi', 'app_version' => '1.3.5'], $keys)
            ->assertOk()->assertJsonPath('code', 0);
        $hosts = static fn ($response) => collect($response->json('data.visible_nodes'))->pluck('ingress_host', 'display_name')->all();
        $both = ['Fixture VLESS' => $private, 'Other VLESS' => $safe];
        self::assertSame($both, $hosts($manifest()));
        self::assertSame(array_fill(0, 3, $both), $this->legacyRouteLists(self::DEVICE, self::INSTALL));

        config(['device_trust.enabled' => true]);
        // Read last-good before a successful request can refresh it with an already-filtered response.
        DB::statement('ALTER TABLE v2_sr_provider_grants RENAME TO unavailable_provider_grants');
        $lastGood = $manifest()->assertJsonPath('data.degraded.served_from_cache', true);
        $onlySafe = ['Other VLESS' => $safe];
        self::assertSame($onlySafe, $hosts($lastGood));
        DB::statement('ALTER TABLE unavailable_provider_grants RENAME TO v2_sr_provider_grants');
        self::assertSame(array_fill(0, 3, $onlySafe), $this->legacyRouteLists(self::DEVICE, self::INSTALL));

        $oldMap->update(['ingress_host' => 'old-app-tier.example.test', 'ingress_port' => 8443]);
        // The database now has a safe host; omitting that row here proves this request read the warm static cache.
        $cached = $manifest();
        self::assertArrayNotHasKey('degraded', $cached->json('data'));
        self::assertSame($onlySafe, $hosts($cached));
        app(SmartRouteMetricsService::class)->bumpManifestGeneration();
        $both['Fixture VLESS'] = 'old-app-tier.example.test';
        self::assertSame($both, $hosts($manifest()));
        self::assertSame(array_fill(0, 3, $both), $this->legacyRouteLists(self::DEVICE, self::INSTALL));
    }

    public function testSignedManifestRefreshUpdatesTheExistingDeviceVersionAfterAnUpgrade(): void
    {
        $profile = DB::table('v2_sr_device_profiles')->where('user_id', 7)->where('device_id', self::DEVICE);
        $seat = DB::table('v2_user_devices')->where('user_id', 7)->first();
        DB::statement('ALTER TABLE v2_sr_device_profiles ADD COLUMN behavior_score INTEGER');
        $profile->update(['behavior_score' => 72]);
        $keys = sodium_crypto_sign_keypair();
        $this->signedPost('device/register', [
            'device_id' => self::DEVICE, 'install_id' => self::INSTALL, 'platform' => 'android',
            'network_type' => 'wifi', 'app_version' => '1.3.5',
            'public_key' => base64_encode(sodium_crypto_sign_publickey($keys)),
        ], $keys)->assertOk()->assertJsonPath('code', 0);
        $before = (clone $profile)->first();
        self::assertSame('1.3.5', $before->app_version);

        config(['smartroute.provider.require_device_signature' => 1, 'smartroute.performance.device_touch_throttle_enabled' => 1]);
        $route = 'manifest/resolve';
        $refresh = ['network_type' => 'wifi', 'app_version' => '1.3.6'];
        $this->signedPost($route, $refresh, sodium_crypto_sign_keypair())->assertForbidden();
        DB::table('v2_user')->insert(['id' => 8, 'token' => 'other-test-account', 'banned' => 0]);
        $this->signedPost($route, $refresh, $keys, 'other-test-account')->assertForbidden()
            ->assertJsonPath('code', 'resource.ownership_mismatch');
        foreach (['', str_repeat('x', 21)] as $invalidVersion) {
            $this->signedPost($route, ['network_type' => 'wifi', 'app_version' => $invalidVersion], $keys)
                ->assertStatus(422);
        }
        DB::statement('ALTER TABLE v2_sr_provider_grants RENAME TO unavailable_provider_grants');
        $this->signedPost($route, $refresh, $keys)->assertStatus(503);
        DB::statement('ALTER TABLE unavailable_provider_grants RENAME TO v2_sr_provider_grants');
        self::assertSame('1.3.5', (clone $profile)->value('app_version'));
        $this->signedPost($route, ['network_type' => 'wifi', 'app_version' => '1.3.5'], $keys)
            ->assertOk()->assertJsonPath('code', 0);
        self::assertTrue(Cache::has('sr:device_touch:' . self::DEVICE));
        $this->signedPost($route, $refresh, $keys)->assertOk()
            ->assertJsonPath('data.trust_level', 'trusted')->assertJsonPath('data.behavior_score', 72);
        $after = (clone $profile)->first();
        self::assertSame('1.3.6', $after->app_version);
        foreach (['id', 'install_id', 'public_key', 'status', 'created_at', 'trust_level', 'exposure_tier', 'behavior_score'] as $field) {
            self::assertSame($before->$field, $after->$field, $field);
        }
        self::assertEquals($seat, DB::table('v2_user_devices')->where('user_id', 7)->sole());
        DB::connection()->enableQueryLog();
        $this->signedPost($route, $refresh, $keys)->assertOk()->assertJsonPath('code', 0);
        $writes = array_filter(DB::connection()->getQueryLog(), static fn($q) =>
            stripos($q['query'], 'update "v2_sr_device_profiles"') !== false);
        self::assertCount(0, $writes);
        $profile->update(['status' => 0]);
        $this->signedPost($route, ['network_type' => 'wifi', 'app_version' => '1.3.7'], $keys)->assertForbidden();
        self::assertSame('1.3.6', $profile->value('app_version'));
    }

    private function signedPost(string $suffix, array $body, string $keys, string $token = self::TOKEN)
    {
        $path = 'api/v1/' . AppClientSettings::path() . '/smart-route/' . $suffix;
        $hash = hash('sha256', json_encode($body));
        $timestamp = (string)time();
        $nonce = bin2hex(random_bytes(16));
        $signed = implode("\n", ['POST', $path, $hash, $timestamp, $nonce, self::DEVICE]);
        return $this->postJson('/' . $path, $body, [
            'Authorization' => $token, 'User-Agent' => 'V2Board/' . ($body['app_version'] ?? '1.3.5'),
            'X-Device-Id' => self::DEVICE, 'X-Timestamp' => $timestamp, 'X-Nonce' => $nonce, 'X-Body-Sha256' => $hash,
            'X-Device-Signature' => base64_encode(sodium_crypto_sign_detached($signed, sodium_crypto_sign_secretkey($keys))),
        ]);
    }

    private function runLegacyClient(bool $pilot, bool $tryChallenge): array
    {
        config(['device_trust.enabled' => $pilot]);
        Cache::store('array')->flush();
        DB::beginTransaction();
        try {
            $base = '/api/v1/' . AppClientSettings::path();
            $headers = ['User-Agent' => 'V2Board/1.3.5'];
            if ($tryChallenge) {
                $this->postJson($base . '/device-trust/challenge', [
                    'public_key' => base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair())),
                ], $headers + ['Authorization' => self::TOKEN])->assertStatus(403)
                    ->assertJsonPath('code', 'installation_not_bound');
            }
            $login = $this->postJson($base . '/login', [
                'email' => 'subscriber@example.test', 'password' => 'fixture-password',
                'device_id' => self::DEVICE, 'install_id' => self::INSTALL,
                'app_version' => '1.3.5', 'os_type' => 'windows',
            ], $headers)->assertOk()->assertJsonPath('status', 1)
                ->assertJsonPath('account_status.status_ok', true)
                ->assertJsonPath('devices.current_device_id', self::DEVICE)
                ->assertJsonPath('devices.count', 1)->assertJsonPath('token', self::TOKEN);

            $body = ['platform' => 'windows', 'network_type' => 'wifi', 'app_version' => '1.3.5',
                'device_id' => self::DEVICE, 'install_id' => self::INSTALL];
            $registered = $this->postJson($base . '/smart-route/device/register', $body, $headers + [
                'Authorization' => $login->json('token'), 'X-Nonce' => bin2hex(random_bytes(16)),
                'X-Timestamp' => (string) time(), 'X-Body-Sha256' => hash('sha256', json_encode($body)),
            ])->assertOk()->assertJsonPath('code', 0)->assertJsonPath('data.device_id', self::DEVICE)
                ->assertJsonPath('data.exposure_tier', 'domestic_limited');

            $app = $this->get($base . '/subscribe?' . http_build_query([
                'token' => self::TOKEN, 'device_id' => self::DEVICE,
            ]), $headers)->assertOk()->assertHeader('X-Encrypted', '1')->assertHeader('X-Encrypt-Method', 'AES-128-CBC');
            self::assertSame($login->json('configs'), $app->getContent());
            $yaml = openssl_decrypt($app->getContent(), 'aes-128-cbc', self::AES_KEY, 0, self::AES_IV);
            $proxy = collect(Yaml::parse($yaml)['proxies'])->firstWhere('name', 'Fixture VLESS');
            self::assertSame('old-app-tier.example.test', $proxy['server']);
            self::assertSame(8443, $proxy['port']);
            self::assertSame(self::UUID, $proxy['uuid']);

            $thirdParty = $this->get('/api/v1/client/subscribe?token=' . self::TOKEN)->assertOk();
            $uri = trim(base64_decode($thirdParty->getContent(), true));
            self::assertSame('public-sub.example.test', parse_url($uri, PHP_URL_HOST));
            self::assertSame(self::UUID, parse_url($uri, PHP_URL_USER));
            self::assertSame(1, DB::table('v2_subscribe_log')->where('user_id', 7)->count());
            $device = DB::table('v2_user_devices')->where('user_id', 7)->first();
            $profile = DB::table('v2_sr_device_profiles')->where('user_id', 7)->first();
            self::assertSame('1.3.5', $device->app_version);
            self::assertSame('1.3.5', $profile->app_version);
            self::assertSame(1, (int) $device->status);
            self::assertSame(1, (int) $profile->status);
            self::assertSame(0, DB::table('v2_dt_challenges')->count());
            self::assertSame(0, DB::table('v2_dt_credentials')->count());
            return [$login->json(), Arr::except($registered->json(), ['server_time']), $app->getContent(),
                $app->headers->get('subscription-userinfo'), $uri, $device->device_id,
                $profile->install_id, $profile->trust_level, $profile->exposure_tier];
        } finally {
            DB::rollBack();
        }
    }

    private function createLegacyFixture(): void
    {
        DB::unprepared('
            CREATE TABLE v2_user (id INTEGER PRIMARY KEY, email TEXT, password TEXT, uuid TEXT, token TEXT,
                plan_id INTEGER, group_id INTEGER, device_limit INTEGER, transfer_enable INTEGER,
                expired_at INTEGER, u INTEGER, d INTEGER, banned INTEGER, last_login_at INTEGER, updated_at INTEGER);
            CREATE TABLE v2_plan (id INTEGER PRIMARY KEY, name TEXT);
            CREATE TABLE v2_order (user_id INTEGER, period TEXT, total_amount INTEGER, trade_no TEXT, status INTEGER, updated_at INTEGER);
            CREATE TABLE v2_invite_code (user_id INTEGER, code TEXT, status INTEGER);
            CREATE TABLE v2_user_devices (id INTEGER PRIMARY KEY, user_id INTEGER, device_id TEXT, status INTEGER,
                device_name TEXT, device_model TEXT, os_type TEXT, os_version TEXT, app_version TEXT, last_active_at INTEGER,
                last_ip TEXT, updated_at INTEGER, created_at INTEGER, UNIQUE(user_id, device_id));
            CREATE TABLE v2_sr_device_profiles (id INTEGER PRIMARY KEY, device_id TEXT UNIQUE, user_id INTEGER, install_id TEXT,
                status INTEGER, trust_level TEXT, exposure_tier TEXT, cooldown_until INTEGER, platform TEXT, app_version TEXT,
                os_version TEXT, device_model TEXT, public_key TEXT, client_capabilities TEXT, environment_class TEXT,
                first_network_type TEXT, last_network_type TEXT, last_active_at INTEGER, last_ip TEXT, last_client_ip TEXT,
                last_request_ip TEXT, last_ip_source TEXT, last_client_ip_at INTEGER, created_at INTEGER, updated_at INTEGER);
            CREATE TABLE v2_sr_provider_grants (id INTEGER PRIMARY KEY, grant_id TEXT, user_id INTEGER, device_id TEXT,
                exposure_tier TEXT, provider_package_id INTEGER, max_fetch_count INTEGER, fetched_count INTEGER,
                last_fetched_at INTEGER, expires_at INTEGER, status TEXT, created_at INTEGER, updated_at INTEGER);
            CREATE TABLE v2_sr_ingress_map (status INTEGER, server_type TEXT, server_id INTEGER, exposure_tier TEXT,
                ingress_host TEXT, ingress_port INTEGER);
            CREATE TABLE v2_server_v2node (id INTEGER PRIMARY KEY, sort INTEGER, show INTEGER, group_id TEXT,
                name TEXT, tags TEXT, host TEXT, port INTEGER, parent_id INTEGER, protocol TEXT, network TEXT, tls INTEGER,
                flow TEXT, network_settings TEXT, created_at INTEGER, updated_at INTEGER);
            CREATE TABLE v2_subscribe_log (user_id INTEGER, email TEXT, ip TEXT, "as" TEXT, isp TEXT, country TEXT,
                city TEXT, user_agent TEXT, created_at TEXT);
            CREATE TABLE v2_subscription_analysis_settings (id INTEGER, marked_host_rule TEXT);
        ');
        foreach (['shadowsocks', 'vmess', 'trojan', 'tuic', 'hysteria', 'vless', 'anytls'] as $protocol) {
            DB::statement("CREATE TABLE v2_server_{$protocol} (id INTEGER PRIMARY KEY, sort INTEGER, show INTEGER DEFAULT 1)");
        }
        DB::table('v2_user')->insert([
            'id' => 7, 'email' => 'subscriber@example.test', 'password' => password_hash('fixture-password', PASSWORD_BCRYPT),
            'uuid' => self::UUID, 'token' => self::TOKEN, 'plan_id' => 1, 'group_id' => 2,
            'device_limit' => 1, 'transfer_enable' => 1000, 'u' => 11, 'd' => 22, 'banned' => 0,
        ]);
        DB::table('v2_plan')->insert(['id' => 1, 'name' => 'Legacy plan']);
        DB::table('v2_invite_code')->insert(['user_id' => 7, 'code' => 'old-code', 'status' => 0]);
        DB::table('v2_user_devices')->insert(['user_id' => 7, 'device_id' => self::DEVICE, 'status' => 1, 'app_version' => '1.3.2']);
        DB::table('v2_sr_device_profiles')->insert(['user_id' => 7, 'device_id' => self::DEVICE, 'install_id' => self::INSTALL,
            'status' => 1, 'trust_level' => 'trusted', 'exposure_tier' => 'domestic_limited', 'first_network_type' => 'wifi',
            'app_version' => '1.3.2', 'created_at' => 1600000000]);
        DB::table('v2_server_v2node')->insert(['id' => 5, 'name' => 'Fixture VLESS', 'protocol' => 'vless', 'network' => 'tcp',
            'tls' => 1, 'group_id' => '[2]', 'tags' => '["TEST"]', 'sort' => 1, 'show' => 1,
            'host' => 'public-sub.example.test', 'port' => 443, 'created_at' => 1600000000, 'updated_at' => 1600000000]);
        DB::table('v2_sr_ingress_map')->insert(['status' => 1, 'server_type' => 'v2node', 'server_id' => 5,
            'exposure_tier' => 'domestic_limited', 'ingress_host' => 'old-app-tier.example.test', 'ingress_port' => 8443]);
    }
}
