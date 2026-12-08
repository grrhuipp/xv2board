<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\SmartRoute\SrProviderGrant;
use App\Services\AppClient\AppClientSettings;
use App\Services\DeviceTrust\DeviceTrustPolicyInput;
use App\Services\SmartRoute\SmartRouteResilienceService;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

final class DeviceTrustLegacyProviderPayloadTest extends TestCase
{
    private const CONTENT = "# keep this comment if the payload is unchanged\nrules:\n  - DOMAIN,pilot.example.test,DIRECT\nproxies:\n"
        . "  - {name: protected, type: http, server: pilot.example.test, port: 443}\n"
        . "  - {name: public, type: http, server: public.example.test, port: 443}\n"
        . "proxy-providers:\n  local:\n    type: inline\n    payload:\n"
        . "      - {name: hopping, type: hysteria2, server: pilot.example.test, port: 442, ports: 442-444}\n";
    private const RULE = 'DOMAIN,pilot.example.test,DIRECT';
    private string $keypair;
    private string $targeted;
    private string $merged;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'test_provider',
            'database.connections.test_provider' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'cache.default' => 'array',
            'app.key' => 'base64:' . base64_encode(random_bytes(32)),
            'device_trust.enabled' => false,
            'smartroute.enabled' => true,
            'smartroute.provider.require_device_signature' => 1,
            'smartroute.security.rate_limit_provider_per_minute' => 60,
            'smartroute.resilience.degrade_enabled' => 1,
        ]);
        DB::unprepared('
            CREATE TABLE v2_user (id INTEGER PRIMARY KEY, email TEXT, banned INTEGER, token TEXT);
            CREATE TABLE v2_sr_device_profiles (id INTEGER PRIMARY KEY, user_id INTEGER, device_id TEXT, public_key TEXT, status INTEGER);
            CREATE TABLE v2_sr_provider_grants (id INTEGER PRIMARY KEY, grant_id TEXT, user_id INTEGER, device_id TEXT,
                exposure_tier TEXT, provider_package_id INTEGER, last_fetched_at INTEGER, max_fetch_count INTEGER, fetched_count INTEGER,
                expires_at INTEGER, status TEXT, updated_at INTEGER, created_at INTEGER);
            CREATE TABLE v2_sr_provider_packages (id INTEGER PRIMARY KEY, exposure_tier TEXT, enabled INTEGER, payload TEXT,
                provider_type TEXT, updated_at INTEGER);
        ');
        require_once database_path('migrations/2026_12_07_000003_create_device_trust_policies.php');
        (new \CreateDeviceTrustPolicies())->up();
        $this->keypair = sodium_crypto_sign_keypair();
        DB::table('v2_user')->insert(['id' => 41, 'token' => 'provider-fixture-token', 'banned' => 0]);
        DB::table('v2_sr_device_profiles')->insert(['device_id' => 'dev_provider_fixture', 'user_id' => 41, 'status' => 1,
            'public_key' => base64_encode(sodium_crypto_sign_publickey($this->keypair))]);
        DB::table('v2_sr_provider_packages')->insert(['id' => 1, 'exposure_tier' => 'intl_only', 'enabled' => 1,
            'provider_type' => 'mihomo_proxy_provider', 'payload' => self::CONTENT, 'updated_at' => 400]);
        $this->targeted = SrProviderGrant::issue(41, 'dev_provider_fixture', 'intl_only', 1, 300, 20)->grant_id;
        $this->merged = SrProviderGrant::issue(41, 'dev_provider_fixture', 'intl_only', null, 300, 20)->grant_id;
    }

    public function testEncodedCacheSeparatesTargetedPackagesFromMergedRules(): void
    {
        $this->assertSame(self::CONTENT, $this->raw($this->fetch($this->targeted)->assertOk()->json('data')));
        $merged = $this->raw($this->fetch($this->merged)->assertOk()->json('data'));
        self::assertSame(['rules' => [self::RULE]], Yaml::parse($merged));
        $this->protectPilotEndpoint();
        $filtered = $this->raw($this->fetch($this->targeted)->assertOk()->json('data'));
        self::assertSame(['public'], array_column(Yaml::parse($filtered)['proxies'], 'name'));
        self::assertSame([], Yaml::parse($filtered)['proxy-providers']['local']['payload']);
        self::assertSame([self::RULE], Yaml::parse($filtered)['rules']);
        self::assertSame($merged, $this->raw($this->fetch($this->merged)->assertOk()->json('data')));
        config(['device_trust.enabled' => false]);
        self::assertSame(self::CONTENT, $this->raw($this->fetch($this->targeted)->assertOk()->json('data')));
    }

    /** @dataProvider encodings */
    public function testLastGoodRechecksActualBytesAfterProtectingANewEndpoint(string $encoding): void
    {
        config(['smartroute.provider.payload_encoding' => $encoding]);
        $old = $this->fetch($this->targeted)->assertOk()->json('data');
        self::assertSame(self::CONTENT, $this->raw($old));
        DB::statement('DROP TABLE v2_sr_provider_packages'); // force the real last-good path
        $this->protectPilotEndpoint();
        $cached = $this->fetch($this->targeted)->assertOk()->assertJsonPath('data.degraded.served_from_cache', true)->json('data');
        self::assertSame($encoding, $cached['encoding']);
        $document = Yaml::parse($this->raw($cached));
        self::assertSame(['public'], array_column($document['proxies'], 'name'));
        self::assertSame([], $document['proxy-providers']['local']['payload']);
        self::assertSame([self::RULE], $document['rules']);

        $old['sha256'] = hash('sha256', 'a different original package');
        (new SmartRouteResilienceService())->rememberProviderPayload($this->targeted, $old);
        $this->fetch($this->targeted)->assertStatus(503)->assertHeader('Retry-After');
    }

    public static function encodings(): array
    {
        return [['plain'], ['base64'], ['gzip+base64']];
    }

    public function testSafeRawBytesRemainUnchangedAndAnUnverifiablePackageIsUnavailable(): void
    {
        config(['device_trust.enabled' => true]); // Original pilot migration settings have no active pool.
        self::assertSame(self::CONTENT, $this->raw($this->fetch($this->targeted)->assertOk()->json('data')));
        $this->protectPilotEndpoint();
        $content = str_replace('server: pilot.example.test', 'server: public.example.test', self::CONTENT);
        DB::table('v2_sr_provider_packages')->where('id', 1)->update(['payload' => $content]);
        self::assertSame($content, $this->raw($this->fetch($this->targeted)->assertOk()->json('data')));

        config(['smartroute.resilience.degrade_enabled' => 0]);
        DB::table('v2_sr_provider_packages')->where('id', 1)->update(['payload' => 'opaque-provider-format']);
        $this->fetch($this->targeted)->assertStatus(503)->assertHeader('Retry-After');
    }

    private function protectPilotEndpoint(): void
    {
        $settings = DeviceTrustPolicyInput::defaults();
        $settings['enabled'] = $settings['tiers']['L3']['enabled'] = true;
        $settings['entries'][] = ['tier' => 'L3', 'node_id' => 3, 'host' => 'pilot.example.test', 'port' => 443, 'sni' => null];
        DB::table('v2_dt_policy')->insert(['id' => 1, 'revision' => 1, 'settings_json' => json_encode($settings)]);
        config(['device_trust.enabled' => true]);
    }

    private function fetch(string $grant)
    {
        $body = ['grant_id' => $grant];
        $path = 'api/v1/' . AppClientSettings::path() . '/smart-route/provider/fetch';
        $hash = hash('sha256', json_encode($body));
        $time = (string) time();
        $nonce = bin2hex(random_bytes(16));
        $message = implode("\n", ['POST', $path, $hash, $time, $nonce, 'dev_provider_fixture']);
        return $this->postJson('/' . $path, $body, [
            'Authorization' => 'provider-fixture-token', 'X-Device-Id' => 'dev_provider_fixture', 'X-Nonce' => $nonce,
            'X-Timestamp' => $time, 'X-Body-Sha256' => $hash,
            'X-Device-Signature' => base64_encode(sodium_crypto_sign_detached($message, sodium_crypto_sign_secretkey($this->keypair))),
        ]);
    }

    private function raw(array $envelope): string
    {
        $raw = match ($envelope['encoding']) {
            'gzip+base64' => gzdecode(base64_decode($envelope['payload'], true)),
            'base64' => base64_decode($envelope['payload'], true),
            'plain' => $envelope['payload'],
        };
        self::assertSame(hash('sha256', $raw), $envelope['sha256']);
        return $raw;
    }
}
