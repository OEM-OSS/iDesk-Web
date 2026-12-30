<?php

use App\Console\Commands\PruneLogs;
use App\Livewire\SettingsPage;
use App\Models\AlarmLog;
use App\Models\AuditConnection;
use App\Models\ConsoleAudit;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

function makeOldAndNewLogs(): void
{
    AuditConnection::create(['rustdesk_id' => '111', 'action' => 'new', 'conn_id' => 1]);
    AlarmLog::create(['rustdesk_id' => '111', 'uuid' => 'u', 'typ' => 0, 'info' => '{}']);
    DB::table('audit_connections')->update(['created_at' => now()->subDays(400), 'closed_at' => now()->subDays(399)]);
    DB::table('alarm_logs')->update(['created_at' => now()->subDays(400)]);

    AuditConnection::create(['rustdesk_id' => '222', 'action' => 'new', 'conn_id' => 2]);
    AlarmLog::create(['rustdesk_id' => '222', 'uuid' => 'u', 'typ' => 0, 'info' => '{}']);
}

it('prunes rows older than the retention window', function () {
    makeOldAndNewLogs();
    Setting::put('log_retention_days', '365');

    Artisan::call('idesk:prune-logs');

    expect(DB::table('audit_connections')->count())->toBe(1)
        ->and(DB::table('alarm_logs')->count())->toBe(1)
        ->and(AuditConnection::first()->rustdesk_id)->toBe('222');
});

it('does nothing when retention is disabled', function () {
    makeOldAndNewLogs();
    Setting::put('log_retention_days', '0');

    Artisan::call('idesk:prune-logs');

    expect(DB::table('audit_connections')->count())->toBe(2)
        ->and(Artisan::output())->toContain('disabled');
});

it('honors the --days override', function () {
    makeOldAndNewLogs();
    Setting::put('log_retention_days', '0'); // disabled in settings…

    Artisan::call('idesk:prune-logs', ['--days' => 30]); // …but overridden

    expect(DB::table('audit_connections')->count())->toBe(1);
});

it('leaves ongoing audit and relay rows available until they close', function () {
    $session = AuditConnection::create(['rustdesk_id' => '123', 'action' => 'new', 'conn_id' => 1, 'from_peer' => '456']);
    $session->forceFill(['created_at' => now()->subHours(25)])->save();
    DB::table('relay_sessions')->insert(['uuid' => 'relay', 'rustdesk_id' => '123', 'created_at' => now()->subHours(25)]);
    Artisan::call('idesk:prune-logs', ['--days' => 1]);
    expect(AuditConnection::count())->toBe(1)->and(DB::table('relay_sessions')->count())->toBe(1);
    $session->update(['closed_at' => now()]);
    DB::table('relay_sessions')->update(['ended_at' => now()]);
    Artisan::call('idesk:prune-logs', ['--days' => 1]);
    expect(AuditConnection::count())->toBe(0)->and(DB::table('relay_sessions')->count())->toBe(0);
});

it('previews a fixed cutoff without changing the schedule and requires a fresh confirmation', function () {
    $this->travelTo(now()->startOfSecond());
    Setting::put('log_retention_days', '365');
    makeOldAndNewLogs();
    DB::table('alarm_logs')->where('rustdesk_id', '222')->update(['created_at' => now()->subDay()]);
    $page = Livewire::actingAs(User::factory()->create(['is_admin' => true]))->test(SettingsPage::class)->set('tab', 'maintenance');
    $page->call('confirmPrune')->assertHasErrors('logRetentionDays')
        ->call('pruneNow')->set('logRetentionDays', 1)->call('confirmPrune')->assertHasErrors('logRetentionDays')
        ->call('pruneNow')->set('logRetentionDays', 365)->call('confirmPrune')->assertHasErrors('logRetentionDays')
        ->call('pruneNow')->call('cancelPrune')->call('confirmPrune')->assertHasErrors('logRetentionDays');
    expect(AlarmLog::count())->toBe(2);
    $page->set('logRetentionDays', 1)->call('pruneNow')->assertSet('prunePreview.days', 1);
    $this->travel(2)->minutes();
    $page->call('confirmPrune')->assertHasNoErrors()->assertSet('prunePreview', null);
    expect(AlarmLog::count())->toBe(1)->and(Setting::get('log_retention_days'))->toBe('365');
});

