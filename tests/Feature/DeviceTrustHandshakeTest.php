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
            $t->integer('user_id');
            $t->string('device_id');
            $t->integer('status');
            $t->primary(['user_id','device_id']);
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

    private function requestConfig(int $id, string $pair)
    {
        $auth = ['Authorization'=>"acct-$id"];
        $key = ['public_key'=>base64_encode(sodium_crypto_sign_publickey($pair))];
        $route = $this->appPath . '/device-trust/';
        $challenge = $this->postJson($route . 'challenge', $key, $auth)->assertOk()->json('data');
        $proof = base64_encode(sodium_crypto_sign_detached($challenge['message'], sodium_crypto_sign_secretkey($pair)));
        return $this->postJson($route . 'config', $key + [
            'challenge_id'=>$challenge['challenge_id'], 'signature'=>$proof,
        ], $auth);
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
    }
}
