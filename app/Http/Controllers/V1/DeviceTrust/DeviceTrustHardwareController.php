<?php

namespace App\Http\Controllers\V1\DeviceTrust;

use App\Http\Controllers\Controller;
use App\Services\DeviceTrust\DeviceHardwareIdentityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class DeviceTrustHardwareController extends Controller
{
    public function challenge(Request $request, DeviceHardwareIdentityService $service): JsonResponse
    {
        return $this->handle($request, [$service, 'challenge']);
    }

    public function bind(Request $request, DeviceHardwareIdentityService $service): JsonResponse
    {
        return $this->handle($request, [$service, 'bind']);
    }

    private function handle(Request $request, callable $handler): JsonResponse
    {
        $headers = ['Cache-Control' => 'private, no-store', 'Vary' => 'Authorization'];
        try {
            // Read proof strings before middleware trimming. The account is supplied separately by smart_route_auth.
            $input = json_decode($request->getContent(), true, 8);
            if (!is_array($input)) {
                throw new HttpException(422, 'invalid_hardware_fields');
            }
            $result = $handler((int)$request->input('user.id'), $input);
            return response()->json(['code' => 'ok', 'data' => $result], 200, $headers);
        } catch (HttpException $e) {
            return response()->json(['code' => $e->getMessage()], $e->getStatusCode(), $headers);
        }
    }
}
