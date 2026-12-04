<?php

namespace Tests\Unit;

use App\Http\Controllers\V1\Admin\SmartRouteController;
use App\Models\SmartRoute\SrDeviceProfile;
use App\Models\SmartRoute\SrTrustProfile;
use App\Services\SmartRoute\BehaviorTrustScorer;
use App\Services\SmartRoute\TelemetryIngestService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SmartRouteProbeReviewTest extends TestCase
{
    private $connection;
    private $device;
    private $telemetry;
    private $scorer;
    private $now;

    protected function setUp(): void
    {
        parent::setUp();
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('Requires pdo_sqlite.');
        }
        $this->connection = config('database.default');
        config([
            'database.default' => 'probe_test',
            'database.connections.probe_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'smartroute' => [
                'evaluation' => ['data_scope' => 'device_history'],
                'telemetry' => ['session_async_enabled' => 0, 'cross_validate_with_server' => 0],
            ],
        ]);
        $this->table('device_profiles',
            'device_id platform trust_level exposure_tier exposure_tier_override last_network_type environment_class',
            'user_id behavior_score status cooldown_until probe_reviewed_at manual_ban_until');
        $this->table('trust_profiles', 'device_id trust_level exposure_tier last_upgrade_reason',
            'user_id behavior_score last_evaluated_at');
        $this->table('behavior_daily_agg', 'device_id date',
            'user_id active_flag stable_session_count stable_connected_minutes effective_bytes_up effective_bytes_down ' .
            'bidirectional_active_windows probe_only_session_count distinct_destinations_daily',
            ['burstiness_ratio', 'probe_without_connect_ratio']);
        $this->table('client_sessions', 'session_id device_id session_type network_type selected_ingress_mode',
            'user_id started_at ended_at effective_connected_seconds effective_bytes_up effective_bytes_down ' .
            'bidirectional_active_windows connection_presence_seconds manual_batch_test_count manual_single_test_count ' .
            'probe_seconds distinct_destinations_count telemetry_suspicious', ['burstiness_ratio']);
        $this->table('telemetry_events', 'device_id session_id event_type meta_json', 'user_id occurred_at');
        $this->table('audit_logs', 'request_id operator_type action target_type before_json after_json reason ip',
            'operator_id target_id');
        Schema::table('v2_sr_behavior_daily_agg', function (Blueprint $table) {
            $table->unique(['user_id', 'device_id', 'date']);
        });
        Schema::table('v2_sr_client_sessions', function (Blueprint $table) {
            $table->unique('session_id');
        });
        $this->device = SrDeviceProfile::create([
            'device_id' => 'pc', 'user_id' => 1, 'platform' => 'windows', 'status' => 1,
            'trust_level' => 'untrusted', 'exposure_tier' => 'intl_only', 'behavior_score' => 0,
        ]);
        $this->telemetry = new TelemetryIngestService();
        $this->scorer = new BehaviorTrustScorer();
        $this->now = time();
    }

    protected function tearDown(): void
    {
        if ($this->connection !== null) {
            DB::purge('probe_test');
            config(['database.default' => $this->connection]);
        }
        parent::tearDown();
    }

    private function table(string $name, string $strings, string $integers, array $floats = []): void
    {
        Schema::create('v2_sr_' . $name, function (Blueprint $table) use ($strings, $integers, $floats) {
            $table->increments('id');
            foreach (explode(' ', $strings) as $column) $table->string($column)->nullable();
            foreach (explode(' ', $integers . ' created_at updated_at') as $column) $table->integer($column)->nullable();
            foreach ($floats as $column) $table->float($column)->default(0);
        });
    }

    private function events(string $type, int $start, int $count = 1, ?string $session = null): void
    {
        $events = [];
        for ($i = 0; $i < $count; $i++) {
            $events[] = ['event_type' => $type, 'occurred_at' => date('c', $start + $i), 'session_id' => $session];
        }
        $this->telemetry->processEventsSync(1, 'pc', $events);
    }

    private function reportSession(string $id, int $start, array $usage = [], int $wall = 10, string $type = 'probe_only'): void
    {
        $this->telemetry->closeSession(1, 'pc', [
            'session_id' => $id, 'started_at' => date('c', $start), 'ended_at' => date('c', $start + $wall),
            'session_type' => $type, 'network_type' => 'wired', 'usage_summary' => $usage,
            'probe_summary' => ['manual_batch_latency_test_count' => 1],
        ]);
    }

    private function admin(?string $level = null): void
    {
        $request = Request::create('/', 'POST', [
            'device_id' => 'pc', 'reason' => 'reviewed', 'user' => ['id' => 2],
            'trust_level' => $level, 'exposure_tier' => 'intl_only',
        ]);
        $controller = new SmartRouteController();
        $response = $level ? $controller->adjustTrust($request) : $controller->unblacklist($request);
        $this->assertSame(200, $response->getStatusCode());
    }

    private function seedScore(string $tier = 'intl_only', string $level = 'basic', int $score = 55): void
    {
        $values = ['trust_level' => $level, 'behavior_score' => $score, 'exposure_tier' => $tier];
        $this->device->refresh()->update($values);
        SrTrustProfile::updateOrCreate(['user_id' => 1, 'device_id' => 'pc'], $values);
    }

    private function assertDecision(string $level, ?int $score = null, string $tier = 'intl_only'): void
    {
        $this->device->refresh();
        $this->assertSame($level, $this->device->trust_level);
        $this->assertSame($tier, $this->device->exposure_tier);
        $this->assertSame(1, $this->device->status);
        if ($score !== null) $this->assertSame($score, $this->device->behavior_score);
        $profile = $this->device->trustProfile;
        if ($profile) {
            $this->assertSame($level, $profile->trust_level);
            $this->assertSame($tier, $profile->exposure_tier);
            if ($score !== null) $this->assertSame($score, (int)$profile->behavior_score);
        }
    }

    private function assertHistoryReset(bool $expected, string $id = 'pc'): void
    {
        $result = $this->scorer->evaluate(1, $id);
        $this->assertSame($expected, $result['probe_score_reset'] ?? false);
    }

    private function assertResetCount(int $expected): void
    {
        $this->assertSame($expected, DB::table('v2_sr_audit_logs')->where('action', 'trust.score_reset')->count());
        $this->assertSame(0, DB::table('v2_sr_audit_logs')->where('action', 'trust.blacklisted')->count());
    }

    public function test_realtime_counts_distinct_manual_tests_and_only_new_evidence_after_release(): void
    {
        $start = $this->now - 600;
        $this->seedScore();
        $this->events('node_list_refresh', $start, 30);
        $this->events('manual_single_latency_test', $start, 9);
        $this->events('manual_single_latency_test', $start, 9);
        $this->events('manual_batch_latency_test', $start, 9);
        $this->events('manual_single_latency_test', $this->now + 3600, 10);
        $this->assertDecision('basic', 55);
        $this->events('manual_batch_latency_test', $start + 9);
        $this->assertDecision('untrusted', 0);
        $this->assertResetCount(1);
        $this->assertNotNull($this->device->trustProfile);
        $this->admin('blacklisted');
        $this->admin();
        $this->assertDecision('untrusted', 0);
        $this->assertGreaterThanOrEqual($this->now, $this->device->probe_reviewed_at);
        $this->assertTrue($this->device->isInCooldown());

        // Move review five minutes into the past to exercise both sides of the boundary without sleeping.
        $cutoff = $this->now - 300;
        $this->device->update(['probe_reviewed_at' => $cutoff]);
        $this->seedScore();
        $this->events('manual_single_latency_test', $cutoff - 9, 10);
        $this->events('disconnect', $cutoff + 1);
        $this->events('manual_single_latency_test', $cutoff + 1, 9);
        $this->assertDecision('basic', 55);
        $this->events('manual_single_latency_test', $cutoff + 10);
        $this->assertDecision('untrusted', 0);
        $this->assertResetCount(2);
    }

    public function test_long_running_connection_and_non_probe_updates_cannot_trigger_a_reset(): void
    {
        $this->seedScore();
        $this->events('connect_success', $this->now - 4200, 1, 'active');
        $this->events('manual_batch_latency_test', $this->now - 60, 10);
        $this->assertDecision('basic', 55);
        // Late disconnect ends the old connection. A refresh must not re-evaluate the old probes.
        $this->events('disconnect', $this->now - 4000, 1, 'active');
        $this->events('node_list_refresh', $this->now);
        $this->assertDecision('basic', 55);
        $this->events('manual_single_latency_test', $this->now);
        $this->assertDecision('untrusted', 0);
        $this->assertResetCount(1);
    }

    public function test_click_or_substantive_overlapping_session_prevents_realtime_reset(): void
    {
        $this->seedScore();
        $this->events('connect_click', $this->now - 300);
        $this->events('manual_single_latency_test', $this->now - 90, 10);
        $this->assertDecision('basic', 55);
        DB::table('v2_sr_telemetry_events')->where('event_type', 'connect_click')->delete();
        $this->reportSession('connected', $this->now - 4100, ['connection_presence_seconds' => 4000], 4000);
        $this->seedScore();
        $this->events('manual_batch_latency_test', $this->now);
        $this->assertDecision('basic', 55);
        $this->assertResetCount(0);
    }

    public function test_historical_replays_and_delayed_uploads_cannot_trigger_resets_after_review(): void
    {
        $start = $this->now - 3000;
        for ($i = 1; $i <= 4; $i++) $this->reportSession('s' . $i, $start);
        $this->reportSession('s4', $start);
        $this->assertHistoryReset(false);
        $this->seedScore();
        $this->reportSession('s5', $start);
        $this->assertHistoryReset(true);
        $this->assertDecision('untrusted', 0);
        $this->admin('blacklisted');
        $this->admin();
        $this->scorer->evaluateAndUpdate(1, 'pc');
        $this->assertDecision('untrusted');
        $this->assertHistoryReset(false);
        $cutoff = $this->now - 600;
        $this->device->update(['probe_reviewed_at' => $cutoff]);
        $this->reportSession('late', $cutoff - 20);
        $this->reportSession('overlap', $cutoff);
        // Even if the client changes the old session's time on retry, its original receipt was before review.
        DB::table('v2_sr_client_sessions')->where('session_id', 's5')->update(['created_at' => $start]);
        $this->reportSession('s5', $cutoff + 10);
        for ($i = 1; $i <= 4; $i++) $this->reportSession('new' . $i, $cutoff + 50);
        $this->assertHistoryReset(false);
        $this->seedScore();
        $this->reportSession('new5', $cutoff + 60);
        $this->assertHistoryReset(true);
        $this->assertDecision('untrusted', 0);
        $this->assertResetCount(2);
    }

    public function test_use_evidence_vetoes_probe_labels_without_creating_stable_usage_credit(): void
    {
        $start = $this->now - 5400;
        // Four genuine probes. Each additional ambiguous session must fail to supply a fifth.
        for ($i = 0; $i < 4; $i++) $this->reportSession('probe' . $i, $start);
        config(['smartroute.downgrade.probe_anomaly_threshold' => 0]);
        $this->events('connect_success', $start, 1, 'connected');
        $this->reportSession('connected', $start);
        $this->reportSession('desktop-no-samples', $start, [], 1200);
        foreach (['effective_connected_seconds' => 120, 'connection_presence_seconds' => 120,
            'effective_bytes_up' => 1, 'effective_bytes_down' => 1, 'distinct_destinations_count' => 1,
            'bidirectional_active_windows' => 1] as $field => $value) {
            $this->reportSession($field, $start, [$field => $value]);
        }
        $this->assertDecision('untrusted');
        $this->assertHistoryReset(false);
        $this->assertEquals(0, DB::table('v2_sr_behavior_daily_agg')->sum('stable_session_count'));
        $this->assertSame(0, DB::table('v2_sr_audit_logs')->count());
    }

    public function test_weighted_ratio_and_threshold_equality_are_device_specific_even_in_account_mode(): void
    {
        config(['smartroute.evaluation.data_scope' => 'account_history']);
        $yesterday = strtotime('yesterday noon', $this->now);
        for ($i = 0; $i < 2; $i++) {
            $this->reportSession('use' . $i, $yesterday - 86400, ['effective_bytes_up' => 100], 10, 'brief');
        }
        for ($i = 0; $i < 8; $i++) $this->reportSession('s' . $i, $yesterday);
        $this->assertHistoryReset(false); // 8/10 equals 0.8
        $this->reportSession('s8', $yesterday);
        $this->assertHistoryReset(true); // 9/11 exceeds 0.8 even though the mean of daily ratios is 0.5
        $this->assertDecision('untrusted', 0);
        $other = $this->device->replicate();
        $other->fill(['device_id' => 'other', 'trust_level' => 'untrusted'])->save();
        $this->scorer->evaluateAndUpdate(1, 'other');
        $this->assertSame('untrusted', $other->refresh()->trust_level);
        $this->assertHistoryReset(false, 'other');
    }

    public function test_expired_or_missing_raw_evidence_alone_cannot_reset_a_score(): void
    {
        for ($i = 0; $i < 5; $i++) $this->reportSession('old' . $i, $this->now - 15 * 86400);
        $this->assertHistoryReset(false);
        DB::table('v2_sr_behavior_daily_agg')->update(['date' => date('Y-m-d', $this->now)]);
        $this->scorer->evaluateAndUpdate(1, 'pc');
        $this->assertHistoryReset(false);
        $this->assertResetCount(0);
    }

    public function test_low_volume_probe_days_cannot_outweigh_sessions_on_a_busier_day(): void
    {
        $yesterday = strtotime('yesterday noon', $this->now);
        for ($i = 0; $i < 2; $i++) {
            $this->reportSession('use' . $i, $yesterday - 5 * 86400, ['effective_bytes_up' => 1], 10, 'brief');
        }
        for ($i = 0; $i < 5; $i++) $this->reportSession('s' . $i, $yesterday - $i * 86400);
        // Five probe days out of six, but only five of the seven sessions were probes.
        $this->assertHistoryReset(false);
    }

    /**
     * Interleave an admin review between the evidence query and writeback. SQLite has no
     * row locks, so this exercises the stale-snapshot check rather than MySQL lock behavior.
     * @dataProvider scoringPaths
     */
    public function test_admin_review_wins_over_an_in_flight_decision(string $path): void
    {
        $reviewed = false;
        DB::listen(function ($query) use (&$reviewed) {
            if (!$reviewed && stripos($query->sql, 'count(distinct') !== false
                && strpos($query->sql, 'v2_sr_telemetry_events') !== false) {
                $reviewed = true;
                DB::table('v2_sr_device_profiles')->where('device_id', 'pc')
                    ->update(['probe_reviewed_at' => time()]);
            }
        });
        if ($path === 'history') {
            for ($i = 0; $i < 4; $i++) $this->reportSession('s' . $i, $this->now - 600);
            $this->seedScore();
            $this->reportSession('s4', $this->now - 600);
        } else {
            $this->seedScore();
            $this->events('manual_single_latency_test', $this->now - 600, 10);
        }
        $this->assertTrue($reviewed);
        $this->assertDecision('basic', 55);
        $this->assertSame(0, DB::table('v2_sr_audit_logs')->count());
    }

    /** @dataProvider partialResets */
    public function test_reset_preserves_access_and_cooldown_and_is_logged_only_once(
        string $path, string $level, int $score
    ): void
    {
        if ($path === 'history') {
            for ($i = 0; $i < 4; $i++) $this->reportSession('s' . $i, $this->now - 600);
        }
        $this->seedScore('domestic_limited', $level, $score);
        $this->device->update([
            'cooldown_until' => $this->now + 86400, 'exposure_tier_override' => 'domestic_limited',
        ]);
        if ($path === 'history') {
            $this->reportSession('s4', $this->now - 600);
            $this->assertHistoryReset(true);
            $this->scorer->evaluateAndUpdate(1, 'pc');
        } else {
            $this->events('manual_single_latency_test', $this->now - 600, 10);
            $this->events('manual_batch_latency_test', $this->now);
        }
        $this->assertDecision('untrusted', 0, 'domestic_limited');
        $this->assertSame('domestic_limited', $this->device->exposure_tier_override);
        $this->assertSame($this->now + 86400, $this->device->cooldown_until);
        $this->assertNull($this->device->manual_ban_until);
        $this->assertNull($this->device->probe_reviewed_at);
        $this->assertResetCount(1);
    }

    public static function scoringPaths(): array
    {
        return [['realtime'], ['history']];
    }

    public static function partialResets(): array
    {
        return [
            ['realtime', 'untrusted', 8], ['history', 'untrusted', 8],
            ['realtime', 'basic', 0], ['history', 'basic', 0],
        ];
    }

    public function test_manual_blacklist_survives_scoring_until_release_or_expiry(): void
    {
        $this->seedScore();
        $this->admin('blacklisted');
        $this->events('manual_single_latency_test', $this->now - 600, 10);
        for ($i = 0; $i < 5; $i++) $this->reportSession('s' . $i, $this->now - 5400);
        $this->scorer->evaluateAndUpdate(1, 'pc');
        $this->assertDecision('blacklisted', 55);
        $this->assertResetCount(0);
        $this->assertGreaterThan($this->now, $this->device->manual_ban_until);
        $this->admin('untrusted');
        $this->assertDecision('untrusted');
        $this->assertNull($this->device->manual_ban_until);
        $this->assertGreaterThanOrEqual($this->now, $this->device->probe_reviewed_at);
        $this->admin('blacklisted');
        $this->device->refresh()->update(['manual_ban_until' => $this->now - 1]);
        $this->scorer->evaluateAndUpdate(1, 'pc');
        $this->assertDecision('untrusted');
    }
}
