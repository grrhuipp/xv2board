<?php
// Use an empty, disposable MySQL database with install.sql and app-smartroute.sql.
// APP_ENV=testing CACHE_DRIVER=array QUEUE_CONNECTION=sync DB_DATABASE=qa_admin php tests/Integration/SmartRouteAdminSmoke.php

use App\Models\User;
use App\Models\SmartRoute\SrProviderPackage;
use App\Services\AuthService;
use App\Services\SmartRoute\DeviceAuthCacheService;
use App\Services\SmartRoute\SmartRouteIngressResolver;
use App\Services\SmartRoute\SmartRouteMetricsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2) . '/vendor/autoload.php';
$app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
set_exception_handler(function (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
});
if (!app()->environment('testing') || config('cache.default') !== 'array' || config('queue.default') !== 'sync'
    || !str_starts_with(DB::connection()->getDatabaseName(), 'qa_') || DB::table('v2_user')->exists()
    || DB::table('v2_sr_device_profiles')->exists() || DB::table('v2_user_devices')->exists()) {
    throw new RuntimeException('Use an empty disposable qa_ database, APP_ENV=testing, CACHE_DRIVER=array and QUEUE_CONNECTION=sync.');
}
function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$base = '/api/v1/' . config('v2board.secure_path', config('v2board.frontend_admin_path', hash('crc32b', config('app.key'))));
$auth = '';
$checks = 0;
$call = function (string $path, ?array $body = null, int $status = 200) use ($kernel, $base, &$auth, &$checks) {
    $url = $base . (str_starts_with($path, '/') ? $path : '/smart-route/' . $path);
    $request = Request::create($url, $body === null ? 'GET' : 'POST', [], [], [], [
        'HTTP_AUTHORIZATION' => $auth, 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
    ], $body === null ? null : json_encode($body));
    $response = $kernel->handle($request);
    $code = $response->getStatusCode();
    $json = json_decode($response->getContent(), true);
    check($code === $status, "$path expected $status, got $code: " . ($json['message'] ?? ''));
    if ($code === 200) {
        check(isset($json['data']), "$path missing data");
        if ($path === 'fetch') check($response->headers->get('X-SmartRoute-Partial-Save') === '1', 'No patch capability');
    }
    $checks++;
    return $json['data'] ?? null;
};

