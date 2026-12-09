<?php

declare(strict_types=1);

namespace App\Http\Controllers\V1\Admin;

use App\Http\Controllers\Controller;
use App\Services\DeviceTrust\DeviceHardwareIdentityService;
use App\Services\DeviceTrust\DeviceSourceRiskService;
use App\Services\DeviceTrust\DeviceTrustPolicyInput;
use App\Services\DeviceTrust\DeviceTrustPolicyService;
use App\Services\DeviceTrust\InstallRatingService;
use App\Services\DeviceTrust\InstallRestrictionService;
use App\Services\DeviceTrust\RegistrationPolicy;
use App\Services\DeviceTrust\SourceRiskSettings;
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
            'source_enabled' => config('device_trust_sources.enabled') === true,
        ]);
    }

    public function fetch(DeviceTrustPolicyService $service)
    {
        return ApiResponse::adminData($service->adminSettings());
    }

    public function groupPrecedence(Request $request, DeviceTrustPolicyInput $policy)
    {
        try {
            return ApiResponse::adminData(['overlaps' => $policy->groupPrecedence($request->input('groups'))]);
        } catch (HttpException $e) {
            return ApiResponse::adminError($e->getMessage(), $e->getStatusCode());
        }
    }

    public function save(Request $request, DeviceTrustPolicyService $service)
    {
        try {
            [$settings, $revision] = $this->policyInput($request);
            return ApiResponse::adminData($service->save($settings, $revision));
        } catch (HttpException $e) {
            return ApiResponse::adminError($e->getMessage(), $e->getStatusCode());
        }
    }

    private function policyInput(Request $request): array
    {
        $revision = $request->input('revision');
        $settings = $request->input('settings');
        if (!is_int($revision) || $revision < 0 || !is_array($settings)) {
            throw new HttpException(422, '请提交读取到的版本号及完整设置');
        }
        return [$settings, $revision];
    }

    public function sourceSettings(SourceRiskSettings $settings)
    {
        abort_unless(config('device_trust_sources.enabled') === true, 404);
        return ApiResponse::adminData($settings->snapshot());
    }

    public function registrationSettings()
    {
        return ApiResponse::adminData(RegistrationPolicy::snapshot());
    }

    public function saveRegistrationSettings(Request $request)
    {
        $revision = $request->input('revision');
        $settings = $request->input('settings');
        if (!is_int($revision) || $revision < 0 || !is_array($settings)) {
            return ApiResponse::adminError('请提交读取到的修订号和完整的安装注册设置', 422);
        }
        try {
            return ApiResponse::adminData(RegistrationPolicy::save($settings, $revision));
        } catch (HttpException $e) {
            return ApiResponse::adminError($e->getMessage(), $e->getStatusCode());
        } catch (\PDOException $e) {
            report($e);
            return ApiResponse::adminError('暂时无法保存安装注册设置', 503);
        }
    }

    public function saveSourceSettings(Request $request, SourceRiskSettings $settings)
    {
        abort_unless(config('device_trust_sources.enabled') === true, 404);
        $revision = $request->input('revision');
        $input = $request->input('settings');
        if (!is_int($revision) || $revision < 0 || !is_array($input)) {
            return ApiResponse::adminError('请提交读取到的修订号和凭证共享设置', 422);
        }
        try {
            return ApiResponse::adminData($settings->save($input, $revision));
        } catch (HttpException $e) {
            return ApiResponse::adminError($e->getMessage(), $e->getStatusCode());
        }
    }

    public function rating(string $install, InstallRatingService $ratings, DeviceSourceRiskService $sources)
    {
        try {
            $identity = $this->ratingIdentity($install, $sources);
            return ApiResponse::adminData($ratings->evaluate($identity['install_id']) + $identity);
        } catch (HttpException $e) {
            return ApiResponse::adminError($e->getMessage(), $e->getStatusCode());
        }
    }

    public function preview(Request $request, string $install, InstallRatingService $ratings, DeviceSourceRiskService $sources)
    {
        try {
            [$settings, $revision] = $this->policyInput($request);
            $identity = $this->ratingIdentity($install, $sources);
            $result = $ratings->preview($identity['install_id'], $settings, $revision);
            $result['current'] += $identity;
            $result['preview'] += $identity;
            return ApiResponse::adminData($result);
        } catch (HttpException $e) {
            return ApiResponse::adminError($e->getMessage(), $e->getStatusCode());
        }
    }

    private function ratingIdentity(string $install, DeviceSourceRiskService $sources): array
    {
        $device = $this->resolveDevice($install);
        $owner = $device['owner_install_id'] ?? $install;
        return ['install_id' => $owner,
            'lookup_id' => $install, 'device_id' => $device['device_id'] ?? null,
            'hardware_conflict' => $device['hardware_conflict'] ?? false,
            'hardware_conflict_detail' => $device['hardware_conflict_detail'] ?? null,
            'hardware_takeovers' => $device['hardware_takeovers'] ?? 0,
            'source_incidents' => $sources->recentIncidents($owner),
        ];
    }

    public function restriction(Request $request, InstallRestrictionService $service)
    {
        try {
            $input = $request->only(['install_id', 'revision', 'restricted', 'reason', 'until']);
            if (is_string($input['install_id'] ?? null)) {
                $device = $this->resolveDevice($input['install_id']);
                $input['install_id'] = $device['owner_install_id'] ?? $input['install_id'];
            }
            return ApiResponse::adminData($service->record($input, (int)$request->input('user.id')));
        } catch (HttpException $e) {
            return ApiResponse::adminError($e->getMessage(), $e->getStatusCode());
        }
    }

    private function resolveDevice(string $lookup): ?array
    {
        if (!str_starts_with($lookup, 'DVE_')) {
            return DeviceHardwareIdentityService::identityForInstall($lookup);
        }
        $device = DeviceHardwareIdentityService::identityForDevice($lookup);
        if (!$device) {
            throw new HttpException(404, '找不到已登记的设备码');
        }
        return $device;
    }
}
