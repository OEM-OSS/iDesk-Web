<?php

use App\Livewire\SettingsPage;
use App\Models\ConsoleAudit;
use App\Models\DeviceGroup;
use App\Models\RelayNode;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\RelayNodeManager;
use App\Services\RelayPool;
use App\Services\ServerLink;
use App\Support\ClientLink;
use App\Support\IceServers;
use Livewire\Livewire;

beforeEach(function () {
    config([
        'idesk.id_server' => 'default.test:22116',
        'idesk.embedded_server' => false,
        'idesk.rdgen_url' => 'https://builder.test/',
        'idesk.webclient_public_stun' => true,
        'idesk.webclient_webrtc_relay_only' => false,
        'idesk.online_window' => 60,
    ]);
    Setting::put('id_server', 'custom.test:32116');
    Setting::put('public_key', base64_encode(str_repeat('A', 32)));
    Setting::put('register_auth_mode', 'open');
    Setting::put('relay_ticket_mode', 'optional');
    Setting::put('server_access_mode', 'open');
    Setting::put('server_ip_match', '1');
    Setting::put('two_factor_required', '1');
    Setting::put(RelayPool::VERSION, '7');
    Setting::put(RelayPool::MANAGED, '1');
    $this->managed = RelayNode::create([
        'kind' => 'managed', 'name' => 'West', 'advertise_host' => 'west.test',
        'registered_at' => now(), 'config_version' => 5, 'applied_version' => 5,
    ])->refresh();
});

it('blocks a read-only settings role from restoring the server even by direct action', function () {
    $role = Role::create(['name' => 'Viewer', 'permissions' => Role::normalizePermissions(['setting' => 'r'])]);
    $settings = Setting::orderBy('key')->pluck('value', 'key')->all();
    $node = $this->managed->getAttributes();
    $page = Livewire::actingAs(User::factory()->create(['role_id' => $role->id]))->test(SettingsPage::class);
    expect($page->html())->toMatch('/<button\b(?=[^>]*wire:click="restoreServerDefaults")[^>]*\sdisabled(?=[\s=>])[^>]*>/');

    $page->call('restoreServerDefaults')->assertForbidden();

    expect(Setting::orderBy('key')->pluck('value', 'key')->all())->toBe($settings)
        ->and($this->managed->refresh()->getAttributes())->toBe($node)
        ->and(ConsoleAudit::count())->toBe(0);
});

