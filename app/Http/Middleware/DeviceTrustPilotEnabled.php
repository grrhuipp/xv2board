<?php

namespace App\Http\Middleware;

use Closure;

final class DeviceTrustPilotEnabled
{
    public function handle($request, Closure $next)
    {
        $response = config('device_trust.enabled') === true
            ? $next($request)
            : response()->json(['code' => 'not_found'], 404);
        $response->headers->set('Cache-Control', 'private, no-store');
        if (!in_array('authorization', array_map('strtolower', $response->getVary()), true)) {
            $response->setVary('Authorization', false);
        }
        return $response;
    }
}