DB::beginTransaction();
try {
    $call('fetch', null, 403);
    foreach ([false, true] as $admin) {
        $user = User::create([
            'email' => ($admin ? 'admin' : 'user') . '@example.invalid', 'is_admin' => $admin, 'password' => 'unused',
            'uuid' => (string)\Illuminate\Support\Str::uuid(), 'token' => bin2hex(random_bytes(16)),
        ]);
        $auth = (new AuthService($user))->generateAuthData(new Request())['auth_data'];
        if (!$admin) {
            $member = $user;
            $call('save', ['fast_check' => ['enabled' => 0]], 403);
        }
    }
    // The old UI submits complete sections, including any unrecognized brand-specific keys.
    DB::table('v2_sr_settings')->insert([
        'section' => 'fast_check', 'key_name' => 'brand_option', 'value_json' => '7', 'updated_at' => time(),
    ]);
    $config = $call('fetch');
    $config['fast_check']['window_days'] = 6;
    $call('save', $config);
    $call('save', ['fast_check' => ['enabled' => 0]]);
    $call('save', ['fast_check' => ['window_days' => 31]], 422);
    $call('save', ['fast_check' => ['window_days' => 1.5]], 422);
    $call('save', ['security' => ['ssl_pins' => ['wrong']]], 422);
    $call('save', ['global_ingress' => ['intl_only_host' => 'https://edge.example.test']], 422);
    $call('save', ['unknown' => ['enabled' => 1]], 422);
    $call('save', ['environment' => ['desktop_default_tier' => 'domestic_sensitive', 'desktop_max_tier' => 'intl_only']], 422);
    $saved = $call('fetch')['fast_check'];
    check($saved['brand_option'] === 7, 'Brand option lost');
    check($saved['enabled'] === 0 && $saved['window_days'] === 6, 'Partial save lost a sibling value');
    check(DB::table('v2_sr_settings')->where('section', 'fast_check')->where('key_name', 'window_days')->value('value_json') === '6', 'Missing persisted sibling');
    $call('runtime/status');
    $call('horizon/grant', []);

    $id = DB::table('v2_server_vmess')->insertGetId([
        'name' => 'Test node', 'group_id' => '[1]', 'host' => 'origin.example.test', 'port' => '443',
        'server_port' => 443, 'network' => 'tcp', 'rate' => '1', 'show' => 1, 'created_at' => time(), 'updated_at' => time(),
    ]);
    $call('server/list');
    $pool = ['name' => 'qa-pool', 'host' => 'a.example.test', 'port' => 443];
    $call('pool/save', $pool);
    $pool['id'] = DB::table('v2_sr_ingress_pool')->where('name', 'qa-pool')->value('id');
    $node = ['server_type' => 'vmess', 'server_id' => $id];
    $layer = ['exposure_tier' => 'intl_only'];
    $mapping = $layer + ['pool_id' => $pool['id']];
    $call('ingress/save', $node + $mapping);
    $call('ingress/batch-save', $node + ['mappings' => [$layer, ['exposure_tier' => 'public_intl', 'pool_id' => PHP_INT_MAX]]], 422);
    $maps = $call("ingress/list?server_type=vmess&server_id=$id");
    check(count($maps) === 1 && $maps[0]['pool_id'] == $pool['id'], 'Invalid batch changed prior mapping');
    $call('pool/delete', ['id' => $pool['id']], 409);
    $metrics = new SmartRouteMetricsService();
    config(['queue.default' => 'qa_missing_queue']);
    try {
        $health = $metrics->queueHealth();
        check($health['status'] === 'unknown' && $health['pending_batches'] === null, 'Broken queue reported as empty');
    } finally {
        config(['queue.default' => 'sync']);
    }
    $generation = $metrics->manifestGeneration();
    $pool['host'] = 'b.example.test';
    $call('pool/save', $pool);
    check($metrics->manifestGeneration() > $generation, 'Pool edit did not invalidate cached manifest');
    $address = (new SmartRouteIngressResolver())->resolveIngress('vmess', $id, 'intl_only');
    check($address['host'] === $pool['host'], 'Resolver did not read edited pool');
    $call('pool/list');
    $call('pool/save', $pool + ['status' => 0]);
    $call('ingress/batch-save', $node + ['mappings' => [$mapping]], 422);
    $call('ingress/delete', ['id' => $maps[0]['id']]);
    $call('pool/delete', ['id' => $pool['id']]);

    $package = $layer + ['name' => 'qa-rule'];
    foreach (['rules: [', 'proxies: []', 'rules: [1]', 'rule-providers: [invalid]'] as $payload) {
        $call('provider-package/save', $package + ['payload' => $payload], 422);
    }
    $payload = "rules:\n  - MATCH,DIRECT";
    $id = $call('provider-package/save', $package + ['payload' => $payload])['id'];
    check(str_contains(SrProviderPackage::mergedForTier('intl_only')['payload'], 'MATCH,DIRECT'), 'Rule missing from merged payload');
    $call('provider-package/save', $package + ['payload' => 'rules: [', 'enabled' => 0, 'id' => $id]);
    $row = collect($call('provider-package/list'))->firstWhere('id', $id);
    check(!$row['is_effective'] && !empty($row['validation_error']), 'Invalid rule lacks warning');
    $call('provider-package/delete', ['id' => $id]);

    $device = function ($key, $srTime, $quotaTime, $installId = null) use ($member) {
        $common = ['user_id' => $member->id, 'device_id' => $key, 'created_at' => time(), 'updated_at' => time()];
        if ($srTime !== false) DB::table('v2_sr_device_profiles')->insert($common + [
            'platform' => 'windows', 'install_id' => $installId, 'last_active_at' => $srTime,
        ]);
        DB::table('v2_user_devices')->insert($common + ['last_active_at' => $quotaTime]);
    };
    $now = time();
    $old = $now - 86400 * 60;
    $device('recent', $old, $now, 'target');
    $device('unknown', null, $old);
    $device('stale', $old, $old);
    $device('orphan', false, $old);
    $device('target', $now, $now);
    DB::table('v2_user_devices')->insert([
        'user_id' => $user->id, 'device_id' => 'legacy-device', 'status' => 1,
        'created_at' => $now, 'updated_at' => $now, 'last_active_at' => $now,
    ]);
    $legacy = $call('device/account-list?search=legacy-device')['items'][0];
    check($legacy['ghost_device_count'] === 1 && !$legacy['devices'] && $legacy['highest_risk_trust_level'] === null,
        'Quota-only devices must remain searchable without a made-up trust level');
    check($call('device/account-list?search=example.invalid')['total'] === 2, 'Email search missed legacy account');
    check($call('device/account-list?search=legacy-device&trust_level=trusted')['total'] === 0, 'Legacy account matched a trust filter');
    check($call('overview')['total_devices'] === 4, 'Overview device count');
    foreach (['device/list', 'device/account-list', '/stat/getAppAudience?days=7'] as $path) $call($path);
    $detail = 'device/detail?device_id=target';
    check(($call($detail)['device']['status'] ?? null) === 1, 'Bound device detail must report integer status 1');
    $target = ['device_id' => 'target', 'user_id' => $member->id, 'reason' => 'QA'];
    $wrongOwner = ['user_id' => $user->id] + $target;
    $call('device/adjust-trust', $wrongOwner + $layer + ['trust_level' => 'blacklisted'], 409);
    $call('device/force-unbind', $wrongOwner, 409);
    $call('device/adjust-trust', $target + $layer + ['trust_level' => 'blacklisted']);
    check($call('blacklist')['total'] === 1, 'Manual blacklist');
    $call('blacklist/remove', $wrongOwner, 409);
    $call('blacklist/remove', $target);
    check($call('blacklist')['total'] === 0, 'Blacklist removal');
    $device('blocked', $old, $old);
    DB::table('v2_sr_device_profiles')->where('device_id', 'blocked')->update(['trust_level' => 'blacklisted']);
    check(DeviceAuthCacheService::getActiveAuthProfile('stale') !== null, 'Missing fixture');
    $cleanup = ['mode' => 'inactive', 'inactive_days' => 30];
    $preview = $call('device/bulk-purge', $cleanup + ['dry_run' => true]);
    check($preview['estimated_affected'] === 3, 'Inactive preview must include stale/orphan bindings');
    DB::table('v2_user_devices')->where('device_id', 'orphan')->update(['device_id' => 'changed']);
    $call('device/bulk-purge', $cleanup + ['confirm_token' => $preview['confirm_token']], 422);
    $preview = $call('device/bulk-purge', $cleanup + ['dry_run' => true]);
    $result = $call('device/bulk-purge', $cleanup + ['confirm_token' => $preview['confirm_token']]);
    check($result['sr_purged'] === 1 && $result['user_devices_purged'] === 2, 'Cleanup mismatch');
    check(DeviceAuthCacheService::getActiveAuthProfile('stale') === null, 'Deleted device still cached');
    check(DB::table('v2_sr_device_profiles')->where('device_id', 'blocked')->exists(), 'Cleanup removed a ban');
    check(DB::table('v2_sr_device_profiles')->whereIn('device_id', ['recent', 'unknown'])->count() === 2, 'Unsafe inactive cleanup');
    $call('device/force-unbind', $target);
    check(($call($detail)['device']['status'] ?? null) === 0, 'Unbound device detail must report integer status 0');
    $call('device/force-unbind', ['device_id' => 'recent', 'reason' => 'QA']);
    DB::table('v2_user_devices')->insert([
        'user_id' => $user->id, 'device_id' => 'target', 'status' => 0, 'created_at' => $old, 'updated_at' => $old,
    ]);
    $call('device/purge-unbound', ['device_id' => 'target', 'dry_run' => true], 422);
    $preview = $call('device/purge-unbound', $target + ['dry_run' => true]);
    check($preview['estimated_affected'] === 2, 'Install ID collision');
    $call('device/purge-unbound', $target + ['confirm_token' => $preview['confirm_token']]);
    check(DB::table('v2_user_devices')->where('user_id', $user->id)->where('device_id', 'target')->exists(), 'Cross-account deletion');
    $token = $member->token;
    $call('device/reset-account', ['user_id' => $member->id, 'reason' => 'QA']);
    check($member->fresh()->token !== $token, 'Account reset must rotate token');
    $preview = $call('device/bulk-purge', ['mode' => 'unbound', 'dry_run' => true]);
    $call('device/bulk-purge', ['mode' => 'unbound', 'confirm_token' => $preview['confirm_token']]);
    check(DB::table('v2_sr_device_profiles')->where('device_id', 'blocked')->exists(), 'Unbound cleanup removed a ban');
    $call('audit-logs');
    foreach ([['before_days' => 0], ['keep_actions' => ['a']], ['end_date' => 'bad'], []] as $unsafe) {
        $call('audit-logs/purge', $unsafe + ['dry_run' => true], 422);
    }
    $criteria = ['actions' => ['device.force_unbind']];
    $preview = $call('audit-logs/purge', $criteria + ['dry_run' => true]);
    $result = $call('audit-logs/purge', $criteria + ['confirm_token' => $preview['confirm_token']]);
    check($preview['estimated_affected'] === 2 && $result['purged'] === 2, 'Audit cleanup mismatch');
    // Exercise the registered middleware and both Horizon grant protocols.
    // No running Horizon workers or published dashboard assets are required.
    $grantPath = $base . '/smart-route/horizon/grant';
    $path = '/' . trim(config('horizon.path'), '/');
    $send = function (Request $r, int $expected) use ($kernel, &$checks) {
        $response = $kernel->handle($r);
        $checks++;
        check($response->getStatusCode() === $expected, 'Unexpected status for ' . $r->path());
        return $response;
    };
    $headers = ['HTTP_AUTHORIZATION' => $auth];
    $crossSite = ['HTTP_ORIGIN' => 'https://other.example.test'];
    $send(Request::create($path . '/api/stats'), 403);
    $send(Request::create($grantPath, 'POST', ['cookie' => 1], [], [], $crossSite + $headers), 403);
    $grant = $send(Request::create($grantPath, 'POST', ['cookie' => 1], [], [], $headers), 200);
    $body = json_decode($grant->getContent(), true)['data'];
    check(!isset($body['token']) && $body['redirect'] === $path, 'Grant token leaked to URL');
    $cookie = $grant->headers->getCookies()[0];
    check($cookie->isHttpOnly() && $cookie->getSameSite() === 'strict' && $cookie->getPath() === $path, 'Cookie scope');
    $jar = [$cookie->getName() => $cookie->getValue()];
    $dashboard = Request::create($path, 'GET', [], $jar);
    $route = app('router')->getRoutes()->match($dashboard);
    $stack = $route->gatherMiddleware();
    check(!in_array('admin', $stack, true) && in_array(\Laravel\Horizon\Http\Middleware\Authenticate::class, $stack, true),
        'Horizon still uses JWT-only admin middleware');
    check(\Laravel\Horizon\Horizon::check($dashboard), 'Valid admin cookie rejected');
    check(\Laravel\Horizon\Horizon::check(Request::create($path, 'GET', [], [], [], $headers)), 'SPA JWT rejected');
    foreach ([$crossSite, ['HTTP_SEC_FETCH_SITE' => 'same-site'], ['HTTP_REFERER' => 'https://other.example.test/']] as $origin) {
        $send(Request::create($path, 'GET', [], $jar, [], $origin), 403);
    }
    $legacy = $send(Request::create($grantPath, 'POST', [], [], [], $headers), 200);
    $target = json_decode($legacy->getContent(), true)['data']['redirect'];
    $nonce = $legacy->headers->getCookies()[0];
    $send(Request::create($target), 403);
    $jar = [$nonce->getName() => $nonce->getValue()];
    $send(Request::create($target, 'GET', [], $jar), 302);
    $send(Request::create($target, 'GET', [], $jar), 403);
    $user->update(['is_admin' => 0]);
    check(!\Laravel\Horizon\Horizon::check($dashboard), 'Revoked role retained access');
    $user->update(['is_admin' => 1]);
    (new AuthService($user))->removeAllSession();
    check(!\Laravel\Horizon\Horizon::check($dashboard), 'Revoked session retained access');
    echo "PASS $checks authenticated and rejected HTTP requests\n";
} finally {
    DB::rollBack();
}
