<?php

use App\Models\Setting;
use Illuminate\Support\Facades\DB;

it('identifies the existing console through the configured database connection', function () {
    $result = DB::connection()->getDriverName() === 'sqlite' ? 'sqlite' : 'existing';
    $this->artisan('idesk:inspect-console-database')->expectsOutput($result)->assertSuccessful();
});

it('reads the active approval mode at server startup', function () {
    config(['idesk.embedded_server' => false]);
    foreach (['approved', 'open'] as $mode) {
        Setting::put('server_access_mode', $mode);
        $this->artisan('idesk:apply-server-restore --print-policy-mode')->expectsOutput($mode)->assertSuccessful();
    }
});
