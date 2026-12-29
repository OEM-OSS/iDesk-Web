<?php

use App\Livewire\AlarmLogList;
use App\Livewire\ConnectionLog;
use App\Livewire\ConnectionReport;
use App\Livewire\ConsoleAuditList;
use App\Livewire\FileTransferLog;
use App\Livewire\LoginLogList;
use App\Models\AlarmLog;
use App\Models\AuditConnection;
use App\Models\AuditFileTransfer;
use App\Models\ConsoleAudit;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\LoginLog;
use App\Models\Role;
use App\Models\User;
use App\Support\Label;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Lang;
use Livewire\Livewire;

$deviceLogPages = [
    'connections' => [ConnectionLog::class],
    'transfers' => [FileTransferLog::class],
    'alarms' => [AlarmLogList::class],
];
$sensitiveLogPages = [
    'logins' => [LoginLogList::class],
    'console' => [ConsoleAuditList::class],
];
$logPages = [...$deviceLogPages, ...$sensitiveLogPages];

function deletionLogRow(string $page, string $target = '731001'): Model
{
    return match ($page) {
        ConnectionLog::class => AuditConnection::create(['rustdesk_id' => $target, 'closed_at' => now(), 'from_peer' => '500001']),
        FileTransferLog::class => AuditFileTransfer::create(['rustdesk_id' => $target, 'path' => '/file.txt']),
        AlarmLogList::class => AlarmLog::create(['rustdesk_id' => $target, 'typ' => 1, 'info' => '{}']),
        LoginLogList::class => LoginLog::create(['username' => $target]),
        ConsoleAuditList::class => ConsoleAudit::create(['username' => $target, 'action' => 'group.create', 'summary' => 'Created group']),
    };
}

function deletionLogOperator(string $permission): User
{
    $role = Role::create(['name' => 'Auditor', 'permissions' => Role::normalizePermissions(['audit' => $permission])]);

    return User::factory()->create(['role_id' => $role->id]);
}

it('deletes single and multiple rows, but clears the entire category regardless of filters', function (string $page) {
    $admin = User::factory()->admin()->create();
    $a = deletionLogRow($page);
    $b = deletionLogRow($page);
    $c = deletionLogRow($page);
    $hidden = deletionLogRow($page, '999999');
    $unrelated = deletionLogRow($page === LoginLogList::class ? AlarmLogList::class : LoginLogList::class);
    $message = fn (int $count) => $page === ConsoleAuditList::class
        ? __('logs.deleted_audit', ['count' => $count])
        : __('logs.deleted', ['count' => $count]);

    $ui = Livewire::actingAs($admin)->test($page);
    expect($ui->html())->toMatch('/wire:click="resetFilters".*?wire:click="clearAll".*?wire:confirm=.*?wire:click="export"/s')
        ->and(substr_count($ui->html(), 'wire:model.live="selected"'))->toBe(8); // Four rows, desktop and mobile.
    $ui->assertSeeHtml('wire:click="toggleSelectAll"')
        ->set('search', '731001')->set('selected', [(string) $a->id])
        ->assertSeeHtml('wire:click="deleteSelected"')->assertSeeHtml('wire:click="clearSelection"')
        ->assertSeeHtml('wire:confirm="'.e(__('logs.delete_selected_confirm', ['count' => 1])).'"')
        ->call('clearSelection')->assertSet('selected', [])
        ->set('selected', [(string) $a->id])->call('deleteSelected')
        ->assertSet('selected', [])->assertSet('actionResult', $message(1))->assertSee($message(1));
    expect($a->fresh())->toBeNull()->and($hidden->fresh())->not->toBeNull();

    $ui->set('selected', [$b->id, (string) $c->id, $b->id, (string) $hidden->id])
        ->call('deleteSelected')->assertSet('selected', [])->assertSet('actionResult', $message(2));
    expect($b->fresh())->toBeNull()->and($c->fresh())->toBeNull()
        ->and($hidden->fresh())->not->toBeNull()
        ->and(ConsoleAudit::where('action', 'logs.delete')->where('user_id', $admin->id)->count())->toBe(2);

    $ui->call('clearAll')->assertSet('selected', [])
        ->assertSet('actionResult', $message($page === ConsoleAuditList::class ? 3 : 1));
    expect($hidden->fresh())->toBeNull()->and($unrelated->fresh())->not->toBeNull()
        ->and(ConsoleAudit::where('action', 'logs.clear')->sole()->user_id)->toBe($admin->id);
    if ($page === ConsoleAuditList::class) {
        expect(ConsoleAudit::sole()->action)->toBe('logs.clear');
    }
})->with($logPages);

