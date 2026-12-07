<?php

declare(strict_types=1);

namespace App\Http\Controllers\V1\DeviceTrust;

use App\Http\Controllers\Controller;
use App\Services\DeviceTrust\DeviceSourceRiskService;
use App\Services\DeviceTrust\NodeCredentialService;
use App\Services\DeviceTrust\SourceActivityReport;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class DeviceSourceActivityController extends Controller
{
    public function store(Request $request, NodeCredentialService $nodes, DeviceSourceRiskService $sources)
    {
        if (!config('device_trust_sources.enabled')) {
            return response()->json(['error' => 'disabled'], 404);
        }
        $nodeId = $nodes->authenticate($request);
        try {
            abort_unless($request->isJson(), 415, 'json_required');
            $rows = SourceActivityReport::decode($request->getContent());
            return response()->json($sources->accept($nodeId, $rows, $nodes));
        } catch (HttpExceptionInterface $error) {
            return response()->json(['error' => $error->getMessage()], $error->getStatusCode());
        }
    }
}
