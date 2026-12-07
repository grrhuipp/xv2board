<?php

declare(strict_types=1);

// Two authenticated accounts and separate PHP processes contend for one synthetic attested identity.
use App\Services\DeviceTrust\DeviceHardwareIdentityService;
use App\Services\DeviceTrust\NodeCredentialService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Process\Process;

require dirname(__DIR__, 2) . '/vendor/autoload.php';
$app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
});

function verify(bool $pass, string $reason): void
{
    if (!$pass) {
        throw new RuntimeException($reason);
    }
}

function waitForBarrier(string $file): void
{
    $until = microtime(true) + 20;
    do {
        clearstatcache(true, $file);
        if (file_exists($file)) {
            return;
        }
        usleep(20000);
    } while (microtime(true) < $until);
    throw new RuntimeException('Timed out at barrier ' . basename($file));
}

function digestKey(string $pair): string
{
    return hash('sha256', sodium_crypto_sign_publickey($pair));
}

function makeProof($service, int $account, string $pair, string $issuer): array
{
    $input = ['public_key' => base64_encode(sodium_crypto_sign_publickey($pair)), 'provider' => 'fixture'];
    $challenge = $service->challenge($account, $input);
    $subject = hash('sha256', 'synthetic-physical-device');
    $signed = $challenge['message'] . "\n" . $subject;
    return $input + ['subject' => $subject, 'challenge_id' => $challenge['challenge_id'],
        'signature' => base64_encode(sodium_crypto_sign_detached($signed, sodium_crypto_sign_secretkey($pair))),
        'attestor_signature' => base64_encode(sodium_crypto_sign_detached($signed, sodium_crypto_sign_secretkey($issuer)))];
}

function verifyGrants($node, array $credentials, int $generation, int $start, int $cut, string $owner): void
{
    foreach ($credentials as $entry) {
        $attribution = $node->resolveUsageCredential(7, $entry['credential_id'], $generation, $start, $cut);
        verify($attribution === ['account_id' => $entry['account_id'], 'install_id' => $owner], 'Lost legitimate delayed usage');
        try {
            $node->resolveUsageCredential(7, $entry['credential_id'], $generation, $cut, $cut + 1);
            throw new RuntimeException('Node accepted a retired generation after cutoff');
        } catch (HttpResponseException $e) {
            verify($e->getResponse()->getStatusCode() === 422, 'Unexpected usage error');
        }
    }
}

function ackCurrent($nodes): array
{
    $sync = $nodes->sync(7);
    $nodes->acknowledge(7, ['revision' => $sync['revision'], 'digest' => $sync['digest'],
        'loaded_count' => count($sync['credentials'])]);
    return $sync['credentials'];
}

verify(app()->environment('testing') && DB::connection()->getDriverName() === 'mysql'
    && in_array(DB::connection()->getConfig('host'), ['127.0.0.1','localhost'], true)
    && str_starts_with(DB::connection()->getDatabaseName(), 'qa_'), 'Use a fresh private loopback MySQL qa_ database');
$mode = $argv[1] ?? 'parent';
$dir = $argv[2] ?? sys_get_temp_dir() . '/dve-race-' . bin2hex(random_bytes(12));
const STARTED = 1800000000;
const CUT = STARTED + 10;
Carbon::setTestNow(Carbon::createFromTimestamp(CUT));
config(['cache.default' => 'array', 'device_trust.enabled' => true, 'device_trust.test_user_ids' => [11,22],
    'device_trust.nodes' => [7 => ['token' => str_repeat('t', 40)]],
    'device_trust_hardware.enabled' => true, 'device_trust_hardware.site_id' => 'race.example']);
$hardware = app(DeviceHardwareIdentityService::class);
if ($mode === 'worker') {
    $account = (int)$argv[3];
    $job = json_decode(file_get_contents("$dir/account-$account.json"), true, 16, JSON_THROW_ON_ERROR);
    config($job['config']);
    touch("$dir/$account-ready");
    waitForBarrier("$dir/proceed");
    try {
        $state = $hardware->bind($account, $job['proof'])['state'];
    } catch (HttpException $e) {
        verify($e->getStatusCode() === 409 && $e->getMessage() === 'hardware_holder_superseded', 'Unexpected contender error');
        $state = 'superseded';
    }
    file_put_contents("$dir/$account-result", $state);
    exit(0);
}

verify($mode === 'parent' && DB::select('SHOW TABLES') === [], 'Parent requires an empty database');
require_once database_path('migrations/2026_12_07_000001_create_device_trust_pilot.php');
require_once database_path('migrations/2026_12_07_000006_create_device_trust_hardware.php');
(new CreateDeviceTrustPilot())->up();
(new CreateDeviceTrustHardware())->up();
DB::statement('CREATE TABLE v2_user (id INT PRIMARY KEY, u INT DEFAULT 0, d INT DEFAULT 0, transfer_enable INT DEFAULT 500,
    banned INT DEFAULT 0, expired_at INT NULL, speed_limit INT DEFAULT 0, device_limit INT DEFAULT 1, group_id INT DEFAULT 2)');
DB::statement('CREATE TABLE v2_user_devices (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, device_id VARCHAR(128), status INT,
    UNIQUE KEY account_seat(user_id,device_id)) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci');
