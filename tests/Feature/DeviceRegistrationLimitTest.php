<?php

namespace Tests\Feature;

use App\Services\AppClient\AppClientSettings;
use App\Utils\CacheKey;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class DeviceRegistrationLimitTest extends TestCase
{
    private const PASSWORD = 'synthetic-registration-password';
    private string $base;
    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = '/api/v1/' . AppClientSettings::path();
        $this->key = sodium_crypto_sign_keypair();
        config([
            'app.key' => 'base64:' . base64_encode(random_bytes(32)),
            'app.debug' => false, 'cache.default' => 'array',
            'device_trust.enabled' => true, 'device_trust.registration_mode' => 'compatible',
            'device_trust.registration_max_accounts' => 2, 'device_trust.registration_window_minutes' => 10,
            'device_trust_hardware.site_id' => 'register-site-A',
            'v2board.app_client_aes_key' => 'test-registerkey', 'v2board.app_client_aes_iv' => 'test-register-iv',
            'v2board.register_limit_by_ip_enable' => 0, 'v2board.stop_register' => 0,
            'v2board.email_verify' => 0, 'v2board.email_whitelist_enable' => 0, 'v2board.email_gmail_limit_enable' => 0,
            'v2board.invite_force' => 0, 'v2board.try_out_plan_id' => 0, 'v2board.invitee_gift_enable' => 0,
            'v2board.is_Invitation_to_give' => 0, 'v2board.recaptcha_enable' => 0,
        ]);
        $this->newSite('registration_a');
        Carbon::setTestNow('2026-12-08 12:00:00');
        $this->beforeApplicationDestroyed(static fn () => Carbon::setTestNow());
    }

    private function newSite(string $connection): void
    {
        config(["database.connections.$connection" => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::setDefaultConnection($connection);
        DB::unprepared('CREATE TABLE v2_user (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT UNIQUE, password TEXT,
            token TEXT, uuid TEXT, invite_user_id INTEGER, last_login_at INTEGER, plan_id INTEGER,
            u INTEGER DEFAULT 0, d INTEGER DEFAULT 0, transfer_enable INTEGER DEFAULT 0, banned INTEGER DEFAULT 0,
            created_at INTEGER, updated_at INTEGER);
            CREATE TABLE v2_invite_code (id INTEGER PRIMARY KEY, user_id INTEGER, code TEXT,
            status INTEGER DEFAULT 0, created_at INTEGER, updated_at INTEGER);
            CREATE TABLE v2_user_devices (id INTEGER PRIMARY KEY, user_id INTEGER, status INTEGER);');
        require_once database_path('migrations/2026_12_08_000001_create_device_registration_limits.php');
        (new \CreateDeviceRegistrationLimits())->up();
    }

    private function challenge(string $email, string $key): array
    {
        $publicKey = base64_encode(sodium_crypto_sign_publickey($key));
        $response = $this->postJson($this->base . '/device-trust/registration/challenge',
            ['email' => $email, 'public_key' => $publicKey])->assertOk()->assertJsonPath('code', 'ok');
        $data = $response->json('data');
        self::assertGreaterThan(now()->timestamp, $data['expires_at']);
        return ['challenge' => $data['challenge'], 'public_key' => $publicKey, 'signature' =>
            base64_encode(sodium_crypto_sign_detached($data['message'], sodium_crypto_sign_secretkey($key)))];
    }

    private function register(string $email, ?array $proof = null, array $fields = []): TestResponse
    {
        $body = $fields + ['email' => $email, 'password' => self::PASSWORD];
        if ($proof !== null) {
            $body['registration_proof'] = $proof;
        }
        return $this->postJson($this->base . '/register', $body);
    }

    public function testCompatibleAndRequiredModesPreserveOriginalAccountAndLoginRoutes(): void
    {
        $this->getJson($this->base . '/config')->assertJsonPath('data.registration_proof', ['version' => 1, 'mode' => 'compatible']);
        $this->register('old@example.test')->assertOk()->assertJsonPath('status', 1);
        config(['device_trust.registration_mode' => 'required']);
        $this->getJson($this->base . '/config')->assertJsonPath('data.registration_proof', ['version' => 1, 'mode' => 'required']);
        $this->register('needs-proof@example.test')->assertStatus(422);
        foreach (['auth', 'redeem'] as $route) {
            $this->postJson("/api/v1/passport/$route/register", ['email' => "$route@example.test", 'password' => self::PASSWORD])
                ->assertOk()->assertJsonStructure(['data' => ['token', 'auth_data']]);
        }
        $this->postJson($this->base . '/login', ['email' => 'old@example.test', 'password' => self::PASSWORD])
            ->assertOk()->assertJsonPath('status', 1);
        self::assertSame(3, DB::table('v2_user')->count());
        self::assertSame(0, DB::table('v2_dt_registration_events')->count());
        config(['device_trust.enabled' => false]);
        self::assertArrayNotHasKey('registration_proof', $this->getJson($this->base . '/config')->assertOk()->json('data'));
        $this->postJson($this->base . '/device-trust/registration/challenge', [])->assertNotFound();
        $this->register('off@example.test')->assertOk()->assertJsonPath('status', 1);
    }

    public function testOnlySuccessfulAccountsOnTheSameInstallationCountWithinTheWindow(): void
    {
        $first = $this->challenge('first@example.test', $this->key);
        $this->register('first@example.test', $first)->assertOk()->assertJsonPath('data', true);
        $this->register('first@example.test', $first)->assertStatus(409);
        config(['v2board.invite_force' => 1]);
        $failed = $this->challenge('failed@example.test', $this->key);
        $this->register('failed@example.test', $failed, ['invite_code' => 'nonexistent'])->assertOk()->assertJsonPath('status', 0);
        config(['v2board.invite_force' => 0]);
        $this->postJson($this->base . '/login', ['email' => 'first@example.test', 'password' => self::PASSWORD])
            ->assertOk()->assertJsonPath('status', 1);
        $start = now()->toImmutable();
        Carbon::setTestNow($start->addMinutes(3));
        $this->register('second@example.test', $this->challenge('second@example.test', $this->key))->assertOk()->assertJsonPath('status', 1);
        $third = 'third@example.test';
        $limited = $this->register($third, $this->challenge($third, $this->key))->assertStatus(429);
        self::assertSame(420, (int)$limited->headers->get('Retry-After'));
        self::assertSame(2, DB::table('v2_user')->count());
        self::assertSame(2, DB::table('v2_dt_registration_events')->count());
        $other = 'independent@example.test';
        $this->register($other, $this->challenge($other, sodium_crypto_sign_keypair()))->assertOk()->assertJsonPath('status', 1);
        Carbon::setTestNow($start->addMinutes(10)->subSecond());
        $this->register($third, $this->challenge($third, $this->key))->assertStatus(429)->assertHeader('Retry-After', '1');
        Carbon::setTestNow($start->addMinutes(10));
        $this->register($third, $this->challenge($third, $this->key))->assertOk()->assertJsonPath('status', 1);
        self::assertSame(4, DB::table('v2_user')->count());
    }

    public function testInvalidProofAndEmailVerificationFailureNeverConsumeTheLastSlot(): void
    {
        config(['device_trust.registration_mode' => 'required', 'device_trust.registration_max_accounts' => 1,
            'v2board.email_verify' => 1]);
        $email = 'verified@example.test';
        $code = '610234';
        $cacheKey = CacheKey::get('EMAIL_VERIFY_CODE', $email);
        Cache::put($cacheKey, $code, 300);
        $proof = $this->challenge($email, $this->key);
        $this->register($email, array_merge($proof, ['signature' => 'invalid']), ['email_code' => $code])->assertStatus(422);
        $this->register($email, $this->challenge($email, $this->key), ['email_code' => '000000'])->assertOk()->assertJsonPath('status', 0);
        self::assertSame(0, DB::table('v2_user')->count());
        self::assertSame($code, Cache::get($cacheKey));
        $this->register($email, $this->challenge($email, $this->key), ['email_code' => $code])->assertOk()->assertJsonPath('status', 1);
        self::assertNull(Cache::get($cacheKey));
        self::assertSame(1, DB::table('v2_user')->count());
        self::assertSame(DB::table('v2_user')->value('id'), DB::table('v2_dt_registration_events')->value('user_id'));
    }

    public function testTighteningTheLimitWaitsForEnoughSuccessfulAccountsToAgeOut(): void
    {
        config(['device_trust.registration_max_accounts' => 3]);
        $start = now()->toImmutable();
        foreach ([0, 1, 4] as $minute) {
            Carbon::setTestNow($start->addMinutes($minute));
            $email = "at-$minute@example.test";
            $this->register($email, $this->challenge($email, $this->key))->assertOk()->assertJsonPath('status', 1);
        }
        config(['device_trust.registration_max_accounts' => 1]);
        Carbon::setTestNow($start->addMinutes(9));
        $email = 'allowed-after-last-expiry@example.test';
        $this->register($email, $this->challenge($email, $this->key))->assertStatus(429)->assertHeader('Retry-After', '300');
        Carbon::setTestNow($start->addMinutes(14));
        $this->register($email, $this->challenge($email, $this->key))->assertOk()->assertJsonPath('status', 1);
    }

    public function testTheSameKeyHasSeparateQuotaOnSeparateSites(): void
    {
        config(['device_trust.registration_mode' => 'required', 'device_trust.registration_max_accounts' => 1]);
        $first = 'same@example.test';
        $this->register($first, $this->challenge($first, $this->key))->assertOk()->assertJsonPath('status', 1);
        config(['device_trust_hardware.site_id' => 'register-site-B']);
        $second = 'site-two@example.test';
        $this->register($second, $this->challenge($second, $this->key))->assertOk()->assertJsonPath('status', 1);
        foreach (['register-site-A', 'register-site-B'] as $site) {
            config(['device_trust_hardware.site_id' => $site]);
            $this->register('next@example.test', $this->challenge('next@example.test', $this->key))->assertStatus(429);
        }
        self::assertSame(2, DB::table('v2_user')->count());
        self::assertSame(2, DB::table('v2_dt_registration_events')->distinct()->count('site_key'));
    }

    public function testChallengeDoesNotLookUpAnAccountAndExpiresWithoutCreatingOne(): void
    {
        $email = 'challenge@example.test';
        $db = DB::connection();
        $db->enableQueryLog();
        try {
            $proof = $this->challenge($email, $this->key);
            foreach ($db->getQueryLog() as $query) {
                self::assertStringNotContainsString('v2_user', strtolower($query['query']));
            }
        } finally {
            $db->disableQueryLog();
        }
        $this->register('different@example.test', $proof)->assertStatus(422);
        config(['device_trust_hardware.site_id' => 'other-site']);
        $this->register($email, $proof)->assertStatus(422);
        config(['device_trust_hardware.site_id' => 'register-site-A']);
        Carbon::setTestNow(now()->addMinutes(2));
        $this->register($email, $proof)->assertStatus(422);
        self::assertSame(0, DB::table('v2_dt_registration_events')->count());
        self::assertSame(0, DB::table('v2_user')->count());
    }

    public function testAReceiptWriteFailureRollsBackTheUserAndOneTimeInvitationTogether(): void
    {
        $email = 'rollback@example.test';
        config(['v2board.email_verify' => 1, 'v2board.invite_force' => 1, 'v2board.invite_never_expire' => 0]);
        $fields = ['invite_code' => 'test-invite', 'email_code' => '527301'];
        $cacheKey = CacheKey::get('EMAIL_VERIFY_CODE', $email);
        Cache::put($cacheKey, $fields['email_code'], 300);
        DB::table('v2_invite_code')->insert(['code' => $fields['invite_code'], 'user_id' => 10, 'status' => 0]);
        DB::statement("CREATE TRIGGER fixture_receipt_failure BEFORE INSERT ON v2_dt_registration_events
            BEGIN SELECT RAISE(ABORT, 'fixture write failure'); END");
        $proof = $this->challenge($email, $this->key);
        $response = $this->register($email, $proof, $fields)->assertStatus(503)->assertJsonPath('code', 'registration_unavailable');
        self::assertStringNotContainsString('fixture write failure', $response->getContent());
        self::assertSame(0, DB::table('v2_dt_registration_events')->count());
        self::assertSame(0, DB::table('v2_user')->count());
        self::assertSame(0, (int)DB::table('v2_invite_code')->value('status'));
        self::assertSame($fields['email_code'], Cache::get($cacheKey));
        DB::statement('DROP TRIGGER fixture_receipt_failure');
        $this->register($email, $proof, $fields)->assertOk()->assertJsonPath('status', 1);
        self::assertSame(1, (int)DB::table('v2_invite_code')->value('status'));
        self::assertNull(Cache::get($cacheKey));
        self::assertSame(1, DB::table('v2_dt_registration_events')->count());
    }

    public function testSignedRequestsCannotBecomeUnmeteredWhenTheLimiterStorageIsMissing(): void
    {
        foreach (['compatible' => 'v2_dt_registration_events', 'required' => 'v2_dt_registration_locks'] as $mode => $table) {
            $this->newSite('missing_' . $mode);
            config(['device_trust.registration_mode' => $mode, 'v2board.invite_force' => 1]);
            DB::table('v2_invite_code')->insert(['code' => 'valid', 'user_id' => 11, 'status' => 0]);
            $email = 'schema@example.test';
            $proof = $this->challenge($email, $this->key);
            DB::connection()->getSchemaBuilder()->drop($table);
            $result = $this->register($email, $proof, ['invite_code' => 'valid'])
                ->assertStatus(503)->assertJsonPath('code', 'registration_unavailable');
            self::assertStringNotContainsString($table, $result->getContent());
            self::assertSame(0, DB::table('v2_user')->count());
            self::assertSame(0, (int)DB::table('v2_invite_code')->value('status'));
        }
    }

    public function testAnAuthenticatedHardwareRecoveryRetainsSuccessesRecordedBeforeTheSignerWasAssociated(): void
    {
        require_once database_path('migrations/2026_12_07_000006_create_device_trust_hardware.php');
        (new \CreateDeviceTrustHardware())->up();
        config(['device_trust_hardware.enabled' => true]);
        $second = sodium_crypto_sign_keypair();
        $current = sodium_crypto_sign_keypair();
        $keys = [$this->key, $second, $current];
        $ids = array_map(static fn($key) => hash('sha256', sodium_crypto_sign_publickey($key)), $keys);
        foreach (['before-a@example.test', 'before-b@example.test'] as $index => $email) {
            $this->register($email, $this->challenge($email, $keys[$index]))->assertOk()->assertJsonPath('status', 1);
        }
        // Seed only the resulting holder mapping; the signed hardware bind itself has a separate HTTP suite.
        $device = 'DVE_' . hash('sha256', 'previously proved device');
        DB::table('v2_dt_hw_devices')->insert(['device_id' => $device, 'owner_install_id' => $ids[0],
            'current_install_id' => $ids[2], 'last_challenge' => 3]);
        foreach ($ids as $id) {
            DB::table('v2_dt_hw_keys')->updateOrInsert(['install_id' => $id], ['device_id' => $device]);
        }
        $email = 'after-recovery@example.test';
        $this->register($email, $this->challenge($email, $second))->assertForbidden();
        $this->register($email, $this->challenge($email, $current))->assertStatus(429);
        self::assertSame(2, DB::table('v2_user')->count());
        self::assertSame(2, DB::table('v2_dt_registration_events')->count());
    }
}
