<?php

namespace Tests\Feature;

use App\Jobs\TrafficFetchJob;
use App\Services\AppClient\AppClientSettings;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Executable contract for both clients. All identities and database contents are synthetic. */
class DeviceTrustHandshakeTest extends TestCase
{
    private const NODE = '/api/v1/device-trust/node/';
    private const AT = 1800000000;
    private $appPath;
    private $nodeHeaders;
    private $legacyNode;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::createFromTimestamp(self::AT));
        $this->appPath = '/api/v1/' . AppClientSettings::path();
        $nodeSecret = bin2hex(random_bytes(32));
        $this->nodeHeaders = ['Authorization' => 'Bearer ' . $nodeSecret, 'X-Node-Id' => '7'];
        config([
            'database.default' => 'contract',
            'database.connections.contract' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'app.key' => 'base64:' . base64_encode(random_bytes(32)),
            'cache.default' => 'array',
            'v2board.server_token' => 'legacy-integration-only',
            'device_trust.enabled' => false,
            'device_trust.test_user_ids' => [41, 42],
            'device_trust.nodes' => [7 => ['token' => $nodeSecret, 'l0_host' => '127.0.0.1', 'l0_port' => 10809]],
        ]);
        $this->legacyNode = '/api/v1/server/UniProxy/%s?node_type=v2node&node_id=7&token=legacy-integration-only';
        Schema::create('v2_user', function (Blueprint $t) {
            $t->integer('id')->primary();
            $t->string('token');
            $t->string('uuid');
            foreach (['device_limit','group_id','u','d','transfer_enable','banned','speed_limit'] as $field) {
                $t->integer($field)->default(0);
            }
            $t->integer('expired_at')->nullable();
        });
        Schema::create('v2_user_devices', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('user_id');
            $t->string('device_id');
            $t->integer('status');
            $t->unique(['user_id','device_id']);
        });
        Schema::create('v2_server_v2node', function (Blueprint $t) {
            $t->integer('id')->primary();
            $t->string('group_id');
            $t->string('protocol');
            $t->string('network');
            $t->integer('tls');
            $t->integer('rate');
        });
        DB::table('v2_server_v2node')->insert([
            'id'=>7, 'group_id'=>'[9]', 'protocol'=>'vless', 'network'=>'tcp', 'tls'=>0, 'rate'=>2,
        ]);
        foreach ([41,42,43] as $id) {
            DB::table('v2_user')->insert([
                'id'=>$id, 'token'=>"acct-$id", 'uuid'=>sprintf('00000000-0000-4000-8000-%012d', $id),
                'group_id'=>9, 'device_limit'=>10, 'transfer_enable'=>100000,
            ]);
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        DB::purge('contract');
        parent::tearDown();
    }

    private function migratePilot(): void
    {
        require_once database_path('migrations/2026_12_07_000001_create_device_trust_pilot.php');
        (new \CreateDeviceTrustPilot())->up();
    }

    public function test_old_client_and_node_replies_are_unchanged_with_and_without_pilot_tables()
    {
        $legacy = function () {
            $status = $this->postJson($this->appPath . '/checkStatus', ['token'=>'acct-43'])->assertOk();
            $bad = $this->postJson($this->appPath . '/checkStatus', ['token'=>'unknown'])->assertStatus(500);
            $users = $this->getJson(sprintf($this->legacyNode, 'user'))->assertOk();
            return [$status->json(), $bad->json(), $users->json()];
        };
        $before = $legacy();
        $this->assertSame(1, $before[0]['status']);
        $this->assertCount(3, $before[2]['users']);
        foreach (['challenge','config'] as $path) {
            $this->postJson($this->appPath . '/device-trust/' . $path)->assertNotFound();
        }
        foreach (['sync','ack','usage'] as $path) {
            $this->postJson(self::NODE . $path)->assertNotFound();
        }
        $this->migratePilot();
        config(['device_trust.enabled'=>true]);
        $this->postJson($this->appPath . '/device-trust/challenge', [], ['Authorization'=>'acct-43'])->assertNotFound();
        $this->assertSame($before, $legacy());
    }

    public function test_signed_multi_node_refresh_batches_policy_and_model_reads_without_reusing_stale_access(): void
    {
        $this->migratePilot();
        require_once database_path('migrations/2026_12_07_000003_create_device_trust_policies.php');
        (new \CreateDeviceTrustPolicies())->up();
        $nodes = [];
        foreach ([10, 9, 8, 7] as $id) {
            $nodes[$id] = ['token' => bin2hex(random_bytes(32)), 'l0_host' => '127.0.0.1',
                'l0_port' => 25000 + $id, 'lease_seconds' => $id * 10];
            DB::table('v2_server_v2node')->updateOrInsert(['id' => $id], [
                'protocol' => 'vless', 'network' => 'tcp', 'group_id' => '[9]', 'tls' => (int)($id === 8), 'rate' => 1,
            ]);
        }
        config(['device_trust.enabled' => true, 'device_trust.nodes' => $nodes]);
        $policy = app(\App\Services\DeviceTrust\DeviceTrustPolicyService::class);
        $settings = $policy->adminSettings()['settings'];
        $settings['enabled'] = true;
        $settings['tiers']['L1']['enabled'] = true;
        foreach (array_keys($nodes) as $id) {
            $settings['entries'][] = ['node_id' => $id, 'tier' => 'L1', 'host' => '127.0.0.1', 'port' => 26000 + $id,
                'sni' => $id === 8 ? 'tls.example.test' : null];
        }
        $settings['entries'][] = ['node_id' => 8, 'tier' => 'L0', 'host' => 'low.example.test', 'port' => 443, 'sni' => null];
        $saved = $policy->save($settings, 0);
        $pair = sodium_crypto_sign_keypair();
        $install = hash('sha256', sodium_crypto_sign_publickey($pair));
        DB::table('v2_user_devices')->insert(['user_id' => 41, 'status' => 1, 'device_id' => $install]);
        $this->requestConfig(41, $pair, true)->assertStatus(202);
        foreach ($nodes as $id => $node) {
            $headers = ['Authorization' => 'Bearer ' . $node['token'], 'X-Node-Id' => (string)$id];
            $snapshot = $this->postJson(self::NODE . 'sync', [], $headers)->assertOk()->json();
            $this->postJson(self::NODE . 'ack', ['revision' => $snapshot['revision'], 'digest' => $snapshot['digest'],
                'loaded_count' => count($snapshot['credentials'])], $headers)->assertOk();
        }
        $credential = DB::table('v2_dt_credentials')->value('id');
        DB::table('v2_dt_usage_records')->insert(['batch_pk' => 1, 'node_id' => 7,
            'sample_id' => (string)Str::uuid(), 'sample_sha256' => str_repeat('a', 64),
            'credential_id' => $credential, 'generation' => 1, 'account_id' => 41, 'install_id' => $install,
            'protocol' => 'vless', 'started_at' => self::AT, 'ended_at' => self::AT + 1, 'rule_version' => 2,
            'bytes_up' => 0, 'bytes_down' => 8, 'observations' => json_encode([['service_id' => str_repeat('b', 64),
                'bytes_up' => 0, 'bytes_down' => 8, 'active' => []]])]);
        Carbon::setTestNow(Carbon::createFromTimestamp(self::AT + 2));
        // Two live grants remain in the DB but lose eligibility at their group and transport gates.
        DB::table('v2_server_v2node')->where('id', 9)->update(['group_id' => '[91]']);
        DB::table('v2_server_v2node')->where('id', 10)->update(['network' => 'ws']);

        $db = DB::connection();
        $db->enableQueryLog();
        try {
            $db->flushQueryLog();
            $config = $this->requestConfig(41, $pair, true)->assertOk()->json('data');
            $queries = array_column($db->getQueryLog(), 'query');
        } finally {
            $db->disableQueryLog();
        }
        self::assertSame('L1', $config['tier']);
        self::assertSame(['V2Node 7', 'V2Node 8'], array_column($config['proxies'], 'name'));
        self::assertSame([26007, 26008], array_column($config['proxies'], 'port'));
        self::assertSame(self::AT + 70, $config['valid_until']);
        self::assertSame('tls.example.test', $config['proxies'][1]['servername']);
        self::assertFalse($config['proxies'][1]['skip-cert-verify']);
        $reads = [];
        foreach (['v2_dt_policy', 'v2_server_v2node'] as $table) {
            $reads[$table] = count(preg_grep('/\bfrom "' . $table . '"/i', $queries));
        }
        self::assertSame(['v2_dt_policy' => 1, 'v2_server_v2node' => 1], $reads);

        $legacy = $this->requestConfig(41, $pair)->assertOk()->json('data');
        self::assertSame('L0', $legacy['tier']);
        self::assertSame([25007, 443], array_column($legacy['proxies'], 'port'));
        self::assertSame('low.example.test', $legacy['proxies'][1]['servername']);
        $settings['tiers']['L1']['days'] = 2;
        $policy->save($settings, $saved['revision']);
        $this->requestConfig(41, $pair, true)->assertOk()->assertJsonPath('data.tier', 'L0');
        Carbon::setTestNow(Carbon::createFromTimestamp(self::AT + 69));
        $crossedExpiry = false;
        DB::listen(function ($query) use (&$crossedExpiry) {
            // Simulate time spent measuring evidence that crosses the first node's ACK expiry.
            if (!$crossedExpiry && str_contains($query->sql, 'from "v2_dt_usage_records"')) {
                Carbon::setTestNow(Carbon::createFromTimestamp(self::AT + 70));
                $crossedExpiry = true;
            }
        });
        $remaining = $this->requestConfig(41, $pair, true)->assertOk()->json('data');
        self::assertTrue($crossedExpiry);
        self::assertSame(['V2Node 8'], array_column($remaining['proxies'], 'name'));
        self::assertSame(self::AT + 80, $remaining['valid_until']);
        DB::table('v2_dt_credentials')->where('id', $credential)->update(['generation' => 2]);
        $this->requestConfig(41, $pair, true)->assertStatus(202)->assertJsonPath('code', 'node_pending');
    }

    private function requestConfig(int $id, string $pair, bool $supportsTiers = false)
    {
        $auth = ['Authorization'=>"acct-$id"];
        if ($supportsTiers) {
            $auth['X-Device-Trust-Tiers'] = '1';
        }
        $key = ['public_key'=>base64_encode(sodium_crypto_sign_publickey($pair))];
        $route = $this->appPath . '/device-trust/';
        $challenge = $this->postJson($route . 'challenge', $key, $auth)->assertOk()->json('data');
        $proof = base64_encode(sodium_crypto_sign_detached($challenge['message'], sodium_crypto_sign_secretkey($pair)));
        return $this->postJson($route . 'config', $key + [
            'challenge_id'=>$challenge['challenge_id'], 'signature'=>$proof,
        ], $auth);
    }

    public function test_installation_evidence_controls_entry_rotation_and_never_changes_account_quota()
    {
        $this->migratePilot();
        require_once database_path('migrations/2026_12_07_000003_create_device_trust_policies.php');
        (new \CreateDeviceTrustPolicies())->up();
        config(['device_trust.enabled' => true]);
        $policy = app(\App\Services\DeviceTrust\DeviceTrustPolicyService::class);
        $settings = $policy->adminSettings()['settings'];
        $settings['enabled'] = true;
        foreach (['L1' => 1, 'L2' => 2, 'L3' => 3] as $tier => $services) {
            $settings['tiers'][$tier] = [
                'enabled' => true, 'days' => 1, 'services' => $services, 'bytes' => 1, 'active_seconds' => 0,
            ];
            $settings['entries'][] = ['tier' => $tier, 'node_id' => 7, 'host' => '127.0.0.1',
                'port' => 24000 + $services, 'sni' => null];
        }
        $saved = $policy->save($settings, 0);
        $this->assertSame(2, $saved['rule_version']);
        $first = sodium_crypto_sign_keypair();
        $second = sodium_crypto_sign_keypair();
        foreach ([[41,$first], [42,$first], [41,$second]] as [$account,$key]) {
            DB::table('v2_user_devices')->insert(['user_id' => $account, 'status' => 1,
                'device_id' => hash('sha256', sodium_crypto_sign_publickey($key))]);
            $this->requestConfig($account, $key, true)->assertStatus(202);
        }
        $ack = function ($snap) {
            return $this->postJson(self::NODE . 'ack', ['revision' => $snap['revision'],
                'digest' => $snap['digest'], 'loaded_count' => count($snap['credentials'])], $this->nodeHeaders);
        };
        $old = $this->postJson(self::NODE . 'sync', [], $this->nodeHeaders)->assertOk()->json();
        $this->assertArrayNotHasKey('observation_policy', $old);
        $ack($old)->assertOk();
        $tierConfig = function ($account, $key, $tier, $port) {
            return $this->requestConfig($account, $key, true)->assertOk()->assertJsonPath('data.tier', $tier)
                ->assertJsonPath('data.proxies.0.port', $port)->json('data');
        };
        $shared = $tierConfig(41, $first, 'L0', 10809);
        $other = $tierConfig(42, $first, 'L0', 10809);
        $headers = $this->nodeHeaders + ['X-Observation-Policy' => '1'];
        $sync = fn() => $this->postJson(self::NODE . 'sync', [], $headers)->assertOk()->json();
        $offered = $sync();
        // Change classification before ACK. A node cannot ACK its previous view.
        $settings['groups'] = [['key'=>'probe', 'name'=>'Probe', 'weight_percent'=>0,
            'domains'=>['speed.example.test'], 'ips'=>[]]];
        $saved = $policy->save($settings, $saved['revision']);
        $ack($offered)->assertStatus(409);
        $snap = $sync();
        $this->assertSame(3, $snap['observation_policy']['rule_version']);
        $started = self::AT + 1;
        Carbon::setTestNow(Carbon::createFromTimestamp($started));
        $ack($snap)->assertOk();
        Carbon::setTestNow(Carbon::createFromTimestamp($started + 5));
        $siteKey = base64_decode($snap['observation_policy']['hmac_key']);
        $make = function ($credential, $service, $seq) use ($started) {
            return ['sample_id' => sprintf('10000000-0000-4000-8000-%012d',$seq),
                'credential_id' => $credential, 'generation' => 1, 'protocol' => 'vless',
                'started_at' => $started, 'ended_at' => $started + 1,
                'bytes_up' => 5, 'bytes_down' => 5, 'rule_version' => 3,
                'observations' => [['service_id' => $service, 'bytes_up' => 5, 'bytes_down' => 5, 'active' => []]]];
        };
        $batch = ['schema_version' => 1, 'batch_id' => '10000000-0000-4000-8000-000000000010',
            'records' => [$make($shared['credential_id'], hash_hmac('sha256','domain:one.test',$siteKey),1),
                $make($other['credential_id'], hash_hmac('sha256','domain:two.test',$siteKey),2),
                $make($shared['credential_id'], $snap['observation_policy']['groups'][0]['service_id'],3)]];
        $preAck = $batch;
        $preAck['records'][0]['started_at'] = self::AT;
        $this->postJson(self::NODE . 'usage', $preAck, $this->nodeHeaders)->assertStatus(422)
            ->assertJsonPath('error', 'node_outside_rule_grant');
        $this->postJson(self::NODE . 'usage', $batch, $this->nodeHeaders)->assertOk()->assertJsonPath('records_inserted',3);
        $this->postJson(self::NODE . 'usage', $batch, $this->nodeHeaders)->assertOk()->assertJsonPath('records_inserted',0);
        $tierConfig(41, $first, 'L2', 24002);
        $tierConfig(42, $first, 'L2', 24002);
        $tierConfig(41, $second, 'L0', 10809);
        $this->requestConfig(41, $first)->assertOk()->assertJsonPath('data.tier','L0');
        $metrics = app(\App\Services\DeviceTrust\InstallRatingService::class)->evaluate($shared['install_id']);
        $this->assertSame(['days'=>1,'services'=>2,'bytes'=>20,'active_seconds'=>0], $metrics['metrics']);
        $settings['tiers']['L2']['days'] = 30;
        $settings['entries'][1]['port'] = 25002; // Newly rotated protected address.
        $adminRoute = collect(app('router')->getRoutes()->getRoutes())->first(function ($route) {
            return str_ends_with($route->uri(), '/device-trust/install/restriction');
        })->uri();
        \Illuminate\Support\Facades\Cache::forever('test-admin', ['id' => 99, 'is_admin' => 1]);
        $admin = ['Authorization' => 'test-admin'];
        $draft = ['revision' => $saved['revision'], 'settings' => $settings];
        $preview = '/' . dirname($adminRoute) . '/' . $shared['install_id'] . '/rating/preview';
        $this->postJson($preview, $draft, $admin)->assertOk()
            ->assertJsonPath('data.current.tier', 'L2')->assertJsonPath('data.preview.tier', 'L1')
            ->assertJsonPath('data.preview.levels.L2.shortfall.days', 29);
        $this->assertSame($saved['revision'], $policy->adminSettings()['revision']);
        $tierConfig(41, $first, 'L2', 24002);
        $tierConfig(41, $second, 'L0', 10809);
        $saved = $this->postJson('/' . dirname($adminRoute, 2) . '/policy', $draft, $admin)
            ->assertOk()->json('data');
        $this->assertSame(3, $saved['rule_version']);
        $tierConfig(41, $first, 'L1', 24001);
        $tierConfig(41, $second, 'L0', 10809);
        $settings['tiers']['L2']['days'] = 1;
        $policy->save($settings, $saved['revision']);
        $tierConfig(42, $first, 'L2', 25002);
        require_once database_path('migrations/2026_12_07_000005_create_device_trust_restrictions.php');
        (new \CreateDeviceTrustRestrictions())->up();
        $action = ['install_id' => $shared['install_id'], 'revision' => 0, 'restricted' => true, 'reason' => 'manual review'];
        $this->postJson('/' . $adminRoute, $action, $admin)->assertOk()->assertJsonPath('data.revision', 1);
        $tierConfig(41, $first, 'L0', 10809);
        $tierConfig(42, $first, 'L0', 10809);
        $action = array_replace($action, ['revision' => 1, 'restricted' => false, 'reason' => 'review complete']);
        $this->postJson('/' . $adminRoute, $action, $admin)->assertOk()->assertJsonPath('data.revision', 2);
        $tierConfig(42, $first, 'L2', 25002);
        $this->assertSame(0, (int)DB::table('v2_user')->sum('u'));
        $this->assertSame(0, (int)DB::table('v2_user')->sum('d'));
    }

    public static function recoveryProviders(): array
    {
        return ['independent attestor' => ['fixture'], 'Android identifier' => ['android_ssaid_v1'],
            'Windows identifier' => ['windows_hwid_v1']];
    }

    /** @dataProvider recoveryProviders */
    public function test_full_seat_hardware_recovery_keeps_the_source_hold_and_history_across_accounts(string $provider)
    {
        $this->migratePilot();
        require_once database_path('migrations/2026_12_07_000003_create_device_trust_policies.php');
        require_once database_path('migrations/2026_12_07_000006_create_device_trust_hardware.php');
        require_once database_path('migrations/2026_12_07_000007_create_device_trust_source_events.php');
        require_once database_path('migrations/2026_12_07_000009_create_device_trust_hardware_takeovers.php');
        (new \CreateDeviceTrustPolicies())->up();
        (new \CreateDeviceTrustHardware())->up();
        (new \CreateDeviceTrustSourceEvents())->up();
        (new \CreateDeviceTrustHardwareTakeovers())->up();
        // This key represents an independent test attestor. This test makes no platform hardware claim.
        $authority = sodium_crypto_sign_keypair();
        $sign = static fn($pair, $message) => base64_encode(sodium_crypto_sign_detached($message, sodium_crypto_sign_secretkey($pair)));
        $pub = static fn($pair) => base64_encode(sodium_crypto_sign_publickey($pair));
        config(['device_trust.enabled' => true, 'device_trust_sources.enabled' => true,
            'device_trust_sources.min_overlap_seconds' => 2, 'device_trust_sources.hold_seconds' => 60,
            'device_trust_hardware.enabled' => true, 'device_trust_hardware.site_id' => 'joint-test',
            'device_trust_hardware.id_key' => base64_encode(random_bytes(32)), 'device_trust_hardware.android_ssaid_recovery' => true,
            'device_trust_hardware.windows_hwid_recovery' => true,
            'device_trust_hardware.providers' => ['fixture' => $pub($authority)]]);
        $policy = app(\App\Services\DeviceTrust\DeviceTrustPolicyService::class);
        $settings = $policy->adminSettings()['settings'];
        $settings['enabled'] = true;
        $settings['tiers']['L2'] = ['enabled' => true, 'days' => 1, 'services' => 1, 'bytes' => 1, 'active_seconds' => 0];
        $settings['entries'][] = ['node_id' => 7, 'tier' => 'L2', 'host' => '127.0.0.1', 'port' => 25002, 'sni' => null];
        $settings['tiers']['L3'] = $settings['tiers']['L2'];
        $settings['entries'][] = ['node_id' => 7, 'tier' => 'L3', 'host' => '127.0.0.1', 'port' => 25003, 'sni' => null];
        $saved = $policy->save($settings, 0);
        $old = sodium_crypto_sign_keypair();
        $reinstalled = sodium_crypto_sign_keypair();
        $fresh = sodium_crypto_sign_keypair();
        $owner = hash('sha256', sodium_crypto_sign_publickey($old));
        DB::table('v2_user')->update(['device_limit' => 1]);
        foreach ([41, 42] as $id) {
            DB::table('v2_user_devices')->insert(['user_id' => $id, 'device_id' => $owner, 'status' => 1]);
        }
        $auth = ['Authorization' => 'acct-41'];
        $base = $this->appPath . '/device-trust/';
        $bind = function ($pair, $state, $label = 'original device') use ($pub, $sign, $provider, $authority, $base, $auth) {
            $key = ['provider' => $provider, 'public_key' => $pub($pair)];
            $challenge = $this->postJson($base . 'hardware/challenge', $key, $auth)->assertOk()->json('data');
            $subject = hash('sha256', $label);
            $signed = $challenge['message'] . "\n" . $subject;
            $proof = ['challenge_id' => $challenge['challenge_id'], 'subject' => $subject, 'signature' => $sign($pair, $signed)];
            if ($provider === 'fixture') {
                $proof['attestor_signature'] = $sign($authority, $signed);
            }
            return $this->postJson($base . 'hardware/bind', $key + $proof, $auth)
                ->assertOk()->assertJsonPath('data.state', $state)->json('data.device_id');
        };
        $device = $bind($old, 'registered');
        $this->assertMatchesRegularExpression('/^DVE_[0-9a-f]{64}$/D', $device);
        foreach ([41, 42] as $id) {
            $this->requestConfig($id, $old, true)->assertStatus(202);
        }
        $ack = function () {
            $snapshot = $this->postJson(self::NODE . 'sync', [], $this->nodeHeaders + ['X-Observation-Policy' => '1'])->assertOk()->json();
            $this->postJson(self::NODE . 'ack', ['revision' => $snapshot['revision'], 'digest' => $snapshot['digest'],
                'loaded_count' => count($snapshot['credentials'])], $this->nodeHeaders)->assertOk();
        };
        $ack();
        $credential = $this->requestConfig(41, $old, true)->assertOk()->json('data.credential_id');
        $setClock = static fn($delta) => Carbon::setTestNow(Carbon::createFromTimestamp(self::AT + $delta));
        $setClock(3);
        $usage = ['sample_id' => 'ab000000-0000-4000-8000-000000000001', 'credential_id' => $credential, 'generation' => 1,
            'protocol' => 'vless', 'rule_version' => 2, 'started_at' => self::AT, 'ended_at' => self::AT + 1,
            'bytes_up' => 0, 'bytes_down' => 32, 'observations' => [['service_id' => hash('sha256', 'fixture service'),
                'bytes_up' => 0, 'bytes_down' => 32, 'active' => []]]];
        $this->postJson(self::NODE . 'usage', ['schema_version' => 1, 'batch_id' => 'ab000000-0000-4000-8000-000000000002',
            'records' => [$usage]], $this->nodeHeaders)->assertOk()->assertJsonPath('records_inserted', 1);
        $original = $this->requestConfig(42, $old, true)->assertOk()->assertJsonPath('data.tier', 'L3')->json('data');
        $this->assertSame($device, $bind($reinstalled, 'recovered'));
        $this->postJson($base . 'challenge', ['public_key' => $pub($old)], $auth)->assertForbidden();
        $pending = $this->requestConfig(42, $reinstalled, true)->assertStatus(202)->json('data');
        $this->assertArrayNotHasKey('proxies', $pending);
        $ack();
        $this->requestConfig(41, $reinstalled, true)->assertOk()->assertJsonPath('data.tier', 'L3');
        $new = $this->requestConfig(42, $reinstalled, true)->assertOk()->assertJsonPath('data.tier', 'L3')
            ->assertJsonPath('data.proxies.0.port', 25003)->assertJsonPath('data.generation', 2)->json('data');
        $this->assertNotSame($original['proxies'][0]['uuid'], $new['proxies'][0]['uuid']);
        $settings['tiers']['L3']['days'] = 30;
        $policy->save($settings, $saved['revision']);
        $this->requestConfig(42, $reinstalled, true)->assertOk()->assertJsonPath('data.tier', 'L2')
            ->assertJsonPath('data.proxies.0.port', 25002);
        $overlap = function (int $gen, int $start) use ($credential) {
            $rows = [];
            foreach (['CN-BJ', 'CN-GD'] as $region) {
                $rows[] = ['sample_id' => (string)\Illuminate\Support\Str::uuid(), 'credential_id' => $credential,
                    'generation' => $gen, 'started_at' => self::AT + $start, 'ended_at' => self::AT + $start + 2,
                    'source_tag' => hash('sha256', 'synthetic source ' . $region), 'region' => $region];
            }
            $this->postJson(self::NODE . 'source-activity', ['schema_version' => 1, 'records' => $rows], $this->nodeHeaders)
                ->assertOk()->assertJsonPath('records_inserted', 2);
        };
        $setClock(6);
        $overlap(2, 4);
        $ack();
        $this->requestConfig(41, $reinstalled, true)->assertOk()->assertJsonPath('data.tier', 'L2')->assertJsonPath('data.generation', 3);
        $setClock(10);
        $overlap(3, 8);
        $ack();
        $this->requestConfig(42, $reinstalled, true)->assertOk()->assertJsonPath('data.tier', 'L0');
        $this->assertSame($device, $bind($fresh, 'recovered'));
        $this->postJson($base . 'challenge', ['public_key' => $pub($reinstalled)], $auth)->assertForbidden();
        $ack();
        foreach ([41, 42] as $id) {
            $this->requestConfig($id, $fresh, true)->assertOk()->assertJsonPath('data.tier', 'L0');
        }
        $setClock(71);
        foreach ([41, 42] as $id) {
            $this->requestConfig($id, $fresh, true)->assertOk()->assertJsonPath('data.tier', 'L2');
        }
        $this->assertSame(2, DB::table('v2_user_devices')->count());
        $this->assertSame(1, DB::table('v2_dt_usage_records')->where('install_id', $owner)->count());
        $this->assertSame(2, DB::table('v2_dt_credentials')->where('install_id', $owner)->count());
        $this->assertSame(0, (int)DB::table('v2_user')->sum('d'));

        // Even with an admitted second seat, another device cannot borrow the first device's node evidence.
        $otherPhone = sodium_crypto_sign_keypair();
        DB::table('v2_user')->where('id', 41)->update(['device_limit' => 2]);
        DB::table('v2_user_devices')->insert(['user_id' => 41, 'device_id' => hash('sha256', sodium_crypto_sign_publickey($otherPhone)), 'status' => 1]);
        $this->assertNotSame($device, $bind($otherPhone, 'registered', 'other device'));
        $this->requestConfig(41, $otherPhone, true)->assertStatus(202);
        $ack();
        $this->requestConfig(41, $otherPhone, true)->assertOk()->assertJsonPath('data.tier', 'L0')->assertJsonPath('data.proxies.0.port', 10809);
        $this->requestConfig(41, $fresh, true)->assertOk()->assertJsonPath('data.tier', 'L2');
        $setClock(91 * 86400);
        $afterInactivity = sodium_crypto_sign_keypair();
        $this->assertSame($device, $bind($afterInactivity, 'recovered'));
        $ack();
        $this->requestConfig(41, $afterInactivity, true)->assertOk()->assertJsonPath('data.tier', 'L0')
            ->assertJsonPath('data.proxies.0.port', 10809);
    }

    public function test_removing_an_account_stops_signing_and_keeps_late_usage_through_the_last_ack(): void
    {
        $this->migratePilot();
        config(['device_trust.enabled' => true]);
        $pair = sodium_crypto_sign_keypair();
        $install = hash('sha256', sodium_crypto_sign_publickey($pair));
        foreach ([41, 42] as $account) {
            DB::table('v2_user_devices')->insert(['user_id' => $account, 'device_id' => $install, 'status' => 1]);
            $this->requestConfig($account, $pair)->assertStatus(202);
        }
        $sync = fn() => $this->postJson(self::NODE . 'sync', [], $this->nodeHeaders)->assertOk()->json();
        $ack = fn(array $snapshot) => $this->postJson(self::NODE . 'ack', [
            'revision' => $snapshot['revision'], 'digest' => $snapshot['digest'],
            'loaded_count' => count($snapshot['credentials']),
        ], $this->nodeHeaders);
        $original = $sync();
        $ack($original)->assertOk();
        $removed = $this->requestConfig(41, $pair)->assertOk()->json('data.credential_id');
        $retained = $this->requestConfig(42, $pair)->assertOk()->json('data.credential_id');
        $pending = $sync();

        Carbon::setTestNow(Carbon::createFromTimestamp(self::AT + 5));
        config(['device_trust.test_user_ids' => [42]]);
        foreach (['challenge', 'config'] as $route) {
            $this->postJson($this->appPath . '/device-trust/' . $route, [], ['Authorization' => 'acct-41'])
                ->assertNotFound()->assertJsonPath('code', 'feature_unavailable');
        }
        $ack($pending)->assertStatus(409)->assertJsonPath('error', 'snapshot_changed');
        $next = $sync();
        self::assertSame([42], array_column($next['credentials'], 'account_id'));
        $ack($next)->assertOk();
        $this->requestConfig(42, $pair)->assertOk()->assertJsonPath('data.credential_id', $retained);

        Carbon::setTestNow(Carbon::createFromTimestamp(self::AT + 10));
        $report = function ($credential, int $from, int $to) {
            $sample = ['sample_id' => (string)Str::uuid(), 'credential_id' => (string)$credential,
                'generation' => 1, 'protocol' => 'vless', 'started_at' => self::AT + $from, 'ended_at' => self::AT + $to,
                'bytes_up' => 11, 'bytes_down' => 17, 'rule_version' => 1, 'observations' => []];
            return ['schema_version' => 1, 'batch_id' => (string)Str::uuid(), 'records' => [$sample]];
        };
        $send = fn($batch) => $this->postJson(self::NODE . 'usage', $batch, $this->nodeHeaders);
        $oldUsage = $report($removed, 1, 5);
        $send($oldUsage)->assertOk()->assertJsonPath('records_inserted', 1);
        $send($oldUsage)->assertOk()->assertJsonPath('duplicate', true)->assertJsonPath('records_inserted', 0);
        $send($report($removed, 4, 6))->assertStatus(422)->assertJsonPath('error', 'credential_outside_grant');
        $send($report($retained, 5, 9))->assertOk()->assertJsonPath('records_inserted', 1);
        foreach ([41, 42] as $account) {
            $row = DB::table('v2_dt_usage_records')->where('account_id', $account)->sole();
            self::assertSame($install, $row->install_id);
            self::assertSame(17, (int)$row->bytes_down);
        }
    }

    public function test_app_node_roundtrip_preserves_account_billing_and_device_attribution()
    {
        $this->migratePilot();
        config(['device_trust.enabled'=>true]);
        Bus::fake();
        $a = sodium_crypto_sign_keypair();
        $b = sodium_crypto_sign_keypair();
        $combos = [[41,$a],[41,$b],[42,$a]];
        foreach ($combos as [$account,$key]) {
            $install = hash('sha256', sodium_crypto_sign_publickey($key));
            DB::table('v2_user_devices')->insert(['user_id'=>$account,'device_id'=>$install,'status'=>1]);
            $pending = $this->requestConfig($account, $key)->assertStatus(202)->assertJsonPath('code', 'node_pending');
            $this->assertArrayNotHasKey('proxies', $pending->json('data'));
        }
        $snapshot = $this->postJson(self::NODE . 'sync', [], $this->nodeHeaders)->assertOk()->json();
        $this->assertCount(3, $snapshot['credentials']);
        $this->requestConfig(41, $a)->assertStatus(202);
        $this->postJson(self::NODE . 'ack', [
            'revision'=>$snapshot['revision'], 'digest'=>$snapshot['digest'], 'loaded_count'=>3,
        ], $this->nodeHeaders)->assertOk();

        $records = [];
        $secrets = [];
        foreach ($combos as $index => [$account,$key]) {
            $config = $this->requestConfig($account, $key)->assertOk()->assertJsonPath('data.tier','L0')->json('data');
            $this->assertSame(self::AT + 120, $config['valid_until']);
            $entry = collect($snapshot['credentials'])->firstWhere('credential_id', (string)$config['credential_id']);
            $this->assertSame($entry['uuid'], $config['proxies'][0]['uuid']);
            $this->assertSame($account, $entry['account_id']);
            $this->assertNotSame(DB::table('v2_user')->where('id', $account)->value('uuid'), $entry['uuid']);
            $secrets[] = $entry['uuid'];
            $records[] = [
                'sample_id'=>sprintf('00000000-0000-4000-8000-%012d',$index + 1),
                'credential_id'=>$entry['credential_id'], 'generation'=>1, 'protocol'=>'vless',
                'started_at'=>self::AT, 'ended_at'=>self::AT+5,
                'bytes_up'=>100, 'bytes_down'=>200, 'rule_version'=>1,
                'observations'=>[['service_id'=>hash('sha256','synthetic-service'),
                    'bytes_up'=>100,'bytes_down'=>200,'active'=>[[self::AT,self::AT+5]]]],
            ];
        }
        $this->assertCount(3, array_unique($secrets));
        Carbon::setTestNow(Carbon::createFromTimestamp(self::AT+6));
        $batch = ['schema_version'=>1,'batch_id'=>'00000000-0000-4000-8000-000000000010','records'=>$records];
        $this->postJson(self::NODE . 'usage', $batch, $this->nodeHeaders)->assertOk()->assertJsonPath('records_inserted',3);
        $this->postJson(self::NODE . 'usage', $batch, $this->nodeHeaders)->assertOk()->assertJsonPath('duplicate',true);
        $this->assertSame(3, DB::table('v2_dt_usage_records')->count());
        $this->assertSame(200, (int)DB::table('v2_dt_usage_records')->where('account_id',41)->sum('bytes_up'));
        $this->assertSame(200, (int)DB::table('v2_dt_usage_records')
            ->where('install_id',hash('sha256',sodium_crypto_sign_publickey($a)))->sum('bytes_up'));
        Bus::assertNothingDispatched();

        // The node sends the raw account totals ONCE, to its existing billing route.
        $this->postJson(sprintf($this->legacyNode, 'push'), [41=>[200,400],42=>[100,200]])->assertOk();
        Bus::assertDispatchedTimes(TrafficFetchJob::class, 1);
        foreach ([41=>[400,800],42=>[200,400]] as $id => [$up,$down]) {
            Redis::shouldReceive('hincrby')->once()->with('v2board_upload_traffic',$id,$up);
            Redis::shouldReceive('hincrby')->once()->with('v2board_download_traffic',$id,$down);
        }
        Bus::dispatched(TrafficFetchJob::class)->first()->handle();
        $legacy = $this->getJson(sprintf($this->legacyNode, 'user'))->assertOk()->json('users');
        $this->assertCount(3, $legacy);
        $this->assertEmpty(array_intersect(array_column($legacy,'uuid'), $secrets));

        // Roll back the site after issuance; preserve old identities and the evidence already accepted.
        config(['device_trust.enabled' => false]);
        $this->postJson(self::NODE . 'sync', [], $this->nodeHeaders)->assertNotFound();
        $this->postJson(self::NODE . 'usage', $batch, $this->nodeHeaders)->assertNotFound();
        $this->postJson($this->appPath . '/device-trust/challenge', [], ['Authorization' => 'acct-41'])->assertNotFound();
        $this->assertSame($legacy, $this->getJson(sprintf($this->legacyNode,'user'))->assertOk()->json('users'));
        $this->assertSame(3, DB::table('v2_dt_usage_records')->count());
        Bus::assertDispatchedTimes(TrafficFetchJob::class, 1);
    }
}
