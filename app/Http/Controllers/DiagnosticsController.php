<?php

namespace App\Http\Controllers;

use App\Services\FleetDiagnostics;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DiagnosticsController extends Controller
{
    public function index(FleetDiagnostics $diagnostics): View
    {
        $report = $diagnostics->report();
        if (! auth()->user()?->consoleAllows('setting', 'rw')) {
            unset($report['application']['version'], $report['application']['channel'],
                $report['application']['api_version'], $report['server_link']['agent'],
                $report['fleet']['versions'], $report['fleet']['newest_reported_version']);
        }

        return view('diagnostics.index', compact('report'));
    }

    public function export(FleetDiagnostics $diagnostics): StreamedResponse
    {
        return response()->streamDownload(function () use ($diagnostics): void {
            echo json_encode($diagnostics->sanitized(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        }, 'idesk-diagnostics.json', [
            'Cache-Control' => 'no-store, private',
            'Content-Type' => 'application/json',
        ]);
    }
}
