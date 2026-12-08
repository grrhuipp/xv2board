<?php

declare(strict_types=1);

namespace App\Http\Controllers\V1\DeviceTrust;

use App\Http\Controllers\Controller;
use App\Services\DeviceTrust\InstallRegistrationGuard;
use App\Services\DeviceTrust\RegistrationPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class InstallRegistrationController extends Controller
{
    public function challenge(Request $request, InstallRegistrationGuard $guard): JsonResponse
    {
        try {
            if (RegistrationPolicy::current()['mode'] === 'off') {
                throw new HttpException(404, 'feature_unavailable');
            }
            $input = $request->only(['email', 'public_key']);
            if (Validator::make($input, [
                'email' => 'required|string|max:255|email:strict', 'public_key' => 'required|string|size:44',
            ])->fails()) {
                throw new HttpException(422, 'invalid_registration_proof');
            }
            return response()->json(['code' => 'ok', 'data' => $guard->challenge($input['email'], $input['public_key'])]);
        } catch (HttpException $e) {
            $code = $e->getStatusCode() === 503 ? 'registration_unavailable' : $e->getMessage();
            return response()->json(['code' => $code], $e->getStatusCode(), $e->getHeaders());
        }
    }
}
