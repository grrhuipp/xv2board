<?php

namespace Tests\Feature;

use App\Models\UserDevice;
use App\Services\AppClient\AppClientSettings;
use App\Services\DeviceTrust\LegacyMigrationService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class DeviceTrustMigrationTest extends TestCase
{
    private const SLOT = 'dev_CanonicalInstallation';
    private string $base;
    private string $old;
    private string $new;
    private string $pub;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'migration_test',
            'database.connections.migration_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'app.key' => 'base64:' . base64_encode(random_bytes(32)),
            'device_trust.enabled' => true, 'device_trust.legacy_migration' => true,
            'device_trust.test_user_ids' => [101, 102],
        ]);
        require_once database_path('migrations/2026_12_07_000001_create_device_trust_pilot.php');
        require_once database_path('migrations/2026_12_07_000002_create_device_trust_migration_anchors.php');
        (new \CreateDeviceTrustPilot())->up();
        (new \CreateDeviceTrustMigrationAnchors())->up();
        Schema::create('v2_user', function (Blueprint $t) {
            $t->integer('id')->primary(); $t->string('token'); $t->string('uuid'); $t->string('email');
            foreach (['u','d','banned'] as $field) $t->integer($field)->default(0);
            $t->integer('transfer_enable')->default(1000); $t->integer('device_limit')->default(1);
            $t->integer('group_id')->default(2); $t->integer('speed_limit')->default(0);
            $t->integer('expired_at')->nullable();
        });
        foreach (['v2_user_devices','v2_sr_device_profiles'] as $table) {
            Schema::create($table, function (Blueprint $t) use ($table) {
                $t->increments('id'); $t->integer('user_id'); $t->string('device_id'); $t->integer('status');
                $t->integer('updated_at')->nullable();
                if ($table === 'v2_user_devices') {
                    $t->integer('created_at')->nullable();
                    $t->integer('last_active_at')->nullable();
                    foreach (['device_name','device_model','os_type','os_version','app_version','last_ip'] as $name) {
                        $t->string($name)->nullable();
                    }
                }
                if ($table === 'v2_sr_device_profiles') $t->string('public_key');
            });
        }
        $this->old = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
        $this->new = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
        $this->pub = $this->pub($this->new);
        foreach ([101, 102] as $id) {
            DB::table('v2_user')->insert(['id'=>$id, 'uuid'=>"uuid-$id",'email'=>"test$id@example.test",'token'=>"token-$id"]);
        }
        $row = ['user_id'=>101, 'device_id'=>self::SLOT, 'status'=>1];
        DB::table('v2_user_devices')->insert($row);
        DB::table('v2_sr_device_profiles')->insert($row + ['public_key'=>$this->pub($this->old)]);
        $this->base = '/api/v1/' . AppClientSettings::path() . '/device-trust/';
    }

    private function pub(string $key): string
    {
        return base64_encode(sodium_crypto_sign_publickey_from_secretkey($key));
    }

    private function send(string $action, array $body, int $user = 101)
    {
        return $this->postJson($this->base.$action, $body, ['Authorization'=>"token-$user"]);
    }

    private function challenge(string $publicKey): array
    {
        return ['public_key'=>$publicKey, 'legacy_device_id'=>self::SLOT];
    }

    private function proof(string $new, string $old): array
    {
        $request = $this->challenge($this->pub($new));
        $response = $this->send('challenge', $request)->assertOk()->assertJsonPath('data.account_id','101')
            ->assertJsonPath('data.email','test101@example.test')
            ->assertJsonPath('data.account_uuid_sha256', hash('sha256', 'uuid-101'));
        $data = $response->json('data');
        self::assertArrayNotHasKey('account_uuid', $data);
        self::assertStringNotContainsString('uuid-101', $response->getContent());
        $message = implode("\n", ['XV2B-DEVICE-MIGRATE-V1', '101', self::SLOT,
            hash('sha256', base64_decode($request['public_key'])), $data['challenge_id']]);
        self::assertSame($message, $data['message']);
        return $request + ['challenge_id'=>$data['challenge_id'],
            'signature'=>base64_encode(sodium_crypto_sign_detached($message, $new)),
            'legacy_signature'=>base64_encode(sodium_crypto_sign_detached($message, $old))];
    }

    public function testFullAccountMigratesInPlaceWithTwoProofsAndOnlyOneClaim(): void
    {
        $this->artisan('device-trust:freeze-legacy', ['account'=>101])->assertExitCode(0);
        $first = $this->proof($this->new, $this->old);
        $this->send('config', $first)->assertStatus(202);
        $this->send('config', $first)->assertStatus(409);
        $this->send('config', $this->proof($this->new, $this->old))->assertStatus(202);
        $other = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
        $this->send('config', $this->proof($other, $this->old))->assertStatus(409);
        self::assertSame(1, DB::table('v2_user_devices')->where('status',1)->count());
        self::assertSame(1, DB::table('v2_dt_credentials')->count());
        self::assertSame(self::SLOT, DB::table('v2_dt_credentials')->value('binding_device_id'));
        self::assertSame(hash('sha256',base64_decode($this->pub)), DB::table('v2_dt_credentials')->value('install_id'));
        $this->send('challenge', ['public_key'=>$this->pub])->assertOk();
    }

    public function testHistoricalDaysNeedTheOriginalFrozenSeatAndExpireNaturally(): void
    {
        require_once database_path('migrations/2026_12_07_000004_create_device_trust_legacy_days.php');
        (new \CreateDeviceTrustLegacyDays())->up();
        Schema::table('v2_sr_device_profiles', function (Blueprint $t) {
            $t->string('exposure_tier')->default('domestic_limited');
        });
        Schema::create('v2_sr_client_sessions', function (Blueprint $t) {
            $t->increments('id');
            foreach (['user_id','started_at','ended_at','effective_bytes_up','effective_bytes_down',
                'effective_connected_seconds','telemetry_suspicious'] as $field) $t->unsignedInteger($field);
            $t->string('device_id');
            $t->string('session_type');
        });
        $now = \Illuminate\Support\Carbon::now(config('app.timezone'));
        $day1 = $now->copy()->subDays(3)->startOfDay();
        $day2 = $day1->copy()->addDay();
        $base = ['user_id'=>101, 'device_id'=>self::SLOT, 'session_type'=>'stable_use_session',
            'effective_bytes_up'=>55,'effective_bytes_down'=>95,'effective_connected_seconds'=>7,'telemetry_suspicious'=>0];
        $session = function ($day, array $extra = []) use ($base) {
            DB::table('v2_sr_client_sessions')->insert($extra + $base + [
                'started_at'=>$day->timestamp + 50, 'ended_at'=>$day->timestamp + 57]);
        };
        $session($day1);
        $session($day1);
        $session($day2);
        $session($now->copy()->subDays(2), ['user_id'=>102]);
        $session($day1->copy()->subDay(), ['session_type'=>'probe_only']);
        $session($day1->copy()->subDays(2), ['ended_at'=>$day1->timestamp+10]);
        $session($day1->copy()->subDays(3), ['effective_bytes_up'=>0]);
        $session($day1->copy()->subDays(4), ['telemetry_suspicious'=>1]);
        $session($day1->copy()->subDays(105));
        $this->artisan('device-trust:freeze-legacy', ['account'=>101])->assertExitCode(0);
        self::assertSame(2, DB::table('v2_dt_legacy_days')->count());
        $session($day1->copy()->subDay());
        app(LegacyMigrationService::class)->freeze(101);
        self::assertSame(2, DB::table('v2_dt_legacy_days')->count());
        $install = hash('sha256',base64_decode($this->pub));
        $read = fn($from) => app(\App\Services\DeviceTrust\LegacyEvidenceService::class)
            ->creditedDays($install, $from, $now->timestamp);
        config(['device_trust.legacy_history_days'=>10, 'device_trust.legacy_history_ceiling'=>3]);
        self::assertEmpty($read(0)['L1']);
        $this->send('config', $this->proof($this->new, $this->old))->assertStatus(202);
        $dates = [$day2->toDateString()=>true,$day1->toDateString()=>true];
        self::assertSame(['L1'=>$dates,'L2'=>$dates,'L3'=>[]], $read(0));
        self::assertEmpty($read($day2->copy()->addDay()->timestamp)['L2']);
        config(['device_trust.legacy_history_days'=>1,'device_trust.legacy_history_ceiling'=>1]);
        self::assertSame(['L1'=>[$day2->toDateString()=>true],'L2'=>[],'L3'=>[]], $read(0));
        \App\Models\UserDevice::unbindDevice(101, self::SLOT);
        self::assertEmpty($read(0)['L1']);
    }

    public function testOnlyFrozenCanonicalDeviceAndPreviousKeyCanAuthorizeTransfer(): void
    {
        $this->send('challenge', $this->challenge($this->pub))->assertStatus(403);
        $snapshot = app(LegacyMigrationService::class);
        self::assertSame(1, $snapshot->freeze(101));
        $this->send('challenge', $this->challenge($this->pub), 102)->assertStatus(403);
        $wrong = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
        self::assertFalse(LegacyMigrationService::acceptsRegistration(101, self::SLOT, $this->pub($wrong)));
        self::assertTrue(LegacyMigrationService::acceptsRegistration(101, self::SLOT, $this->pub($this->old)));
        $this->send('config', $this->proof($this->new,$wrong))->assertStatus(403);
        $proof = $this->proof($this->new,$this->old);
        DB::table('v2_sr_device_profiles')->update(['public_key'=>$this->pub($wrong)]);
        self::assertSame(1,$snapshot->freeze(101));
        $this->send('config',$proof)->assertStatus(403);
        self::assertSame($this->pub($this->old), DB::table('v2_dt_legacy_anchors')->value('public_key'));
        self::assertSame(0, DB::table('v2_dt_credentials')->count());
    }

    public function testUnbindAndLegacyRebindNeverRevivePilotCredentialOrReplaceFrozenEpoch(): void
    {
        app(LegacyMigrationService::class)->freeze(101);
        $this->send('config', $this->proof($this->new,$this->old))->assertStatus(202);
        $this->artisan('reset:devices', ['--user'=>'101'])->assertExitCode(0);
        self::assertSame(0, DB::table('v2_user_devices')->where('status', 1)->count());
        UserDevice::bindDevice(101, ['device_id'=>self::SLOT]);
        app(LegacyMigrationService::class)->freeze(101);
        $this->send('challenge', $this->challenge($this->pub))->assertStatus(403);
        $this->send('challenge', ['public_key'=>$this->pub])->assertStatus(403);
        self::assertNotNull(DB::table('v2_dt_credentials')->value('revoked_at'));
    }

    public function testSnapshotRejectsAmbiguousOrLateRegistrations(): void
    {
        DB::table('v2_sr_device_profiles')->insert(['user_id'=>101, 'device_id'=>self::SLOT, 'status'=>1,
            'public_key'=>$this->pub($this->old)]);
        self::assertSame(0, app(LegacyMigrationService::class)->freeze(101));
        DB::table('v2_sr_device_profiles')->where('id',2)->delete();
        self::assertSame(0, app(LegacyMigrationService::class)->freeze(101));
        $this->send('challenge', $this->challenge($this->pub))->assertStatus(403);
    }

    public function testNodeSnapshotFollowsTheFrozenRowAndOriginalKey(): void
    {
        Schema::create('v2_server_v2node', function (Blueprint $t) {
            $t->integer('id')->primary(); $t->string('group_id'); $t->string('protocol');
        });
        DB::table('v2_server_v2node')->insert(['id'=>5, 'group_id'=>'[2]', 'protocol'=>'vless']);
        app(LegacyMigrationService::class)->freeze(101);
        $this->send('config', $this->proof($this->new,$this->old))->assertStatus(202);
        $nodes = app(\App\Services\DeviceTrust\NodeCredentialService::class);
        $initial = $nodes->sync(5);
        self::assertCount(1, $initial['credentials']);
        self::assertSame(101, $initial['credentials'][0]['account_id']);
        self::assertSame(1, $initial['credentials'][0]['account_device_limit']);
        config(['device_trust.legacy_migration' => false]);
        self::assertSame([], $nodes->sync(5)['credentials']);
        config(['device_trust.legacy_migration' => true]);
        DB::table('v2_sr_device_profiles')->update(['status'=>0]);
        self::assertSame([], $nodes->sync(5)['credentials']);
        DB::table('v2_sr_device_profiles')->update(['status'=>1]);
        DB::table('v2_user_devices')->delete();
        DB::table('v2_user_devices')->insert(['user_id'=>101,'device_id'=>self::SLOT,'status'=>1]);
        self::assertSame([], $nodes->sync(5)['credentials']);
        $this->send('challenge', $this->challenge($this->pub))->assertStatus(403);
    }

    public function testSameLegacyKeyAcrossTwoCanonicalSeatsIsAmbiguous(): void
    {
        $extra = ['user_id'=>101, 'device_id'=>'dev_AnotherSeat', 'status'=>1];
        DB::table('v2_user_devices')->insert($extra);
        DB::table('v2_sr_device_profiles')->insert($extra + ['public_key'=>$this->pub($this->old)]);
        self::assertSame(0, app(LegacyMigrationService::class)->freeze(101));
        $this->send('challenge', $this->challenge($this->pub))->assertStatus(403);
    }

    public function testCaseInsensitiveLegacyColumnsStillRequireTheExactFrozenKeyAndDevice(): void
    {
        DB::statement('DROP TABLE v2_sr_device_profiles');
        DB::statement('CREATE TABLE v2_sr_device_profiles (
            id INTEGER PRIMARY KEY, user_id INTEGER, device_id TEXT COLLATE NOCASE,
            status INTEGER, public_key TEXT COLLATE NOCASE)');
        $key = $this->pub($this->old);
        DB::table('v2_sr_device_profiles')->insert([
            'user_id'=>101, 'device_id'=>self::SLOT, 'status'=>1, 'public_key'=>$key]);
        DB::statement('CREATE TABLE v2_server_v2node (id INTEGER PRIMARY KEY, group_id TEXT, protocol TEXT)');
        DB::table('v2_server_v2node')->insert(['id'=>5, 'group_id'=>'[2]', 'protocol'=>'vless']);
        self::assertSame(1, app(LegacyMigrationService::class)->freeze(101));
        $this->send('config', $this->proof($this->new,$this->old))->assertStatus(202);
        $nodes = app(\App\Services\DeviceTrust\NodeCredentialService::class);
        self::assertCount(1, $nodes->sync(5)['credentials']);
        $upper = strtoupper($key);
        $different = $upper === $key ? strtolower($key) : $upper;
        self::assertNotSame($key, $different);
        DB::table('v2_sr_device_profiles')->update(['public_key'=>$different]);
        self::assertSame([], $nodes->sync(5)['credentials']);
        DB::table('v2_sr_device_profiles')->update(['public_key'=>$key, 'device_id'=>strtolower(self::SLOT)]);
        self::assertSame([], $nodes->sync(5)['credentials']);
    }
}
