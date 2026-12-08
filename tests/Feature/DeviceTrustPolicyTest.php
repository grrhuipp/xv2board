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

    public function test_draft_groups_show_nearest_domain_precedence_and_validate_exact_ips_without_saving(): void
    {
        $this->migrate();
        $groups = [
            ['key' => 'video', 'name' => 'Video', 'weight_percent' => 100, 'domains' => ['example.test'], 'ips' => []],
            ['key' => 'gray', 'name' => 'Gray', 'weight_percent' => 0, 'domains' => ['CDN.Example.Test.'], 'ips' => ['::ffff:192.0.2.8']],
            ['key' => 'media', 'name' => 'Media', 'weight_percent' => 75, 'domains' => ['img.cdn.example.test', 'notexample.test'], 'ips' => []],
        ];
        $endpoint = $this->base . '/group-precedence';
        $auth = ['authorization' => 'policy-admin-test'];
        $this->postJson($endpoint, ['groups' => $groups], ['authorization' => 'policy-user-test'])->assertForbidden();
        $rules = $this->postJson($endpoint, ['groups' => $groups], $auth)->assertOk()->json('data.overlaps');
        self::assertSame(['cdn.example.test', 'img.cdn.example.test'], array_column(array_column($rules, 'first'), 'domain'));
        self::assertSame(['example.test', 'cdn.example.test'], array_column(array_column($rules, 'then'), 'domain'));
        self::assertSame(0, $rules[0]['first']['weight_percent']);
        self::assertSame('Media', $rules[1]['first']['group']);
        $this->postJson($endpoint, ['groups' => []], $auth)->assertOk()->assertJsonPath('data.overlaps', []);

        $settings = $this->service->adminSettings()['settings'];
        $settings['groups'] = $groups;
        $normalized = (new \App\Services\DeviceTrust\DeviceTrustPolicyInput())->normalize($settings);
        self::assertSame(['::ffff:192.0.2.8'], $normalized['groups'][0]['ips']);
        $groups[0]['ips'] = ['192.0.2.8'];
        $this->postJson($endpoint, ['groups' => $groups], $auth)->assertStatus(422);
        $settings['groups'] = $groups;
        $this->postSnapshot($settings, 0)->assertStatus(422);
        $groups[0]['ips'] = [];
        $groups[0]['domains'][] = 'cdn.example.test';
        $this->postJson($endpoint, ['groups' => $groups], $auth)->assertStatus(422);
        self::assertSame(0, $this->service->adminSettings()['revision']);
        self::assertSame(0, DB::table('v2_dt_policy_rules')->count());

        $initial = $this->postSnapshot($normalized, 0)->assertOk()->json('data');
        $stored = $this->service->adminSettings()['settings'];
        self::assertSame(['::ffff:192.0.2.8'], $stored['groups'][0]['ips']);
        $this->postSnapshot($stored, $initial['revision'])->assertOk()->assertJsonPath('data.revision', $initial['revision']);
        $stored['tiers']['L2']['days'] = 30;
        $this->postSnapshot($stored, $initial['revision'])->assertOk()
            ->assertJsonPath('data.revision', $initial['revision'] + 1)->assertJsonPath('data.rule_version', $initial['rule_version']);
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

    public static function oldAddressConflicts(): array
    {
        return [['group'], ['entry']];
    }

    /** @dataProvider oldAddressConflicts */
    public function test_only_an_unchanged_old_policy_can_be_disabled_without_revalidating_its_address_conflict(string $conflict): void
    {
        $this->migrate();
        require_once database_path('migrations/2026_12_07_000001_create_device_trust_pilot.php');
        (new \CreateDeviceTrustPilot())->up();
        config(['device_trust.nodes.7.l0_host' => '192.0.2.22']);
        $settings = $this->service->adminSettings()['settings'];
        $settings['enabled'] = $settings['tiers']['L2']['enabled'] = true;
        $settings['groups'] = [
            ['key'=>'one','name'=>'One','domains'=>[],'ips'=>['192.0.2.10'],'weight_percent'=>50],
            ['key'=>'two','name'=>'Two','domains'=>[],'ips'=>['192.0.2.11'],'weight_percent'=>25],
        ];
        $settings['entries'][] = ['tier'=>'L2','node_id'=>7,'host'=>'::ffff:192.0.2.23','port'=>443,'sni'=>null];
        $settings = $this->postSnapshot($settings, 0)->assertOk()->json('data.settings');
        // These literal pairs were distinct to the original PHP validator.
        if ($conflict === 'group') {
            $settings['groups'][1]['ips'] = ['::ffff:192.0.2.10'];
            $rule = DB::table('v2_dt_policy_rules')->where('rule_version', 2);
            $historical = json_decode($rule->value('settings_json'), true, 16, JSON_THROW_ON_ERROR);
            $historical['groups'][1]['ips'] = $settings['groups'][1]['ips'];
            $rule->update(['settings_json' => json_encode($historical, JSON_THROW_ON_ERROR)]);
        } else {
            $settings['entries'][0]['host'] = '::ffff:192.0.2.22';
        }
        DB::table('v2_dt_policy')->where('id', 1)->update(['settings_json' => json_encode($settings, JSON_THROW_ON_ERROR)]);
        $before = $this->service->version(2);
        $wire = $this->service->nodePolicy();
        $disabled = array_replace($settings, ['enabled' => false]);
        // Clients can reorder JSON object properties without changing any value or list position.
        $submission = array_reverse($disabled, true);
        $submission['groups'][0] = array_reverse($submission['groups'][0], true);
        $preview = fn($s, $r) => $this->postJson(dirname($this->base) . '/install/' . str_repeat('f', 64) . '/rating/preview',
            ['revision' => $r, 'settings' => $s], ['authorization' => 'policy-admin-test']);
        Carbon::setTestNow(Carbon::createFromTimestamp(self::AT + 60));
        $preview($submission, 0)->assertStatus(409);
        $preview($submission, 1)->assertOk()->assertJsonPath('data.current.enabled', true)
            ->assertJsonPath('data.preview.enabled', false)->assertJsonPath('data.preview.rule_version', 3);
        $reorderedGroups = array_reverse($disabled['groups']);
        foreach ([['window_days' => 89], ['window_days' => '90'], ['extra' => null], ['groups' => $reorderedGroups]] as $change) {
            $modified = array_replace($disabled, $change);
            $preview($modified, 1)->assertStatus(422);
            $this->postSnapshot($modified, 1)->assertStatus(422);
        }
        self::assertSame($wire, $this->service->nodePolicy());
        self::assertSame($before, $this->service->version(2));
        $this->postSnapshot($submission, 1)->assertOk()->assertJsonPath('data.revision', 2)
            ->assertJsonPath('data.rule_version', 3)->assertJsonPath('data.settings', $disabled);
        self::assertNull($this->service->nodePolicy());
        self::assertNull($this->service->entry(7, 'L2'));
        self::assertSame(array_replace($before, ['effective_until' => self::AT + 60]), $this->service->version(2));
        self::assertFalse($this->service->version(3)['scorable']);
        $this->postSnapshot($submission, 2)->assertOk()->assertJsonPath('data.revision', 2);
        $preview($settings, 2)->assertStatus(422);
        $this->postSnapshot($settings, 2)->assertStatus(422);
        self::assertSame($disabled, $this->service->adminSettings()['settings']);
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
        config(['device_trust.nodes.8.l0_host' => '192.0.2.8']);
        $s['entries'][0]['host'] = '::ffff:192.0.2.8';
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

    public function test_protected_entries_are_separate_from_subscriptions_and_legacy_app_routes(): void
    {
        $this->migrate();
        DB::unprepared('CREATE TABLE v2_server_vmess (id INTEGER PRIMARY KEY, show INTEGER, group_id TEXT, host TEXT, port TEXT);
            CREATE TABLE v2_sr_ingress_map (status INTEGER, server_type TEXT, server_id INTEGER, exposure_tier TEXT,
                ingress_host TEXT, ingress_port INTEGER, pool_id INTEGER);
            CREATE TABLE v2_sr_ingress_pool (id INTEGER PRIMARY KEY, status INTEGER, host TEXT, port INTEGER);');
        DB::table('v2_server_vmess')->insert([
            ['id'=>1, 'show'=>1, 'group_id'=>'[30]', 'host'=>'PUBLIC.example.test.', 'port'=>'1440-1449'],
            ['id'=>2, 'show'=>1, 'group_id'=>'[31]', 'host'=>'second.example.test', 'port'=>'443'],
            ['id'=>3, 'show'=>0, 'group_id'=>'[30]', 'host'=>'hidden.example.test', 'port'=>'1445'],
            ['id'=>4, 'show'=>1, 'group_id'=>'[]', 'host'=>'nogroup.example.test', 'port'=>'1445'],
        ]);
        DB::table('v2_sr_ingress_map')->insert([
            ['status'=>1,'server_type'=>'vmess','server_id'=>1,'exposure_tier'=>'intl_only',
                'ingress_host'=>'legacy-low.example.test','ingress_port'=>null,'pool_id'=>null],
            ['status'=>1,'server_type'=>'vmess','server_id'=>1,'exposure_tier'=>'domestic_sensitive',
                'ingress_host'=>'overridden.example.test','ingress_port'=>411,'pool_id'=>1],
        ]);
        DB::table('v2_sr_ingress_pool')->insert(['id'=>1, 'status'=>1, 'host'=>'[2001:db8::1]', 'port'=>444]);
        config(['smartroute.global_ingress'=>['fallback_enabled'=>true,'intl_only_host'=>'fallback.example.test']]);

        $settings = $this->service->adminSettings()['settings'];
        $settings['enabled'] = true;
        $entry = ['tier'=>'L3', 'node_id'=>7, 'host'=>'', 'port'=>0, 'sni'=>null];
        foreach ([['public.example.test',1440], ['public.example.test',1449], ['legacy-low.example.test',1445],
            ['2001:0db8::1',444], ['fallback.example.test',443]] as [$host, $port]) {
            $settings['entries'] = [array_replace($entry, compact('host', 'port'))];
            $this->postSnapshot($settings, 0)->assertStatus(422);
            self::assertSame(0, $this->service->adminSettings()['revision']);
        }
        $revision = 0;
        foreach ([['public.example.test',1450], ['overridden.example.test',411], ['hidden.example.test',1445],
            ['nogroup.example.test',1445], ['fallback.example.test',1445]] as [$host, $port]) {
            $settings['entries'] = [array_replace($entry, compact('host', 'port'))];
            $this->postSnapshot($settings, $revision++)->assertOk();
        }

        // Operators can still disable the pilot after an independent legacy edit.
        DB::table('v2_server_vmess')->where('id',2)->update(['port'=>'1445']);
        $this->postSnapshot($settings, $revision)->assertStatus(422);
        $settings['enabled'] = false;
        $this->postSnapshot($settings, $revision)->assertOk();
        $settings['enabled'] = true;
        $this->postSnapshot($settings, $revision + 1)->assertStatus(422);
    }

    public function test_rating_detail_is_exact_install_and_admin_only(): void
    {
        $install = str_repeat('f', 64);
        $url = substr($this->base, 0, -strlen('/policy')) . '/install/' . $install . '/rating';
        $this->getJson($url, ['authorization' => 'policy-user-test'])->assertForbidden();
        $this->getJson($url, ['authorization' => 'policy-admin-test'])->assertOk()
            ->assertJsonPath('data.tier', 'L0')->assertJsonPath('data.install_id', $install);
    }

    public function test_draft_preview_checks_permissions_schema_revision_and_save_validation_without_creating_policy_state(): void
    {
        $admin = ['authorization' => 'policy-admin-test'];
        $install = str_repeat('e', 64);
        $base = dirname($this->base) . '/install/';
        $path = $base . $install . '/rating/preview';
        $snapshot = $this->service->adminSettings();
        $input = ['revision' => 0, 'settings' => $snapshot['settings']];
        $this->postJson($path, $input)->assertForbidden();
        $this->postJson($path, $input, ['authorization' => 'policy-user-test'])->assertForbidden();
        $this->postJson($path, $input, $admin)->assertStatus(503);
        $this->migrate();
        $this->postJson($path, ['settings' => $input['settings']], $admin)->assertStatus(422);
        $this->postJson($path, ['revision' => '0', 'settings' => []], $admin)->assertStatus(422);
        $this->postJson($path, ['revision' => 0, 'settings' => []], $admin)->assertStatus(422);
        $this->postJson($path, ['revision' => 1] + $input, $admin)->assertStatus(409);
        $this->postJson($base . 'DVE_' . $install . '/rating/preview', $input, $admin)->assertNotFound();
        // A valid bare fingerprint can be inspected before it has a seat, just like the rating GET.
        $initial = $this->getJson($base . $install . '/rating', $admin)->assertOk()->json('data');
        $this->postJson($path, $input, $admin)->assertOk()->assertJsonPath('data.revision', 0)
            ->assertJsonPath('data.current', $initial)->assertJsonPath('data.preview', $initial);

        require_once database_path('migrations/2026_12_07_000001_create_device_trust_pilot.php');
        (new \CreateDeviceTrustPilot())->up();
        $input['settings']['enabled'] = true;
        $this->postJson($path, $input, $admin)->assertOk()->assertJsonPath('data.current', $initial)
            ->assertJsonPath('data.preview.tier', 'L0')->assertJsonPath('data.preview.revision', 1)
            ->assertJsonPath('data.preview.rule_version', 2);
        $input['settings']['entries'][] = ['tier' => 'L2', 'node_id' => 7, 'host' => 'public.example.test', 'port' => 443, 'sni' => null];
        DB::unprepared('CREATE TABLE v2_server_vmess (id INTEGER PRIMARY KEY, show INTEGER, group_id TEXT, host TEXT, port TEXT)');
        DB::table('v2_server_vmess')->insert(['id' => 1, 'show' => 1, 'group_id' => '[1]', 'host' => 'public.example.test', 'port' => '443']);
        $this->postJson($path, $input, $admin)->assertStatus(422);
        self::assertSame($snapshot, $this->service->adminSettings());
        self::assertSame(0, DB::table('v2_dt_policy')->count());
        self::assertSame(0, DB::table('v2_dt_policy_rules')->count());
        config(['device_trust.enabled' => false]);
        $this->postJson($path, $input, $admin)->assertNotFound();
    }

    public function test_source_policy_requires_opt_in_and_writes_independently_of_classification(): void
    {
        $url = substr($this->base, 0, -strlen('policy')) . 'source-settings';
        $admin = ['authorization' => 'policy-admin-test'];
        $this->getJson($url, $admin)->assertNotFound();
        config(['device_trust_sources.enabled' => true, 'device_trust_sources.min_overlap_seconds' => 17]);
        $this->getJson($url, ['authorization' => 'policy-user-test'])->assertForbidden();
        $snapshot = $this->getJson($url, $admin)->assertOk()->assertJsonPath('data.revision', 0)
            ->assertJsonPath('data.settings.min_overlap_seconds', 17)->json('data');
        $settings = ['min_overlap_seconds' => 12, 'repeat_window_seconds' => 3600, 'hold_seconds' => 600];
        $post = fn (array $input, int $revision = 0) => $this->postJson($url,
            ['revision' => $revision, 'settings' => $input], $admin);
        $post($settings)->assertStatus(503);
        require_once database_path('migrations/2026_12_07_000008_create_device_trust_source_settings.php');
        (new \CreateDeviceTrustSourceSettings())->up();
        foreach ([['min_overlap_seconds' => 1], ['repeat_window_seconds' => 2592001], ['hold_seconds' => '60'],
            ['enabled' => true]] as $bad) {
            $post(array_replace($settings, $bad))->assertStatus(422);
        }
        $this->assertSame($snapshot, $this->getJson($url, $admin)->assertOk()->json('data'));
        $post($settings)->assertOk()->assertJsonPath('data.revision', 1);
        $this->assertSame($settings, app(\App\Services\DeviceTrust\SourceRiskSettings::class)->current());
        $post($snapshot['settings'])->assertStatus(409);
        $post($settings, 1)->assertOk()->assertJsonPath('data.revision', 1);
        $this->assertSame(1, $this->service->current()['rule_version']);
        config(['device_trust_sources.enabled' => false]);
        $post($settings, 1)->assertNotFound();
    }
}
