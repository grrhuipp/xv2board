<?php

namespace Tests\Feature;

use App\Services\DeviceTrust\DeviceTrustPolicyService;
use App\Services\DeviceTrust\InstallRatingService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

final class DeviceTrustRatingTest extends TestCase
{
    private string $install;
    private array $current;
    private array $versions;
    private InstallRatingService $rating;
    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'rating_test',
            'database.connections.rating_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'app.timezone' => 'Asia/Shanghai']);
        Carbon::setTestNow(Carbon::parse('2026-12-07 12:00:00', 'Asia/Shanghai'));
        require_once database_path('migrations/2026_12_07_000001_create_device_trust_pilot.php');
        (new \CreateDeviceTrustPilot())->up();
        $this->install = hash('sha256', 'one installation');
        $off = ['enabled' => false, 'days' => 1, 'services' => 1, 'bytes' => 1, 'active_seconds' => 1];
        $this->current = ['revision' => 7, 'rule_version' => 2, 'enabled' => true, 'window_days' => 90,
            'tiers' => ['L1' => ['enabled' => true] + $off, 'L2' => $off, 'L3' => $off]];
        $this->versions = [2 => ['rule_version' => 2, 'effective_from' => 0, 'effective_until' => null,
            'scorable' => true, 'weight_percent_by_service' => [], 'reading_grace_seconds' => 0,
            'daily_active_cap_seconds' => 0]];
        $policies = Mockery::mock(DeviceTrustPolicyService::class);
        $policies->shouldReceive('current')->andReturnUsing(fn() => $this->current);
        $policies->shouldReceive('version')->andReturnUsing(fn($v) => $this->versions[$v] ?? null);
        $this->rating = new InstallRatingService($policies);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        DB::purge('rating_test');
        parent::tearDown();
    }

    private function timestamp(string $wallTime): int
    {
        return Carbon::parse($wallTime, config('app.timezone'))->timestamp;
    }

    /** One sample with equal raw and observed uplink; samples with no observations include keepalive bytes. */
    private function sample(int $start, int $end, array $observations, int $version = 2,
        int $account = 1, int $node = 1, ?string $install = null): void
    {
        DB::table('v2_dt_usage_records')->insert([
            'batch_pk' => 1, 'node_id' => $node, 'sample_id' => sprintf('00000000-0000-4000-8000-%012d', ++$this->seq),
            'sample_sha256' => str_repeat('f', 64), 'credential_id' => 1, 'generation' => 1, 'account_id' => $account,
            'install_id' => $install ?? $this->install, 'protocol' => 'vless', 'started_at' => $start, 'ended_at' => $end,
            'bytes_up' => max(1, array_sum(array_column($observations, 'bytes_up'))), 'bytes_down' => 0,
            'rule_version' => $version, 'observations' => json_encode($observations, JSON_THROW_ON_ERROR),
        ]);
    }

    private function obs(?string $service, int $bytes, int $from, int $to): array
    {
        return ['service_id' => $service, 'bytes_up' => $bytes, 'bytes_down' => 0, 'active' => [[$from, $to]]];
    }

    public function test_window_wide_distinct_services_weighted_union_and_per_install_eligibility(): void
    {
        $video = hash('sha256', 'grouped video domains');
        $web = hash('sha256', 'main domain');
        $gray = hash('sha256', 'speedtest');
        $this->versions[2]['weight_percent_by_service'] = [$video => 50, $gray => 0];
        $this->versions[2]['reading_grace_seconds'] = 4;
        $this->current['tiers']['L1'] = ['enabled' => true, 'days' => 2, 'services' => 2, 'bytes' => 171, 'active_seconds' => 17];
        $this->current['tiers']['L2'] = ['services' => 3] + $this->current['tiers']['L1'];
        $older = $this->timestamp('2026-12-03 10:00:00');
        $this->sample($older, $older + 1, [$this->obs($gray, 8000, $older, $older + 1)]);
        $this->sample($older + 86400, $older + 86401, []);
        $t = $this->timestamp('2026-12-07 10:00:00');
        $this->sample($t, $t + 6, [$this->obs($video, 100, $t, $t + 6)]);
        $this->sample($t + 5, $t + 11, [$this->obs($web, 100, $t + 5, $t + 11)], 2, 2, 2);
        $this->sample($t + 7, $t + 8, [$this->obs($video, 1, $t + 7, $t + 8)], 2, 2, 1);
        $this->sample($t + 8, $t + 9, [$this->obs($video, 1, $t + 8, $t + 9)]);
        $this->sample($t + 14, $t + 16, [$this->obs(null, 20, $t + 14, $t + 16)]);
        $this->sample($t, $t + 100, [$this->obs(hash('sha256', 'elsewhere'), 999, $t, $t + 100)], 2, 1, 1, str_repeat('a', 64));

        $result = $this->rating->evaluate($this->install);
        self::assertSame(['days' => 2, 'services' => 2, 'bytes' => 171, 'active_seconds' => 17], $result['metrics']);
        self::assertSame('L1', $result['tier']);
        self::assertSame(['services' => 1], $result['levels']['L2']['shortfall']);
        $this->current['tiers']['L2']['services'] = 2;
        self::assertSame('L2', $this->rating->evaluate($this->install)['tier']);
        $this->current['tiers']['L1']['days'] = $this->current['tiers']['L2']['days'] = 15;
        self::assertSame('L0', $this->rating->evaluate($this->install)['tier']);
    }

    public function test_empty_legacy_unrecognised_and_gray_only_evidence_cannot_award_a_core_tier(): void
    {
        $t = $this->timestamp('2026-12-01 11:00:00');
        $gray = hash('sha256', 'ip check');
        $this->versions[1] = ['scorable' => false] + $this->versions[2];
        $this->versions[2]['weight_percent_by_service'] = [$gray => 0];
        $this->current['tiers']['L3'] = ['enabled' => true, 'days' => 1, 'services' => 0, 'bytes' => 0, 'active_seconds' => 0];
        foreach ([1, 8] as $v) {
            $this->sample($t, $t + 30, [$this->obs(hash('sha256', 'old'), 500, $t, $t + 30)], $v);
        }
        $this->sample($t + 86400, $t + 86420, []);
        $this->sample($t + 2 * 86400, $t + 2 * 86400 + 20, [$this->obs($gray, 500, $t + 2 * 86400, $t + 2 * 86400 + 20)]);
        $result = $this->rating->evaluate($this->install);
        self::assertSame(['days' => 1, 'services' => 0, 'bytes' => 0, 'active_seconds' => 0], $result['metrics']);
        self::assertSame('L0', $result['tier']);
        self::assertContains('no_effective_usage', $result['levels']['L3']['reasons']);
    }

    public function test_offsets_and_grace_respect_site_midnight_and_cannot_create_a_new_day(): void
    {
        config(['app.timezone' => 'America/New_York']);
        Carbon::setTestNow(Carbon::parse('2026-11-02 00:05:00', 'America/New_York'));
        $this->current['window_days'] = 2;
        $this->versions[2]['reading_grace_seconds'] = 60;
        $begin = $this->timestamp('2026-11-01 00:00:00');
        $midnight = $this->timestamp('2026-11-02 00:00:00');
        self::assertSame(25 * 3600, $midnight - $begin);
        $this->sample($begin - 20, $begin, [$this->obs('d', 20, $begin - 20, $begin)]);
        $this->sample($begin, $begin + 1, [$this->obs(null, 8, $begin, $begin + 1)]);
        $this->sample($midnight - 3, $midnight, [$this->obs(null, 9, $midnight - 3, $midnight)]);
        $this->sample($midnight, $midnight + 20, []);
        $this->sample($midnight + 300, $midnight + 310, [$this->obs(null, 777, $midnight + 300, $midnight + 310)]);
        $result = $this->rating->evaluate($this->install);
        self::assertSame($begin, $result['window_from']);
        self::assertSame(['days' => 1, 'services' => 0, 'bytes' => 17, 'active_seconds' => 64], $result['metrics']);
        $this->current['window_days'] = 1;
        self::assertSame(['days' => 0, 'services' => 0, 'bytes' => 0, 'active_seconds' => 0],
            $this->rating->evaluate($this->install)['metrics']);
    }

    public function test_observed_small_response_counts_usage_but_cannot_create_reading_time(): void
    {
        $t = $this->timestamp('2026-12-07 10:00:00');
        $this->versions[2]['reading_grace_seconds'] = 600;
        $this->sample($t, $t + 1, [
            ['service_id' => hash('sha256', 'small reply'), 'bytes_up' => 9, 'bytes_down' => 0, 'active' => []],
        ]);
        self::assertSame(['days' => 1, 'services' => 1, 'bytes' => 9, 'active_seconds' => 0],
            $this->rating->evaluate($this->install)['metrics']);
    }

    public function test_historical_weights_grace_and_daily_allowance_at_rule_change(): void
    {
        $t = $this->timestamp('2026-11-03 12:00:00');
        $id = hash('sha256', 'service that was reweighted');
        $this->versions[2]['daily_active_cap_seconds'] = 8;
        $this->versions[2]['effective_until'] = $t;
        $this->versions[2]['weight_percent_by_service'] = [$id => 50];
        $this->versions[2]['reading_grace_seconds'] = 600;
        $this->versions[3] = ['effective_from' => $t, 'effective_until' => null, 'reading_grace_seconds' => 0,
            'weight_percent_by_service' => [$id => 100], 'daily_active_cap_seconds' => 6] + $this->versions[2];
        $this->current['rule_version'] = 3;
        $this->sample($t - 60, $t - 50, [$this->obs($id, 1000, $t - 60, $t - 50)]);
        $this->sample($t, $t + 80, [$this->obs($id, 1000, $t, $t + 80)], 3);
        // Rejected-at-ingest combinations are excluded even if present in the evidence store.
        $this->sample($t - 1, $t + 1, [$this->obs($id, 99, $t - 1, $t + 1)]);
        $this->sample($t - 2, $t, [$this->obs($id, 99, $t - 2, $t)], 3);
        $next = $t + 86400;
        $this->sample($next, $next + 20, [$this->obs($id, 10, $next, $next + 20)], 3);
        self::assertSame(['days' => 2, 'services' => 1, 'bytes' => 1510, 'active_seconds' => 14],
            $this->rating->evaluate($this->install)['metrics']);
        $this->versions[3]['daily_active_cap_seconds'] = 12;
        self::assertSame(24, $this->rating->evaluate($this->install)['metrics']['active_seconds']);
    }

    public function test_event_time_paging_does_not_skip_samples_sharing_a_timestamp_and_scores_only_elapsed_grace(): void
    {
        $t = $this->timestamp('2026-12-07 11:59:58');
        $id = hash('sha256', 'paged');
        $this->versions[2]['reading_grace_seconds'] = 600;
        for ($i = 0; $i < 257; ++$i) {
            $this->sample($t, $t + 1, [$this->obs($id, 1, $t, $t + 1)]);
        }
        $result = $this->rating->evaluate($this->install);
        self::assertSame(['days' => 1, 'services' => 1, 'bytes' => 257, 'active_seconds' => 2], $result['metrics']);
        $this->current['enabled'] = false;
        self::assertSame('L0', $this->rating->evaluate($this->install)['tier']);
    }
}
