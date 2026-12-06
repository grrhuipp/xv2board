<?php

namespace Tests\Unit;

use App\Models\SmartRoute\SrClientSession;
use App\Services\SmartRoute\TrafficRiskPolicy;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TrafficRiskPolicyTest extends TestCase
{
    private $connection;
    private $day;
    private $next;
    private $policy;

    protected function setUp(): void
    {
        parent::setUp();
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('Requires pdo_sqlite.');
        }
        $this->connection = config('database.default');
        config([
            'database.default' => 'risk_test',
            'database.connections.risk_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'smartroute.telemetry.cross_validate_with_server' => 1,
            'smartroute.telemetry.suspicious_deviation_threshold' => 0.5,
        ]);
        Schema::create('v2_sr_client_sessions', function (Blueprint $t) {
            $t->increments('id');
            $t->string('session_id')->unique();
            $t->integer('user_id');
            $t->string('device_id');
            $t->integer('started_at')->nullable();
            $t->integer('ended_at')->nullable();
            $t->bigInteger('effective_bytes_up');
            $t->bigInteger('effective_bytes_down');
        });
        Schema::create('v2_stat_user', function (Blueprint $t) {
            $t->integer('user_id');
            $t->decimal('server_rate');
            $t->integer('record_at');
            $t->string('record_type');
            $t->bigInteger('u');
            $t->bigInteger('d');
        });
        $this->day = strtotime('2026-10-01');
        $this->next = strtotime('tomorrow', $this->day);
        $this->policy = new TrafficRiskPolicy();
    }

    protected function tearDown(): void
    {
        if ($this->connection !== null) {
            DB::purge('risk_test');
            config(['database.default' => $this->connection]);
        }
        parent::tearDown();
    }

    private function report($name, $start, $end, $up, $down = 0, $user = 1): SrClientSession
    {
        DB::table('v2_sr_client_sessions')->updateOrInsert(['session_id' => $name], [
            'user_id' => $user, 'device_id' => $name,
            'started_at' => $start, 'ended_at' => $end,
            'effective_bytes_up' => $up, 'effective_bytes_down' => $down,
        ]);
        return SrClientSession::where('session_id', $name)->firstOrFail();
    }

    private function bucket($day, $up, $down = 0, $rate = 1, $type = 'd', $user = 1): void
    {
        DB::table('v2_stat_user')->insert([
            'user_id' => $user, 'server_rate' => $rate,
            'record_at' => $day, 'record_type' => $type, 'u' => $up, 'd' => $down,
        ]);
    }

    public function test_raw_account_totals_include_all_rates_and_closed_devices_once(): void
    {
        $d = $this->day;
        $this->bucket($d, 40, 0, 3);
        $this->bucket($d, 0, 60, 0.5);
        $this->bucket($d, 999, 0, 2, 'm');
        $this->bucket($d, 999, 0, 1, 'd', 2);
        $this->bucket($d + 1, 999);
        $this->bucket($this->next, 999);
        $s = $this->report('a', $d + 5, $d + 60, 3, 2);
        $this->assertSame('within', $this->policy->assess($s, $d + 60)['state']);
        $this->report('other-user', $d, $d + 1, 999, 0, 2);
        $this->report('open', $d, null, 999);
        $this->report('reversed', $d + 1, $d, 999);
        $this->report('day-before', $d - 1, $d + 1, 999);
        $this->report('day-after', $this->next - 1, $this->next + 1, 999);
        $this->report('b', $d + 60, $this->next, 0, 145);
        $at = $this->next + 3600;
        $r = $this->policy->assess($s, $at);
        $this->assertSame([
            'state' => 'within', 'retry_at' => null, 'first_day' => $d,
            'end_exclusive' => $this->next, 'threshold' => 0.5,
            'session_count' => 2, 'client_bytes' => 150, 'server_bytes' => 100,
        ], $r);
        $this->report('b', $d + 60, $this->next, 1, 145);
        $r = $this->policy->assess($s, $at);
        $this->assertSame('over', $r['state']);
        $this->assertSame(2, $r['session_count']);
        $this->assertSame(151, $r['client_bytes']);
        $zero = $this->report('zero', $d, $d + 1, 0);
        $this->assertSame('within', $this->policy->assess($zero, $at)['state']);
    }

    public function test_grace_period_and_late_accounting_are_reversible(): void
    {
        $at = $this->next + 3600;
        $s = $this->report('a', $this->day, $this->day + 10, 115);
        config(['smartroute.telemetry.suspicious_deviation_threshold' => 0.15]);
        $r = $this->policy->assess($s, $at - 1);
        $this->assertSame('pending', $r['state']);
        $this->assertSame($at, $r['retry_at']);
        $this->assertSame('insufficient', $this->policy->assess($s, $at)['state']);
        $this->bucket($this->day, 99);
        $this->assertSame('pending', $this->policy->assess($s, $at - 1)['state']);
        $this->assertSame('over', $this->policy->assess($s, $at)['state']);
        $this->bucket($this->day, 1, 0, 2);
        $this->assertSame('within', $this->policy->assess($s, $at + 1)['state']);
    }

    public function test_cross_midnight_requires_complete_daily_coverage_before_warning(): void
    {
        $d = $this->day;
        $n = $this->next;
        $until = strtotime('tomorrow', $n);
        $at = $until + 3600;
        $s = $this->report('spanning', $n - 10, $n + 10, 130);
        $prior = $this->report('midnight', $n - 1, $n, 15);
        $this->report('later', $n, $n + 2, 6);
        $this->bucket($d, 10);
        $this->assertSame('within', $this->policy->assess($prior, $at)['state']);
        $this->assertSame($n, $this->policy->assess($prior, $at)['end_exclusive']);
        $this->assertSame('insufficient', $this->policy->assess($s, $at)['state']);
        $this->bucket($n, 90);
        $r = $this->policy->assess($s, $at);
        $this->assertSame('over', $r['state']);
        $this->assertSame($until, $r['end_exclusive']);
        $this->assertSame(3, $r['session_count']);
        $this->assertSame(151, $r['client_bytes']);
        $this->assertSame(100, $r['server_bytes']);
    }

    public function test_bad_times_retention_clock_skew_and_disabled_policy(): void
    {
        $now = $this->day;
        foreach ([[null, $now], [$now, null], [$now, $now - 1], [$now, $now + 301],
                  [strtotime('-45 days', $now) - 1, $now]] as [$start, $end]) {
            $s = $this->report('bad', $start, $end, 100);
            $r = $this->policy->assess($s, $now);
            $this->assertSame('invalid', $r['state']);
            $this->assertNull($r['retry_at']);
        }
        $s = $this->report('instant', $now, $now, 1);
        $this->report('skewed', $now, $now + 300, 2);
        $this->report('future', $now, $now + 301, 999);
        $this->bucket($now, 10);
        $r = $this->policy->assess($s, $now);
        $this->assertSame('within', $r['state']);
        $this->assertSame(3, $r['client_bytes']);
        $this->assertSame($this->next, $r['end_exclusive']);
        config(['smartroute.telemetry.cross_validate_with_server' => 0]);
        Schema::drop('v2_stat_user');
        $this->assertSame('disabled', $this->policy->assess($s, $now)['state']);
    }
}
