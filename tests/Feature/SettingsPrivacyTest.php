<?php

use App\Livewire\SettingsPage;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Support\BuildInfo;
use App\Support\IceServers;
use Livewire\Livewire;

it('hides build and runtime details on settings and diagnostics for every role', function (bool $admin) {
    config([
        'idesk.build_version' => '89.78.67', 'idesk.build_channel' => 'release',
        'idesk.update_check' => true,
    ]);
    if ($admin) {
        $actor = User::factory()->admin()->create();
    } else {
        $role = Role::create(['name' => 'Observer', 'permissions' => Role::normalizePermissions(['setting' => 'r'])]);
        $actor = User::factory()->create(['role_id' => $role->id]);
    }

    foreach (['/settings', '/diagnostics'] as $page) {
        $response = $this->actingAs($actor)->get($page)->assertOk()
            ->assertSee('iDesk')
            ->assertDontSee(BuildInfo::label())
            ->assertDontSee('89.78.67')
            ->assertDontSee(PHP_VERSION)
            ->assertDontSee(app()->version())
            ->assertDontSee('rd-about', false);
        expect($response->getContent())->not->toMatch('~github\.com|OEM-OSS~i');
    }
})->with(['administrator' => true, 'read only' => false]);

it('withholds saved ICE values and runtime details from settings snapshots', function (string $access) {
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
        ->assertDontSee('89.78.67')
        ->assertDontSee(PHP_VERSION)
        ->assertDontSee(app()->version())
        ->assertDontSee('private-password')
        ->assertDontSee('private-relay.test');

    if ($access === 'r') {
        $component->assertDontSee('wire:model="webClientIceServers"', false)
            ->assertDontSee(__('settings.needs_cortendesk_server_1_1'))
            ->set('clearWebClientIceServers', true)
            ->call('save')->assertForbidden();
        expect(Setting::get(IceServers::SETTING_WEB_CLIENT_SERVERS))->toBe($servers);

        return;
    }

    $component->assertSee('wire:model="webClientIceServers"', false)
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

it('uses the public STUN environment default until an operator saves an explicit choice', function () {
    expect(IceServers::allowPublicStun())->toBeTrue();
    config(['idesk.webclient_public_stun' => false]);
    Livewire::actingAs(User::factory()->admin()->create())->test(SettingsPage::class)
        ->assertSet('webClientPublicStun', false)
        ->assertSet('webClientWebRtcRelayOnly', false)
        ->set('webClientPublicStun', true)
        ->call('save')->assertHasNoErrors();

    expect(Setting::get(IceServers::SETTING_PUBLIC_STUN))->toBe('1')
        ->and(IceServers::forWebClient()['allowPublicStun'])->toBeTrue()
        ->and(IceServers::forShareViewer()['allowPublicStun'])->toBeTrue();

    Livewire::actingAs(User::factory()->admin()->create())->test(SettingsPage::class)
        ->assertSet('webClientPublicStun', true)
        ->set('webClientPublicStun', false)
        ->call('save')->assertHasNoErrors();

    expect(Setting::get(IceServers::SETTING_PUBLIC_STUN))->toBe('0')
        ->and(IceServers::forWebClient()['allowPublicStun'])->toBeFalse()
        ->and(IceServers::forShareViewer()['allowPublicStun'])->toBeFalse();
});

it('checks relay-only mode against the saved, replaced or explicitly cleared ICE list without exposing it', function () {
    $saved = 'stun:stun.test,turns://user:private-password@relay.test:5349';
    Setting::put(IceServers::SETTING_WEB_CLIENT_SERVERS, $saved);
    $component = Livewire::actingAs(User::factory()->admin()->create())->test(SettingsPage::class)
        ->set('webClientWebRtcRelayOnly', true)
        ->call('save')->assertHasNoErrors()
        ->assertSet('webClientIceServers', '')
        ->assertDontSee('private-password');
    expect(Setting::get(IceServers::SETTING_WEB_CLIENT_SERVERS))->toBe($saved)
        ->and(IceServers::forWebClient()['relayOnly'])->toBeTrue();

    $component->set('clearWebClientIceServers', true)
        ->call('save')->assertHasErrors('webClientWebRtcRelayOnly')
        ->assertSee(__('settings.webclient_relay_needs_turn'))
        ->assertDontSee('private-password');
    $component->set('clearWebClientIceServers', false)
        ->set('webClientIceServers', 'stun:private.test')
        ->call('save')->assertHasErrors('webClientWebRtcRelayOnly');
    expect(Setting::get(IceServers::SETTING_WEB_CLIENT_SERVERS))->toBe($saved);
});

it('requires a TURN server when enabling relay-only mode', function (string $saved) {
    Setting::put(IceServers::SETTING_WEB_CLIENT_SERVERS, $saved);
    $component = Livewire::actingAs(User::factory()->admin()->create())->test(SettingsPage::class)
        ->set('webClientWebRtcRelayOnly', true)
        ->call('save')->assertHasErrors('webClientWebRtcRelayOnly')
        ->assertSet('tab', 'server');
    expect(IceServers::relayOnly())->toBeFalse();

    $component->set('webClientIceServers', 'TURN://user:password@relay.test:3478')
        ->call('save')->assertHasNoErrors()
        ->assertSet('webClientIceServers', '');
    expect(IceServers::relayOnly())->toBeTrue();
})->with(['', 'stun:stun.test', 'turn:missing-credentials.test']);
