<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class DeviceTrustUsageTest extends TestCase
{
    private const URL = '/api/v1/device-trust/node/usage';
    private const BATCH = '3dc37c5b-48d1-42ce-bad4-4235f1c7e401';
    private const SAMPLE = '49b8dbb4-c856-42da-8ab3-db7f6297e810';
    private const SECOND = '97300ac5-bcdc-42f8-a646-7c63162c3435';
    private $from;
    private $headers;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'usage_test',
            'database.connections.usage_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'device_trust.enabled' => true,
            'device_trust.test_user_ids' => [77],
            'device_trust.nodes' => [9 => ['token' => str_repeat('a', 32)], 10 => ['token' => str_repeat('b', 32)]],
            'device_trust.rule_version' => 1,
        ]);
        require_once database_path('migrations/2026_12_07_000001_create_device_trust_pilot.php');
        (new \CreateDeviceTrustPilot())->up();
        $this->headers = ['Authorization' => 'Bearer ' . str_repeat('a', 32), 'X-Node-Id' => '9', 'User-Agent' => 'DeviceTrustTest'];
        $this->from = strtotime('yesterday noon');
        DB::table('v2_dt_credentials')->insert([
            'id' => 51, 'user_id' => 77, 'install_id' => str_repeat('f', 64), 'binding_device_id' => 'device',
            'generation' => 1, 'protocol_secret' => 'unused', 'created_at' => $this->from - 300, 'updated_at' => $this->from,
        ]);
        DB::table('v2_dt_node_grants')->insert([
            'node_id' => 9, 'credential_id' => 51, 'generation' => 1, 'applied_at' => $this->from,
            'lease_until' => $this->from + 120,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        DB::purge('usage_test');
        parent::tearDown();
    }

    private function sample(): array
    {
        return [
            'sample_id' => self::SAMPLE, 'credential_id' => '51', 'generation' => 1, 'protocol' => 'vless',
            'started_at' => $this->from, 'ended_at' => $this->from + 60, 'bytes_up' => 160, 'bytes_down' => 80,
            'rule_version' => 1, 'observations' => [[
                'service_id' => str_repeat('e', 64), 'bytes_up' => 100, 'bytes_down' => 50,
                'active' => [[$this->from + 1, $this->from + 6]],
            ], [
                'service_id' => null, 'bytes_up' => 10, 'bytes_down' => 20, 'active' => [[$this->from + 2, $this->from + 4]],
            ]],
        ];
    }

    private function batch(array $records, string $batchId = self::BATCH): array
    {
        return ['schema_version' => 1, 'batch_id' => $batchId, 'records' => $records];
    }

    public function test_shadow_report_and_retries_keep_the_authoritative_account_and_install(): void
    {
        Bus::fake();
        $s = $this->sample();
        $this->postJson(self::URL, $this->batch([$s]), $this->headers)->assertOk()
            ->assertExactJson(['accepted' => true, 'duplicate' => false, 'records_received' => 1, 'records_inserted' => 1]);
        $stored = DB::table('v2_dt_usage_records')->first();
        $this->assertSame(77, (int)$stored->account_id);
        $this->assertSame(str_repeat('f', 64), $stored->install_id);
        $this->assertSame(160, (int)$stored->bytes_up);
        $o = json_decode($stored->observations, true);
        $this->assertNull($o[0]['service_id']);
        $this->assertSame([[$this->from + 1, $this->from + 6]], $o[1]['active']);

        // Reordered properties and services are an identical retry. An ACK lost
        // before revocation must not turn the retry into a failed report.
        $s['observations'] = array_reverse($s['observations']);
        $s = array_reverse($s, true);
        DB::table('v2_dt_credentials')->where('id', 51)->update(['revoked_at' => $this->from + 2]);
        $this->postJson(self::URL, $this->batch([$s]), $this->headers)->assertOk()
            ->assertJson(['duplicate' => true, 'records_inserted' => 0]);
        $this->postJson(self::URL, $this->batch([$s], self::SECOND), $this->headers)->assertOk()
            ->assertJson(['duplicate' => false, 'records_inserted' => 0]);

        $this->assertSame(1, DB::table('v2_dt_usage_records')->count());
        Bus::assertNothingDispatched();
    }

    public function test_reused_batch_or_sample_id_with_changed_payload_rolls_back(): void
    {
        $s = $this->sample();
        $this->postJson(self::URL, $this->batch([$s]), $this->headers)->assertOk();
        ++$s['bytes_up'];
        $this->postJson(self::URL, $this->batch([$s]), $this->headers)->assertStatus(409)->assertJson(['error' => 'batch_id_conflict']);
        $new = $this->sample();
        $new['sample_id'] = '00000000-0000-4000-8000-000000000011';
        $this->postJson(self::URL, $this->batch([$new, $s], self::SECOND), $this->headers)
            ->assertStatus(409)->assertJson(['error' => 'sample_id_conflict']);
        $this->assertSame(1, DB::table('v2_dt_usage_batches')->count());
        $this->assertSame(1, DB::table('v2_dt_usage_records')->count());
    }

    public function test_only_intervals_acknowledged_by_this_node_and_before_revocation_are_accepted(): void
    {
        $s = $this->sample();
        $other = ['Authorization' => 'Bearer ' . str_repeat('b', 32), 'X-Node-Id' => '10', 'User-Agent' => 'DeviceTrustTest'];
        $this->postJson(self::URL, $this->batch([$s]), $other)->assertStatus(422);
        $this->postJson(self::URL, $this->batch([array_merge($s, ['ended_at' => $this->from + 121])]), $this->headers)->assertStatus(422);
        $this->postJson(self::URL, $this->batch([array_merge($s, ['generation' => 2])]), $this->headers)->assertStatus(422);
        DB::table('v2_dt_credentials')->where('id', 51)->update(['revoked_at' => $s['ended_at']]);
        $this->postJson(self::URL, $this->batch([array_merge($s, ['ended_at' => $s['ended_at'] + 1])]), $this->headers)->assertStatus(422);
        $this->assertSame(0, DB::table('v2_dt_usage_batches')->count());
        $this->postJson(self::URL, $this->batch([$s]), $this->headers)->assertOk();
    }

    public function test_disabled_unauthenticated_and_malformed_reports_do_not_write_a_receipt(): void
    {
        $s = $this->sample();
        config(['device_trust.enabled' => false]);
        $this->postJson(self::URL, $this->batch([$s]), $this->headers)->assertNotFound();
        config(['device_trust.enabled' => true]);
        $this->postJson(self::URL, $this->batch([$s]), ['User-Agent' => 'DeviceTrustTest'])->assertUnauthorized();
        $invalid = [
            $s + ['account_id' => 11], array_merge($s, ['credential_id' => 51]), array_merge($s, ['rule_version' => 2]),
            array_merge($s, ['bytes_up' => '160']), array_merge($s, ['observations' => (object)['0' => $s['observations'][0]]]),
        ];
        foreach (['domain.example', 'https://example.org', str_repeat('A', 64)] as $bad) {
            $copy = $s;
            $copy['observations'][0]['service_id'] = $bad;
            $invalid[] = $copy;
        }
        $copy = $s;
        $copy['observations'][0]['active'] = [[$this->from, $this->from + 3], [$this->from + 2, $this->from + 5]];
        $invalid[] = $copy;
        $copy = $s;
        $copy['observations'][0]['bytes_down'] = 80;
        $invalid[] = $copy;
        foreach ($invalid as $item) {
            $this->postJson(self::URL, $this->batch([$item]), $this->headers)->assertStatus(422);
        }
        $this->assertSame(0, DB::table('v2_dt_usage_batches')->count());
        $this->assertSame(0, DB::table('v2_dt_usage_records')->count());
    }

    public function test_raw_only_report_retention_and_body_limits(): void
    {
        Carbon::setTestNow(Carbon::createFromTimestamp($this->from + 120));
        $s = $this->sample();
        $s['observations'] = [];
        $this->postJson(self::URL, $this->batch([$s]), $this->headers)->assertOk();
        $this->assertSame('[]', DB::table('v2_dt_usage_records')->value('observations'));

        // An ACK may have been lost long ago. An identical receipt stays idempotent,
        // but a previously unseen sample outside retention cannot create new stats.
        Carbon::setTestNow(Carbon::createFromTimestamp($this->from + 91 * 86400));
        $this->postJson(self::URL, $this->batch([$s]), $this->headers)->assertOk()->assertJson(['duplicate' => true]);
        $s['sample_id'] = self::SECOND;
        $this->postJson(self::URL, $this->batch([$s], self::SECOND), $this->headers)->assertStatus(422)
            ->assertJson(['error' => 'sample_outside_retention']);
        $this->postJson(self::URL, ['excess' => str_repeat('x', 262144)], $this->headers)->assertStatus(413);
        $this->post(self::URL, [], $this->headers)->assertStatus(415);
        $this->assertSame(1, DB::table('v2_dt_usage_records')->count());
        $this->assertSame(1, DB::table('v2_dt_usage_batches')->count());
    }
}