it('refuses invalid cleanup windows and concurrent policy changes', function () {
    Setting::put('log_retention_days', '365');
    makeOldAndNewLogs();
    $page = Livewire::actingAs(User::factory()->create(['is_admin' => true]))->test(SettingsPage::class);
    foreach ([0, -1, '1.5', 3651, true, false] as $value) {
        $page->set('logRetentionDays', $value)->call('pruneNow')->assertHasErrors('logRetentionDays')->assertSet('prunePreview', null);
    }
    $page->set('logRetentionDays', true)->call('save')->assertHasErrors('logRetentionDays');
    expect(Setting::get('log_retention_days'))->toBe('365');
    $page->set('logRetentionDays', 1)->call('pruneNow');
    Setting::put('log_retention_days', '0');
    $page->call('confirmPrune')->assertHasErrors('logRetentionDays');
    expect(AlarmLog::count())->toBe(2)->and(Setting::get('log_retention_days'))->toBe('0');
});

it('registers the daily schedule', function () {
    $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events());
    $match = $events->first(fn ($e) => str_contains($e->command ?? '', 'idesk:prune-logs'));
    expect($match)->not->toBeNull();
});

it('clears all seven log histories independently of retention and keeps ongoing sessions and the new audit', function (string $days) {
    Setting::put('log_retention_days', $days);
    makeOldAndNewLogs();
    DB::table('relay_sessions')->insert([
        ['uuid' => 'closed', 'rustdesk_id' => '111', 'ended_at' => now()],
        ['uuid' => 'open', 'rustdesk_id' => '222', 'ended_at' => null],
    ]);
    DB::table('audit_file_transfers')->insert(['rustdesk_id' => '222']);
    DB::table('login_logs')->insert(['username' => 'operator']);
    DB::table('notification_deliveries')->insert(['event' => 'alarm', 'status' => 'sent', 'title' => 'Alert']);
    ConsoleAudit::system('logs.prune', 'Previous cleanup');

    $admin = User::factory()->admin()->create();
    $page = Livewire::actingAs($admin)->test(SettingsPage::class)->set('tab', 'maintenance')
        ->assertSeeHtml('wire:click="pruneNow"')->assertSeeHtml('wire:click="clearAllLogs"')
        ->assertSeeHtml('wire:confirm="'.e(__('settings.clear_all_logs_confirm')).'"');
    if ($days === '0') {
        $page->call('pruneNow')->assertHasErrors('logRetentionDays');
    } else {
        $page->set('logRetentionDays', 30)->call('pruneNow')->assertSet('prunePreview.days', 30);
    }
    $page->call('clearAllLogs')->assertHasNoErrors()->assertSet('prunePreview', null);

    $result = $page->get('pruneResult');
    foreach (PruneLogs::TABLES as $table) {
        expect($result)->toContain(__('settings.cleared_table', ['table' => $table, 'count' => $table === 'alarm_logs' ? 2 : 1]));
    }
    expect($result)->toContain(__('settings.cleared_total', ['count' => 8]))
        ->and(Setting::get('log_retention_days'))->toBe($days)
        ->and(AuditConnection::sole()->rustdesk_id)->toBe('222')
        ->and(DB::table('relay_sessions')->pluck('uuid')->all())->toBe(['open']);
    foreach (['audit_file_transfers', 'login_logs', 'alarm_logs', 'notification_deliveries'] as $table) {
        expect(DB::table($table)->count())->toBe(0);
    }
    $audit = ConsoleAudit::sole();
    expect($audit->action)->toBe('logs.clear')->and($audit->user_id)->toBe($admin->id)
        ->and($audit->target_type)->toBe('logs');
    $page->set('logRetentionDays', 30)->call('confirmPrune')->assertHasErrors('logRetentionDays');
})->with(['0', '365']);

