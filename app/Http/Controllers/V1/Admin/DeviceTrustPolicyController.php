<?php

declare(strict_types=1);

namespace App\Http\Controllers\V1\Admin;

use App\Http\Controllers\Controller;
use App\Services\DeviceTrust\DeviceTrustPolicyService;
use App\Services\DeviceTrust\InstallRatingService;
use App\Services\DeviceTrust\InstallRestrictionService;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class DeviceTrustPolicyController extends Controller
{
    public function page(Request $request)
    {
        $host = $request->header('x-forwarded-host', $request->server('HTTP_HOST'));
        if ($hosts = config('v2board.whitehost')) {
            abort_unless(in_array(strtolower($host), array_map('strtolower', explode(',', $hosts)), true), 403);
        }
        return view('admin.device-trust-policy', [
            'secure_path' => config('v2board.secure_path', config('v2board.frontend_admin_path', hash('crc32b', config('app.key')))),
        ]);
    }

    public function fetch(DeviceTrustPolicyService $service)
    {
        return ApiResponse::adminData($service->adminSettings());
    }

    public function save(Request $request, DeviceTrustPolicyService $service)
    {
        $revision = $request->input('revision');
        $settings = $request->input('settings');
        if (!is_int($revision) || $revision < 0 || !is_array($settings)) {
            return ApiResponse::adminError('请提交读取到的版本号及完整设置', 422);
        }
        try {
            return ApiResponse::adminData($service->save($settings, $revision));
        } catch (HttpException $e) {
            return ApiResponse::adminError($e->getMessage(), $e->getStatusCode());
        }
    }

    public function rating(string $install, InstallRatingService $ratings)
    {
        return ApiResponse::adminData($ratings->evaluate($install));
    }

    public function restriction(Request $request, InstallRestrictionService $service)
    {
        try {
            return ApiResponse::adminData($service->record(
                $request->only(['install_id', 'revision', 'restricted', 'reason', 'until']),
                (int)$request->input('user.id')
            ));
        } catch (HttpException $e) {
            return ApiResponse::adminError($e->getMessage(), $e->getStatusCode());
        }
    }
}