it('restores only the server card and invalidates relay acknowledgements once', function () {
    $actor = User::factory()->admin()->create();
    $key = Setting::get('public_key');
    $group = DeviceGroup::create(['name' => 'Incoming']);
    Setting::put('rdgen_url', 'https://custom.test');
    Setting::put('client_url_scheme', ClientLink::LEGACY);
    Setting::put('webclient_webrtc', '0');
    Setting::put('webclient_public_stun', '0');
    Setting::put('webclient_webrtc_relay_only', '1');
    Setting::put('webclient_ice_servers', 'turn://user:private-password@relay.test');
    Setting::put('downloads_on_login', '1');
    Setting::put('online_window', '240');
    Setting::put('require_device_approval', '1');
    Setting::put('auto_approve_signed_in', '1');
    Setting::put('default_device_group_id', (string) $group->id);
    Setting::put('new_devices_incoming_only', '1');
    Setting::put('log_retention_days', '90');
    $embedded = RelayNode::create([
        'kind' => 'embedded', 'name' => 'Local', 'advertise_host' => 'local.test',
        'config_version' => 3, 'applied_version' => 3,
    ])->refresh();
    $legacy = RelayNode::create(['kind' => 'legacy', 'name' => 'Old', 'advertise_host' => 'old.test'])->refresh();
    $before = Setting::pluck('value', 'key');
    $unchanged = fn (RelayNode $node) => collect($node->getAttributes())
        ->except(['config_version', 'applied_version', 'updated_at'])->all();
    $managed = $unchanged($this->managed);

    $page = Livewire::actingAs($actor)->test(SettingsPage::class)
        ->assertSee(__('settings.restore_server_defaults'))
        ->assertSeeHtml('wire:confirm="'.e(__('settings.restore_server_defaults_confirm')).'"')
        ->assertSet('originalClient', true)->assertSet('webClientIceServersSet', true)
        ->set('onlineWindow', 1)->call('save')->assertHasErrors('onlineWindow')
        ->set('publicKey', 'unsubmitted')->set('twoFactorRequired', false)
        ->set('webClientIceServers', 'stun:unsaved.test')->set('clearWebClientIceServers', true)
        ->call('restoreServerDefaults')->assertHasNoErrors()
        ->assertSee(__('settings.server_defaults_restored'))->assertSet('saved', true)
        ->assertSet('tab', 'server')->assertSet('idServer', '')->assertSet('publicKey', $key)
        ->assertSet('rdgenUrl', 'https://builder.test')->assertSet('clientUrlScheme', ClientLink::DEFAULT)
        ->assertSet('originalClient', false)->assertSet('webClientWebRtc', true)
        ->assertSet('webClientPublicStun', true)->assertSet('webClientWebRtcRelayOnly', false)
        ->assertSet('webClientIceServers', '')->assertSet('webClientIceServersSet', false)
        ->assertSet('clearWebClientIceServers', false)->assertSet('downloadsOnLogin', false)
        ->assertSet('onlineWindow', 60)->assertSet('requireDeviceApproval', false)
        ->assertSet('autoApproveSignedIn', false)->assertSet('defaultDeviceGroupId', 0)
        ->assertSet('newDevicesIncomingOnly', false)->assertSet('registerAuthMode', 'strict')
        ->assertSet('relayTicketMode', 'required')->assertSet('serverAccessMode', ServerLink::MODE_APPROVED)
        ->assertSet('serverIpMatch', false);

    $defaults = [
        'id_server' => '', 'rdgen_url' => 'https://builder.test', 'client_url_scheme' => ClientLink::DEFAULT,
        'webclient_webrtc' => '1', 'webclient_public_stun' => '1', 'webclient_webrtc_relay_only' => '0',
        'webclient_ice_servers' => '', 'downloads_on_login' => '0', 'online_window' => '60',
        'require_device_approval' => '0', 'auto_approve_signed_in' => '0', 'default_device_group_id' => '0',
        'new_devices_incoming_only' => '0', 'register_auth_mode' => 'strict', 'relay_ticket_mode' => 'required',
        'server_access_mode' => ServerLink::MODE_APPROVED, 'server_ip_match' => '0',
    ];
    $version = Setting::get(RelayPool::VERSION);
    expect(Setting::pluck('value', 'key')->sortKeys()->all())
        ->toBe($before->merge($defaults)->put(RelayPool::VERSION, $version)->sortKeys()->all())
        ->and((int) $version)->toBeGreaterThan(7)
        ->and(Setting::server('id_server'))->toBe('default.test:22116')
        ->and(Setting::server('public_key'))->toBe($key)
        ->and(Setting::get('two_factor_required'))->toBe('1')
        ->and(IceServers::forWebClient())->toMatchArray(['iceServers' => '', 'allowPublicStun' => true, 'relayOnly' => false])
        ->and(RelayNode::count())->toBe(3)
        ->and($this->managed->refresh()->config_version)->toBe(6)
        ->and($this->managed->applied_version)->toBeNull()
        ->and($unchanged($this->managed))->toBe($managed)
        ->and($embedded->refresh()->config_version)->toBe(4)
        ->and($embedded->applied_version)->toBeNull()
        ->and($legacy->fresh()->getAttributes())->toBe($legacy->getAttributes())
        ->and(app(RelayNodeManager::class)->configuration($this->managed)['relay_ticket_mode'])->toBe('required')
        ->and(ConsoleAudit::where('user_id', $actor->id)->orderBy('action')->pluck('action')->all())->toBe([
            'settings.register-auth', 'settings.relay-ticket', 'settings.server-access', 'settings.server-ip-match', 'settings.update',
        ]);

    $this->managed->update(['applied_version' => 6]);
    $page->call('restoreServerDefaults')->assertHasNoErrors();
    expect(Setting::get(RelayPool::VERSION))->toBe($version)
        ->and($this->managed->refresh()->config_version)->toBe(6)
        ->and($this->managed->applied_version)->toBe(6)
        ->and($embedded->refresh()->config_version)->toBe(4)
        ->and(ConsoleAudit::count())->toBe(6)
        ->and(ConsoleAudit::where('action', 'settings.update')->count())->toBe(2);
});

