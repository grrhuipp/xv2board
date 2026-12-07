<?php

declare(strict_types=1);

// Integration test on a fresh, private loopback MySQL database prefixed qa_.
// The child pauses after an old snapshot read and before ACK takes its credential locks.
use App\Services\DeviceTrust\DeviceCredentialRotation;
use App\Services\DeviceTrust\DeviceSourceRiskService;
use App\Services\DeviceTrust\NodeCredentialService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

require dirname(__DIR__, 2) . '/vendor/autoload.php';
$app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
});
if (!app()->environment('testing') || DB::connection()->getDriverName() !== 'mysql'
    || !in_array(DB::connection()->getConfig('host'), ['127.0.0.1', 'localhost'], true)
    || !str_starts_with(DB::connection()->getDatabaseName(), 'qa_')) {
    throw new RuntimeException('Requires APP_ENV=testing and a fresh loopback qa_ database.');
}
config(['device_trust.enabled' => true, 'device_trust_sources.enabled' => true,
    'device_trust_sources.min_overlap_seconds' => 4, 'device_trust.test_user_ids' => [41],
    'device_trust.nodes' => [7 => ['token' => str_repeat('a', 40)], 8 => ['token' => str_repeat('b', 40)]]]);
const BASE_TIME = 1800000000;
Carbon::setTestNow(Carbon::createFromTimestamp(BASE_TIME + 30));
$nodes = app(NodeCredentialService::class);

function demand(bool $condition, string $reason): void
{
    if (!$condition) {
        throw new RuntimeException($reason);
    }
}

function waitUntilFile(string $path): void
{
    $limit = microtime(true) + 20;
    while (!file_exists($path) && microtime(true) < $limit) {
        usleep(20000);
        clearstatcache();
    }
    demand(file_exists($path), 'Timed out at test barrier ' . basename($path));
}

function ackBody(array $snapshot): array
{
    return ['revision' => $snapshot['revision'], 'digest' => $snapshot['digest'],
        'loaded_count' => count($snapshot['credentials'])];
}

function newWorker(string $mode, string $dir): Process
{
    $args = [PHP_BINARY];
    if (PHP_OS_FAMILY === 'Windows' && extension_loaded('com_dotnet')) {
        array_push($args, '-d', 'extension=com_dotnet');
    }
    array_push($args, __FILE__, $mode, $dir);
    $p = new Process($args, dirname(__DIR__, 2));
    $p->setTimeout(40);
    $p->start();
    return $p;
}

$mode = $argv[1] ?? 'parent';
if ($mode === 'ack') {
    $dir = $argv[2];
    DB::listen(static function ($event) use ($dir): void {
        if (str_contains($event->sql, 'from `v2_dt_credentials` as `c`')
            && !file_exists($dir . '/snapshot-read')) {
            touch($dir . '/snapshot-read');
            waitUntilFile($dir . '/rotated');
        }
    });
    $body = json_decode(file_get_contents($dir . '/ack.json'), true, 8, JSON_THROW_ON_ERROR);
    try {
        $nodes->acknowledge(7, $body);
        throw new RuntimeException('Stale ACK incorrectly accepted');
    } catch (HttpResponseException $e) {
        demand($e->getResponse()->getStatusCode() === 409, 'Expected stale ACK 409');
    }
    exit(0);
}
if ($mode === 'report7' || $mode === 'report8') {
    $dir = $argv[2];
    $nodeId = (int)substr($mode, -1);
    Carbon::setTestNow(Carbon::createFromTimestamp(BASE_TIME + 45));
    touch($dir . '/' . $mode . '-ready');
    waitUntilFile($dir . '/report-go');
    $report = json_decode(file_get_contents($dir . '/' . $mode . '.json'), true, 8, JSON_THROW_ON_ERROR);
    $result = app(DeviceSourceRiskService::class)->accept($nodeId, [$report], $nodes);
    demand($result['records_inserted'] === 1, 'Fresh reporter record was not stored');
    exit(0);
}
demand($mode === 'parent' && DB::select('SHOW TABLES') === [], 'Run parent on an empty database');
require_once database_path('migrations/2026_12_07_000001_create_device_trust_pilot.php');
require_once database_path('migrations/2026_12_07_000007_create_device_trust_source_events.php');
(new CreateDeviceTrustPilot())->up();
(new CreateDeviceTrustSourceEvents())->up();
DB::statement('CREATE TABLE v2_user (id INT PRIMARY KEY, u INT DEFAULT 0, d INT DEFAULT 0, transfer_enable INT DEFAULT 1000,
 expired_at INT NULL, banned INT DEFAULT 0, speed_limit INT DEFAULT 1, device_limit INT DEFAULT 2, group_id INT DEFAULT 9)');
DB::statement('CREATE TABLE v2_user_devices (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, device_id VARCHAR(128), status INT)');
DB::statement('CREATE TABLE v2_server_v2node (id INT PRIMARY KEY, protocol VARCHAR(16), group_id JSON)');
DB::table('v2_user')->insert(['id' => 41]);
$install = hash('sha256', 'synthetic-race-install');
DB::table('v2_user_devices')->insert(['user_id' => 41, 'device_id' => $install, 'status' => 1]);
DB::table('v2_dt_credentials')->insert(['install_id' => $install, 'user_id' => 41, 'binding_device_id' => $install,
    'protocol_secret' => Crypt::encryptString((string)\Illuminate\Support\Str::uuid()),
    'generation' => 1, 'created_at' => BASE_TIME, 'updated_at' => BASE_TIME]);
