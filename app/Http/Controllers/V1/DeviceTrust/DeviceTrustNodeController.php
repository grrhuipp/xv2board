<?php

declare(strict_types=1);

namespace App\Http\Controllers\V1\DeviceTrust;

use App\Http\Controllers\Controller;
use App\Services\DeviceTrust\NodeCredentialService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DeviceTrustNodeController extends Controller
{
    public function sync(Request $request, NodeCredentialService $service): JsonResponse
    {
        return response()->json($service->sync($service->authenticate($request),
            $request->header('X-Observation-Policy') === '1'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function ack(Request $request, NodeCredentialService $service): JsonResponse
    {
        $nodeId = $service->authenticate($request);
        return response()->json($service->acknowledge($nodeId, $request->json()->all()))
            ->header('Cache-Control', 'private, no-store');
    }
}
