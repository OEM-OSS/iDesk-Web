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

it('refuses unrelated migration history before issuing an external console id', function () {
    if (DB::connection()->getDriverName() === 'sqlite') {
        $this->artisan('idesk:inspect-console-database')->expectsOutput('sqlite')->assertSuccessful();

        return;
    }

    // RefreshDatabase rolls this change back. Even matching table names
    // cannot make another application's migration history valid.
    DB::table('migrations')->where('migration', '2026_07_21_000001_create_core_domain_tables')->delete();
    $this->artisan('idesk:inspect-console-database')->expectsOutput('foreign')->assertSuccessful();
    $this->artisan('idesk:inspect-console-database --initialize-id')->assertFailed();
    expect(Setting::get(Setting::INSTALLATION_ID))->toBeNull();
});

it('binds an external console only after preflight and keeps its id across restarts', function () {
    if (DB::connection()->getDriverName() === 'sqlite') {
        $this->artisan('idesk:inspect-console-database')->expectsOutput('sqlite')->assertSuccessful();

        return;
    }

    $this->artisan('idesk:inspect-console-database')->expectsOutput('existing')->assertSuccessful();
    expect(Setting::get(Setting::INSTALLATION_ID))->toBeNull();
    expect(Artisan::call('idesk:inspect-console-database --initialize-id'))->toBe(0);
    $id = trim(Artisan::output());
    expect($id)->toMatch('/^[a-f0-9]{64}$/')
        ->and(Setting::get(Setting::INSTALLATION_ID))->toBe($id);
    $this->artisan('idesk:inspect-console-database --initialize-id')->expectsOutput($id)->assertSuccessful();
    expect(Artisan::call('idesk:inspect-console-database --with-target'))->toBe(0)
        ->and(trim(Artisan::output()))->toMatch('/^existing:[a-f0-9]{64}:'.$id.'$/');
});

it('starts with approved access and strict registration before either mode has been saved', function () {
    config(['idesk.embedded_server' => false]);
    expect(Setting::get('server_access_mode'))->toBeNull()
        ->and(Setting::get('register_auth_mode'))->toBeNull();

    $this->artisan('idesk:apply-server-restore --print-startup-modes')
        ->expectsOutput('approved:strict')->assertSuccessful();
});

it('reads the active approval mode at server startup', function () {
    config(['idesk.embedded_server' => false]);
    foreach (['approved', 'open'] as $mode) {
        Setting::put('server_access_mode', $mode);
        $this->artisan('idesk:apply-server-restore --print-policy-mode')->expectsOutput($mode)->assertSuccessful();
    }
});

it('loads registration independently of connection approval before the first policy pull', function () {
    config(['idesk.embedded_server' => false]);
    Setting::put('server_access_mode', 'open');
    foreach (['strict', 'approved', 'open'] as $mode) {
        Setting::put('register_auth_mode', $mode);
        $this->artisan('idesk:apply-server-restore --print-startup-modes')
            ->expectsOutput('open:'.$mode)->assertSuccessful();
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
