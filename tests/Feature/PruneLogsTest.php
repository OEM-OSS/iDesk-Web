<?php

use App\Livewire\SettingsPage;
use App\Models\AlarmLog;
use App\Models\AuditConnection;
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