DB::statement('CREATE TABLE v2_server_v2node (id INT PRIMARY KEY, protocol VARCHAR(16), group_id JSON)');
DB::table('v2_server_v2node')->insert(['id' => 7, 'protocol' => 'vless', 'group_id' => '[2]']);

$original = sodium_crypto_sign_keypair();
$issuer = sodium_crypto_sign_keypair();
$owner = digestKey($original);
$shared = ['app.key' => 'base64:' . base64_encode(random_bytes(32)), 'device_trust_hardware.id_key' => base64_encode(random_bytes(32)),
    'device_trust_hardware.providers' => ['fixture' => base64_encode(sodium_crypto_sign_publickey($issuer))]];
config($shared);
$nodes = app(NodeCredentialService::class);
Carbon::setTestNow(Carbon::createFromTimestamp(STARTED));
foreach ([11,22] as $account) {
    DB::table('v2_user')->insert(['id' => $account]);
    DB::table('v2_user_devices')->insert(['user_id' => $account, 'device_id' => $owner, 'status' => 1]);
    DB::table('v2_dt_credentials')->insert(['user_id' => $account, 'install_id' => $owner, 'binding_device_id' => $owner,
        'protocol_secret' => Crypt::encryptString((string)Str::uuid()), 'generation' => 1, 'created_at' => STARTED, 'updated_at' => STARTED]);
    $dve = $hardware->bind($account, makeProof($hardware, $account, $original, $issuer))['device_id'];
}
$oldCredentials = ackCurrent($nodes);
verify(count($oldCredentials) === 2, 'Expected original two account credentials');
Carbon::setTestNow(Carbon::createFromTimestamp(CUT));
verify(mkdir($dir, 0700), 'Cannot create private barrier directory');
$workers = [];
try {
    $contenders = [];
    foreach ([11,22] as $account) {
        $contenders[$account] = sodium_crypto_sign_keypair();
        $proof = makeProof($hardware, $account, $contenders[$account], $issuer);
        file_put_contents("$dir/account-$account.json", json_encode(['proof' => $proof, 'config' => $shared], JSON_THROW_ON_ERROR));
        $cmd = [PHP_BINARY];
        if (PHP_OS_FAMILY === 'Windows' && extension_loaded('com_dotnet')) {
            array_push($cmd, '-d', 'extension=com_dotnet');
        }
        array_push($cmd, __FILE__, 'worker', $dir, (string)$account);
        $worker = new Process($cmd, dirname(__DIR__, 2));
        $worker->setTimeout(40);
        $worker->start();
        $workers[$account] = $worker;
    }
    foreach (array_keys($workers) as $account) {
        waitForBarrier("$dir/$account-ready");
    }
    touch("$dir/proceed");
    $states = [];
    foreach ($workers as $account => $worker) {
        $worker->wait();
        verify($worker->isSuccessful(), $worker->getErrorOutput());
        $states[$account] = file_get_contents("$dir/$account-result");
    }
    $winner = array_search('recovered', $states, true);
    $loser = array_search('superseded', $states, true);
    verify($winner !== false && $loser !== false, 'Expected just one of two completed recoveries');
    verify($hardware::identityForDevice($dve)['current_install_id'] === digestKey($contenders[$winner]), 'Wrong current holder');
    verify($hardware::identityForInstall(digestKey($contenders[$loser])) === null, 'Competing install associated');
    verify(DB::table('v2_dt_credentials')->where('generation', 2)->where('install_id', $owner)->count() === 2, 'Repeated or partial credential rotation');
    $beforeNext = ackCurrent($nodes);
    Carbon::setTestNow(Carbon::createFromTimestamp(CUT + 10));
    verifyGrants($nodes, $oldCredentials, 1, STARTED + 1, CUT, $owner);
    $fresh = $hardware->bind($loser, makeProof($hardware, $loser, $contenders[$loser], $issuer));
    verify($fresh['state'] === 'recovered' && $fresh['device_id'] === $dve, 'Fresh follow-up recovery failed');
    Carbon::setTestNow(Carbon::createFromTimestamp(CUT + 11));
    verifyGrants($nodes, $beforeNext, 2, CUT + 1, CUT + 10, $owner);
    verify(DB::table('v2_dt_credentials')->where('generation', 3)->where('install_id', $owner)->count() === 2, 'Wrong final credential generation');
    foreach ([11,22] as $account) {
        $slot = DB::table('v2_dt_hw_seats')->where('user_id', $account)->sole();
        verify($slot->owner_install_id === $owner && !(bool)$slot->revoked && DB::table('v2_user_devices')
            ->where('user_id', $account)->where('id', $slot->binding_row)->where('device_id', $owner)->where('status', 1)->exists(), 'Lost original seat');
    }
    verify(DB::table('v2_user_devices')->count() === 2, 'Recovery consumed extra seats');
    echo "PASS MySQL concurrent recovery, two accounts at quota, one winner, two historical grant cutoffs, fresh subsequent recovery\n";
} finally {
    foreach ($workers as $worker) {
        if ($worker->isRunning()) {
            $worker->stop();
        }
    }
    foreach (glob($dir . '/*') as $file) {
        unlink($file);
    }
    rmdir($dir);
}
