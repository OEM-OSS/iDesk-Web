<?php

use App\Models\Setting;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

it('identifies the existing console through the configured database connection', function () {
    $result = DB::connection()->getDriverName() === 'sqlite' ? 'sqlite' : 'existing';
    $this->artisan('idesk:inspect-console-database')->expectsOutput($result)->assertSuccessful();

    expect(Artisan::call('idesk:inspect-console-database --with-target'))->toBe(0)
        ->and(trim(Artisan::output()))->toMatch($result === 'sqlite' ? '/^sqlite$/' : '/^existing:[a-f0-9]{64}$/');
});

it('reads the active approval mode at server startup', function () {
    config(['idesk.embedded_server' => false]);
    foreach (['approved', 'open'] as $mode) {
        Setting::put('server_access_mode', $mode);
        $this->artisan('idesk:apply-server-restore --print-policy-mode')->expectsOutput($mode)->assertSuccessful();
    }
});

it('limits external console detection to the configured database', function () {
    $db = DB::connection();
    if (! in_array($db->getDriverName(), ['mysql', 'mariadb'], true)) {
        $this->artisan('idesk:inspect-console-database')->expectsOutput('sqlite')->assertSuccessful();

        return;
    }

    $db->enableQueryLog();
    try {
        $this->artisan('idesk:inspect-console-database')->expectsOutput('existing')->assertSuccessful();
        $query = collect($db->getQueryLog())->last(fn ($row) => str_contains($row['query'], 'information_schema.tables'));
        expect($query['query'])->toContain('table_schema = '.$db->getPdo()->quote($db->getDatabaseName()));
    } finally {
        $db->disableQueryLog();
    }
});
