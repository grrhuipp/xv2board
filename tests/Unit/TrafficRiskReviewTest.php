<?php

namespace Tests\Unit;

use App\Models\SmartRoute\SrAuditLog;
use App\Models\SmartRoute\SrClientSession;
use App\Services\SmartRoute\TelemetryIngestService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TrafficRiskReviewTest extends TestCase
{
    private $connection;
    private $redis;
    private $service;
    private $day;
    private $due;

    protected function setUp(): void
    {
        parent::setUp();
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('Requires pdo_sqlite.');
        }
        $this->connection = config('database.default');
        config([
            'database.default' => 'traffic_test',
            'database.connections.traffic_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'smartroute.telemetry.cross_validate_with_server' => 1,
            'smartroute.telemetry.suspicious_deviation_threshold' => 0.5,
        ]);
        Schema::create('v2_sr_client_sessions', function (Blueprint $t) {
            $t->increments('id');
            $t->string('session_id')->unique();
            $t->string('device_id');
            $t->string('session_type')->default('brief');
            foreach (['user_id', 'started_at', 'ended_at', 'created_at', 'updated_at',
                'telemetry_suspicious', 'effective_bytes_up', 'effective_bytes_down'] as $field) {
                $t->integer($field)->default(0);
            }
        });
        Schema::create('v2_stat_user', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('user_id');
            $t->integer('record_at');
            $t->string('record_type')->default('d');
            $t->float('server_rate')->default(1);
            $t->integer('u');
            $t->integer('d');
        });
        Schema::create('v2_sr_audit_logs', function (Blueprint $t) {
            $t->increments('id');
            foreach (['request_id', 'operator_type', 'action', 'target_type', 'before_json',
                'after_json', 'reason', 'ip'] as $field) {
                $t->string($field)->nullable();
            }
            foreach (['operator_id', 'target_id', 'created_at'] as $field) {
                $t->integer($field)->nullable();
            }
        });
        $this->redis = new class {
            public $pending = [];
            public function connection() { return $this; }
            public function zadd($key, $score, $member)
            {
                $created = !isset($this->pending[$key][$member]);
                $this->pending[$key][$member] = (int)$score;
                return (int)$created;
            }
            public function zrangebyscore($key, $min, $max, $options = [])
            {
                $due = array_filter($this->pending[$key] ?? [], static function ($score) use ($min, $max) {
                    return ($min === '-inf' || $score >= $min) && $score <= $max;
                });
                asort($due);
                [$offset, $limit] = $options['limit'] ?? [0, count($due)];
                return array_map('strval', array_slice(array_keys($due), $offset, $limit));
            }
            public function zrem($key, $member)
            {
                $exists = isset($this->pending[$key][$member]);
                unset($this->pending[$key][$member]);
                if (empty($this->pending[$key])) unset($this->pending[$key]);
                return (int)$exists;
            }
        };
        Redis::swap($this->redis);
        $this->service = new TelemetryIngestService();
        $this->day = strtotime('2026-10-15');
        $this->due = strtotime('2026-10-16') + 3600;
    }

    protected function tearDown(): void
    {
        if ($this->connection !== null) {
            DB::purge('traffic_test');
            config(['database.default' => $this->connection]);
        }
        parent::tearDown();
    }

    private function report(int $bytes, string $device = 'pc', int $flag = 0): SrClientSession
    {
        $n = SrClientSession::count() + 1;
        $end = $this->day + 3600 * $n;
        return SrClientSession::create([
            'user_id' => 7, 'session_id' => 'test-' . $n, 'device_id' => $device,
            'started_at' => $end - 120, 'ended_at' => $end, 'created_at' => $end, 'updated_at' => $end,
            'effective_bytes_up' => 1000, 'effective_bytes_down' => $bytes - 1000,
            'telemetry_suspicious' => $flag,
        ]);
    }

    private function accountTotal(int $bytes, ?int $date = null): void
    {
        DB::table('v2_stat_user')->updateOrInsert(
            ['user_id' => 7, 'record_at' => $date ?? $this->day],
            ['u' => 500, 'd' => $bytes - 500]
        );
    }

    public function test_pending_excess_is_deduplicated_and_audited_only_after_settlement(): void
    {
        $this->accountTotal(100000000);
        $s = $this->report(180000000);
        $this->service->reviewTraffic($s, $s->ended_at);
        $this->service->reviewTraffic($s->fresh(), $s->ended_at + 60);
        $this->assertCount(1, $this->redis->pending);
        $this->assertSame([$this->due], array_values(reset($this->redis->pending)));
        $this->assertSame(0, $this->service->reviewPendingTraffic($this->due - 1));
        $this->assertSame(0, $s->fresh()->telemetry_suspicious);
        $this->assertSame(0, SrAuditLog::count());

        $this->assertSame(1, $this->service->reviewPendingTraffic($this->due));
        $this->assertSame(1, $s->fresh()->telemetry_suspicious);
        $this->assertEmpty($this->redis->pending);
        $this->assertSame(0, $this->service->reviewPendingTraffic($this->due + 60));
        $this->service->reviewTraffic($s->fresh(), $this->due + 120);
        $this->assertSame(1, SrAuditLog::count());
        $audit = SrAuditLog::first();
        $this->assertSame('traffic.account_excess', $audit->action);
        $this->assertSame('user', $audit->target_type);
        $this->assertSame(7, (int)$audit->target_id);
        $this->assertNotEmpty($audit->request_id);
        $this->assertEquals(1, $audit->after_json['session_count']);
        $this->assertEquals(180000000, $audit->after_json['client_bytes']);
        $this->assertEquals(100000000, $audit->after_json['server_bytes']);
        $this->assertEquals(0.5, $audit->after_json['threshold']);
    }

    public function test_late_server_accounting_clears_pending_without_flag_or_audit(): void
    {
        $this->accountTotal(100000000);
        $s = $this->report(180000000);
        $this->service->reviewTraffic($s, $s->ended_at);
        $this->assertNotEmpty($this->redis->pending);
        // Exactly 50% above the corrected ledger is within tolerance.
        $this->accountTotal(120000000);
        $this->service->reviewPendingTraffic($this->due);
        $this->assertEmpty($this->redis->pending);
        $this->assertSame(0, $s->fresh()->telemetry_suspicious);
        $this->assertSame(0, SrAuditLog::count());
    }

    public function test_small_sessions_on_the_same_device_do_not_rewrite_an_old_flag(): void
    {
        $this->accountTotal(100000000);
        $old = $this->report(700000, 'pc', 1);
        $new = $this->report(600000);
        $this->service->reviewTraffic($new, $new->ended_at);
        $this->service->reviewTraffic($old, $this->due);
        $this->service->reviewTraffic($new, $this->due);
        $this->assertSame(1, $old->fresh()->telemetry_suspicious);
        $this->assertSame(0, $new->fresh()->telemetry_suspicious);
        $this->assertEmpty($this->redis->pending);
        $this->assertSame(0, SrAuditLog::count());
    }

    public function test_missing_historical_statistics_cannot_be_replaced_with_todays_total(): void
    {
        $this->accountTotal(1000000, strtotime('2026-10-16'));
        $s = $this->report(90000000);
        $this->service->reviewTraffic($s, $this->due);
        $this->assertSame(0, $s->fresh()->telemetry_suspicious);
        $this->assertSame(0, SrAuditLog::count());
    }

    public function test_account_excess_across_devices_has_one_audit_and_one_marker(): void
    {
        $this->accountTotal(100000000);
        $one = $this->report(90000000);
        $two = $this->report(90000000, 'mobile');
        foreach ([$one, $two, $two, $one] as $s) {
            $this->service->reviewTraffic($s->fresh(), $this->due);
        }
        $this->assertSame(1, SrClientSession::where('telemetry_suspicious', 1)->count());
        $this->assertSame(1, SrAuditLog::where('action', 'traffic.account_excess')->count());
        $this->assertEquals(2, SrAuditLog::first()->after_json['session_count']);
    }
}
