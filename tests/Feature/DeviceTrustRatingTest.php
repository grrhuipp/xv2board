<?php

namespace Tests\Feature;

use App\Services\DeviceTrust\DeviceTrustPolicyService;
use App\Services\DeviceTrust\InstallRatingService;
use App\Services\DeviceTrust\InstallRestrictionService;
use App\Services\DeviceTrust\LegacyEvidenceService;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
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
            'app.timezone' => 'Asia/Shanghai', 'cache.default' => 'array',
            'app.key' => 'base64:' . base64_encode(random_bytes(32))]);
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
        $this->rating = new InstallRatingService($policies, new LegacyEvidenceService(), new InstallRestrictionService());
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

    private function createMigratedInstallation(): void
    {
        require_once database_path('migrations/2026_12_07_000002_create_device_trust_migration_anchors.php');
        require_once database_path('migrations/2026_12_07_000004_create_device_trust_legacy_days.php');
        (new \CreateDeviceTrustMigrationAnchors())->up();
        (new \CreateDeviceTrustLegacyDays())->up();
        DB::unprepared('CREATE TABLE v2_sr_device_profiles (id INTEGER PRIMARY KEY, user_id INTEGER,
            device_id TEXT, status INTEGER, trust_level TEXT, manual_ban_until INTEGER, public_key TEXT);
            CREATE TABLE v2_user_devices (id INTEGER PRIMARY KEY, user_id INTEGER, device_id TEXT, status INTEGER);');
        $seat = ['id' => 1, 'user_id' => 1, 'device_id' => 'dev_old', 'status' => 1];
        DB::table('v2_user_devices')->insert($seat);
        DB::table('v2_sr_device_profiles')->insert($seat + ['trust_level' => 'trusted', 'public_key' => 'frozen']);
        DB::table('v2_dt_legacy_anchors')->insert(['user_id' => 1, 'device_id' => 'dev_old',
            'binding_row' => 1, 'profile_row' => 1, 'public_key' => 'frozen']);
        DB::table('v2_dt_credentials')->insert(['user_id' => 1, 'install_id' => $this->install, 'binding_device_id' => 'dev_old',
            'protocol_secret' => 'test', 'created_at' => 1, 'updated_at' => 1]);
    }

    public function test_manual_hold_follows_verified_old_device_across_accounts_but_expires_without_wiping_usage(): void
    {
        $this->createMigratedInstallation();
        $t = $this->timestamp('2026-12-05 12:00:00');
        $now = now()->timestamp;
        // All actual qualifying use came from another account on the same installation.
        $this->sample($t, $t + 2, [$this->obs('service', 5, $t, $t + 2)], 2, 2);
        $profile = DB::table('v2_sr_device_profiles')->where('id', 1);
        $profile->update(['trust_level' => 'blacklisted']);
        self::assertSame('L1', $this->rating->evaluate($this->install)['tier']);
        $profile->update(['manual_ban_until' => $now + 1]);
        $held = $this->rating->evaluate($this->install);
        self::assertSame('L0', $held['tier']);
        self::assertContains('manual_device_restriction', $held['levels']['L1']['reasons']);
        $other = hash('sha256', 'other key on banned account');
        $this->sample($t, $t + 2, [$this->obs('service', 5, $t, $t + 2)], 2, 1, 1, $other);
        self::assertSame('L1', $this->rating->evaluate($other)['tier']);
        $profile->update(['manual_ban_until' => $now]);
        $released = $this->rating->evaluate($this->install);
        self::assertSame('L1', $released['tier']);
        self::assertSame($held['metrics'], $released['metrics']);
    }

    public function test_migrated_days_help_only_the_proved_device_and_cannot_supply_bytes_time_or_services(): void
    {
        $this->createMigratedInstallation();
        config(['device_trust.enabled' => true, 'device_trust.legacy_migration' => true,
            'device_trust.test_user_ids' => [1], 'device_trust.legacy_history_days' => 15, 'device_trust.legacy_history_ceiling' => 3]);
        foreach (['2026-12-02' => 3, '2026-12-03' => 2, '2026-12-04' => 1, '2026-12-05' => 1] as $date => $tier) {
            DB::table('v2_dt_legacy_days')->insert(['user_id' => 1, 'device_id' => 'dev_old',
                'day_start' => $this->timestamp($date), 'frozen_tier' => $tier]);
        }
        $rule = ['days' => 3, 'enabled' => true, 'services' => 1, 'bytes' => 5, 'active_seconds' => 2];
        $this->current['tiers'] = array_fill_keys(['L1', 'L2', 'L3'], $rule);
        $before = $this->rating->evaluate($this->install);
        self::assertSame('L0', $before['tier']);
        self::assertSame(['L1' => 4, 'L2' => 2, 'L3' => 1], $before['legacy_days']);
        self::assertSame(['services' => 1, 'bytes' => 5, 'active_seconds' => 2], $before['levels']['L1']['shortfall']);
        $this->current['tiers']['L2'] = ['enabled' => true, 'days' => 2, 'services' => 0, 'bytes' => 0, 'active_seconds' => 0];
        $atUpgrade = $this->rating->evaluate($this->install);
        self::assertSame('L2', $atUpgrade['tier']);
        self::assertSame(['days' => 0, 'services' => 0, 'bytes' => 0, 'active_seconds' => 0], $atUpgrade['metrics']);
        self::assertSame('L0', $this->rating->evaluate(hash('sha256', 'another installation'))['tier']);
        $this->current['tiers']['L2'] = $rule;
        $t = $this->timestamp('2026-12-05 12:00:00');
        $this->sample($t, $t + 2, [$this->obs('service', 5, $t, $t + 2)], 2, 2);
        $result = $this->rating->evaluate($this->install);
        self::assertSame(['days' => 1, 'services' => 1, 'bytes' => 5, 'active_seconds' => 2], $result['metrics']);
        self::assertSame(['L1' => 3, 'L2' => 2, 'L3' => 1], $result['legacy_days']);
        self::assertSame(3, $result['levels']['L2']['credited_days']);
        self::assertSame(['days' => 1], $result['levels']['L3']['shortfall']);
        self::assertSame('L2', $result['tier']);
    }

    public function test_operator_actions_require_admin_and_known_install_are_versioned_and_expire(): void
    {
        $path = '/' . collect(app('router')->getRoutes()->getRoutes())->first(function ($route) {
            return str_ends_with($route->uri(), '/device-trust/install/restriction');
        })->uri();
        config(['cache.default' => 'array', 'device_trust.enabled' => true]);
        Cache::forever('review-admin', ['id' => 71, 'is_admin' => 1]);
        Cache::forever('ordinary-member', ['id' => 72, 'is_admin' => 0]);
        $admin = ['Authorization' => 'review-admin'];
        $input = ['install_id' => $this->install, 'revision' => 0, 'restricted' => true,
            'reason' => 'Manual review', 'until' => null, 'admin_id' => 15, 'user' => ['id' => 15]];
        $this->postJson($path, $input)->assertForbidden();
        $this->postJson($path, $input, ['Authorization' => 'ordinary-member'])->assertForbidden();
        $this->postJson($path, $input, $admin)->assertStatus(503);
        require_once database_path('migrations/2026_12_07_000005_create_device_trust_restrictions.php');
        (new \CreateDeviceTrustRestrictions())->up();
        $this->postJson($path, $input, $admin)->assertNotFound();
        DB::table('v2_dt_credentials')->insert(['user_id' => 2, 'install_id' => $this->install, 'binding_device_id' => $this->install,
            'protocol_secret' => 'test', 'created_at' => 1, 'updated_at' => 1]);
        $now = now()->timestamp;
        $t = $now - 7;
        $this->sample($t, $t + 2, [$this->obs('service', 5, $t, $t + 2)]);
        foreach ([['reason' => ' '], ['restricted' => 'false'], ['until' => $now], ['revision' => -1]] as $bad) {
            $this->postJson($path, array_replace($input, $bad), $admin)->assertStatus(422);
        }
        $this->postJson($path, $input, $admin)->assertOk()->assertJsonPath('data.admin_id', 71)
            ->assertJsonPath('data.until', null)->assertJsonPath('data.revision', 1);
        $held = $this->rating->evaluate($this->install);
        self::assertSame('L0', $held['tier']);
        self::assertSame('Manual review', $held['manual_restriction']['reason']);
        $this->postJson($path, array_replace($input, ['restricted' => false]), $admin)->assertStatus(409);
        $this->postJson($path, array_replace($input, ['revision' => 1, 'until' => $now + 10]), $admin)
            ->assertOk()->assertJsonPath('data.revision', 2);
        Carbon::setTestNow(Carbon::createFromTimestamp($now + 10));
        $after = $this->rating->evaluate($this->install);
        self::assertNull($after['manual_restriction']);
        self::assertSame(2, $after['restriction_revision']);
        self::assertSame('L1', $after['tier']);
        self::assertSame($held['metrics'], $after['metrics']);
        config(['device_trust.enabled' => false]);
        $this->postJson($path, array_replace($input, ['revision' => 2]), $admin)->assertNotFound();
        self::assertSame([1, 2], DB::table('v2_dt_restriction_events')->orderBy('revision')->pluck('revision')->all());
    }

    public static function historicalDailyAllowances(): array
    {
        return [[6, 14], [12, 24]];
    }

    public function test_recovered_device_keeps_usage_and_restrictions_across_signing_keys(): void
    {
        $this->createMigratedInstallation();
        require_once database_path('migrations/2026_12_07_000005_create_device_trust_restrictions.php');
        require_once database_path('migrations/2026_12_07_000006_create_device_trust_hardware.php');
        require_once database_path('migrations/2026_12_07_000007_create_device_trust_source_events.php');
        require_once database_path('migrations/2026_12_07_000009_create_device_trust_hardware_takeovers.php');
        (new \CreateDeviceTrustRestrictions())->up();
        (new \CreateDeviceTrustHardware())->up();
        (new \CreateDeviceTrustSourceEvents())->up();
        (new \CreateDeviceTrustHardwareTakeovers())->up();
        config(['device_trust.enabled' => true, 'device_trust_sources.enabled' => true,
            'device_trust.legacy_migration' => true, 'device_trust.test_user_ids' => [1],
            'device_trust.legacy_history_days' => 15, 'device_trust.legacy_history_ceiling' => 3]);
        $this->app->instance(InstallRatingService::class, $this->rating);
        Cache::forever('rating-admin', ['id' => 71, 'is_admin' => 1]);
        $admin = ['Authorization' => 'rating-admin'];
        $restriction = '/' . collect(app('router')->getRoutes()->getRoutes())->first(fn($route) =>
            str_ends_with($route->uri(), '/device-trust/install/restriction'))->uri();
        $read = fn($id) => $this->getJson(dirname($restriction) . '/' . $id . '/rating', $admin);

        // Persist the identity mapping resulting from a verified recovery.
        $device = 'DVE_' . hash('sha256', 'proven hardware');
        $recovered = hash('sha256', 'reinstalled signing key');
        $other = hash('sha256', 'different machine on same account');
        DB::table('v2_dt_hw_devices')->insert(['device_id' => $device, 'owner_install_id' => $this->install,
            'current_install_id' => $recovered, 'last_challenge' => 2]);
        foreach ([$this->install, $recovered] as $key) {
            DB::table('v2_dt_hw_keys')->insert(['install_id' => $key, 'device_id' => $device]);
        }
        $now = now()->timestamp;
        $t = $this->timestamp('2026-12-06 11:00:00');
        $service = hash('sha256', 'one service');
        $this->sample($t, $t + 3, [$this->obs($service, 10, $t, $t + 3)]);
        $this->sample($t + 2, $t + 5, [$this->obs($service, 20, $t + 2, $t + 5)], 2, 2, 2);
        $this->sample($t, $t + 6, [$this->obs($service, 99, $t, $t + 6)], 2, 1, 1, $other);
        foreach (['2026-12-05', '2026-12-06'] as $day) {
            DB::table('v2_dt_legacy_days')->insert(['user_id' => 1, 'device_id' => 'dev_old',
                'day_start' => $this->timestamp($day), 'frozen_tier' => 1]);
        }
        $metrics = ['days' => 1, 'services' => 1, 'bytes' => 30, 'active_seconds' => 5];
        foreach ([$device, $this->install, $recovered] as $key) {
            $read($key)->assertOk()->assertJsonPath('data.device_id', $device)
                ->assertJsonPath('data.install_id', $this->install)->assertJsonPath('data.metrics', $metrics)
                ->assertJsonPath('data.legacy_days.L1', 1)->assertJsonPath('data.tier', 'L1');
        }
        $read('DVE_' . $other)->assertNotFound();
        $read($device)->assertJsonPath('data.hardware_conflict', false)->assertJsonPath('data.hardware_conflict_detail', null)
            ->assertJsonPath('data.hardware_takeovers', 0);
        DB::table('v2_dt_hw_takeovers')->insert(['device_id' => $device, 'install_id' => $recovered, 'taken_at' => now()->timestamp - 60]);
        DB::table('v2_dt_hw_conflicts')->insert(['device_id' => $device, 'first_refused_at' => now()->timestamp - 30,
            'last_refused_at' => now()->timestamp - 10, 'refusal_count' => 2]);
        foreach ([$device, $recovered] as $key) {
            $read($key)->assertJsonPath('data.hardware_conflict', true)->assertJsonPath('data.hardware_takeovers', 1)
                ->assertJsonPath('data.hardware_conflict_detail.refusal_count', 2)
                ->assertJsonPath('data.hardware_conflict_detail.last_refused_at', now()->timestamp - 10);
        }
        $read($other)->assertJsonPath('data.hardware_conflict', false)->assertJsonPath('data.device_id', null);

        $incident = ['install_id' => $this->install, 'credential_id' => 1, 'region_a' => 'CN-BJ', 'region_b' => 'CN-GD',
            'started_at' => $now - 15, 'overlap_seconds' => 10];
        DB::table('v2_dt_source_incidents')->insert($incident + ['generation' => 1, 'new_generation' => 2,
            'reason' => 'credential_rotated', 'occurred_at' => $now - 1]);
        $read($recovered)->assertJsonPath('data.tier', 'L1')->assertJsonPath('data.source_restriction', null)
            ->assertJsonPath('data.source_incidents.0.reason', 'credential_rotated');
        DB::table('v2_dt_source_incidents')->insert($incident + ['generation' => 2, 'new_generation' => 3,
            'reason' => 'repeated_credential_sharing', 'occurred_at' => $now, 'hold_until' => $now + 60]);
        $read($device)->assertJsonPath('data.tier', 'L0')->assertJsonPath('data.source_restriction.until', $now + 60)
            ->assertJsonPath('data.levels.L1.reasons', ['repeated_credential_sharing'])->assertJsonPath('data.metrics', $metrics);
        config(['device_trust_sources.enabled' => false]);
        $read($recovered)->assertJsonPath('data.tier', 'L0')->assertJsonPath('data.source_restriction.until', $now + 60);
        $read($other)->assertJsonPath('data.tier', 'L1')->assertJsonPath('data.source_incidents', [])
            ->assertJsonPath('data.metrics.bytes', 99);

        $action = ['install_id' => $device, 'revision' => 0, 'restricted' => true, 'reason' => 'manual review', 'until' => null];
        $this->postJson($restriction, $action, $admin)->assertOk()->assertJsonPath('data.revision', 1);
        $read($recovered)->assertJsonPath('data.levels.L1.reasons', ['manual_device_restriction', 'repeated_credential_sharing']);
        Carbon::setTestNow(Carbon::createFromTimestamp($now + 60));
        $read($this->install)->assertJsonPath('data.tier', 'L0')->assertJsonPath('data.source_restriction', null)
            ->assertJsonPath('data.manual_restriction.reason', 'manual review');
        $this->postJson($restriction, array_replace($action, [
            'install_id' => $recovered, 'revision' => 1, 'restricted' => false,
        ]), $admin)->assertOk()->assertJsonPath('data.revision', 2);
        $read($device)->assertJsonPath('data.tier', 'L1')->assertJsonPath('data.metrics', $metrics)
            ->assertJsonPath('data.legacy_days.L1', 1)->assertJsonCount(2, 'data.source_incidents');
    }

    public function test_preview_compares_one_recovered_install_with_historical_evidence_and_matches_the_actual_save(): void
    {
        $this->createMigratedInstallation();
        require_once database_path('migrations/2026_12_07_000003_create_device_trust_policies.php');
        require_once database_path('migrations/2026_12_07_000005_create_device_trust_restrictions.php');
        require_once database_path('migrations/2026_12_07_000006_create_device_trust_hardware.php');
        (new \CreateDeviceTrustPolicies())->up();
        (new \CreateDeviceTrustRestrictions())->up();
        (new \CreateDeviceTrustHardware())->up();
        config(['device_trust.enabled' => true, 'device_trust.daily_cache' => true, 'device_trust.legacy_migration' => true,
            'device_trust.test_user_ids' => [1], 'device_trust.legacy_history_days' => 15, 'device_trust.legacy_history_ceiling' => 2]);
        $device = 'DVE_' . hash('sha256', 'preview verified device');
        $recovered = hash('sha256', 'replacement signing key');
        DB::table('v2_dt_hw_devices')->insert(['device_id' => $device, 'owner_install_id' => $this->install,
            'current_install_id' => $recovered, 'last_challenge' => 2]);
        DB::table('v2_dt_hw_keys')->insert(['install_id' => $recovered, 'device_id' => $device]);
        $admin = ['authorization' => 'preview-admin'];
        Cache::forever('preview-admin', ['id' => 7, 'is_admin' => 1]);
        $policyUrl = '/' . collect(app('router')->getRoutes())->first(fn($r) =>
            str_ends_with($r->uri(), '/device-trust/policy'))->uri();
        $ratingUrl = dirname($policyUrl) . '/install/' . $device . '/rating';
        $post = fn($settings, $revision = 1) => $this->postJson($ratingUrl . '/preview', compact('settings', 'revision'), $admin);

        Carbon::setTestNow(Carbon::parse('2026-12-01 08:00:00', 'Asia/Shanghai'));
        $service = new DeviceTrustPolicyService();
        $settings = $service->adminSettings()['settings'];
        $settings['enabled'] = true;
        $settings['tiers']['L1']['enabled'] = $settings['tiers']['L2']['enabled'] = true;
        $settings['tiers']['L2']['days'] = 3;
        $settings['groups'][] = ['key' => 'video', 'name' => 'Video', 'weight_percent' => 50,
            'domains' => ['video.example'], 'ips' => []];
        $settings = $service->save($settings, 0)['settings'];
        $wire = $service->nodePolicy();
        $serviceId = $wire['groups'][0]['service_id'];
        foreach (['2026-12-05 09:00:00', '2026-12-07 09:00:00'] as $day) {
            $t = $this->timestamp($day);
            $this->sample($t, $t + 2, [$this->obs($serviceId, 20, $t, $t + 2)]);
        }
        DB::table('v2_dt_legacy_days')->insert(['user_id' => 1, 'device_id' => 'dev_old',
            'day_start' => $this->timestamp('2026-12-06 00:00:00'), 'frozen_tier' => 2]);
        Carbon::setTestNow(Carbon::parse('2026-12-07 12:00:00', 'Asia/Shanghai'));
        $cacheWrites = 0;
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Cache\Events\KeyWritten::class,
            function ($event) use (&$cacheWrites) {
                if (str_starts_with($event->key, 'dt:day:')) {
                    ++$cacheWrites;
                }
            });
        $draft = $settings;
        $draft['tiers']['L2']['days'] = 4;
        $draft['groups'][0]['weight_percent'] = 0;
        $draft['reading_grace_seconds'] = 60;
        DB::enableQueryLog();
        $data = $post($draft)->assertOk()->assertJsonPath('data.revision', 1)
            ->assertJsonPath('data.current.tier', 'L2')->assertJsonPath('data.preview.tier', 'L1')
            ->assertJsonPath('data.preview.lookup_id', $device)->assertJsonPath('data.preview.install_id', $this->install)
            ->assertJsonPath('data.preview.legacy_days.L2', 1)->assertJsonPath('data.preview.levels.L2.shortfall.days', 1)
            ->assertJsonPath('data.preview.metrics', ['days' => 2, 'services' => 1, 'bytes' => 20, 'active_seconds' => 2])
            ->assertJsonPath('data.preview.revision', 2)->assertJsonPath('data.preview.rule_version', 3)->json('data');
        $short = array_replace($draft, ['window_days' => 1]);
        $post($short)->assertOk()->assertJsonPath('data.preview.metrics.days', 1)
            ->assertJsonPath('data.preview.metrics.bytes', 10)->assertJsonPath('data.preview.legacy_days.L2', 0)
            ->assertJsonPath('data.preview.levels.L2.shortfall.days', 3);
        foreach (DB::getQueryLog() as $query) {
            self::assertDoesNotMatchRegularExpression('/^\s*(insert|update|delete|replace|create|alter|drop)\b/i', $query['query']);
        }
        DB::disableQueryLog();
        self::assertSame(0, $cacheWrites);
        self::assertSame($wire, $service->nodePolicy());
        self::assertSame($data['current'], $this->getJson($ratingUrl, $admin)->assertOk()->json('data'));
        $this->postJson($policyUrl, ['revision' => 1, 'settings' => $draft], $admin)->assertOk();
        self::assertSame($data['preview'], $this->getJson($ratingUrl, $admin)->assertOk()->json('data'));
        $post($draft)->assertStatus(409);

        DB::table('v2_dt_restriction_events')->insert(['install_id' => $this->install, 'revision' => 1, 'restricted' => true,
            'reason' => 'operator hold', 'admin_id' => 7, 'created_at' => now()->timestamp]);
        $post($settings, 2)->assertOk()->assertJsonPath('data.preview.tier', 'L0')
            ->assertJsonPath('data.preview.levels.L2.reasons', ['manual_device_restriction'])
            ->assertJsonPath('data.preview.manual_restriction.reason', 'operator hold');
    }

    /** @dataProvider historicalDailyAllowances */
    public function test_historical_weights_grace_and_daily_allowance_at_rule_change(int $dailyCap, int $expectedTime): void
    {
        $t = $this->timestamp('2026-11-03 12:00:00');
        $id = hash('sha256', 'service that was reweighted');
        $this->versions[2]['daily_active_cap_seconds'] = 8;
        $this->versions[2]['effective_until'] = $t;
        $this->versions[2]['weight_percent_by_service'] = [$id => 50];
        $this->versions[2]['reading_grace_seconds'] = 600;
        $this->versions[3] = ['effective_from' => $t, 'effective_until' => null, 'reading_grace_seconds' => 0,
            'weight_percent_by_service' => [$id => 100], 'daily_active_cap_seconds' => $dailyCap] + $this->versions[2];
        $this->current['rule_version'] = 3;
        $this->sample($t - 60, $t - 50, [$this->obs($id, 1000, $t - 60, $t - 50)]);
        $this->sample($t, $t + 80, [$this->obs($id, 1000, $t, $t + 80)], 3);
        // Rejected-at-ingest combinations are excluded even if present in the evidence store.
        $this->sample($t - 1, $t + 1, [$this->obs($id, 99, $t - 1, $t + 1)]);
        $this->sample($t - 2, $t, [$this->obs($id, 99, $t - 2, $t)], 3);
        $next = $t + 86400;
        $this->sample($next, $next + 20, [$this->obs($id, 10, $next, $next + 20)], 3);
        self::assertSame(['days' => 2, 'services' => 1, 'bytes' => 1510, 'active_seconds' => $expectedTime],
            $this->rating->evaluate($this->install)['metrics']);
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

    public function test_closed_day_cache_reuses_only_matching_committed_rows_and_rechecks_today_and_rules(): void
    {
        $this->current['window_days'] = 4;
        $this->versions[2]['reading_grace_seconds'] = 10;
        $old = $this->timestamp('2026-12-06 12:00:00');
        $oldStart = $this->timestamp('2026-12-06');
        $recent = $this->timestamp('2026-12-07 11:59:58');
        $id = hash('sha256', 'site');
        $this->sample($old, $old + 1, [$this->obs($id, 100, $old, $old + 1)]);
        DB::table('v2_dt_usage_records')->update(['id' => 3]);
        $this->sample($recent, $recent + 1, [$this->obs($id, 10, $recent, $recent + 1)]);
        $rawDates = $published = [];
        DB::listen(function ($event) use (&$rawDates) {
            if (strpos($event->sql, '"observations"') !== false && str_starts_with($event->sql, 'select')) {
                $rawDates[] = $event->bindings[1];
            }
        });
        Event::listen(KeyWritten::class, function ($event) use (&$published) {
            if (str_starts_with($event->key, 'dt:day:')) {
                $published[] = $event->key;
            }
        });
        self::assertSame(13, $this->rating->evaluate($this->install)['metrics']['active_seconds']);
        self::assertContains($oldStart, $rawDates);
        self::assertCount(1, $published);
        $rawDates = [];
        Carbon::setTestNow(Carbon::createFromTimestamp($recent + 6));
        $this->current['tiers']['L1']['services'] = 2;
        $warm = $this->rating->evaluate($this->install);
        self::assertSame(17, $warm['metrics']['active_seconds']);
        self::assertSame('L0', $warm['tier']);
        self::assertNotContains($oldStart, $rawDates);

        // A later commit may expose a previously reserved ID below the visible high watermark (3).
        $this->sample($old + 1, $old + 2, [$this->obs(hash('sha256', 'second'), 15, $old + 1, $old + 2)]);
        DB::table('v2_dt_usage_records')->where('started_at', $old + 1)->update(['id' => 2]);
        $after = $this->rating->evaluate($this->install);
        self::assertContains($oldStart, $rawDates);
        self::assertSame('L1', $after['tier']);
        self::assertSame(['days'=>2, 'services'=>2, 'bytes'=>125, 'active_seconds'=>18], $after['metrics']);
        self::assertCount(2, $published);
        Cache::put(end($published), 'invalid cached payload', 60);
        $rawDates = [];
        self::assertSame($after, $this->rating->evaluate($this->install));
        self::assertContains($oldStart, $rawDates);
        config(['device_trust.daily_cache' => false]);
        self::assertSame($after, $this->rating->evaluate($this->install));
        config(['device_trust.daily_cache' => true, 'cache.default' => 'offline-store']);
        self::assertSame($after, $this->rating->evaluate($this->install));
        $this->current['window_days'] = 1;
        self::assertSame(10, $this->rating->evaluate($this->install)['metrics']['bytes']);
    }

    public function test_rolled_back_evidence_never_warms_a_shared_key_and_fractions_span_cached_days(): void
    {
        $this->current['window_days'] = 4;
        $old = $this->timestamp('2026-12-05 12:00:00');
        $id = hash('sha256', 'half');
        $this->versions[2]['weight_percent_by_service'] = [$id => 50];
        $writes = 0;
        Event::listen(KeyWritten::class, function ($event) use (&$writes) {
            if (str_starts_with($event->key, 'dt:day:')) {
                ++$writes;
            }
        });
        DB::beginTransaction();
        $this->sample($old, $old + 1, [$this->obs($id, 200, $old, $old + 1)]);
        self::assertSame(100, $this->rating->evaluate($this->install)['metrics']['bytes']);
        DB::rollBack();
        self::assertSame(0, $writes);
        $this->sample($old, $old + 1, [$this->obs($id, 1, $old, $old + 1)]);
        $next = $old + 86400;
        $this->sample($next, $next + 1, [$this->obs($id, 1, $next, $next + 1)]);
        $expected = ['days' => 2, 'services' => 1, 'bytes' => 1, 'active_seconds' => 1];
        self::assertSame($expected, $this->rating->evaluate($this->install)['metrics']);
        self::assertSame($expected, $this->rating->evaluate($this->install)['metrics']);
        self::assertSame(2, $writes);
    }
}