foreach ([7, 8] as $nodeId) {
    DB::table('v2_server_v2node')->insert(['id' => $nodeId, 'protocol' => 'vless', 'group_id' => '[9]']);
}
$dir = sys_get_temp_dir() . '/source-race-' . bin2hex(random_bytes(12));
demand(mkdir($dir, 0700), 'Cannot create barrier directory');
try {
    Carbon::setTestNow(Carbon::createFromTimestamp(BASE_TIME));
    $nodes->acknowledge(7, ackBody($nodes->sync(7)));
    file_put_contents($dir . '/ack.json', json_encode(ackBody($nodes->sync(7)), JSON_THROW_ON_ERROR));
    Carbon::setTestNow(Carbon::createFromTimestamp(BASE_TIME + 30));
    $worker = newWorker('ack', $dir);
    waitUntilFile($dir . '/snapshot-read');
    app(DeviceCredentialRotation::class)->rotate(1, 1);
    touch($dir . '/rotated');
    $worker->wait();
    demand($worker->isSuccessful(), $worker->getErrorOutput());
    demand((int)DB::table('v2_dt_node_grants')->where('generation', 1)->max('lease_until') === BASE_TIME + 30,
        'Stale ACK extended a superseded grant');
    Carbon::setTestNow(Carbon::createFromTimestamp(BASE_TIME + 31));
    demand($nodes->resolveUsageCredential(7, '1', 1, BASE_TIME + 1, BASE_TIME + 30)['install_id'] === $install,
        'Legitimate delayed usage lost');
    try {
        $nodes->resolveUsageCredential(7, '1', 1, BASE_TIME + 30, BASE_TIME + 31);
        throw new RuntimeException('Post-cutoff usage accepted');
    } catch (HttpResponseException $e) {
        demand($e->getResponse()->getStatusCode() === 422, 'Wrong post-cutoff usage status');
    }
    echo "PASS concurrent rotation closes old grant, stale ACK 409, legitimate late usage accepted\n";
    $workers = [];
    foreach ([7 => 'CN-BJ', 8 => 'CN-GD'] as $nodeId => $region) {
        $nodes->acknowledge($nodeId, ackBody($nodes->sync($nodeId)));
        $sample = ['sample_id' => (string)\Illuminate\Support\Str::uuid(), 'credential_id' => '1', 'generation' => 2,
            'started_at' => BASE_TIME + 32, 'ended_at' => BASE_TIME + 40,
            'source_tag' => hash('sha256', $region), 'region' => $region];
        file_put_contents($dir . '/report' . $nodeId . '.json', json_encode($sample, JSON_THROW_ON_ERROR));
        $workers[] = newWorker('report' . $nodeId, $dir);
    }
    waitUntilFile($dir . '/report7-ready');
    waitUntilFile($dir . '/report8-ready');
    touch($dir . '/report-go');
    foreach ($workers as $p) {
        $p->wait();
        demand($p->isSuccessful(), $p->getErrorOutput());
    }
    demand(DB::table('v2_dt_source_incidents')->count() === 1 && DB::table('v2_dt_source_events')->count() === 2
        && (int)DB::table('v2_dt_credentials')->value('generation') === 3, 'Concurrent cross-node action mismatch');
    echo "PASS two real concurrent reporters create one incident, one rotation, two records\n";

    $risk = app(DeviceSourceRiskService::class);
    config(['device_trust_sources.repeat_window_seconds' => 60]);
    Carbon::setTestNow(Carbon::createFromTimestamp(BASE_TIME + 45));
    foreach ([7, 8] as $nodeId) {
        $nodes->acknowledge($nodeId, ackBody($nodes->sync($nodeId)));
    }
    Carbon::setTestNow(Carbon::createFromTimestamp(BASE_TIME + 180));
    foreach ([7 => 'CN-BJ', 8 => 'CN-GD'] as $nodeId => $region) {
        $historical = ['sample_id' => (string)\Illuminate\Support\Str::uuid(), 'credential_id' => '1', 'generation' => 3,
            'started_at' => BASE_TIME + 46, 'ended_at' => BASE_TIME + 52,
            'source_tag' => hash('sha256', $region), 'region' => $region];
        demand($risk->accept($nodeId, [$historical], $nodes)['records_inserted'] === 1, 'Historical grant was lost');
        $nodes->acknowledge($nodeId, ackBody($nodes->sync($nodeId)));
    }
    demand(DB::table('v2_dt_source_incidents')->count() === 1, 'Delayed source data triggered an incident');
    Carbon::setTestNow(Carbon::createFromTimestamp(BASE_TIME + 191));
    foreach ([7 => 'CN-BJ', 8 => 'CN-GD'] as $nodeId => $region) {
        $fresh = ['sample_id' => (string)\Illuminate\Support\Str::uuid(), 'credential_id' => '1', 'generation' => 3,
            'started_at' => BASE_TIME + 181, 'ended_at' => BASE_TIME + 190,
            'source_tag' => hash('sha256', $region), 'region' => $region];
        $risk->accept($nodeId, [$fresh], $nodes);
    }
    demand($risk->activeHold($install) === null && $risk->recentIncidents($install)[0]['reason'] === 'credential_rotated'
        && (int)DB::table('v2_dt_credentials')->value('generation') === 4, 'Expired repeat window incorrectly limited the device');
    echo "PASS delayed traffic retained without action, fresh overlap after repeat expiry rotates without L0\n";
} finally {
    foreach (glob($dir . '/*') as $file) {
        unlink($file);
    }
    rmdir($dir);
}
