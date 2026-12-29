<?php

use App\Livewire\AddressBookManager;
use App\Livewire\DeviceList;
use App\Livewire\GroupList;
use App\Livewire\SettingsPage;
use App\Models\AddressBook;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Support\ClientLink;
use Livewire\Livewire;

it('rejects reserved schemes even when stored and strips controls from old client IDs', function () {
    foreach (['javascript', 'vbscript', 'data', 'blob', 'file', 'about', 'http', 'https',
        'mailto', 'tel', 'ftp', 'ws', 'wss', 'filesystem'] as $scheme) {
        expect(ClientLink::normalize('  '.strtoupper($scheme).'://'))->toBe('');
    }
    Setting::put(ClientLink::SETTING, 'JavaScript');
    expect(ClientLink::to("A\0\nB\x7f\u{2028}C?key=x\u{2029}y"))->toBe('idesk://connection/new/ABC?key=xy')
        ->and(ClientLink::normalize('support-1://'))->toBe('support-1');
});

it('rejects embedded controls on both device ID forms', function () {
    $admin = User::factory()->admin()->create();
    $book = AddressBook::create(['name' => 'Office', 'owner_user_id' => $admin->id, 'is_personal' => false]);
    Livewire::actingAs($admin)->test(DeviceList::class)->call('create')
        ->set('formRustdeskId', "desk\n123")->call('save')->assertHasErrors('formRustdeskId');
    Livewire::actingAs($admin)->test(AddressBookManager::class)
        ->call('selectBook', $book->id)->call('openAddEntry')
        ->set('entryRustdeskId', "id\x7f-test")->call('saveEntry')->assertHasErrors('entryRustdeskId');
    expect($book->entries()->count())->toBe(0);
});

it('normalizes both URL and later group and settings tab changes', function () {
    $admin = User::factory()->admin()->create();
    $invalid = "devices' tab-marker";
    Livewire::actingAs($admin)->withQueryParams(['tab' => $invalid])->test(GroupList::class)
        ->assertSet('tab', 'devices')->assertSeeHtml("create('devices')")->assertDontSeeHtml("create('devices' tab-marker")
        ->set('tab', 'users')->assertSet('tab', 'users')
        ->set('tab', $invalid)->assertSet('tab', 'devices')->assertSeeHtml("create('devices')")->assertDontSeeHtml("create('devices' tab-marker");
    Livewire::actingAs($admin)->withQueryParams(['tab' => $invalid])->test(SettingsPage::class)
        ->assertSet('tab', 'server')->set('tab', 'notifications')->assertSet('tab', 'notifications')
        ->set('tab', $invalid)->assertSet('tab', 'server');
});

it('restricts installer and identity provider URLs to web protocols', function () {
    Livewire::actingAs(User::factory()->admin()->create())->test(SettingsPage::class)
        ->set('rdgenUrl', 'ftp://example.org/build')->set('oidcDiscoveryUrl', 'ftp://example.org/discovery')
        ->set('oidcPublicBaseUrl', 'ftp://example.org/base')->call('save')
        ->assertHasErrors(['rdgenUrl', 'oidcDiscoveryUrl', 'oidcPublicBaseUrl']);
});

it('keeps audit cleanup and outbound transport out of a settings delegate save', function () {
    $role = Role::create(['name' => 'Settings', 'permissions' => ['setting' => 'rw', 'audit' => 'r']]);
    $actor = User::factory()->create(['role_id' => $role->id]);
    Setting::put('smtp_host', 'mail.example.org');
    Setting::put('smtp_port', '2525');
    Setting::put('log_retention_days', '90');
    Livewire::actingAs($actor)->test(SettingsPage::class)
        ->set('tab', 'email')->assertSet('tab', 'server')->assertSet('smtpHost', '')
        ->assertDontSeeHtml('wire:model="smtpHost"')->assertDontSeeHtml('wire:model="appriseEndpoint"')
        ->assertDontSeeHtml('wire:click="sendTestEmail"')->assertDontSeeHtml('wire:click="sendTestNotification"')
        ->assertDontSeeHtml('wire:model="logRetentionDays"')->assertDontSeeHtml('wire:click="pruneNow"')
        ->set('smtpHost', 'other.example.org')->set('smtpPort', 25)->set('smtpEnabled', true)
        ->set('appriseEndpoint', 'https://other.example.org')->set('appriseUrls', 'untrusted')
        ->set('appriseConfigKey', 'untrusted')->set('logRetentionDays', 1)
        ->set('onlineWindow', 92)->call('save')->assertHasNoErrors();
    expect(Setting::get('smtp_host'))->toBe('mail.example.org')
        ->and(Setting::get('smtp_port'))->toBe('2525')
        ->and(Setting::get('log_retention_days'))->toBe('90')
        ->and(Setting::get('online_window'))->toBe('92');
    foreach (['apprise_endpoint', 'apprise_urls', 'apprise_config_key'] as $key) {
        expect((string) Setting::get($key))->toBe('');
    }
});

it('authorizes every maintenance and outbound action at invocation', function (string $action) {
    $role = Role::create(['name' => 'Settings', 'permissions' => ['setting' => 'rw']]);
    $actor = User::factory()->create(['role_id' => $role->id]);
    Livewire::actingAs($actor)->test(SettingsPage::class)->call($action)->assertForbidden();
})->with(['pruneNow', 'confirmPrune', 'sendTestEmail', 'sendTestNotification']);
