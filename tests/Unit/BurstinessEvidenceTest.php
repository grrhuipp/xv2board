<?php

namespace Tests\Unit;

use App\Models\SmartRoute\SrBehaviorDailyAgg;
use App\Services\SmartRoute\BehaviorTrustScorer;
use App\Services\SmartRoute\BurstinessEvidence;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class BurstinessEvidenceTest extends TestCase
{
    private $connection;
    private $day;

    protected function setUp(): void
    {
        parent::setUp();
        if (!extension_loaded('pdo_sqlite')) $this->markTestSkipped('Requires pdo_sqlite.');
        $this->connection = config('database.default');
        config([
            'database.default' => 'burst_test',
            'database.connections.burst_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'smartroute' => [
                'fast_check' => ['enabled' => 0],
                'evaluation' => ['data_scope' => 'recent_device'],
                'upgrade_domestic_limited' => [
                    'window_days' => 7, 'active_days' => 1, 'stable_sessions' => 1,
                    'stable_connected_minutes' => 1, 'effective_bytes_mb' => 1, 'distinct_destinations' => 1,
                    'burstiness_ratio_max' => 0.65,
                ],
            ],
        ]);
        Schema::create('v2_sr_device_profiles', function (Blueprint $t) {
            $t->integer('user_id');
            $t->string('device_id');
        });
        Schema::create('v2_sr_client_sessions', function (Blueprint $t) {
            $t->string('device_id');
            foreach (['user_id', 'created_at', 'started_at', 'ended_at', 'effective_connected_seconds',
                'bidirectional_active_windows', 'effective_bytes_up', 'effective_bytes_down'] as $f) {
                $t->integer($f)->nullable();
            }
            $t->float('burstiness_ratio');
        });
        Schema::create('v2_sr_behavior_daily_agg', function (Blueprint $t) {
            $t->string('device_id');
            $t->string('date');
            $t->integer('user_id')->default(1);
            $t->integer('updated_at')->nullable();
            $t->integer('active_flag')->default(1);
            $t->integer('stable_session_count')->default(4);
            $t->integer('stable_connected_minutes')->default(60);
            $t->integer('effective_bytes_down')->default(100 * 1024 * 1024);
            $t->integer('effective_bytes_up')->default(1000);
            $t->integer('distinct_destinations_daily')->default(20);
            $t->float('probe_without_connect_ratio')->default(0);
            $t->float('burstiness_ratio')->default(1);
        });
        $this->day = strtotime('yesterday');
        $this->daily($this->day);
    }

    protected function tearDown(): void
    {
        if ($this->connection !== null) {
            DB::purge('burst_test');
            config(['database.default' => $this->connection]);
        }
        parent::tearDown();
    }

    private function daily(int $day, string $device = 'pc'): void
    {
        DB::table('v2_sr_behavior_daily_agg')->insert([
            'device_id' => $device, 'date' => date('Y-m-d', $day), 'updated_at' => time(),
        ]);
    }

    private function report(float $ratio, array $overrides = []): void
    {
        $start = $overrides['started_at'] ?? $this->day;
        DB::table('v2_sr_client_sessions')->insert($overrides + [
            'user_id' => 1, 'device_id' => 'pc', 'created_at' => time(),
            'started_at' => $start, 'ended_at' => $start + 600, 'effective_connected_seconds' => 600,
            'bidirectional_active_windows' => 2, 'effective_bytes_up' => 1000, 'effective_bytes_down' => 3000,
            'burstiness_ratio' => $ratio,
        ]);
    }

    private function evaluate(string $scope = 'recent_device'): array
    {
        config(['smartroute.evaluation.data_scope' => $scope]);
        return (new BehaviorTrustScorer())->evaluate(1, 'pc');
    }

    public function test_short_sessions_do_not_penalize_score_or_relax_raw_tier_gate(): void
    {
        $legacy = $this->evaluate();
        $this->assertContains('burstiness_legacy', $legacy['reasons']);
        $this->assertContains('burstiness_penalty: -10', $legacy['reasons']);
        $this->report(1, ['effective_connected_seconds' => 5, 'ended_at' => $this->day + 5,
            'bidirectional_active_windows' => 1]);
        $decision = $this->evaluate();
        $this->assertContains('burstiness_insufficient: samples=0', $decision['reasons']);
        $this->assertSame($legacy['behavior_score'] + 10, $decision['behavior_score']);
        $this->assertNotContains('eligible_domestic_limited', $decision['reasons']);
        $this->assertSame(1.0, SrBehaviorDailyAgg::first()->burstiness_ratio);
        DB::table('v2_sr_behavior_daily_agg')->update(['burstiness_ratio' => 0.5]);
        $this->assertContains('eligible_domestic_limited', $this->evaluate()['reasons']);
    }

    public function test_concentration_still_penalizes_and_invalid_evidence_cannot_dilute_it(): void
    {
        $this->report(0.91);
        foreach ([
            ['ended_at' => $this->day + 599], ['effective_connected_seconds' => 599],
            ['effective_connected_seconds' => 900], ['ended_at' => null],
            ['bidirectional_active_windows' => 0], ['bidirectional_active_windows' => 1],
            ['bidirectional_active_windows' => 3], ['effective_bytes_up' => 0],
            ['effective_bytes_down' => 0], ['effective_bytes_up' => 1], ['burstiness_ratio' => 0],
            ['burstiness_ratio' => -1], ['burstiness_ratio' => 1.01],
        ] as $bad) $this->report(0.5, $bad);
        $this->daily(strtotime('-1 day', $this->day));
        $decision = $this->evaluate();
        $this->assertContains('burstiness_evidence: samples=1, ratio=0.9100', $decision['reasons']);
        $this->assertContains('burstiness_penalty: -7', $decision['reasons']);
        DB::table('v2_sr_client_sessions')->where('burstiness_ratio', 0.91)->update(['burstiness_ratio' => 0.66]);
        $this->assertNotContains('burstiness_penalty: -0', $this->evaluate()['reasons']);
    }

    public function test_equal_weight_per_device_day_and_exact_score_scope(): void
    {
        $older = strtotime('-12 days', $this->day);
        $this->daily($older);
        $this->daily($this->day, 'phone');
        $this->report(0.8);
        $this->report(1);
        $this->report(0.5, ['started_at' => $older]);
        $this->report(0.7, ['device_id' => 'phone']);
        $this->report(1, ['device_id' => 'phone', 'started_at' => $older]); // No matching pair.
        $this->report(1, ['user_id' => 2]);
        $this->report(1, ['device_id' => 'PC']); // IDs use byte-exact equality.
        $this->report(1, ['started_at' => strtotime('-2 days', $this->day)]); // No aggregate.
        $this->assertContains('burstiness_evidence: samples=2, ratio=0.9000', $this->evaluate()['reasons']);
        $this->assertContains('burstiness_evidence: samples=3, ratio=0.7000', $this->evaluate('device_history')['reasons']);
        $this->assertContains('burstiness_evidence: samples=4, ratio=0.7000', $this->evaluate('account_history')['reasons']);
    }

    public function test_rollout_requires_a_new_session_on_this_device_even_for_account_history(): void
    {
        $cut = time() - 3600;
        $rule = new BurstinessEvidence($cut);
        $this->daily($this->day, 'phone');
        $this->report(1, ['created_at' => $cut - 1]);
        $this->report(1, ['device_id' => 'PC']);
        $this->report(0.8, ['device_id' => 'phone']);
        $pairs = SrBehaviorDailyAgg::all();
        $this->assertFalse($rule->assess(1, 'pc', $pairs)['active']);
        $this->report(1, ['created_at' => $cut, 'bidirectional_active_windows' => 1]);
        $r = $rule->assess(1, 'pc', $pairs);
        $this->assertTrue($r['active']);
        $this->assertSame(2, $r['samples']); // Valid pre-rollout evidence still counts.
        $this->assertEqualsWithDelta(0.9, $r['ratio'], 0.00001);
        DB::table('v2_sr_behavior_daily_agg')->where('device_id', 'pc')->update(['updated_at' => $cut - 1]);
        $pairs = SrBehaviorDailyAgg::all();
        DB::enableQueryLog();
        $this->assertFalse($rule->assess(1, 'pc', $pairs)['active']);
        $this->assertEmpty(DB::getQueryLog());
    }
}
