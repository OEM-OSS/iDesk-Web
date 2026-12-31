<?php

use App\Console\Commands\PruneLogs;
use App\Livewire\SettingsPage;
use App\Models\ConsoleAudit;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

function seedRetentionHistory(int $age): void
{
    $at = now()->subDays($age);
    foreach ([
        'audit_connections' => ['rustdesk_id' => '111', 'closed_at' => $at],
        'relay_sessions' => ['rustdesk_id' => '111', 'uuid' => "relay-{$age}", 'ended_at' => $at],
        'audit_file_transfers' => ['rustdesk_id' => '111'],
        'notification_deliveries' => ['event' => 'alarm', 'title' => 'Alert', 'status' => 'sent'],
        'alarm_logs' => ['rustdesk_id' => '111'],
        'login_logs' => ['username' => 'operator'],
        'console_audits' => ['action' => 'settings.update', 'summary' => 'Changed settings'],
    ] as $table => $row) {
        DB::table($table)->insert($row + ['created_at' => $at]);
    }
}

it('uses three independent windows even when the inherited default is disabled', function () {
    Setting::put('log_retention_days', '0');
    Setting::put('log_retention_sessions_days', '7');
    Setting::put('log_retention_security_days', '30');
    Setting::put('log_retention_audit_days', '90');
    foreach ([1, 14, 45, 120] as $age) {
        seedRetentionHistory($age);
    }
    $this->artisan('idesk:prune-logs')->assertSuccessful();

    foreach (['audit_connections', 'relay_sessions', 'audit_file_transfers', 'notification_deliveries'] as $table) {
        expect(DB::table($table)->count())->toBe(1);
    }
    expect(DB::table('alarm_logs')->count())->toBe(2)
        ->and(DB::table('login_logs')->count())->toBe(2)
        ->and(ConsoleAudit::count())->toBe(3);
});

it('inherits blank and null windows, keeps explicit zero and honors a CLI override for every tier', function () {
    Setting::put('log_retention_days', '30');
    Setting::put('log_retention_sessions_days', '');
    Setting::put('log_retention_security_days', null);
    Setting::put('log_retention_audit_days', '0');
    seedRetentionHistory(60);
    $this->artisan('idesk:prune-logs', ['--days' => 0])->assertSuccessful();
    foreach (PruneLogs::TABLES as $table) {
        expect(DB::table($table)->count())->toBe(1);
    }

    $this->artisan('idesk:prune-logs')->assertSuccessful();
    foreach (PruneLogs::TABLES as $table) {
        expect(DB::table($table)->count())->toBe($table === 'console_audits' ? 1 : 0);
    }
    $this->artisan('idesk:prune-logs', ['--days' => 1])->assertSuccessful();
    expect(ConsoleAudit::count())->toBe(0)
        ->and(Setting::get('log_retention_audit_days'))->toBe('0');
});

it('stores inherited and disabled tiers separately and validates the maintenance fields', function () {
    $admin = User::factory()->admin()->create();
    $page = Livewire::actingAs($admin)->test(SettingsPage::class);
    foreach (['logRetentionSessionsDays', 'logRetentionSecurityDays', 'logRetentionAuditDays'] as $field) {
        $page->assertSeeHtml('wire:model="'.$field.'"')
            ->set('tab', 'server')->set($field, true)->call('save')
            ->assertHasErrors($field)->assertSet('tab', 'maintenance')
            ->set($field, -1)->call('pruneNow')->assertHasErrors($field)
            ->set($field, 3651)->call('pruneNow')->assertHasErrors($field)
            ->set($field, null);
    }
    $page->set('logRetentionDays', 45)
        ->set('logRetentionSessionsDays', 3)
        ->set('logRetentionSecurityDays', '')
        ->set('logRetentionAuditDays', '0')
        ->call('save')->assertHasNoErrors();

    expect(Setting::get('log_retention_sessions_days'))->toBe('3')
        ->and(Setting::get('log_retention_security_days'))->toBeNull()
        ->and(Setting::get('log_retention_audit_days'))->toBe('0');
    Livewire::actingAs($admin)->test(SettingsPage::class)
        ->assertSet('logRetentionSessionsDays', 3)
        ->assertSet('logRetentionSecurityDays', null)
        ->assertSet('logRetentionAuditDays', 0)
        ->call('pruneNow')->assertHasNoErrors()
        ->assertSet('prunePreview.tiers.security.days', 45)
        ->assertSet('prunePreview.tiers.audit.count', 0)
        ->assertSee(__('settings.prune_skipped'));
});

