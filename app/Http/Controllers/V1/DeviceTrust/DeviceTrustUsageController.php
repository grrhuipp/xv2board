<?php

namespace App\Http\Controllers\V1\DeviceTrust;

use App\Http\Controllers\Controller;
use App\Services\DeviceTrust\NodeCredentialService;
use App\Services\DeviceTrust\UsageReport;
use App\Services\DeviceTrust\UsageService;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class DeviceTrustUsageController extends Controller
{
    public function store(Request $request, NodeCredentialService $nodes, UsageService $usage)
    {
        $nodeId = $nodes->authenticate($request);
        try {
            abort_unless($request->isJson(), 415, 'json_required');
            $batch = UsageReport::decode($request->getContent());
            $response = response()->json($usage->accept($nodeId, $batch, $nodes));
        } catch (HttpExceptionInterface $error) {
            $response = response()->json(['error' => $error->getMessage()], $error->getStatusCode());
        }
        return $response->header('Cache-Control', 'no-store');
    }
}
