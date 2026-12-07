<?php

namespace Tests\Feature;

use App\Services\DeviceTrust\DeviceTrustPolicyService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DeviceTrustPolicyTest extends TestCase
{
    private const AT = 1800000000;
    private string $base;
    private DeviceTrustPolicyService $service;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'policy_test',
            'database.connections.policy_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'cache.default' => 'array',
            'app.key' => 'base64:' . base64_encode(random_bytes(32)),
            'app.timezone' => 'Asia/Shanghai',
            'device_trust.enabled' => true,
            'device_trust.nodes' => [7 => [
                'token' => 'node-api-secret-never-expose-to-admin-forms',
                'l0_host' => 'l0.example.test', 'l0_port' => 443,
            ]],
        ]);
        $route = collect(app('router')->getRoutes()->getRoutes())->first(function ($route) {
            return str_ends_with($route->uri(), '/device-trust/policy') && in_array('GET', $route->methods());
        });
        $this->base = '/' . $route->uri();
        Cache::forever('policy-admin-test', ['id' => 41, 'is_admin' => 1]);
        Cache::forever('policy-user-test', ['id' => 42, 'is_admin' => 0]);
        Carbon::setTestNow(Carbon::createFromTimestamp(self::AT));
        $this->service = new DeviceTrustPolicyService();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        DB::purge('policy_test');
        parent::tearDown();
    }

    private function migrate(): void
    {
        require_once database_path('migrations/2026_12_07_000003_create_device_trust_policies.php');
        (new \CreateDeviceTrustPolicies())->up();
    }

    private function group(): array
    {
        return [
            'key' => 'video', 'name' => '视频', 'weight_percent' => 75,
            'domains' => ['video.example.', 'IMG.example.test'], 'ips' => ['2001:0db8:0000:0000:0000:0000:0000:0001'],
        ];
    }

    private function postSnapshot(array $settings, int $revision)
    {
        return $this->postJson($this->base, ['revision' => $revision, 'settings' => $settings], ['authorization' => 'policy-admin-test']);
    }

    public function test_policy_requires_an_administrator_and_old_unmigrated_pilot_keeps_l0(): void
    {
        $this->getJson($this->base)->assertForbidden();
        $this->getJson($this->base, ['authorization' => 'policy-user-test'])->assertForbidden();
        $snapshot = $this->getJson($this->base, ['authorization' => 'policy-admin-test'])->assertOk()
            ->assertJsonPath('data.settings.enabled', false)->assertJsonPath('data.settings.window_days', 90)->json('data');
        self::assertSame(['host' => 'l0.example.test', 'port' => 443, 'sni' => null], $this->service->entry(7, 'L0'));
        self::assertNull($this->service->entry(7, 'L3'));
        self::assertNull($this->service->nodePolicy());
        self::assertFalse($this->service->version(1)['scorable']);
        self::assertNull($this->service->version(2));
        $this->postSnapshot($snapshot['settings'], 0)->assertStatus(503);
        config(['device_trust.enabled' => false]);
        $this->getJson($this->base, ['authorization' => 'policy-admin-test'])->assertNotFound();
    }

    public function test_admin_save_versions_classification_but_reapplies_thresholds_and_entries_immediately(): void
    {
        $this->migrate();
        $s = $this->service->adminSettings()['settings'];
        $s['enabled'] = true;
        $s['groups'] = [$this->group()];
        $s['reading_grace_seconds'] = 15;
        $s['tiers']['L2']['enabled'] = true;
        $s['tiers']['L2']['days'] = 15;
        $s['entries'][] = ['tier' => 'L2', 'node_id' => 7, 'host' => 'secret-entry.example.test', 'port' => 8443, 'sni' => null];
        $saved = $this->postSnapshot($s, 0)->assertOk()->assertJsonPath('data.revision', 1)->assertJsonPath('data.rule_version', 2);
        $s = $saved->json('data.settings');
        $wire = $this->service->nodePolicy();
        self::assertSame(2, $wire['rule_version']);
        self::assertSame(self::AT, $wire['effective_from']);
        self::assertSame('Asia/Shanghai', $wire['timezone']);
        self::assertSame(32, strlen(base64_decode($wire['hmac_key'], true)));
        $id = hash_hmac('sha256', 'group:video', base64_decode($wire['hmac_key'], true));
        self::assertSame([['service_id' => $id, 'domains' => ['img.example.test','video.example'], 'ips' => ['2001:db8::1']]], $wire['groups']);
        self::assertSame(75, $this->service->version(2)['weight_percent_by_service'][$id]);
        self::assertStringNotContainsString($wire['hmac_key'], $saved->getContent());
        self::assertStringNotContainsString('node-api-secret', $saved->getContent());
        self::assertStringNotContainsString($wire['hmac_key'], DB::table('v2_dt_policy')->value('encrypted_site_key'));
        self::assertStringNotContainsString('secret-entry', json_encode($wire));
        self::assertSame('secret-entry.example.test', $this->service->entry(7, 'L2')['host']);
        self::assertNull($this->service->entry(7, 'L1'));
        self::assertNull($this->service->entry(8, 'L2'));

        // Concurrent stale and duplicate writes cannot roll back another admin's changes.
        $this->postSnapshot($s, 0)->assertStatus(409);
        $this->postSnapshot($s, 1)->assertOk()->assertJsonPath('data.revision', 1);
        $s['tiers']['L2']['days'] = 30;
        $s['entries'][0]['host'] = 'next-entry.example.test';
        $s['groups'][0]['name'] = '视频服务';
        $this->postSnapshot($s, 1)->assertOk()->assertJsonPath('data.revision', 2)->assertJsonPath('data.rule_version', 2);
        self::assertSame(30, $this->service->current()['tiers']['L2']['days']);
        self::assertSame('next-entry.example.test', $this->service->entry(7, 'L2')['host']);
        self::assertSame($wire, $this->service->nodePolicy());

        Carbon::setTestNow(Carbon::createFromTimestamp(self::AT + 120));
        $s['groups'][0]['weight_percent'] = 0;
        $this->postSnapshot($s, 2)->assertOk()->assertJsonPath('data.rule_version', 3);
        self::assertSame(self::AT + 120, $this->service->version(2)['effective_until']);
        self::assertSame(75, $this->service->version(2)['weight_percent_by_service'][$id]);
        self::assertSame(self::AT + 120, $this->service->version(3)['effective_from']);
        self::assertNull($this->service->version(3)['effective_until']);
        self::assertSame(0, $this->service->version(3)['weight_percent_by_service'][$id]);
        self::assertSame($wire['groups'], $this->service->nodePolicy()['groups']);
        self::assertSame($wire['hmac_key'], $this->service->nodePolicy()['hmac_key']);

        $s['enabled'] = false;
        $this->postSnapshot($s, 3)->assertOk()->assertJsonPath('data.rule_version', 4);
        self::assertNull($this->service->nodePolicy());
        self::assertFalse($this->service->version(4)['scorable']);
        self::assertNull($this->service->entry(7, 'L2'));
        self::assertTrue(Schema::hasTable('v2_dt_node_rule_grants'));
    }

    public function test_partially_installed_migration_keeps_node_policy_off(): void
    {
        $this->migrate();
        $settings = $this->service->adminSettings()['settings'];
        $settings['enabled'] = true;
        Schema::drop('v2_dt_node_rule_grants');
        $this->postSnapshot($settings, 0)->assertStatus(503);
        self::assertNull($this->service->nodePolicy());
        Schema::drop('v2_dt_policy_rules');
        self::assertNull($this->service->nodePolicy());
    }

    public function test_ambiguous_rules_unsafe_inputs_and_empty_upgrade_are_rejected_atomically(): void
    {
        $this->migrate();
        $initial = $this->service->adminSettings();
        $s = $initial['settings'];
        $g = $this->group();
        $another = $g;
        $another['key'] = 'other';
        $this->postSnapshot(array_replace($s, ['groups' => [$g,$another]]), 0)->assertStatus(422);
        $g['domains'] = ['https://video.example/watch'];
        $this->postSnapshot(array_replace($s, ['groups' => [$g]]), 0)->assertStatus(422);
        $this->postSnapshot(array_replace($s, ['reading_grace_seconds' => -1]), 0)->assertStatus(422);
        $this->postSnapshot(array_replace($s, ['window_days' => '30']), 0)->assertStatus(422);
        $this->postSnapshot(array_replace($s, ['entries' => [['tier' => 'L2', 'node_id' => 8, 'host' => 'hi.test', 'port' => 443, 'sni' => null]]]), 0)->assertStatus(422);
        $s['tiers']['L3']['enabled'] = true;
        $s['tiers']['L3']['days'] = 0;
        $this->postSnapshot($s, 0)->assertStatus(422);
        self::assertSame($initial, $this->service->adminSettings());
        self::assertSame(0, DB::table('v2_dt_policy_rules')->count());
    }

    public function test_one_endpoint_can_be_shared_only_within_its_tier_across_nodes_and_default_l0(): void
    {
        $this->migrate();
        config(['device_trust.nodes.8' => ['l0_host' => '2001:db8::1', 'l0_port' => 443]]);
        $s = $this->service->adminSettings()['settings'];
        $s['entries'] = [['tier' => 'L2', 'node_id' => 7, 'host' => 'L0.example.test.', 'port' => 443, 'sni' => null]];
        $this->postSnapshot($s, 0)->assertStatus(422);
        $s['entries'][0]['host'] = '2001:0db8:0000:0000:0000:0000:0000:0001';
        $this->postSnapshot($s, 0)->assertStatus(422);
        $s['entries'][0]['host'] = 'tier.example.test';
        $s['entries'][] = array_replace($s['entries'][0], ['tier' => 'L3', 'node_id' => 8]);
        $this->postSnapshot($s, 0)->assertStatus(422);
        $s['entries'][1]['tier'] = 'L2';
        $this->postSnapshot($s, 0)->assertOk()->assertJsonPath('data.revision', 1);
    }

    public function test_management_page_renders_the_editor_without_secrets_and_checks_site_hosts(): void
    {
        $url = str_replace('/api/v1', '', substr($this->base, 0, -strlen('/device-trust/policy'))) . '/device-trust-policy';
        $this->get($url)->assertOk()->assertSee('添加服务分组')->assertSee('查看安装评级')
            ->assertDontSee('node-api-secret')->assertDontSee('l0.example.test');
        config(['v2board.whitehost' => 'admin.example.test']);
        $this->get($url)->assertForbidden();
        config(['device_trust.enabled' => false]);
        $this->get($url)->assertNotFound();
    }

    public function test_rating_detail_is_exact_install_and_admin_only(): void
    {
        $install = str_repeat('f', 64);
        $url = substr($this->base, 0, -strlen('/policy')) . '/install/' . $install . '/rating';
        $this->getJson($url, ['authorization' => 'policy-user-test'])->assertForbidden();
        $this->getJson($url, ['authorization' => 'policy-admin-test'])->assertOk()
            ->assertJsonPath('data.tier', 'L0')->assertJsonPath('data.install_id', $install);
    }
}
