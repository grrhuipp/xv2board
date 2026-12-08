<?php

namespace Tests\Feature;

use App\Services\DeviceTrust\DeviceTrustPolicyService;
use App\Services\DeviceTrust\LegacyIngressExposure;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class DeviceTrustPublicSubscriptionTest extends TestCase
{
    private const SUB = '/api/v1/client/subscribe?token=test-public-sub-token';
    private const PRIVATE_HOST = 'pilot-only.example.test';
    private const PUBLIC_HOST = 'ordinary.example.test';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'public_sub_test',
            'database.connections.public_sub_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'cache.default' => 'array',
            'app.key' => 'base64:' . base64_encode(random_bytes(32)),
            'app.debug' => false,
            'device_trust.enabled' => true,
            'device_trust.test_user_ids' => [], // Ordinary subscribers are outside the pilot.
            'device_trust.nodes' => [11 => [], 12 => [], 13 => []],
            'ip2region.database_path' => storage_path('app/ip2region'),
            'v2board.show_subscribe_method' => 0,
            'v2board.show_info_to_server_enable' => 1,
            'v2board.user_rule' => '',
            'v2board.as_rule_asns' => '',
        ]);
        DB::unprepared('
            CREATE TABLE v2_user (id INTEGER PRIMARY KEY, email TEXT, uuid TEXT, token TEXT, plan_id INTEGER,
                group_id INTEGER, transfer_enable INTEGER, expired_at INTEGER, u INTEGER, d INTEGER, banned INTEGER);
            CREATE TABLE v2_server_v2node (id INTEGER PRIMARY KEY, sort INTEGER, show INTEGER, group_id TEXT,
                name TEXT, host TEXT, port TEXT, parent_id INTEGER, protocol TEXT, network TEXT, tls INTEGER,
                flow TEXT, network_settings TEXT, created_at INTEGER, updated_at INTEGER);
            CREATE TABLE v2_subscribe_log (user_id INTEGER, email TEXT, ip TEXT, "as" TEXT, isp TEXT,
                country TEXT, city TEXT, user_agent TEXT, created_at TEXT);
            CREATE TABLE v2_subscription_analysis_settings (id INTEGER, marked_host_rule TEXT);
            CREATE TABLE v2_subscription_analysis_marks (user_id INTEGER);
        ');
        foreach (['shadowsocks', 'vmess', 'trojan', 'tuic', 'hysteria', 'vless', 'anytls'] as $type) {
            DB::statement("CREATE TABLE v2_server_{$type} (id INTEGER PRIMARY KEY, sort INTEGER, show INTEGER)");
        }
        DB::table('v2_user')->insert(['id' => 7, 'group_id' => 2, 'email' => 'ordinary@example.test',
            'uuid' => '5e5c0da3-a63d-473a-8241-a6cd6e2da33d', 'token' => 'test-public-sub-token',
            'transfer_enable' => 1000, 'u' => 0, 'd' => 0, 'banned' => 0]);
        require_once database_path('migrations/2026_12_07_000003_create_device_trust_policies.php');
        (new \CreateDeviceTrustPolicies())->up();
    }

    public function testPublicSubFiltersTheFinalAsMarkedAndAccountRuleDestinations(): void
    {
        foreach (['AS rule', 'Marked', 'Account', 'Override', 'Adjacent port'] as $i => $name) {
            $this->addServer($i + 1, $name, $i === 4 ? 444 : 443);
        }
        $this->savePolicy();

        // A bundled local XDB assigns this fixture request's address to AS45102.
        $this->withServerVariables(['REMOTE_ADDR' => '223.5.5.5']);
        config(['v2board.as_rule_mode' => 'blacklist', 'v2board.as_rule_asns' => 'AS45102',
            'v2board.as_rule_node_keyword' => 'AS rule', 'v2board.as_rule_host' => self::PRIVATE_HOST,
            'v2board.user_rule' => '7,Account,' . self::PRIVATE_HOST . ';7,Override,' . self::PUBLIC_HOST]);
        DB::table('v2_subscription_analysis_marks')->insert(['user_id' => 7]);
        DB::table('v2_subscription_analysis_settings')->insert(['id' => 1, 'marked_host_rule' => json_encode([
            'enabled' => true, 'rules' => 'Marked,' . self::PRIVATE_HOST . ';Override,' . self::PRIVATE_HOST .
                ';Adjacent port,' . self::PRIVATE_HOST,
        ])]);

        config(['device_trust.enabled' => false]);
        $private = self::PRIVATE_HOST . ':443';
        $expected = [self::PUBLIC_HOST . ':443', self::PRIVATE_HOST . ':444'];
        self::assertSame(array_merge([$private, $private, $private], $expected), $this->destinations());
        config(['device_trust.enabled' => true]);
        self::assertSame($expected, $this->destinations());

        // The information rows copy the first remaining safe destination only.
        self::assertSame(array_merge([$expected[0], $expected[0]], $expected), $this->destinations('&flag=general'));
        DB::table('v2_server_v2node')->whereIn('id', [4, 5])->update(['show' => 0]);
        self::assertSame([], $this->destinations('&flag=general'));
    }

    public function testInactivePoolsRetainOriginalResponseAndPolicyReadFailureReturnsNoRoutes(): void
    {
        $this->addServer(1, 'Change after save', 443);
        $this->savePolicy(false);
        config(['v2board.user_rule' => '7,*,' . self::PRIVATE_HOST]);
        $unchanged = $this->get(self::SUB)->assertOk()->getContent();
        self::assertSame([self::PRIVATE_HOST . ':443'], $this->destinations());
        $this->savePolicy(true, false);
        self::assertSame($unchanged, $this->get(self::SUB)->assertOk()->getContent());
        $this->savePolicy();
        self::assertSame([], $this->destinations());
        DB::table('v2_dt_policy')->where('id', 1)->update(['settings_json' => '{']);
        $this->getJson(self::SUB)->assertStatus(503)->assertExactJson(['message' => 'subscription_routes_unavailable']);
        config(['device_trust.enabled' => false]);
        self::assertSame($unchanged, $this->get(self::SUB)->assertOk()->getContent());
    }

    public function testRangesAndCanonicalHostFormsUseTheSameProtectedEndpoint(): void
    {
        $this->savePolicy();
        $servers = [
            ['host' => ' PILOT-ONLY.EXAMPLE.TEST. ', 'port' => '80, 441-443'],
            ['host' => '[2001:0db8:0:0:0:0:0:1]', 'port' => '443-445'],
            ['host' => 'bücher.example.test.', 'port' => 443],
            ['host' => self::PRIVATE_HOST, 'port' => '443-bad'],
            ['host' => self::PRIVATE_HOST, 'port' => '445-443'],
            ['host' => self::PRIVATE_HOST, 'port' => '1-442,444-65535'],
            ['host' => self::PUBLIC_HOST, 'port' => 443],
        ];
        self::assertSame(array_slice($servers, -2), LegacyIngressExposure::active()->filter($servers));

        $policies = app(DeviceTrustPolicyService::class);
        $snapshot = $policies->adminSettings();
        $settings = $snapshot['settings'];
        $settings['entries'][0]['host'] = '::ffff:192.0.2.11';
        $policies->save($settings, $snapshot['revision']);
        $distinctPort = ['host' => '192.0.2.11', 'port' => 444];
        self::assertSame([$distinctPort], LegacyIngressExposure::active()->filter([
            ['host' => '192.0.2.11', 'port' => 443], $distinctPort,
        ]));
    }

    private function savePolicy(bool $policyEnabled = true, bool $tierEnabled = true): void
    {
        $policies = app(DeviceTrustPolicyService::class);
        $snapshot = $policies->adminSettings();
        $settings = $snapshot['settings'];
        $settings['enabled'] = $policyEnabled;
        $settings['tiers']['L3']['enabled'] = $tierEnabled;
        $settings['entries'] = [];
        foreach ([11 => self::PRIVATE_HOST, 12 => '2001:db8::1', 13 => 'xn--bcher-kva.example.test'] as $node => $host) {
            $settings['entries'][] = ['node_id' => $node, 'tier' => 'L3', 'host' => $host, 'port' => 443, 'sni' => null];
        }
        $policies->save($settings, $snapshot['revision']);
    }

    private function addServer(int $id, string $name, int $port): void
    {
        DB::table('v2_server_v2node')->insert(['id' => $id, 'sort' => $id, 'show' => 1, 'group_id' => '[2]',
            'name' => $name, 'host' => self::PUBLIC_HOST, 'port' => $port, 'protocol' => 'vless',
            'network' => 'tcp', 'tls' => 0, 'created_at' => 1, 'updated_at' => 1]);
    }

    private function destinations(string $query = ''): array
    {
        $uris = trim(base64_decode($this->get(self::SUB . $query)->assertOk()->getContent(), true));
        return $uris === '' ? [] : array_map(static fn ($uri) =>
            parse_url($uri, PHP_URL_HOST) . ':' . parse_url($uri, PHP_URL_PORT), preg_split('/\R/', $uris));
    }
}
