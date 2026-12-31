<?php

namespace App\Http\Controllers;

use App\Http\Middleware\ThrottleHealthProbe;
use App\Services\FleetDiagnostics;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class HealthController extends Controller
{
    public function live(): JsonResponse
    {
        return response()->json(['live' => true]);
    }

    public function ready(Request $request, FleetDiagnostics $diagnostics): JsonResponse
    {
        $readiness = $diagnostics->readiness();
        if ($request->attributes->get(ThrottleHealthProbe::DIRECT_LOOPBACK) !== true) {
            $readiness = [
                'ready' => (bool) $readiness['ready'],
                'database' => (bool) $readiness['database'],
                'id_server' => (bool) $readiness['id_server'],
                'relay_server' => (bool) $readiness['relay_server'],
            ];
        }

        return response()->json($readiness, $readiness['ready'] ? 200 : 503, ['Cache-Control' => 'no-store']);
    }
}
