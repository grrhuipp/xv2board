<?php

namespace Tests\Unit;

use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;

class SmartRouteProbeReviewMigrationTest extends TestCase
{
    public function testBackfillsAdminDecisionsOnlyForTheCurrentDeviceOwner(): void
    {
        require_once dirname(__DIR__, 2) . '/database/migrations/2026_12_05_000001_add_smartroute_probe_review.php';
        $previous = Facade::getFacadeApplication();
        $app = new Container();
        $db = new Capsule($app);
        $db->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $app->instance('db', $db->getDatabaseManager());
        $app->instance('db.schema', $db->getConnection()->getSchemaBuilder());
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
        try {
            $this->checkDecisions();
        } finally {
            $db->getConnection()->disconnect();
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication($previous);
        }
    }

    private function checkDecisions(): void
    {
        DB::statement('CREATE TABLE v2_sr_device_profiles (id INTEGER PRIMARY KEY, user_id INTEGER,
            device_id TEXT, status INTEGER, trust_level TEXT, created_at INTEGER)');
        DB::statement('CREATE TABLE v2_sr_audit_logs (id INTEGER PRIMARY KEY, operator_type TEXT,
            operator_id INTEGER, target_type TEXT, target_id INTEGER, action TEXT, reason TEXT,
            before_json TEXT, after_json TEXT, created_at INTEGER)');
        $at = time() - 3600;
        foreach (range(1, 106) as $id) {
            DB::table('v2_sr_device_profiles')->insert([
                'id' => $id, 'user_id' => $id, 'device_id' => "dev_{$id}", 'created_at' => $at - 86400 * 60,
                'status' => $id === 4 ? 0 : 1, 'trust_level' => $id === 5 ? 'trusted' : 'blacklisted',
            ]);
        }
        $log = static function ($id, $action, $before, $after, $options = []) use ($at) {
            DB::table('v2_sr_audit_logs')->insert($options + [
                'target_type' => 'device_profile', 'target_id' => $id, 'action' => $action,
                'operator_type' => 'admin', 'operator_id' => 1, 'created_at' => $at,
                'before_json' => json_encode(['trust_level' => $before]),
                'after_json' => json_encode(['trust_level' => $after]),
            ]);
        };
        $ban = 'trust.admin_adjust';
        foreach ([1, 2, 4, 6, 8, 9] as $id) {
            $log($id, 'trust.unblacklist', 'blacklisted', 'untrusted');
        }
        $log(1, 'device.register', null, null, ['operator_type' => 'user', 'operator_id' => 1]);
        $log(2, $ban, 'untrusted', 'blacklisted');
        $log(3, $ban, 'basic', 'blacklisted');
        $log(3, $ban, 'blacklisted', 'trusted');
        $log(5, $ban, 'trusted', 'blacklisted');
        $log(6, 'device.register', null, null, [
            'operator_type' => 'user', 'operator_id' => 6, 'reason' => 'cross_account_rebind',
        ]);
        $log(7, $ban, 'trusted', 'blacklisted', ['created_at' => $at - 31 * 86400]);
        $log(8, 'device.register', null, null, ['operator_type' => 'user', 'operator_id' => 88]);
        $log(9, 'device.reset_account', null, null, ['target_type' => 'user']);
        $log(10, 'trust.unblacklist', 'blacklisted', 'untrusted', ['operator_type' => 'system']);
        foreach (range(11, 106) as $id) {
            $log($id, 'trust.unblacklist', 'blacklisted', 'untrusted');
        }
        for ($i = 0; $i < 51; $i++) {
            $log(1, $ban, 'untrusted', 'basic');
        }

        $migration = new \AddSmartrouteProbeReview();
        $migration->up();
        $profiles = DB::table('v2_sr_device_profiles')->get()->keyBy('id');
        foreach ([1, 2, 3, 106] as $id) {
            $this->assertSame($at, (int)$profiles[$id]->probe_reviewed_at);
            $this->assertSame('blacklisted', $profiles[$id]->trust_level);
        }
        $this->assertSame($at + 30 * 86400, (int)$profiles[2]->manual_ban_until);
        $this->assertNull($profiles[3]->manual_ban_until);
        foreach (range(4, 10) as $id) {
            $this->assertNull($profiles[$id]->probe_reviewed_at);
            $this->assertNull($profiles[$id]->manual_ban_until);
        }

        DB::table('v2_sr_device_profiles')->where('id', 2)
            ->update(['probe_reviewed_at' => $at + 1, 'manual_ban_until' => null]);
        $migration->down();
        $migration->up();
        $preserved = DB::table('v2_sr_device_profiles')->where('id', 2)->first();
        $this->assertSame($at + 1, (int)$preserved->probe_reviewed_at);
        $this->assertNull($preserved->manual_ban_until);
    }
}
