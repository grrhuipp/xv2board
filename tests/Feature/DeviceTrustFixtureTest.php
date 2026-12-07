<?php

namespace Tests\Feature;

use App\Services\AppClient\AppClientSettings;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class DeviceTrustFixtureTest extends TestCase
{
    private array $fixture;
    private array $nodeHeaders;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixture = json_decode(file_get_contents(base_path('tests/Fixtures/device-trust-v1.json')),
            true, 16, JSON_THROW_ON_ERROR);
        $signing = $this->fixture['signing'];
        $node = $this->fixture['usage']['node_id'];
        $nodeToken = bin2hex(random_bytes(32));
        $this->nodeHeaders = ['Authorization' => 'Bearer ' . $nodeToken, 'X-Node-Id' => (string)$node];
        Carbon::setTestNow(Carbon::createFromTimestamp($this->fixture['clock']['acknowledged_at_unix']));
        config([
            'database.default' => 'fixture_test',
            'database.connections.fixture_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'app.key' => 'base64:' . base64_encode(random_bytes(32)),
            'cache.default' => 'array',
            'device_trust.enabled' => true,
            'device_trust.test_user_ids' => [$signing['account_id']],
            'device_trust.nodes' => [$node => ['token' => $nodeToken, 'l0_host' => '127.0.0.1', 'l0_port' => 10809]],
        ]);
        require_once database_path('migrations/2026_12_07_000001_create_device_trust_pilot.php');
        (new \CreateDeviceTrustPilot())->up();

        Schema::create('v2_user', function (Blueprint $table) {
            $table->integer('id')->primary();
            $table->string('token');
            foreach (['group_id', 'u', 'd', 'transfer_enable', 'speed_limit', 'device_limit', 'banned'] as $field) {
                $table->integer($field)->default(0);
            }
            $table->integer('expired_at')->nullable();
        });
        Schema::create('v2_user_devices', function (Blueprint $table) {
            $table->integer('user_id');
            $table->string('device_id');
            $table->integer('status');
        });
        Schema::create('v2_server_v2node', function (Blueprint $table) {
            $table->integer('id')->primary();
            $table->string('group_id');
            $table->string('protocol');
            $table->string('network');
            $table->integer('tls');
        });
        DB::table('v2_user')->insert([
            'id' => $signing['account_id'], 'token' => 'fixture-account', 'group_id' => 9, 'transfer_enable' => 10000,
        ]);
        DB::table('v2_user_devices')->insert([
            'user_id' => $signing['account_id'], 'device_id' => $signing['challenge_response']['data']['install_id'], 'status' => 1,
        ]);
        DB::table('v2_server_v2node')->insert([
            'id' => $node, 'group_id' => '[9]', 'protocol' => 'vless', 'network' => 'tcp', 'tls' => 0,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        DB::purge('fixture_test');
        parent::tearDown();
    }

    public function test_public_signing_and_usage_vectors_match_the_server(): void
    {
        $this->assertSame(1, $this->fixture['fixture_version']);
        $signing = $this->fixture['signing'];
        $challenge = $signing['challenge_response']['data'];
        $keypair = sodium_crypto_sign_seed_keypair(hex2bin($signing['public_test_seed_hex']));
        $publicKey = sodium_crypto_sign_publickey($keypair);
        $this->assertSame(base64_encode($publicKey), $signing['challenge_request']['public_key']);
        $this->assertSame(hash('sha256', $publicKey), $challenge['install_id']);
        $signature = sodium_crypto_sign_detached($challenge['message'], sodium_crypto_sign_secretkey($keypair));
        $this->assertSame(base64_encode($signature), $signing['config_request']['signature']);

        $appPath = '/api/v1/' . AppClientSettings::path() . '/device-trust/';
        $accountHeaders = ['Authorization' => 'fixture-account'];
        $issued = $this->postJson($appPath . 'challenge', $signing['challenge_request'], $accountHeaders)->assertOk();
        $issuedId = $issued->json('data.challenge_id');
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $issuedId);
        $expected = $signing['challenge_response'];
        $expected['data']['message'] = str_replace($challenge['challenge_id'], $issuedId, $challenge['message']);
        $expected['data']['challenge_id'] = $issuedId;
        $issued->assertExactJson($expected);

        // Substitute the public vector's nonce only in this isolated test database,
        // preserving the server-issued account binding, installation and expiry.
        $this->assertSame(1, DB::table('v2_dt_challenges')->where('id', $issuedId)->update(['id' => $challenge['challenge_id']]));
        $this->postJson($appPath . 'config', $signing['config_request'], $accountHeaders)
            ->assertStatus(202)->assertExactJson($signing['expected_pending']);
        $this->postJson($appPath . 'config', $signing['config_request'], $accountHeaders)
            ->assertStatus(409)->assertJsonPath('code', 'challenge_unavailable');

        $usage = $this->fixture['usage'];
        $nodePath = '/api/v1/device-trust/node/';
        $snapshot = $this->postJson($nodePath . 'sync', [], $this->nodeHeaders)->assertOk()->json();
        $this->assertCount(1, $snapshot['credentials']);
        $entry = $snapshot['credentials'][0];
        $record = $usage['body']['records'][0];
        $this->assertSame($signing['account_id'], $entry['account_id']);
        $this->assertSame($record['credential_id'], $entry['credential_id']);
        $this->assertSame($record['generation'], $entry['generation']);
        $this->postJson($nodePath . 'ack', [
            'revision' => $snapshot['revision'], 'digest' => $snapshot['digest'], 'loaded_count' => 1,
        ], $this->nodeHeaders)->assertOk();
        Carbon::setTestNow(Carbon::createFromTimestamp($this->fixture['clock']['received_at_unix']));
        foreach (['expected_first_ack', 'expected_retry_ack'] as $expectedAck) {
            $this->postJson($nodePath . 'usage', $usage['body'], $this->nodeHeaders)->assertOk()
                ->assertExactJson($usage[$expectedAck]);
        }
        $status = Artisan::call('device-trust:reconcile', [
            'node' => $usage['node_id'], 'from' => gmdate('Y-m-d\TH:i:s\Z', $record['started_at']),
            'to' => gmdate('Y-m-d\TH:i:s\Z', $record['ended_at']),
        ]);
        $this->assertSame(0, $status);
        $report = json_decode(Artisan::output(), true, 16, JSON_THROW_ON_ERROR);
        $this->assertSame($usage['expected_reconcile'], $report['totals']);
        $this->assertSame([['account_id' => $signing['account_id']] + $usage['expected_reconcile']], $report['accounts']);
        $this->assertSame([['install_id' => $challenge['install_id']] + $usage['expected_reconcile']], $report['installs']);
    }
}