it('hides and rejects a full clear without both write grants', function (string $setting, string $audit) {
    $role = Role::create(['name' => 'Delegate', 'permissions' => Role::normalizePermissions(compact('setting', 'audit'))]);
    $user = User::factory()->create(['role_id' => $role->id]);
    makeOldAndNewLogs();

    Livewire::actingAs($user)->test(SettingsPage::class)->set('tab', 'maintenance')
        ->assertDontSeeHtml('wire:click="clearAllLogs"')
        ->call('clearAllLogs')->assertForbidden();

    expect(AlarmLog::count())->toBe(2)->and(AuditConnection::count())->toBe(2)
        ->and(ConsoleAudit::where('action', 'logs.clear')->exists())->toBeFalse();
})->with([['rw', 'none'], ['rw', 'r'], ['r', 'rw']]);

it('counts all batches for a full clear by a delegate with both write grants', function () {
    $role = Role::create(['name' => 'Cleanup', 'permissions' => ['setting' => 'rw', 'audit' => 'rw']]);
    $user = User::factory()->create(['role_id' => $role->id]);
    $batch = array_fill(0, 500, ['username' => 'sample']);
    for ($i = 0; $i < 20; $i++) {
        DB::table('login_logs')->insert($batch);
    }
    DB::table('login_logs')->insert(['username' => 'last']);

    Livewire::actingAs($user)->test(SettingsPage::class)->call('clearAllLogs')->assertHasNoErrors()
        ->assertSee(__('settings.cleared_table', ['table' => 'login_logs', 'count' => 10_001]))
        ->assertSee(__('settings.cleared_total', ['count' => 10_001]));
    expect(DB::table('login_logs')->count())->toBe(0)->and(ConsoleAudit::sole()->user_id)->toBe($user->id);
});

it('deletes only eligible primary keys in bounded batches on every database', function () {
    $row = ['rustdesk_id' => '111', 'uuid' => 'u', 'typ' => 0, 'info' => '{}', 'created_at' => now()];
    for ($i = 0; $i < 11; $i++) {
        DB::table('alarm_logs')->insert(array_fill(0, 100, $row));
    }
    DB::table('alarm_logs')->insert(['rustdesk_id' => '222'] + $row);
    DB::flushQueryLog();
    DB::enableQueryLog();
    $deleted = PruneLogs::deleteInBatches(DB::table('alarm_logs')->where('rustdesk_id', '111')->orderByDesc('id'));
    $queries = collect(DB::getQueryLog())->filter(fn ($q) => preg_match('/^\s*delete\b/i', $q['query']));
    DB::disableQueryLog();
    expect($queries)->toHaveCount(2)->and($deleted)->toBe(1100)
        ->and(AlarmLog::sole()->rustdesk_id)->toBe('222');
});

it('keeps retryable notifications through retention and full clears', function () {
    $table = DB::table('notification_deliveries');
    $row = ['event' => 'alarm', 'title' => 'Retry', 'status' => 'failed', 'created_at' => now()->subDays(90)];
    $table->insert($row + ['next_retry_at' => now()->subMinute()]);
    $table->insert($row);
    PruneLogs::pruneBefore(now()->subDay(), 1);
    expect($table->count())->toBe(1);
    PruneLogs::clearAll();
    expect($table->sole()->next_retry_at)->not->toBeNull();
});

it('does not load server-wide groups, delivery history or device targets for a settings delegate', function () {
    $role = Role::create(['name' => 'Operator', 'permissions' => ['setting' => 'r']]);
    $user = User::factory()->create(['role_id' => $role->id]);
    \App\Models\DeviceGroup::create(['name' => 'Another team']);
    \App\Models\UserGroup::create(['name' => 'Private']);
    \App\Models\Device::create(['rustdesk_id' => '654321', 'uuid' => 'hidden']);
    DB::table('notification_deliveries')->insert(['event' => 'alarm', 'title' => 'Private alert', 'status' => 'sent']);
    $page = Livewire::actingAs($user)->test(SettingsPage::class);
    foreach (['userGroups', 'appriseDeviceGroups', 'deviceGroups', 'appriseDevices', 'notificationDeliveries',
        'notificationDeliveryDevices', 'presenceSnoozeGroups', 'presenceSnoozeDevices'] as $field) {
        expect($page->viewData($field))->toBeEmpty();
    }
});