it('previews and deletes the same eligible rows with a fixed cutoff and leaves pending work intact', function () {
    $this->travelTo(now()->startOfSecond());
    Setting::put('log_retention_days', '0');
    seedRetentionHistory(120);
    seedRetentionHistory(30);
    $old = now()->subDays(120);
    DB::table('audit_connections')->insert(['rustdesk_id' => '222', 'created_at' => $old]);
    DB::table('relay_sessions')->insert(['rustdesk_id' => '222', 'uuid' => 'active', 'created_at' => $old]);
    DB::table('notification_deliveries')->insert([
        'event' => 'alarm', 'status' => 'failed', 'title' => 'Retry',
        'next_retry_at' => now()->subMinute(), 'created_at' => $old,
    ]);
    $page = Livewire::actingAs(User::factory()->admin()->create())->test(SettingsPage::class)
        ->set('logRetentionSessionsDays', 7)
        ->set('logRetentionSecurityDays', 30)
        ->set('logRetentionAuditDays', 90)
        ->call('pruneNow')->assertHasNoErrors()
        ->assertSet('prunePreview.tiers.sessions.count', 8)
        ->assertSet('prunePreview.tiers.security.count', 2)
        ->assertSet('prunePreview.tiers.audit.count', 1);
    expect(DB::table('audit_connections')->count())->toBe(3);

    $this->travel(2)->minutes();
    $page->call('confirmPrune')->assertHasNoErrors()->assertSet('prunePreview', null)
        ->assertSee(__('settings.cleared_total', ['count' => 11]));
    expect(DB::table('audit_connections')->sole()->closed_at)->toBeNull()
        ->and(DB::table('relay_sessions')->sole()->ended_at)->toBeNull()
        ->and(DB::table('notification_deliveries')->sole()->next_retry_at)->not->toBeNull()
        ->and(DB::table('audit_file_transfers')->count())->toBe(0)
        ->and(DB::table('login_logs')->count())->toBe(1)
        ->and(DB::table('alarm_logs')->count())->toBe(1)
        ->and(ConsoleAudit::where('action', 'settings.update')->count())->toBe(1)
        ->and(ConsoleAudit::where('action', 'logs.prune')->count())->toBe(1)
        ->and(Setting::get('log_retention_days'))->toBe('0')
        ->and(Setting::get('log_retention_sessions_days'))->toBeNull();
});

it('requires another review after edits, concurrent changes or newly eligible sessions', function () {
    Setting::put('log_retention_days', '30');
    seedRetentionHistory(60);
    $page = Livewire::actingAs(User::factory()->admin()->create())->test(SettingsPage::class);
    $page->call('pruneNow')->set('logRetentionAuditDays', 30)
        ->call('confirmPrune')->assertHasErrors('logRetentionDays')
        ->call('pruneNow')->assertHasNoErrors();
    Setting::put('log_retention_sessions_days', '10');
    $page->call('confirmPrune')->assertHasErrors('logRetentionDays');
    DB::table('audit_connections')->update(['closed_at' => null]);
    $page->call('pruneNow')->assertHasNoErrors();
    DB::table('audit_connections')->update(['closed_at' => now()]);
    $page->call('confirmPrune')->assertHasErrors('logRetentionDays');
    foreach (PruneLogs::TABLES as $table) {
        expect(DB::table($table)->count())->toBe(1);
    }
});

it('prevents settings delegates without audit write access from editing or pruning a tier', function () {
    $role = Role::create(['name' => 'Operator', 'permissions' => ['setting' => 'rw', 'audit' => 'r']]);
    $user = User::factory()->create(['role_id' => $role->id]);
    Setting::put('log_retention_audit_days', '365');
    Livewire::actingAs($user)->test(SettingsPage::class)
        ->assertDontSeeHtml('wire:model="logRetentionAuditDays"')
        ->set('logRetentionAuditDays', 1)->call('save')->assertHasNoErrors()
        ->call('pruneNow')->assertForbidden();
    expect(Setting::get('log_retention_audit_days'))->toBe('365');
});
