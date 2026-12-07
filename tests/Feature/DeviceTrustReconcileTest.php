<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DeviceTrustReconcileTest extends TestCase
{
    private const FROM = '2026-12-07T00:00:00Z';
    private const TO = '2026-12-07T00:10:00Z';
    private $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'reconcile_test',
            'database.connections.reconcile_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'device_trust.enabled' => true,
            'device_trust.nodes' => [9 => ['token' => str_repeat('x', 32)]],
        ]);
        require_once database_path('migrations/2026_12_07_000001_create_device_trust_pilot.php');
        (new \CreateDeviceTrustPilot())->up();
    }

    protected function tearDown(): void
    {
        DB::purge('reconcile_test');
        parent::tearDown();
    }

    private function add(int $node, int $account, string $install, int $start, int $end, int $up, int $down): void
    {
        $base = strtotime(self::FROM);
        DB::table('v2_dt_usage_records')->insert([
            'batch_pk' => 1, 'node_id' => $node, 'sample_id' => sprintf('00000000-0000-4000-8000-%012d', ++$this->sequence),
            'sample_sha256' => str_repeat('a', 64), 'credential_id' => 30, 'generation' => 1,
            'account_id' => $account, 'install_id' => str_repeat($install, 64), 'protocol' => 'vless',
            'started_at' => $base + $start, 'ended_at' => $base + $end, 'bytes_up' => $up, 'bytes_down' => $down,
            'rule_version' => 1, 'observations' => '[]',
        ]);
    }

    private function runCommand(string $node = '9', string $from = self::FROM, string $to = self::TO): array
    {
        $status = Artisan::call('device-trust:reconcile', ['node' => $node, 'from' => $from, 'to' => $to]);
        return [$status, json_decode(trim(Artisan::output()), true, 16, JSON_THROW_ON_ERROR)];
    }

    public function test_raw_bytes_group_by_account_and_install_with_one_read_only_snapshot(): void
    {
        $this->add(9, 1, 'b', 0, 50, 4503599627370495, 12);
        $this->add(9, 1, 'c', 25, 60, 4503599627370495, 5);
        $this->add(9, 2, 'b', 50, 600, 7, 8);
        $this->add(9, 3, 'c', -60, 0, 234, 30);
        $this->add(9, 3, 'c', 600, 660, 567, 90);
        $this->add(8, 2, 'b', -10, 10, 999, 999);

        DB::enableQueryLog();
        [$code, $out] = $this->runCommand();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertSame(0, $code);
        $this->assertSame('shadow', $out['source']);
        $this->assertSame(['samples' => 3, 'bytes_up' => '9007199254740997', 'bytes_down' => '25'], $out['totals']);
        $this->assertSame([
            ['account_id' => 1, 'samples' => 2, 'bytes_up' => '9007199254740990', 'bytes_down' => '17'],
            ['account_id' => 2, 'samples' => 1, 'bytes_up' => '7', 'bytes_down' => '8'],
        ], $out['accounts']);
        $this->assertSame([
            ['install_id' => str_repeat('b', 64), 'samples' => 2, 'bytes_up' => '4503599627370502', 'bytes_down' => '20'],
            ['install_id' => str_repeat('c', 64), 'samples' => 1, 'bytes_up' => '4503599627370495', 'bytes_down' => '5'],
        ], $out['installs']);
        $this->assertCount(1, $queries);
        $this->assertStringContainsString('select', strtolower($queries[0]['query']));
    }

    public function test_range_cutting_samples_returns_error_instead_of_partial_totals(): void
    {
        $this->add(9, 1, 'a', -10, 10, 100, 80);
        $this->add(9, 1, 'b', 595, 610, 90, 1);
        [$code, $out] = $this->runCommand();
        $this->assertNotSame(0, $code);
        $this->assertSame('sample_crosses_window', $out['error']);
        $this->assertSame(2, $out['partial_samples']);
        $this->assertArrayNotHasKey('totals', $out);
    }

    public function test_invalid_windows_unknown_nodes_and_disabled_switch(): void
    {
        [$code, $out] = $this->runCommand();
        $this->assertSame(0, $code);
        $this->assertSame(['samples' => 0, 'bytes_up' => '0', 'bytes_down' => '0'], $out['totals']);
        $this->assertSame([], $out['accounts']);
        $this->assertSame([], $out['installs']);
        foreach ([['9', self::TO, self::FROM], ['9', self::FROM, self::FROM],
            ['9', '2026-02-30T00:00:00Z', self::TO], ['9', '2026-12-07T00:00:00+08:00', self::TO]] as $args) {
            [$code, $out] = $this->runCommand(...$args);
            $this->assertSame(2, $code);
            $this->assertSame('invalid_utc_window', $out['error']);
        }
        [$code, $out] = $this->runCommand('8');
        $this->assertSame(1, $code);
        $this->assertSame('node_not_in_pilot', $out['error']);
        config(['device_trust.enabled' => false]);
        [$code, $out] = $this->runCommand();
        $this->assertSame(1, $code);
        $this->assertSame('pilot_disabled', $out['error']);
    }
}
