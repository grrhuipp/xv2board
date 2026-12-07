<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\DeviceTrust\NodeCredentialService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DeviceTrustNodeTest extends TestCase
{
    private const START = 1800000000;
    private const SYNC = '/api/v1/device-trust/node/sync';
    private const ACK = '/api/v1/device-trust/node/ack';

    private NodeCredentialService $service;

    protected function setUp(): void
    {
        parent::setUp();
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('Requires pdo_sqlite');
        }
        $this->service = new NodeCredentialService();
        Carbon::setTestNow(Carbon::createFromTimestamp(self::START));
        config([
            'database.default' => 'node_pilot_test',
            'database.connections.node_pilot_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'app.key' => 'base64:' . base64_encode(random_bytes(32)),
            'device_trust.enabled' => true,
            'device_trust.test_user_ids' => [2, 3, 4, 5, 6],
            'device_trust.nodes' => [
                7 => ['token' => str_repeat('a', 40), 'l0_host' => 'edge.example.test', 'l0_port' => 443, 'lease_seconds' => 120],
                8 => ['token' => str_repeat('b', 40), 'l0_host' => 'other.example.test', 'l0_port' => 443],
            ],
        ]);
        Schema::create('v2_user', function (Blueprint $t) {
            $t->integer('id')->primary();
            foreach (['group_id', 'banned', 'u', 'd', 'transfer_enable', 'speed_limit', 'device_limit'] as $field) {
                $t->integer($field)->default(0);
            }
            $t->integer('expired_at')->nullable();
        });
        Schema::create('v2_user_devices', function (Blueprint $t) {
            $t->integer('user_id');
            $t->string('device_id');
            $t->integer('status')->default(1);
        });
        Schema::create('v2_server_v2node', function (Blueprint $t) {
            $t->integer('id')->primary();
            $t->string('group_id');
            $t->string('protocol');
        });
        require_once database_path('migrations/2026_12_07_000001_create_device_trust_pilot.php');
        (new \CreateDeviceTrustPilot())->up();
        DB::table('v2_server_v2node')->insert([
            ['id' => 7, 'group_id' => '[10]', 'protocol' => 'vless'],
            ['id' => 8, 'group_id' => '[20]', 'protocol' => 'vless'],
        ]);
        foreach (range(1, 6) as $i) {
            DB::table('v2_user')->insert([
                'id' => $i, 'group_id' => $i === 6 ? 20 : 10, 'transfer_enable' => 1000,
                'banned' => $i === 3 ? 1 : 0, 'd' => $i === 4 ? 1000 : 0,
                'expired_at' => $i === 5 ? self::START - 1 : null, 'speed_limit' => 8, 'device_limit' => 2,
            ]);
            $install = hash('sha256', 'test-install-' . $i);
            DB::table('v2_user_devices')->insert(['user_id' => $i, 'device_id' => $install]);
            DB::table('v2_dt_credentials')->insert([
                'id' => $i, 'user_id' => $i, 'install_id' => $install, 'binding_device_id' => $install,
                'protocol_secret' => Crypt::encryptString(sprintf('00000000-0000-4000-8000-%012d', $i)),
                'created_at' => self::START - 5, 'updated_at' => self::START - 5,
            ]);
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        DB::purge('node_pilot_test');
        parent::tearDown();
    }

    private function headersFor(int $nodeId = 7): array
    {
        return ['X-Node-Id' => (string)$nodeId, 'Authorization' => 'Bearer ' . str_repeat($nodeId === 7 ? 'a' : 'b', 40)];
    }

    private function sync(int $nodeId = 7): array
    {
        return $this->postJson(self::SYNC, [], $this->headersFor($nodeId))->assertOk()->json();
    }

    private function ack(array $sync): array
    {
        return ['revision' => $sync['revision'], 'digest' => $sync['digest'], 'loaded_count' => count($sync['credentials'])];
    }

    public function test_closed_by_default_and_legacy_shared_token_cannot_authenticate(): void
    {
        config(['device_trust.enabled' => false]);
        $this->postJson(self::SYNC, [], $this->headersFor())->assertNotFound();
        config(['device_trust.enabled' => true]);
        $this->postJson(self::SYNC, ['token' => str_repeat('a', 40), 'node_id' => 7])->assertUnauthorized();
        $this->postJson(self::SYNC, [], ['X-Node-Id' => '8', 'Authorization' => 'Bearer ' . str_repeat('a', 40)])->assertUnauthorized();
        config(['device_trust.nodes.8.token' => str_repeat('a', 40)]);
        $this->postJson(self::SYNC, [], $this->headersFor())->assertUnauthorized();
        $this->assertSame(0, DB::table('v2_dt_node_state')->count());
    }

    public function test_only_entitled_accounts_and_acknowledged_nodes_are_visible(): void
    {
        $sync = $this->sync();
        $this->assertSame(['2'], array_column($sync['credentials'], 'credential_id'));
        $this->assertSame(8, $sync['credentials'][0]['account_speed_limit']);
        $this->assertSame(2, $sync['credentials'][0]['account_device_limit']);
        $this->assertSame(['6'], array_column($this->sync(8)['credentials'], 'credential_id'));
        $this->assertSame([], $this->service->readyNodes(2, 1));
        $ack = $this->ack($sync);
        $this->postJson(self::ACK, array_merge($ack, ['loaded_count' => 0]), $this->headersFor())->assertStatus(409);
        $this->postJson(self::ACK, $ack, $this->headersFor())->assertOk()->assertJsonPath('lease_until', self::START + 120);
        $this->assertSame([7], array_map(fn($n) => (int)$n->id, $this->service->readyNodes(2, 1)));
        Carbon::setTestNow(Carbon::createFromTimestamp(self::START + 5));
        $this->postJson(self::ACK, $ack, $this->headersFor())->assertOk()->assertJsonPath('lease_until', self::START + 120);
        $this->assertSame(1, DB::table('v2_dt_node_grants')->count());
        $next = $this->sync();
        $this->postJson(self::ACK, $ack, $this->headersFor())->assertStatus(409);
        $this->assertCount(1, $this->service->readyNodes(2, 1)); // Outstanding snapshot does not clear earlier ACK.
        DB::table('v2_user_devices')->where('user_id', 2)->update(['status' => 0]);
        $this->postJson(self::ACK, $this->ack($next), $this->headersFor())->assertStatus(409);
        $this->assertSame([], $this->service->readyNodes(2, 1));
    }

    public function test_stock_v2node_adapter_on_loopback_if_binary_is_provided(): void
    {
        $binary = getenv('DEVICE_TRUST_V2NODE_BINARY');
        if (!$binary) {
            $this->markTestSkipped('Optional stock V2Node v0.4.6 Windows loopback test; supply DEVICE_TRUST_V2NODE_BINARY.');
        }
        $base = (array)DB::table('v2_dt_credentials')->where('id', 2)->first();
        $copy = array_merge($base, [
            'id' => 102, 'install_id' => hash('sha256', 'other-test-install'),
            'binding_device_id' => hash('sha256', 'other-test-install'),
            'protocol_secret' => Crypt::encryptString('3edd3bf4-c297-45f8-b2ea-4d9db2b46f09'),
        ]);
        DB::table('v2_user_devices')->insert(['user_id' => 2, 'device_id' => $copy['binding_device_id']]);
        DB::table('v2_dt_credentials')->insert($copy);
        $snapshot = $this->sync();
        $probe = new \Symfony\Component\Process\Process([
            'node', base_path('tests/Fixtures/device-trust-stock-v2node.cjs'), $binary,
        ]);
        $probe->setTimeout(40);
        $probe->setInput(json_encode($snapshot, JSON_THROW_ON_ERROR));
        $probe->mustRun();
        $data = json_decode($probe->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertFalse($data['nativeDeviceEndpoints']);
        $this->assertSame([['2',8192,8192],['102',12288,12288]], $data['perCredential']);
        $this->assertSame(2, $data['parentAccount']);
        $this->assertSame(20480, $data['rawBytesEachDirection']);
        $this->assertContains('/api/v1/server/UniProxy/push', $data['legacyPanelPaths']);
        $this->assertSame([], $this->service->readyNodes(2, 1)); // Stock V2Node never acknowledged the pilot.
    }


    public function test_non_contiguous_leases_remain_separate_and_revocation_preserves_earlier_intervals(): void
    {
        $this->postJson(self::ACK, $this->ack($this->sync()), $this->headersFor())->assertOk();
        Carbon::setTestNow(Carbon::createFromTimestamp(self::START + 135));
        $this->assertSame([], $this->service->readyNodes(2, 1));
        $this->postJson(self::ACK, $this->ack($this->sync()), $this->headersFor())->assertOk();
        $this->assertSame(2, DB::table('v2_dt_node_grants')->count());
        Carbon::setTestNow(Carbon::createFromTimestamp(self::START + 150));
        DB::table('v2_dt_credentials')->where('id', 2)->update(['revoked_at' => self::START + 145]);
        $this->postJson(self::ACK, $this->ack($this->sync()), $this->headersFor())->assertOk();
        $this->assertSame(2, $this->service->resolveUsageCredential(7, '2', 1, self::START, self::START + 10)['account_id']);

        foreach ([[7, 1, 110, 136], [8, 1, 0, 10], [7, 2, 0, 10], [7, 1, 140, 146]] as [$node, $gen, $from, $to]) {
            try {
                $this->service->resolveUsageCredential($node, '2', $gen, self::START + $from, self::START + $to);
                $this->fail('Out-of-grant records must be rejected');
            } catch (HttpResponseException $e) {
                $this->assertSame(422, $e->getResponse()->getStatusCode());
            }
        }
    }
}
