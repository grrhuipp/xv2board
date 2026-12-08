<?php

// Run against a new, empty, local qa_* MySQL 8 database with access to performance_schema.data_lock_waits.
use App\Services\AppClient\AppClientSettings;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

require dirname(__DIR__, 2) . '/vendor/autoload.php';
$app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
$app->make(ConsoleKernel::class)->bootstrap();

if (!app()->environment('testing') || DB::connection()->getDriverName() !== 'mysql'
    || DB::connection()->getConfig('host') !== '127.0.0.1'
    || !str_starts_with(DB::connection()->getDatabaseName(), 'qa_')) {
    throw new RuntimeException('Select a disposable local qa_* MySQL database and APP_ENV=testing.');
}

config(['device_trust.enabled' => true, 'device_trust_hardware.enabled' => false,
    'device_trust_hardware.site_id' => 'registration-race', 'device_trust.registration_mode' => 'required',
    'device_trust.registration_max_accounts' => 2, 'device_trust.registration_window_minutes' => 30,
    'v2board.register_limit_by_ip_enable' => 0, 'v2board.email_whitelist_enable' => 0,
    'v2board.email_gmail_limit_enable' => 0, 'v2board.stop_register' => 0, 'v2board.invite_force' => 1,
    'v2board.email_verify' => 0, 'v2board.invite_never_expire' => 0, 'v2board.try_out_plan_id' => 0,
    'v2board.invitee_gift_enable' => 0, 'v2board.is_Invitation_to_give' => 0, 'cache.default' => 'array']);

function sendRegistrationRequest(string $path, array $fields): array
{
    $path = '/api/v1/' . AppClientSettings::path() . '/' . $path;
    $request = Request::create($path, 'POST', [], [], [], ['HTTP_ACCEPT' => 'application/json',
        'CONTENT_TYPE' => 'application/json'], json_encode($fields, JSON_THROW_ON_ERROR));
    $kernel = app(Kernel::class);
    $response = $kernel->handle($request);
    $result = ['http' => $response->getStatusCode(), 'body' => json_decode($response->getContent(), true),
        'retry' => (int)$response->headers->get('Retry-After')];
    $kernel->terminate($request, $response);
    return $result;
}

function proofForAccount(string $email, string $pair): array
{
    $pub = base64_encode(sodium_crypto_sign_publickey($pair));
    $challenge = sendRegistrationRequest('device-trust/registration/challenge', ['email' => $email, 'public_key' => $pub]);
    if ($challenge['http'] !== 200 || ($challenge['body']['code'] ?? null) !== 'ok') {
        throw new RuntimeException('The real registration challenge was unavailable.');
    }
    $data = $challenge['body']['data'];
    return ['email' => $email, 'password' => 'synthetic-test-password', 'invite_code' => strtok($email, '@'),
        'registration_proof' => ['public_key' => $pub, 'challenge' => $data['challenge'], 'signature' =>
            base64_encode(sodium_crypto_sign_detached($data['message'], sodium_crypto_sign_secretkey($pair)))]];
}

if (($argv[1] ?? null) === '--submit') {
    $fields = json_decode(stream_get_contents(STDIN), true, 16, JSON_THROW_ON_ERROR);
    $reply = sendRegistrationRequest('register', $fields);
    echo json_encode(['http' => $reply['http'], 'status' => $reply['body']['status'] ?? null,
        'code' => $reply['body']['code'] ?? null, 'retry' => $reply['retry']], JSON_THROW_ON_ERROR);
    exit;
}

if (DB::select('SHOW TABLES')) {
    throw new RuntimeException('Use a new, empty database.');
}
DB::unprepared('CREATE TABLE v2_user (id INT UNSIGNED PRIMARY KEY AUTO_INCREMENT, email VARCHAR(190) UNIQUE,
    password VARCHAR(255), uuid CHAR(36), token VARCHAR(64), invite_user_id INT, last_login_at INT,
    created_at INT, updated_at INT) ENGINE=InnoDB;
    CREATE TABLE v2_invite_code (id INT PRIMARY KEY AUTO_INCREMENT, code VARCHAR(64) UNIQUE,
    user_id INT, status INT DEFAULT 0, created_at INT, updated_at INT) ENGINE=InnoDB;');
