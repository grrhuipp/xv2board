<?php

namespace App\Http\Middleware;

use Closure;

final class DeviceTrustPilotEnabled
{
    public function handle($request, Closure $next)
    {
        if (config('device_trust.enabled') !== true) {
            return response()->json(['code' => 'not_found'], 404)
                ->header('Cache-Control', 'private, no-store');
        }
        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }
}
