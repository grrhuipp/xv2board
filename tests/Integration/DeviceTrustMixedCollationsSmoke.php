<?php

// Run on MySQL 8 with APP_ENV=testing and a new, empty local qa_* database.
use App\Services\DeviceTrust\DeviceTrustPolicyService;
use App\Services\DeviceTrust\InstallRatingService;
use App\Services\DeviceTrust\LegacyEvidenceService;
use App\Services\DeviceTrust\LegacyMigrationService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2) . '/vendor/autoload.php';
$app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
});

if (!app()->environment('testing') || DB::connection()->getDriverName() !== 'mysql'
    || !in_array(DB::connection()->getConfig('host'), ['127.0.0.1','localhost'], true)
    || !str_starts_with(DB::connection()->getDatabaseName(), 'qa_')
    || DB::select("SHOW TABLES LIKE 'v2_user%'") || DB::select("SHOW TABLES LIKE 'v2_dt_%'")) {
    throw new RuntimeException('Use a fresh, local qa_* MySQL 8 database with APP_ENV=testing.');
}
function expectSame($expected, $actual, string $label): void
{
    if ($expected !== $actual) {
        throw new RuntimeException("Failed: $label");
    }
    echo "PASS $label\n";
}

$token = bin2hex(random_bytes(24));
config(['device_trust.enabled'=>true,'device_trust.legacy_migration'=>true,'device_trust.test_user_ids'=>[8],
    'app.key'=>'base64:' . base64_encode(random_bytes(32)), 'cache.default'=>'array',
    'device_trust.legacy_history_days'=>10,'device_trust.legacy_history_ceiling'=>2,
    'device_trust.nodes'=>[7=>['token'=>$token,'l0_host'=>'pilot.invalid','l0_port'=>443]]]);
foreach (glob(database_path('migrations/2026_12_07_00000[1-5]*.php')) as $migration) {
    require_once $migration;
}
foreach ([CreateDeviceTrustPilot::class, CreateDeviceTrustMigrationAnchors::class, CreateDeviceTrustPolicies::class,
    CreateDeviceTrustLegacyDays::class, CreateDeviceTrustRestrictions::class] as $migration) {
    (new $migration())->up();
}
DB::statement('CREATE TABLE v2_user (id INT PRIMARY KEY, u INT DEFAULT 0, d INT DEFAULT 0, transfer_enable INT DEFAULT 500,
    expired_at INT NULL, banned INT DEFAULT 0, speed_limit INT DEFAULT 1, device_limit INT DEFAULT 3, group_id INT DEFAULT 2)');
DB::statement('CREATE TABLE v2_user_devices (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, device_id VARCHAR(128), status INT,
    UNIQUE KEY seat (user_id,device_id)) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci');
DB::statement('CREATE TABLE v2_sr_device_profiles (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, device_id VARCHAR(128),
    public_key VARCHAR(64), status INT, exposure_tier VARCHAR(30), trust_level VARCHAR(30), manual_ban_until BIGINT,
    KEY device (user_id,device_id)) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci');
DB::statement('CREATE TABLE v2_sr_client_sessions (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, device_id VARCHAR(128),
    started_at INT, ended_at INT, effective_bytes_up INT, effective_bytes_down INT, effective_connected_seconds INT,
    telemetry_suspicious INT,session_type VARCHAR(30)) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci');
DB::statement('CREATE TABLE v2_server_v2node (id INT PRIMARY KEY, protocol VARCHAR(16), group_id JSON)');
DB::table('v2_user')->insert(['id'=>8]);
DB::table('v2_server_v2node')->insert(['id'=>7,'protocol'=>'vless','group_id'=>'[2]']);
$install = hash('sha256', 'mixed-collations-test');
$old = 'dev_FrozenKey';
$key = base64_encode(str_repeat('x', 32));
$now = now();
DB::table('v2_user_devices')->insert(['user_id'=>8,'device_id'=>$old,'status'=>1]);
DB::table('v2_sr_device_profiles')->insert(['user_id'=>8,'device_id'=>$old,'status'=>1,'public_key'=>$key,
    'exposure_tier'=>'domestic_limited','trust_level'=>'blacklisted','manual_ban_until'=>$now->timestamp + 3600]);