it('selects only the current page, clears on paging and rejects a forged off-page ID', function (string $page) {
    $oldest = deletionLogRow($page);
    $newer = collect(range(1, 20))->map(fn () => (string) deletionLogRow($page)->id);
    $ui = Livewire::actingAs(User::factory()->admin()->create())->test($page)->call('toggleSelectAll');
    expect($ui->get('selected'))->toEqualCanonicalizing($newer->all());
    $ui->call('toggleSelectAll')->assertSet('selected', [])
        ->call('toggleSelectAll')->call('gotoPage', 2)->assertSet('selected', [])
        ->call('toggleSelectAll')->assertSet('selected', [(string) $oldest->id])
        ->set('selected', [(string) $oldest->id, $newer->first()])
        ->call('deleteSelected')->assertSet('selected', [])->assertSet('paginators.page', 1);
    expect($oldest->fresh())->toBeNull()
        ->and($oldest->newQuery()->whereKey($newer->all())->count())->toBe(20);
})->with($logPages);

it('does not render management controls for operational log readers or accept their actions', function (string $page) {
    $reader = deletionLogOperator('r');
    Device::withoutEvents(fn () => Device::create(['rustdesk_id' => '731001', 'uuid' => 'reader', 'user_id' => $reader->id, 'status' => 'active']));
    $row = deletionLogRow($page);
    foreach (['toggleSelectAll', 'deleteSelected', 'clearAll'] as $method) {
        Livewire::actingAs($reader)->test($page)->assertSee('731001')
            ->assertDontSeeHtml('wire:model.live="selected"')->assertDontSeeHtml('wire:click="toggleSelectAll"')
            ->set('selected', [(string) $row->id])->assertDontSeeHtml('rd-log-selection')
            ->assertDontSeeHtml('wire:click="clearAll"')->assertDontSeeHtml('wire:click="deleteSelected"')
            ->call($method)->assertForbidden();
    }
    expect($row->fresh())->not->toBeNull()->and(ConsoleAudit::count())->toBe(0);
})->with($deviceLogPages);

it('guards sensitive logs on mount and checks permissions again after a downgrade', function (string $page) {
    $reader = deletionLogOperator('r');
    Livewire::actingAs($reader)->test($page)->assertForbidden();
    $row = deletionLogRow($page);
    foreach (['deleteSelected', 'clearAll'] as $method) {
        $reader->role->update(['permissions' => Role::normalizePermissions(['audit' => 'rw'])]);
        $ui = Livewire::actingAs($reader->refresh())->test($page)->set('selected', [(string) $row->id]);
        $reader->role->update(['permissions' => Role::normalizePermissions(['audit' => 'r'])]);
        $reader->refresh();
        $ui->call($method)->assertForbidden();
    }
    expect($row->fresh())->not->toBeNull();
})->with($sensitiveLogPages);