it('lets a settings manager restore deployment defaults while keeping the bundled key read-only', function () {
    $key = base64_encode(str_repeat('B', 32));
    $saved = Setting::get('public_key');
    Setting::whereIn('key', ['register_auth_mode', 'relay_ticket_mode', 'server_access_mode', 'server_ip_match'])->delete();
    config([
        'idesk.embedded_server' => true, 'idesk.public_key' => $key,
        'idesk.webclient_public_stun' => false, 'idesk.webclient_webrtc_relay_only' => true,
        'idesk.downloads_on_login' => true, 'idesk.online_window' => 90,
    ]);
    $role = Role::create(['name' => 'Manager', 'permissions' => Role::normalizePermissions(['setting' => 'rw'])]);
    Livewire::actingAs(User::factory()->create(['role_id' => $role->id]))->test(SettingsPage::class)
        ->set('publicKey', 'unsubmitted')->call('restoreServerDefaults')->assertHasNoErrors()
        ->assertSet('publicKey', $key)->assertSee(__('settings.public_key_from_bundled_server'))
        ->assertSet('webClientPublicStun', false)->assertSet('webClientWebRtcRelayOnly', true)
        ->assertSet('downloadsOnLogin', true)->assertSet('onlineWindow', 90);

    expect(Setting::get('public_key'))->toBe($saved)
        ->and(Setting::server('public_key'))->toBe($key)
        ->and(Setting::get('webclient_public_stun'))->toBe('0')
        ->and(Setting::get('webclient_webrtc_relay_only'))->toBe('1')
        ->and(Setting::get('downloads_on_login'))->toBe('1')
        ->and(Setting::get('online_window'))->toBe('90')
        ->and(Setting::get('register_auth_mode'))->toBe('strict')
        ->and(Setting::get('relay_ticket_mode'))->toBe('required')
        ->and(Setting::get('server_access_mode'))->toBe('approved')
        ->and(Setting::get('server_ip_match'))->toBe('0')
        ->and(Setting::get(RelayPool::VERSION))->toBe('7')
        ->and(ConsoleAudit::sole()->action)->toBe('settings.update');
});

it('rejects a conflicting inherited ID port before restoring any server setting', function (int $port) {
    $this->managed->update(['native_ws_enabled' => true, 'advertise_port' => $port]);
    $settings = Setting::orderBy('key')->pluck('value', 'key')->all();
    $node = $this->managed->refresh()->getAttributes();

    Livewire::actingAs(User::factory()->admin()->create())->test(SettingsPage::class)
        ->call('restoreServerDefaults')->assertHasErrors('idServer')
        ->assertSee(__('relays.id_conflict'))->assertSet('saved', false)
        ->assertSet('idServer', 'custom.test:32116')->assertSet('relayTicketMode', 'optional');

    expect(Setting::orderBy('key')->pluck('value', 'key')->all())->toBe($settings)
        ->and($this->managed->refresh()->getAttributes())->toBe($node)
        ->and(ConsoleAudit::count())->toBe(0);
})->with([22116, 22115]);
