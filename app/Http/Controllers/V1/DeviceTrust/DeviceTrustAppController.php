<?php

declare(strict_types=1);

namespace App\Http\Controllers\V1\DeviceTrust;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\DeviceTrust\AccountAdmission;
use App\Services\DeviceTrust\InstallCredentialService;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class DeviceTrustAppController extends Controller
{
    public function admission(Request $request): JsonResponse
    {
        $userId = (int)$request->input('user.id', 0);
        if ($userId <= 0) {
            return response()->json(['code' => 'admission_unavailable'], 503);
        }

        try {
            $uuid = User::whereKey($userId)->useWritePdo()->value('uuid');
            if (!is_string($uuid) || $uuid === '') {
                return response()->json(['code' => 'admission_unavailable'], 503);
            }
            $state = AccountAdmission::state($userId);
        } catch (QueryException $e) {
            report($e);
            return response()->json(['code' => 'admission_unavailable'], 503);
        }
        return response()->json(['code' => 'ok', 'data' => [
            'account_id' => (string)$userId,
            'account_uuid_sha256' => hash('sha256', strtolower($uuid)),
            'state' => $state,
        ]]);
    }

    public function challenge(Request $request, InstallCredentialService $service): JsonResponse
    {
        return $this->respond($request, function (int $userId) use ($request, $service) {
            return ['code' => 'ok', 'data' => $service->challenge($userId, $request->input('public_key'),
                $request->input('legacy_device_id'))];
        });
    }

    public function config(Request $request, InstallCredentialService $service): JsonResponse
    {
        return $this->respond($request, function (int $userId) use ($request, $service) {
            return $service->config($userId, $request->input('public_key'),
                $request->input('challenge_id'), $request->input('signature'),
                $request->input('legacy_device_id'), $request->input('legacy_signature'),
                $request->header('X-Device-Trust-Tiers') === '1');
        });
    }

    private function respond(Request $request, callable $action): JsonResponse
    {
        $headers = ['Cache-Control' => 'private, no-store', 'Vary' => 'Authorization'];
        // smart_route_auth supplies user.id from the authenticated account.
        $userId = (int)$request->input('user.id', 0);
        if (!config('device_trust.enabled', false) || $userId <= 0 || !AccountAdmission::isAllowlisted($userId)) {
            return response()->json(['code' => 'feature_unavailable'], 404, $headers);
        }

        try {
            $result = $action($userId);
            if ($result['code'] === 'node_pending') {
                $headers['Retry-After'] = (string)$result['data']['retry_after_seconds'];
                return response()->json($result, 202, $headers);
            }
            return response()->json($result, 200, $headers);
        } catch (HttpException $e) {
            return response()->json(['code' => $e->getMessage()], $e->getStatusCode(), $headers);
        }
    }
}