it('restricts both writes to visible device groups for a delegated operator', function (string $page) {
    $writer = deletionLogOperator('rw');
    $group = DeviceGroup::create(['name' => 'Visible']);
    $other = DeviceGroup::create(['name' => 'Private']);
    $writer->deviceGroups()->attach($group);
    foreach (['731001' => $group, '999999' => $other] as $target => $owner) {
        Device::withoutEvents(fn () => Device::create([
            'rustdesk_id' => (string) $target, 'uuid' => 'log-'.$target,
            'device_group_id' => $owner->id, 'status' => 'active',
        ]));
    }
    $visible = deletionLogRow($page);
    $remaining = deletionLogRow($page);
    $hidden = deletionLogRow($page, '999999');
    $ui = Livewire::actingAs($writer)->test($page)
        ->set('selected', [$visible->id, $hidden->id])->call('deleteSelected');
    expect($visible->fresh())->toBeNull()->and($hidden->fresh())->not->toBeNull();

    // Re-check the scope at deletion even if the previous response showed this row.
    $writer->deviceGroups()->attach($other);
    $ui->set('selected', [(string) $hidden->id])->assertSet('selected', [(string) $hidden->id]);
    $writer->deviceGroups()->detach($other->id);
    $ui->call('deleteSelected')->assertSet('selected', []);
    expect($hidden->fresh())->not->toBeNull();

    $ui->call('clearAll');
    expect($remaining->fresh())->toBeNull()->and($hidden->fresh())->not->toBeNull();
})->with($deviceLogPages);

it('omits live sessions from both checkbox layouts and never coerces malformed keys into deletions', function () {
    $closed = deletionLogRow(ConnectionLog::class);
    $active = AuditConnection::create(['rustdesk_id' => '731001', 'from_peer' => '500001']);
    $ui = Livewire::actingAs(User::factory()->admin()->create())->test(ConnectionLog::class);
    expect(substr_count($ui->html(), 'wire:model.live="selected"'))->toBe(2);
    $ui->call('toggleSelectAll')->assertSet('selected', [(string) $closed->id])
        ->set('selected', [0, -1, [$closed->id], true, $closed->id.'abc', $closed->id.'.5', $closed->id.'e0', (string) $active->id])
        ->call('deleteSelected')->assertSet('selected', []);
    expect($closed->fresh())->not->toBeNull()->and($active->fresh())->not->toBeNull()
        ->and(ConsoleAudit::where('action', 'logs.delete')->exists())->toBeFalse();
    $ui->call('clearAll');
    expect($closed->fresh())->toBeNull()->and($active->fresh())->not->toBeNull();
});

it('drops selections on every filter and filter reset', function (string $page, string $field, string|int $value) {
    $row = deletionLogRow($page);
    $ui = Livewire::actingAs(User::factory()->admin()->create())->test($page);
    $ui->call('toggleSelectAll')->assertSet('selected', [(string) $row->id])
        ->set($field, $value)->assertSet('selected', [])
        ->call('resetFilters')->call('toggleSelectAll')->assertSet('selected', [(string) $row->id])
        ->call('resetFilters')->assertSet('selected', []);
})->with([
    [ConnectionLog::class, 'search', '731001'],
    [ConnectionLog::class, 'path', 'unknown'],
    [ConnectionLog::class, 'relayNode', 'unknown'],
    [FileTransferLog::class, 'dateFrom', '2020-01-01'],
    [AlarmLogList::class, 'type', '1'],
    [LoginLogList::class, 'dateTo', '2099-12-31'],
    [ConsoleAuditList::class, 'action', 'group.create'],
    [ConsoleAuditList::class, 'perPage', 50],
]);

it('registers both audit actions in both locales and leaves the connection report read-only', function () {
    foreach (['logs.delete', 'logs.clear'] as $code) {
        expect(ConsoleAuditList::ACTIONS)->toHaveKey($code);
        foreach (['en', 'zh'] as $locale) {
            expect(Lang::hasForLocale(Label::key('audit_action', $code), $locale))->toBeTrue();
        }
    }
    Livewire::actingAs(User::factory()->admin()->create())->test(ConnectionReport::class)
        ->assertDontSeeHtml('wire:model.live="selected"')->assertDontSeeHtml('wire:click="toggleSelectAll"')
        ->assertDontSeeHtml('wire:click="deleteSelected"')->assertDontSeeHtml('wire:click="clearAll"');
});
