<?php

declare(strict_types=1);

namespace App\Services\DeviceTrust;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class InstallRestrictionService
{
    private const EVENTS = 'v2_dt_restriction_events';

    /** The last operator action is authoritative even after its expiry or release. */
    public function latest(string $installId): ?array
    {
        if (!Schema::hasTable(self::EVENTS)) {
            return null;
        }
        $row = DB::table(self::EVENTS)->where('install_id', $installId)->orderByDesc('revision')->first();
        if (!$row) {
            return null;
        }
        return ['install_id' => $installId, 'revision' => (int)$row->revision,
            'restricted' => (bool)$row->restricted, 'until' => $row->expires_at === null ? null : (int)$row->expires_at,
            'reason' => $row->reason, 'updated_at' => (int)$row->created_at, 'admin_id' => (int)$row->admin_id];
    }

    public function record(array $input, int $adminId): array
    {
        $install = $input['install_id'] ?? null;
        $restricted = $input['restricted'] ?? null;
        $expected = $input['revision'] ?? null;
        $reason = is_string($input['reason'] ?? null) ? trim($input['reason']) : '';
        $until = $input['until'] ?? null;
        $now = now()->timestamp;
        if (!is_string($install) || !preg_match('/^[a-f0-9]{64}$/D', $install) || !is_bool($restricted)
            || !is_int($expected) || $expected < 0 || $expected >= 4294967295 || $reason === '' || mb_strlen($reason) > 300
            || ($until !== null && (!$restricted || !is_int($until) || $until <= $now || $until > 253402300799))) {
            throw new HttpException(422, '请提供有效的安装指纹、限制状态、版本、原因及到期时间');
        }
        if (!Schema::hasTable(self::EVENTS) || !Schema::hasTable('v2_dt_credentials')) {
            throw new HttpException(503, '请先安装试点人工限级数据库迁移');
        }
        return DB::transaction(function () use ($install, $restricted, $expected, $reason, $until, $now, $adminId) {
            if (!DB::table('v2_dt_credentials')->where('install_id', $install)->exists()) {
                throw new HttpException(404, '找不到已验证的试点安装');
            }
            $revision = (int)DB::table(self::EVENTS)->where('install_id', $install)->max('revision');
            $data = ['install_id' => $install, 'revision' => $revision + 1, 'restricted' => $restricted,
                'expires_at' => $until, 'reason' => $reason, 'admin_id' => $adminId, 'created_at' => $now];
            if ($revision !== $expected || !DB::table(self::EVENTS)->insertOrIgnore($data)) {
                throw new HttpException(409, '该安装的人工限制已更新，请刷新后重试');
            }
            return ['install_id' => $install, 'revision' => $revision + 1, 'restricted' => $restricted,
                'until' => $until, 'reason' => $reason, 'updated_at' => $now, 'admin_id' => $adminId];
        }, 3);
    }
}
