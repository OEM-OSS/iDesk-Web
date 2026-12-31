<?php

use App\Livewire\SettingsPage;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Support\IceServers;
use Livewire\Livewire;

it('withholds saved ICE values from settings snapshots and limits runtime details to operators', function (string $access) {
    config(['idesk.build_version' => '89.78.67', 'idesk.server_secret' => '']);
    Setting::put('server_access_mode', 'approved');
    $role = Role::create(['name' => 'Settings access', 'permissions' => Role::normalizePermissions(['setting' => $access])]);
    $actor = User::factory()->create(['role_id' => $role->id]);
    $servers = 'turn://user:private-password@private-relay.test:3478';
    Setting::put(IceServers::SETTING_WEB_CLIENT_SERVERS, $servers);

    $component = Livewire::actingAs($actor)->test(SettingsPage::class)
        ->assertSet('webClientIceServers', '')
        ->assertSet('webClientIceServersSet', true)
        ->assertSee(__('settings.ice_configured'))
        ->assertDontSee('private-password')
        ->assertDontSee('private-relay.test');

    if ($access === 'r') {
        $component->assertDontSee('wire:model="webClientIceServers"', false)
            ->assertDontSee('89.78.67')
            ->assertDontSee(__('settings.needs_cortendesk_server_1_1'))
            ->assertDontSee(PHP_VERSION)
            ->assertDontSee(app()->version())
            ->set('clearWebClientIceServers', true)
            ->call('save')->assertForbidden();
        expect(Setting::get(IceServers::SETTING_WEB_CLIENT_SERVERS))->toBe($servers);

        return;
    }

    $component->assertSee('wire:model="webClientIceServers"', false)
        ->assertSee('89.78.67')
        ->assertSee(PHP_VERSION)
        ->call('save')->assertHasNoErrors();
    expect(Setting::get(IceServers::SETTING_WEB_CLIENT_SERVERS))->toBe($servers);

    $component->set('webClientIceServers', 'turn://user:replacement@relay.test')
        ->call('save')->assertHasNoErrors()
        ->assertSet('webClientIceServers', '')
        ->assertDontSee('user:replacement');
    expect(Setting::get(IceServers::SETTING_WEB_CLIENT_SERVERS))->toBe('turn://user:replacement@relay.test');

    $component->set('clearWebClientIceServers', true)
        ->call('save')->assertHasNoErrors()
        ->assertSet('webClientIceServersSet', false)
        ->assertSet('clearWebClientIceServers', false);
    expect(Setting::get(IceServers::SETTING_WEB_CLIENT_SERVERS))->toBe('');
})->with(['r', 'rw']);