require_once database_path('migrations/2026_12_08_000001_create_device_registration_limits.php');
(new CreateDeviceRegistrationLimits())->up();
foreach (['seed', 'first', 'second'] as $label) {
    DB::table('v2_invite_code')->insert(['code' => $label, 'user_id' => 42, 'status' => 0]);
}
$pair = sodium_crypto_sign_keypair();
$seed = sendRegistrationRequest('register', proofForAccount('seed@example.test', $pair));
if ($seed['http'] !== 200 || ($seed['body']['status'] ?? null) !== 1) {
    throw new RuntimeException('The first successful account was not created.');
}
$requests = [];
foreach (['first', 'second'] as $label) {
    $requests[$label] = proofForAccount("$label@example.test", $pair);
}
$children = [];
DB::beginTransaction();
try {
    // Hold the install lock until Performance Schema shows that both workers are actually blocked.
    if (!DB::table('v2_dt_registration_locks')->lockForUpdate()->first()) {
        throw new RuntimeException('Seed registration did not create an installation lock.');
    }
    $connectionId = DB::selectOne('SELECT CONNECTION_ID() AS id')->id;
    foreach ($requests as $label => $request) {
        $process = new Process([PHP_BINARY, __FILE__, '--submit'], base_path(), null, json_encode($request, JSON_THROW_ON_ERROR), 40);
        $process->start();
        $children[$label] = $process;
    }
    $deadline = microtime(true) + 25;
    do {
        $waiting = DB::selectOne('SELECT COUNT(DISTINCT w.REQUESTING_THREAD_ID) AS n
            FROM performance_schema.data_lock_waits w JOIN performance_schema.threads t
              ON t.THREAD_ID = w.BLOCKING_THREAD_ID WHERE t.PROCESSLIST_ID = ?', [$connectionId]);
        if ((int)$waiting->n === 2) break;
        foreach ($children as $process) {
            if (!$process->isRunning()) {
                throw new RuntimeException('A worker ended before both database lock waits were observed.');
            }
        }
        usleep(20000);
    } while (microtime(true) < $deadline);
    if ((int)$waiting->n !== 2) throw new RuntimeException('Two simultaneous waiters were not observed.');
    DB::rollBack();

    $results = [];
    $statuses = [];
    foreach ($children as $label => $process) {
        if ($process->wait() !== 0) throw new RuntimeException("Registration worker $label failed.");
        $reply = json_decode($process->getOutput(), true, 16, JSON_THROW_ON_ERROR);
        $results[$label] = $reply;
        $statuses[] = $reply['http'];
        $created = DB::table('v2_user')->where('email', "$label@example.test")->exists();
        $inviteUsed = (int)DB::table('v2_invite_code')->where('code', $label)->value('status') === 1;
        if ($created !== $inviteUsed || $created !== ($reply['http'] === 200 && $reply['status'] === 1)
            || ($reply['http'] === 429 && $reply['retry'] <= 0)) {
            throw new RuntimeException('Registration reply, invitation and account rows differ.');
        }
    }
    sort($statuses);
    $accounts = DB::table('v2_user')->orderBy('id')->pluck('id')->all();
    $events = DB::table('v2_dt_registration_events')->orderBy('user_id')->pluck('user_id')->all();
    if ($statuses !== [200, 429] || count($accounts) !== 2 || $accounts !== $events) {
        throw new RuntimeException('Expected one acceptance, one 429 and one event per account: ' . json_encode($results));
    }
    echo json_encode(['simultaneous_waiters' => 2, 'results' => $results, 'account_rows' => count($accounts),
        'unique_success_events' => count($events), 'used_invites' => DB::table('v2_invite_code')->where('status', 1)->count()],
        JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL;
} finally {
    if (DB::transactionLevel() > 0) DB::rollBack();
    foreach ($children as $process) $process->stop(1);
}