foreach ([2=>$old, 3=>strtolower($old)] as $daysAgo=>$id) {
    $start = $now->copy()->subDays($daysAgo)->startOfDay()->timestamp + 120;
    DB::table('v2_sr_client_sessions')->insert(['user_id'=>8,'device_id'=>$id,'started_at'=>$start,'ended_at'=>$start+3,
        'effective_bytes_up'=>10,'effective_bytes_down'=>20,'effective_connected_seconds'=>3,'telemetry_suspicious'=>0,
        'session_type'=>'stable_use_session']);
}
expectSame(1, app(LegacyMigrationService::class)->freeze(8), 'freeze mixed legacy seat/profile collations');
expectSame(1, DB::table('v2_dt_legacy_days')->count(), 'only byte-identical history date frozen');
DB::table('v2_dt_credentials')->insert(['user_id'=>8,'install_id'=>$install,'binding_device_id'=>$old,'generation'=>1,
    'protocol_secret'=>Crypt::encryptString('20000000-0000-4000-8000-000000000001'),'created_at'=>$now->timestamp,'updated_at'=>$now->timestamp]);
$policies = app(DeviceTrustPolicyService::class);
$settings = $policies->adminSettings()['settings'];
$settings['enabled'] = true;
$policies->save($settings, 0);
$sync = function () use ($token) {
    $req = Request::create('/api/v1/device-trust/node/sync', 'POST', [], [], [],
        ['HTTP_ACCEPT'=>'application/json','HTTP_X_NODE_ID'=>'7','HTTP_AUTHORIZATION'=>'Bearer '.$token]);
    $kernel = app(HttpKernel::class);
    $res = $kernel->handle($req);
    $kernel->terminate($req, $res);
    expectSame(200, $res->getStatusCode(), 'HTTP node/sync');
    return count(json_decode($res->getContent(), true, 16, JSON_THROW_ON_ERROR)['credentials']);
};
$credited = fn() => count(app(LegacyEvidenceService::class)->creditedDays($install, 0, $now->timestamp)['L1']);
$held = fn() => in_array('manual_device_restriction', app(InstallRatingService::class)
    ->evaluate($install)['levels']['L1']['reasons'], true);
expectSame(1, $sync(), 'exact migrated seat returned');
expectSame(1, $credited(), 'original seat/key can carry one historical date');
expectSame(true, $held(), 'original operator restriction matched');
DB::table('v2_sr_device_profiles')->update(['public_key'=>strtoupper($key)]);
expectSame(0, $sync(), 'case-changed frozen key excluded');
expectSame(0, $credited(), 'case-changed key cannot carry history');
expectSame(false, $held(), 'case-changed key cannot carry operator restriction');
DB::table('v2_sr_device_profiles')->update(['public_key'=>$key]);
DB::table('v2_user_devices')->update(['device_id'=>strtolower($old)]);
expectSame(0, $sync(), 'case-changed binding excluded');

$newInstall = hash('sha256', 'new installation');
DB::table('v2_user_devices')->insert(['user_id'=>8,'device_id'=>$newInstall,'status'=>1]);
DB::table('v2_dt_credentials')->insert(['user_id'=>8,'install_id'=>$newInstall,'binding_device_id'=>$newInstall,'generation'=>1,
    'protocol_secret'=>Crypt::encryptString('20000000-0000-4000-8000-000000000002'),'created_at'=>$now->timestamp,'updated_at'=>$now->timestamp]);
expectSame(1, $sync(), 'exact new-install seat returned independently');
DB::table('v2_user_devices')->where('device_id',$newInstall)->update(['device_id'=>strtoupper($newInstall)]);
expectSame(0, $sync(), 'case-changed new-install seat excluded');
