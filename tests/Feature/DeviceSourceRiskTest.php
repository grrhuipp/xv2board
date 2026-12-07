<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\DeviceTrust\DeviceSourceRiskService;
use App\Services\DeviceTrust\NodeCredentialService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

final class DeviceSourceRiskTest extends TestCase
{
    private const T = 1800000000;
    private const BASE = '/api/v1/device-trust/node/';
    private const OWNER = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->time(0);
        config(['database.default' => 'source_test', 'database.connections.source_test' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
        ], 'app.key' => 'base64:' . base64_encode(random_bytes(32)), 'device_trust.enabled' => true,
            'device_trust_sources.enabled' => true, 'device_trust_sources.min_overlap_seconds' => 4,
            'device_trust_sources.hold_seconds' => 60, 'device_trust.test_user_ids' => [41],
            'device_trust.nodes' => [7 => ['token' => str_repeat('a', 40)], 8 => ['token' => str_repeat('b', 40)]]]);
        require_once database_path('migrations/2026_12_07_000001_create_device_trust_pilot.php');
        require_once database_path('migrations/2026_12_07_000007_create_device_trust_source_events.php');
        (new \CreateDeviceTrustPilot())->up();
        (new \CreateDeviceTrustSourceEvents())->up();
        Schema::create('v2_user', function (Blueprint $t) {
            $t->integer('id')->primary();
            foreach (['banned', 'u', 'd', 'group_id', 'transfer_enable', 'speed_limit', 'device_limit'] as $key) {
                $t->integer($key)->default(0);
            }
            $t->integer('expired_at')->nullable();
        });
        Schema::create('v2_user_devices', function (Blueprint $t) {
            $t->integer('user_id'); $t->string('device_id'); $t->integer('status');
        });
        Schema::create('v2_server_v2node', function (Blueprint $t) {
            $t->integer('id')->primary(); $t->string('group_id'); $t->string('protocol');
        });
        DB::table('v2_user')->insert(['id' => 41, 'group_id' => 9, 'transfer_enable' => 10000]);
        foreach ([7, 8] as $node) {
            DB::table('v2_server_v2node')->insert(['id' => $node, 'group_id' => '[9]', 'protocol' => 'vless']);
        }
        foreach ([1 => self::OWNER, 2 => hash('sha256', 'another-device')] as $id => $install) {
            DB::table('v2_user_devices')->insert(['user_id' => 41, 'device_id' => $install, 'status' => 1]);
            DB::table('v2_dt_credentials')->insert(['user_id' => 41, 'id' => $id, 'install_id' => $install,
                'binding_device_id' => $install, 'protocol_secret' => Crypt::encryptString((string)Str::uuid()),
                'created_at' => self::T, 'updated_at' => self::T]);
        }
        foreach ([7, 8] as $node) {
            $this->ack($node, $this->sync($node))->assertOk();
        }
        $this->time(30);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        DB::purge('source_test');
        parent::tearDown();
    }

    private function time(int $after): void
    {
        Carbon::setTestNow(Carbon::createFromTimestamp(self::T + $after));
    }

    private function headersFor(int $node): array
    {
        return ['X-Node-Id' => (string)$node, 'Authorization' => 'Bearer ' . str_repeat($node === 7 ? 'a' : 'b', 40)];
    }

    private function sync(int $node): array
    {
        return $this->postJson(self::BASE . 'sync', [], $this->headersFor($node))->assertOk()->json();
    }

    private function ack(int $node, array $sync)
    {
        return $this->postJson(self::BASE . 'ack', ['revision' => $sync['revision'], 'digest' => $sync['digest'],
            'loaded_count' => count($sync['credentials'])], $this->headersFor($node));
    }

    private function sample(string $tag, ?string $region, int $from, int $until, int $generation = 1, int $credential = 1): array
    {
        return ['sample_id' => sprintf('00000000-0000-4000-8000-%012d', ++$this->seq),
            'credential_id' => (string)$credential, 'generation' => $generation,
            'started_at' => self::T + $from, 'ended_at' => self::T + $until,
            'source_tag' => hash('sha256', $tag), 'region' => $region];
    }

    private function sendSamples(int $node, array $rows)
    {
        return $this->postJson(self::BASE . 'source-activity', ['schema_version' => 1, 'records' => $rows],
            $this->headersFor($node));
    }

    public function test_sequential_geo_change_ambiguous_sources_other_installs_and_idle_gaps_do_not_raise_incidents(): void
    {
        $this->sendSamples(7, [$this->sample('a', 'CN-BJ', 1, 7), $this->sample('b', 'CN-GD', 7, 14),
            $this->sample('c', null, 1, 30), $this->sample('a2', 'CN-BJ', 1, 7),
            $this->sample('another', 'CN-GD', 1, 20, 1, 2)])->assertOk();
        $this->sendSamples(8, [$this->sample('b', 'CN-GD', 2, 3), $this->sample('b', 'CN-GD', 4, 6),
            $this->sample('a', 'CN-GD', 1, 7), $this->sample('b', 'CN-GD', 2, 3)])->assertOk();
        self::assertSame(0, DB::table('v2_dt_source_incidents')->count());
        self::assertSame([1, 1], DB::table('v2_dt_credentials')->orderBy('id')->pluck('generation')->all());
    }

    public function test_two_nodes_rotate_once_new_generation_needs_ack_and_only_fresh_repeated_evidence_limits_owner(): void
    {
        Bus::fake();
        $nodes = app(NodeCredentialService::class);
        $risk = app(DeviceSourceRiskService::class);
        $old = $this->sync(7);
        $a = $this->sample('a', 'CN-BJ', 10, 12);
        $b = $this->sample('b', 'CN-GD', 11, 17);
        $this->sendSamples(7, [$a, $this->sample('a', 'CN-BJ', 12, 17)])->assertOk();
        $this->sendSamples(8, [$b])->assertOk()->assertJsonPath('records_inserted', 1);
        $this->sendSamples(8, [array_reverse($b, true)])->assertOk()->assertJsonPath('records_inserted', 0);
        self::assertSame(2, DB::table('v2_dt_credentials')->where('id', 1)->value('generation'));
        self::assertNull($risk->activeHold(self::OWNER));
        self::assertSame(6, $risk->recentIncidents(self::OWNER)[0]['overlap_seconds']);
        self::assertSame([], $nodes->readyNodes(1, 2));
        $this->ack(7, $old)->assertStatus(409);
        $new = $this->sync(7);
        self::assertNotSame($old['credentials'][0]['uuid'], $new['credentials'][0]['uuid']);
        self::assertSame($old['credentials'][1], $new['credentials'][1]);
        $this->ack(7, $new)->assertOk();
        $this->ack(8, $this->sync(8))->assertOk();
        self::assertCount(2, $nodes->readyNodes(1, 2));
        $this->time(42);
        $this->sendSamples(7, [$this->sample('b', 'CN-GD', 19, 29)])->assertOk();
        $this->sendSamples(7, [$this->sample('b', 'CN-GD', 29, 31)])->assertStatus(422);
        self::assertSame(1, DB::table('v2_dt_source_incidents')->count());
        self::assertSame(self::OWNER, $nodes->resolveUsageCredential(7, '1', 1, self::T + 15, self::T + 30)['install_id']);
        $this->sendSamples(7, [$this->sample('a', 'CN-BJ', 32, 37, 2)])->assertOk();
        $again = $this->sample('b', 'CN-GD', 33, 40, 2);
        $this->sendSamples(8, [$again])->assertOk();
        $this->sendSamples(8, [$again])->assertOk()->assertJsonPath('records_inserted', 0);
        self::assertSame(3, DB::table('v2_dt_credentials')->where('id', 1)->value('generation'));
        self::assertSame('repeated_credential_sharing', $risk->activeHold(self::OWNER)['reason']);
        self::assertSame(self::T + 102, $risk->activeHold(self::OWNER)['until']);
        self::assertNull($risk->activeHold(hash('sha256', 'another-device')));
        self::assertSame(0, DB::table('v2_dt_usage_records')->count());
        self::assertSame(0, (int)DB::table('v2_user')->sum('u'));
        Bus::assertNothingDispatched();
        $this->time(102);
        self::assertNull($risk->activeHold(self::OWNER));
        self::assertCount(2, $risk->recentIncidents(self::OWNER));
        $this->time(4000);
        $this->artisan('device-trust:prune-source-activity')->assertExitCode(0);
        self::assertSame(0, DB::table('v2_dt_source_events')->count());
        self::assertCount(2, $risk->recentIncidents(self::OWNER));
    }

    public function test_source_reports_for_a_removed_account_keep_evidence_without_rotating_or_limiting(): void
    {
        $this->sendSamples(7, [$this->sample('a', 'CN-BJ', 1, 7)])->assertOk();
        $this->sendSamples(8, [$this->sample('b', 'CN-GD', 1, 7)])->assertOk();
        self::assertSame(2, DB::table('v2_dt_credentials')->where('id', 1)->value('generation'));
        foreach ([7, 8] as $node) {
            $this->ack($node, $this->sync($node))->assertOk();
        }
        $this->time(40);
        $this->sendSamples(7, [$this->sample('a', 'CN-BJ', 32, 39, 2)])->assertOk();
        config(['device_trust.test_user_ids' => []]);
        foreach ([7, 8] as $node) {
            $this->ack($node, $this->sync($node))->assertOk();
        }
        $this->time(45);
        $delayed = $this->sample('b', 'CN-GD', 32, 40, 2);
        $this->sendSamples(8, [$delayed])->assertOk()->assertJsonPath('records_inserted', 1);
        $this->sendSamples(8, [$delayed])->assertOk()->assertJsonPath('records_inserted', 0);
        $this->sendSamples(8, [$this->sample('b', 'CN-GD', 39, 41, 2)])->assertStatus(422);
        self::assertSame(4, DB::table('v2_dt_source_events')->count());
        self::assertSame(1, DB::table('v2_dt_source_incidents')->count());
        self::assertSame(2, DB::table('v2_dt_credentials')->where('id', 1)->value('generation'));
        self::assertNull(app(DeviceSourceRiskService::class)->activeHold(self::OWNER));
    }

    public function test_source_input_rejects_extra_fields_unsent_time_and_changed_receipts_atomically(): void
    {
        $r = $this->sample('a', 'CN-BJ', 1, 5);
        config(['device_trust_sources.enabled' => false]);
        $this->sendSamples(7, [$r])->assertNotFound();
        config(['device_trust_sources.enabled' => true]);
        $this->postJson(self::BASE . 'source-activity', [])->assertUnauthorized();
        foreach (['region' => 'CN', 'credential_id' => '01', 'generation' => 0, 'ended_at' => self::T + 40,
            'source_tag' => '127.0.0.1', 'sample_id' => '1234'] as $key => $invalid) {
            $this->sendSamples(7, [array_replace($r, [$key => $invalid])])->assertStatus(422);
        }
        $this->sendSamples(7, [$r + ['destination' => 'example.invalid']])->assertStatus(422);
        $this->sendSamples(7, [$r, $r])->assertStatus(422);
        $this->sendSamples(7, [$r])->assertOk();
        $this->sendSamples(7, [$this->sample('b', null, 2, 3), array_replace($r, ['region' => 'CN-GD'])])
            ->assertStatus(409);
        self::assertSame(1, DB::table('v2_dt_source_events')->count());
        $this->time(620);
        $this->sendSamples(7, [$r])->assertOk()->assertJsonPath('records_inserted', 0);
        $this->sendSamples(7, [$this->sample('b', 'CN-GD', 4, 7)])->assertStatus(422);
    }
}
