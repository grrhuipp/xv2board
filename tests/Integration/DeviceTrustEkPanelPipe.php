<?php

declare(strict_types=1);

use App\Services\AppClient\AppClientSettings;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// Local JSON-lines adapter for the Go TPM reference test. No listener or persistent database.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function reply(array $data): void
{
    fwrite(STDOUT, json_encode($data, JSON_THROW_ON_ERROR) . "\n");
    fflush(STDOUT);
}

function publicKey($value): string
{
    $raw = is_string($value) ? base64_decode($value, true) : false;
    if ($raw === false || strlen($raw) !== 32 || base64_encode($raw) !== $value) {
        throw new RuntimeException('Invalid fixture public key');
    }
    return $raw;
}

$root = dirname(__DIR__, 2);
$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'xv2b-ek-panel-' . bin2hex(random_bytes(16));
if (!mkdir($tmp, 0700)) {
    throw new RuntimeException('Cannot create fixture directory');
}
register_shutdown_function(static function () use ($tmp) {
    foreach (glob($tmp . DIRECTORY_SEPARATOR . '*') as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
    rmdir($tmp);
});
$environment = [
    'APP_BASE_PATH' => $root, 'APP_ENV' => 'testing', 'APP_DEBUG' => 'false',
    'APP_KEY' => 'base64:' . base64_encode(random_bytes(32)), 'DB_CONNECTION' => 'sqlite',
    'DB_DATABASE' => ':memory:', 'QUEUE_CONNECTION' => 'sync', 'CACHE_DRIVER' => 'array',
    'SESSION_DRIVER' => 'array', 'LOG_CHANNEL' => 'null',
];
foreach (['CONFIG','SERVICES','PACKAGES','ROUTES','EVENTS'] as $cache) {
    $environment["APP_{$cache}_CACHE"] = $tmp . DIRECTORY_SEPARATOR . strtolower($cache) . '.php';
}
foreach ($environment as $name => $value) {
    $_SERVER[$name] = $_ENV[$name] = $value;
    putenv($name . '=' . $value);
}

require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$app->useEnvironmentPath($tmp);
$app->addAbsoluteCachePathPrefix($tmp . DIRECTORY_SEPARATOR);
$app->instance('request', Request::create('/'));
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
$init = json_decode((string)fgets(STDIN), true, 8, JSON_THROW_ON_ERROR);
if (($init['op'] ?? null) !== 'init' || !preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]{0,127}$/D', $init['site'] ?? '')) {
    throw new RuntimeException('Expected init and a test site');
}
$issuer = publicKey($init['issuer'] ?? null);
$owner = hash('sha256', publicKey($init['public_key'] ?? null));
$token = bin2hex(random_bytes(24));
config([
    'device_trust.enabled' => true, 'device_trust.test_user_ids' => [1],
    'device_trust_hardware.enabled' => true, 'device_trust_hardware.site_id' => $init['site'],
    'device_trust_hardware.id_key' => base64_encode(random_bytes(32)),
    'device_trust_hardware.providers' => ['windows_tpm_ek_v1' => base64_encode($issuer)],
]);
require $root . '/database/migrations/2026_12_07_000001_create_device_trust_pilot.php';
require $root . '/database/migrations/2026_12_07_000006_create_device_trust_hardware.php';
(new CreateDeviceTrustPilot())->up();
(new CreateDeviceTrustHardware())->up();
DB::statement('CREATE TABLE v2_user (id INTEGER PRIMARY KEY, token TEXT, email TEXT, uuid TEXT, banned INTEGER,
    u INTEGER, d INTEGER, transfer_enable INTEGER, group_id INTEGER, speed_limit INTEGER, device_limit INTEGER, expired_at INTEGER)');
DB::statement('CREATE TABLE v2_user_devices (id INTEGER PRIMARY KEY, user_id INTEGER, device_id TEXT, status INTEGER, updated_at INTEGER)');
DB::table('v2_user')->insert(['id' => 1, 'token' => $token, 'email' => 'fixture@example.invalid',
    'uuid' => 'test', 'banned' => 0, 'u' => 0, 'd' => 0, 'transfer_enable' => 1000,
    'group_id' => 1, 'device_limit' => 1]);
DB::table('v2_user_devices')->insert(['id' => 1, 'user_id' => 1, 'device_id' => $owner, 'status' => 1]);
$base = '/api/v1/' . AppClientSettings::path() . '/device-trust/';
$routes = ['challenge' => 'hardware/challenge', 'bind' => 'hardware/bind', 'config_challenge' => 'challenge'];
reply(['ready' => true, 'account' => 1]);
while (($line = fgets(STDIN)) !== false) {
    $input = json_decode($line, true, 8, JSON_THROW_ON_ERROR);
    if (!isset($routes[$input['op'] ?? '']) || !is_array($input['body'] ?? null)) {
        throw new RuntimeException('Unknown fixture operation');
    }
    $request = Request::create($base . $routes[$input['op']], 'POST', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => $token,
    ], json_encode($input['body'], JSON_THROW_ON_ERROR));
    $response = $kernel->handle($request);
    reply(['status' => $response->getStatusCode(), 'body' => json_decode($response->getContent(), true, 16, JSON_THROW_ON_ERROR)]);
    $kernel->terminate($request, $response);
}
