<?php

use App\Services\FleetDiagnostics;
use Illuminate\Support\Facades\Cache;

/*
 * The scheduler heartbeat is the only signal the diagnostics page has that
 * cron is actually running, so a missing or malformed one must read as stale
 * rather than as healthy.
 */

it('updates the scheduler heartbeat using either command name', function (string $command) {
    Cache::forget('idesk:diagnostics:scheduler-heartbeat');

    $this->artisan($command)->assertExitCode(0);

    $this->assertNotNull(Cache::get('idesk:diagnostics:scheduler-heartbeat'));
})->with(['idesk:diagnostics-heartbeat', 'cortendesk:diagnostics-heartbeat']);

it('invalid scheduler heartbeat is treated as stale', function () {
    Cache::put('idesk:diagnostics:scheduler-heartbeat', 'not-a-date');

    $report = app(FleetDiagnostics::class)->report();

    $this->assertFalse($report['scheduler']['ok']);
    $this->assertNull($report['scheduler']['last_seen_at']);
});
