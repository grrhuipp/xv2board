<?php

namespace Tests\Feature;

use App\Services\DeviceTrust\RegistrationPolicy;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class DeviceRegistrationSettingsTest extends TestCase
{
    private const ADMIN = ['authorization' => 'registration-settings-admin'];
    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'registration_admin_test',
            'database.connections.registration_admin_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'cache.default' => 'array',
            'app.key' => 'base64:' . base64_encode(random_bytes(32)),
            'device_trust.enabled' => true,
            'device_trust.registration_mode' => 'off',
            'device_trust.registration_max_accounts' => 3,
            'device_trust.registration_window_minutes' => 1440,
        ]);
        Cache::forever(self::ADMIN['authorization'], ['id' => 61, 'is_admin' => 1]);
        Cache::forever('registration-settings-user', ['id' => 62, 'is_admin' => 0]);
        $route = collect(app('router')->getRoutes()->getRoutes())->first(function ($route) {
            return str_ends_with($route->uri(), '/device-trust/registration-settings') && in_array('GET', $route->methods());
        });
        $this->url = '/' . $route->uri();
    }

    protected function tearDown(): void
    {
        DB::purge('registration_admin_test');
        parent::tearDown();
    }

    private function migrate(): void
    {
        require_once database_path('migrations/2026_12_08_000002_create_device_registration_settings.php');
        (new \CreateDeviceRegistrationSettings())->up();
    }

    private function save(array $settings, int $revision = 0)
    {
        return $this->postJson($this->url, ['revision' => $revision, 'settings' => $settings], self::ADMIN);
    }

    public function test_rollout_uses_environment_until_an_admin_saves_and_never_reads_the_database_when_disabled(): void
    {
        $default = ['mode' => 'off', 'max_accounts' => 3, 'window_minutes' => 1440];
        self::assertSame($default, RegistrationPolicy::current());
        config(['device_trust.registration_mode' => 'compatible']);
        $compatible = array_replace($default, ['mode' => 'compatible']);
        $this->getJson($this->url, self::ADMIN)->assertOk()->assertJsonPath('data', ['revision' => 0, 'settings' => $compatible]);
        $this->save($compatible)->assertStatus(503);
        $this->migrate();
        $this->save($compatible)->assertOk()->assertJsonPath('data.revision', 0);
        config(['device_trust.registration_mode' => 'off']);
        self::assertSame($compatible, RegistrationPolicy::current());
        $strict = ['mode' => 'required', 'max_accounts' => 1, 'window_minutes' => 129600];
        $this->save($strict)->assertOk()->assertJsonPath('data', ['revision' => 1, 'settings' => $strict]);
        $this->save($compatible)->assertStatus(409);
        $this->save($strict, 1)->assertOk()->assertJsonPath('data.revision', 1);

        // A replica with no settings table must not allow this installation to register unsigned.
        DB::connection()->setReadPdo(new \PDO('sqlite::memory:'));
        self::assertSame($strict, RegistrationPolicy::current());
        config(['device_trust.enabled' => false]);
        DB::connection()->enableQueryLog();
        DB::connection()->flushQueryLog();
        self::assertSame($default, RegistrationPolicy::current());
        $this->getJson($this->url, self::ADMIN)->assertNotFound();
        $this->save($default, 1)->assertNotFound();
        self::assertSame([], DB::connection()->getQueryLog());
    }

    public function test_admin_only_validates_modes_and_boundaries_and_explains_the_effect_on_existing_users(): void
    {
        $this->migrate();
        $base = ['mode' => 'compatible', 'max_accounts' => 1000, 'window_minutes' => 1];
        $user = ['authorization' => 'registration-settings-user'];
        $this->getJson($this->url)->assertForbidden();
        $this->getJson($this->url, $user)->assertForbidden();
        $this->postJson($this->url, ['revision' => 0, 'settings' => $base], $user)->assertForbidden();
        foreach ([['mode' => 'unknown'], ['max_accounts' => 0], ['max_accounts' => 1001], ['max_accounts' => '3'],
            ['window_minutes' => 0], ['window_minutes' => 129601], ['enabled' => true]] as $bad) {
            $this->save(array_replace($base, $bad))->assertStatus(422);
        }
        $this->save(['mode' => 'off'])->assertStatus(422);
        $this->postJson($this->url, ['revision' => '0', 'settings' => $base], self::ADMIN)->assertStatus(422);
        self::assertSame(0, DB::table('v2_dt_registration_settings')->count());
        $this->save($base)->assertOk()->assertJsonPath('data.settings', $base);
        $page = str_replace('/api/v1', '', substr($this->url, 0, -strlen('/device-trust/registration-settings'))) . '/device-trust-policy';
        $this->get($page)->assertOk()->assertSee('同一安装注册新账号')->assertSee('兼容')->assertSee('所有 App 新注册均需安装签名')
            ->assertSee('已有账号登录、网页注册和套餐设备名额')->assertSee('saveRegistrationSettings()');
    }

    public function test_damaged_database_state_keeps_new_registrations_closed(): void
    {
        DB::statement('CREATE TABLE migrations (migration TEXT)');
        DB::table('migrations')->insert(['migration' => '2026_12_08_000002_create_device_registration_settings']);
        $this->getJson($this->url, self::ADMIN)->assertStatus(503);
        DB::statement('CREATE TABLE v2_dt_registration_settings (id INTEGER PRIMARY KEY, revision INTEGER)');
        DB::table('v2_dt_registration_settings')->insert(['id' => 1, 'revision' => 1]);
        $this->getJson($this->url, self::ADMIN)->assertStatus(503);
        $this->save(['mode' => 'off', 'max_accounts' => 3, 'window_minutes' => 1440], 1)
            ->assertStatus(503)->assertJsonPath('message', '暂时无法保存安装注册设置');
        try {
            RegistrationPolicy::current();
            self::fail('A settings table with a missing column cannot authorize registration.');
        } catch (HttpException $e) {
            self::assertSame(503, $e->getStatusCode());
            self::assertSame('registration_unavailable', $e->getMessage());
        }
    }

    public function test_begin_transaction_failure_reports_unavailable_to_the_registration_client(): void
    {
        $unavailable = new class('sqlite::memory:') extends \PDO {
            public function beginTransaction(): bool
            {
                throw new \PDOException('Test connection failed before any SELECT');
            }
        };
        DB::connection()->setPdo($unavailable);
        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('registration_unavailable');
        RegistrationPolicy::current();
    }
}
