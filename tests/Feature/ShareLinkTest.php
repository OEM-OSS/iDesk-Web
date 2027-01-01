<?php

use App\Livewire\DeviceShares;
use App\Models\ConsoleAudit;
use App\Models\Device;
use App\Models\DeviceShare;
use App\Models\DeviceShareSession;
use App\Models\Role;
use App\Models\Setting;
use App\Models\Strategy;
use App\Models\User;
use App\Services\RelayPool;
use App\Services\ServerLink;
use App\Support\IceServers;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;

/*
 * Share links (PR #142, docs/share-links.md): a secret link opens the web
 * client for one device, for someone without an account.
 */

const SHARE_SECRET = 'share-test-secret';

/** A share for $this->device, made through the console, and its link token. */
function makeShare(User $user, Device $device, string $duration = '1h', int $viewers = 1): array
{
    $component = Livewire::actingAs($user)->test(DeviceShares::class, ['deviceId' => $device->id])
        ->call('startCreate')
        ->set('label', 'Support call')
        ->set('duration', $duration)
        ->set('maxViewers', $viewers)
        ->call('create')
        ->assertHasNoErrors()
        ->assertDontSeeHtml('wire:poll.10s');
    $link = $component->viewData('newLink');
    expect(get_object_vars($component->instance()))->not->toHaveKey('newLink');
    app('auth')->forgetGuards();

    return [DeviceShare::latest('id')->firstOrFail(), substr($link, strpos($link, '#') + 1)];
}

function startShare(string $token)
{
    return test()->postJson('/s/start', ['token' => $token]);
}

function pingShare(string $token, string $session)
{
    return test()->postJson('/s/ping', ['token' => $token, 'session' => $session]);
}

beforeEach(function () {
    config(['idesk.share_links' => true, 'idesk.server_secret' => SHARE_SECRET]);
    $this->device = Device::create(['rustdesk_id' => '123456789', 'uuid' => 'u-1', 'hostname' => 'pc']);
    $this->other = Device::create(['rustdesk_id' => '987654321', 'uuid' => 'u-2', 'hostname' => 'other']);
    $this->admin = User::factory()->admin()->create();
});

/** The fields of a cdw2 ticket, after checking its HMAC. */
function boundTicket(string $ticket): array
{
    [$signed, $sig] = [substr($ticket, 0, strrpos($ticket, '.')), substr($ticket, strrpos($ticket, '.') + 1)];
    expect(hash_equals(hash_hmac('sha256', $signed, SHARE_SECRET), $sig))->toBeTrue();
    [$prefix, $exp, $target, $subject] = explode('.', $signed);

    return compact('prefix', 'exp', 'target', 'subject');
}

it('creates a link shown once and stored only as a hash', function () {
    [$share, $token] = makeShare($this->admin, $this->device);

    expect($token)->toMatch('/^[a-f0-9]{64}$/')
        ->and($share->token_hash)->toBe(hash('sha256', $token))
        ->and($share->max_viewers)->toBe(1)
        ->and((int) round(now()->diffInMinutes($share->expires_at)))->toBe(60)
        ->and(ConsoleAudit::where('action', 'device.share.create')->count())->toBe(1);
});

it('needs write access to the device to create a link', function () {
    $role = Role::create(['name' => 'Device viewer', 'permissions' => Role::normalizePermissions(['device' => 'r'])]);
    $viewer = User::factory()->create(['role_id' => $role->id]);
    $this->device->forceFill(['user_id' => $viewer->id])->save();

    Livewire::actingAs($viewer)->test(DeviceShares::class, ['deviceId' => $this->device->id])
        ->call('startCreate')
        ->assertForbidden();
    expect(DeviceShare::count())->toBe(0);
});

it('refuses share issuance overtaken by a logout or password change', function (string $action) {
    $form = Livewire::actingAs($this->admin)->test(DeviceShares::class, ['deviceId' => $this->device->id])
        ->call('startCreate')->set('label', 'Interrupted');
    $current = $this->admin->fresh();
    if ($action === 'logout') {
        $current->revokeAllAccess();
    } else {
        $current->forceFill(['password' => 'new-test-password'])->revokeBrowserSessions();
    }
    $form->call('create')->assertForbidden();
    expect(DeviceShare::count())->toBe(0)
        ->and(ConsoleAudit::where('action', 'device.share.create')->exists())->toBeFalse();
})->with(['logout', 'password']);

it('rechecks identity, visibility and deletion before creating a share', function (string $change) {
    $role = Role::create(['name' => 'Support', 'permissions' => Role::normalizePermissions(['device' => 'rw'])]);
    $owner = User::factory()->create(['role_id' => $role->id]);
    $this->device->forceFill(['user_id' => $owner->id])->save();
    $form = Livewire::actingAs($owner)->test(DeviceShares::class, ['deviceId' => $this->device->id])
        ->call('startCreate')->set('label', 'Help');
    match ($change) {
        'replace' => $this->device->update(['uuid' => 'replacement']),
        'transfer' => $this->device->forceFill(['user_id' => $this->admin->id])->save(),
        'delete' => $this->device->delete(),
        'disable' => User::whereKey($owner->id)->update(['is_active' => false]),
    };
    $form->call('create')->assertForbidden();
    expect(DeviceShare::count())->toBe(0);
})->with(['replace', 'transfer', 'delete', 'disable']);

it('opens a link with a ticket bound to the shared device', function () {
    [$share, $token] = makeShare($this->admin, $this->device);

    $res = startShare($token)->assertOk()->assertJsonPath('client.peerId', '123456789');
    $ticket = boundTicket($res->json('client.signalToken'));

    expect($ticket['prefix'])->toBe('cdw2')
        ->and($ticket['target'])->toBe('123456789')
        ->and($ticket['subject'])->toBe('share-'.$share->id)
        // Minutes, not the link's hour.
        ->and((int) $ticket['exp'])->toBeLessThanOrEqual(time() + ServerLink::SHARE_TICKET_TTL_SECONDS)
        ->and(ConsoleAudit::where('action', 'device.share.open')->count())->toBe(1)
        ->and(DeviceShareSession::count())->toBe(1);
});

it('refreshes the share route without widening the ticket and checks revocation before publishing a route', function () {
    [$share, $token] = makeShare($this->admin, $this->device);
    $route = [
        'ws_relay_url' => 'wss://share.example.com/relay',
        'relay_node_uid' => '5aaeb99a-d91c-4947-a724-11c9935fd27b',
        'relay_server' => 'tcp.example.com:31117',
        'relay_pool_version' => 10,
    ];
    $unavailable = array_fill_keys(array_keys($route), null);
    $this->partialMock(RelayPool::class)->shouldReceive('webRoute')->times(3)->andReturn($route, $unavailable, $route);
    $session = startShare($token)->assertOk()
        ->assertJsonPath('client.wsRelayUrl', $route['ws_relay_url'])
        ->assertJsonPath('client.relayNodeUid', $route['relay_node_uid'])
        ->assertJsonPath('client.relayServer', $route['relay_server'])
        ->assertJsonPath('client.relayPoolVersion', $route['relay_pool_version'])
        ->json('session');

    pingShare($token, $session)->assertOk()->assertJson($unavailable)->assertJsonStructure(array_keys($route));
    $res = pingShare($token, $session)->assertOk()->assertJson($route);
    expect(boundTicket($res->json('signal_token'))['target'])->toBe('123456789')
        ->and($res->headers->get('Cache-Control'))->toContain('no-store');

    $share->forceFill(['revoked_at' => now()])->save();
    pingShare($token, $session)->assertStatus(410)->assertJsonMissingPath('ws_relay_url');
});

it('never lets a ticket outlive its link', function () {
    [$share] = makeShare($this->admin, $this->device, '15m');
    $share->forceFill(['expires_at' => now()->addSeconds(60)])->save();

    expect((int) boundTicket(ServerLink::shareTicket($share->fresh()))['exp'])->toBe($share->expires_at->getTimestamp());
});

it('gives a share viewer the STUN servers but not the TURN credentials', function () {
    Setting::put(IceServers::SETTING_WEB_CLIENT_SERVERS, 'stun:stun.example.com:3478,turn://user:pass@turn.example.com:3478');
    Setting::put(IceServers::SETTING_RELAY_ONLY, '1');
    [, $token] = makeShare($this->admin, $this->device);

    startShare($token)->assertOk()
        ->assertJsonPath('client.webrtc.iceServers', 'stun:stun.example.com:3478')
        ->assertJsonPath('client.webrtc.allowPublicStun', true)
        ->assertJsonPath('client.webrtc.relayOnly', false)
        ->assertDontSee('turn.example.com');
});

it('passes the explicit public STUN policy to a share viewer without TURN servers', function () {
    Setting::put(IceServers::SETTING_PUBLIC_STUN, '0');
    Setting::put(IceServers::SETTING_WEB_CLIENT_SERVERS, 'turns://user:private-secret@relay.test:5349');
    [, $token] = makeShare($this->admin, $this->device);

    startShare($token)->assertOk()
        ->assertJsonPath('client.webrtc.iceServers', '')
        ->assertJsonPath('client.webrtc.allowPublicStun', false)
        ->assertJsonPath('client.webrtc.relayOnly', false)
        ->assertDontSee('private-secret');
});

it('can revoke the oldest of 21 live links and ends its open viewer on the next ping', function () {
    [$share, $token] = makeShare($this->admin, $this->device);
    $session = startShare($token)->assertOk()->json('session');
    foreach (range(1, 20) as $id) {
        DeviceShare::create([
            'device_id' => $this->device->id,
            'user_id' => $this->admin->id,
            'label' => 'Newer '.$id,
            'token_hash' => DeviceShare::newToken()['hash'],
            'max_viewers' => 1,
            'expires_at' => now()->addHour(),
        ]);
    }
    Livewire::actingAs($this->admin)->test(DeviceShares::class, ['deviceId' => $this->device->id])
        ->assertDontSee('Support call')
        ->call('gotoPage', 2, 'deviceSharesPage')
        ->assertSee('Support call')
        ->call('revoke', $share->id);
    app('auth')->forgetGuards();
    expect($share->fresh()->revoked_at)->not->toBeNull();
    pingShare($token, $session)->assertStatus(410);
});

it('rejects non-string share credentials without changing the live viewer slot', function () {
    [$share, $token] = makeShare($this->admin, $this->device);
    $key = startShare($token)->assertOk()->json('session');

    foreach ([[$token], ['nested' => $token], 123, false, null] as $invalid) {
        $this->postJson('/s/start', ['token' => $invalid])
            ->assertNotFound()->assertJsonPath('reason', 'link_invalid');
        foreach (['/s/ping', '/s/end'] as $url) {
            $this->postJson($url, ['token' => $invalid, 'session' => $key])
                ->assertNotFound()->assertJsonPath('reason', 'link_invalid');
            $this->postJson($url, ['token' => $token, 'session' => $invalid])
                ->assertNotFound()->assertJsonPath('reason', 'link_invalid');
        }
    }

    expect($share->sessions()->sole()->ended_at)->toBeNull();
    pingShare($token, $key)->assertOk();
});

it('refuses unknown, expired and ended links', function () {
    startShare(str_repeat('a', 64))->assertNotFound()->assertJsonPath('reason', 'link_invalid');
    startShare('not-a-token')->assertNotFound();

    [$share, $token] = makeShare($this->admin, $this->device);
    $share->forceFill(['expires_at' => now()->subMinute()])->save();
    startShare($token)->assertNotFound();

    [$share, $token] = makeShare($this->admin, $this->device);
    Livewire::actingAs($this->admin)->test(DeviceShares::class, ['deviceId' => $this->device->id])->call('revoke', $share->id);
    app('auth')->forgetGuards();
    startShare($token)->assertNotFound();
    expect(ConsoleAudit::where('action', 'device.share.revoke')->count())->toBe(1);
});

it('stops working when its creator loses access', function () {
    [, $token] = makeShare($this->admin, $this->device);
    $this->admin->forceFill(['is_active' => false])->save();

    startShare($token)->assertNotFound();
});

it('rechecks the creator and device when a grant changes between token lookup and slot claim', function (string $change) {
    $owner = User::factory()->create();
    $this->device->forceFill(['user_id' => $owner->id])->save();
    [, $token] = makeShare($owner, $this->device);
    $role = Role::create(['name' => 'Viewer', 'permissions' => Role::normalizePermissions(['device' => 'r'])]);
    $changed = false;
    // The preflight check already passed. Simulate a handover or revocation
    // visible to the first locking read in the claim transaction.
    Event::listen(TransactionBeginning::class, function () use ($owner, $role, $change, &$changed) {
        if ($changed) {
            return;
        }
        $changed = true;
        match ($change) {
            'handover' => Device::whereKey($this->device->id)->update(['user_id' => $this->admin->id]),
            'disable' => User::whereKey($owner->id)->update(['is_active' => false]),
            'downgrade' => User::whereKey($owner->id)->update(['role_id' => $role->id]),
        };
    });

    startShare($token)->assertNotFound()->assertJsonPath('reason', 'link_invalid')->assertJsonMissingPath('client.signalToken');
    expect($changed)->toBeTrue()
        ->and(DeviceShareSession::count())->toBe(0)
        ->and(ConsoleAudit::where('action', 'device.share.open')->exists())->toBeFalse();
})->with(['handover', 'disable', 'downgrade']);

it('does not let an SSO-pending creator issue a new share ticket or renew a live one', function () {
    [$share, $token] = makeShare($this->admin, $this->device);
    $key = startShare($token)->assertOk()->json('session');
    User::whereKey($this->admin->id)->update(['oidc_status' => 'pending']);

    expect($share->fresh()->isUsable())->toBeFalse();
    startShare($token)->assertNotFound()->assertJsonPath('reason', 'link_invalid');
    pingShare($token, $key)->assertStatus(410)->assertJsonPath('reason', 'link_ended')
        ->assertJsonMissingPath('signal_token');
    expect(DeviceShareSession::sole()->ended_at)->not->toBeNull();
});

it('locks an unexpired viewer again before renewing a ticket', function (string $change) {
    [$share, $token] = makeShare($this->admin, $this->device);
    $key = startShare($token)->assertOk()->json('session');
    $viewer = DeviceShareSession::sole();
    $changed = false;
    Event::listen(TransactionBeginning::class, function () use ($viewer, $share, $change, &$changed) {
        if ($changed) {
            return;
        }
        $changed = true;
        match ($change) {
            'creator' => User::whereKey($this->admin->id)->update(['oidc_status' => 'pending']),
            'device' => Device::whereKey($this->device->id)->update(['deleted_at' => now()]),
            'share' => DeviceShare::whereKey($share->id)->update(['revoked_at' => now()]),
            'session' => DeviceShareSession::whereKey($viewer->id)->update(['ended_at' => now()]),
            'key' => DeviceShareSession::whereKey($viewer->id)->update(['key_hash' => hash('sha256', 'other')]),
        };
    });

    pingShare($token, $key)->assertStatus(410)->assertJsonPath('reason', 'link_ended')
        ->assertJsonMissingPath('signal_token')->assertJsonMissingPath('ws_relay_url');
    expect($changed)->toBeTrue();
    if ($change === 'key') {
        expect($viewer->refresh()->ended_at)->toBeNull();
    } else {
        expect($viewer->refresh()->ended_at)->not->toBeNull();
    }
})->with(['creator', 'device', 'share', 'session', 'key']);

it('holds the viewer limit, and a lapsed viewer does not come back over it', function () {
    [, $token] = makeShare($this->admin, $this->device);

    $first = startShare($token)->assertOk()->json('session');
    startShare($token)->assertStatus(409)->assertJsonPath('reason', 'link_full');

    // The first page stops pinging; its slot lapses and someone else takes it.
    Carbon::setTestNow(now()->addSeconds(DeviceShareSession::LIVE_SECONDS + 5));
    $second = startShare($token)->assertOk()->json('session');

    pingShare($token, $first)->assertStatus(410)->assertJsonPath('reason', 'link_full');
    pingShare($token, $second)->assertOk();
    Carbon::setTestNow();
});

it('lets a lapsed viewer back in when there is room', function () {
    [, $token] = makeShare($this->admin, $this->device);
    $session = startShare($token)->json('session');

    Carbon::setTestNow(now()->addSeconds(DeviceShareSession::LIVE_SECONDS + 5));
    pingShare($token, $session)->assertOk();
    expect(DeviceShareSession::query()->live()->count())->toBe(1);
    Carbon::setTestNow();
});

it('hands out a fresh ticket on every ping and 410 once the link ends', function () {
    [$share, $token] = makeShare($this->admin, $this->device);
    $session = startShare($token)->json('session');

    Carbon::setTestNow(now()->addSeconds(40));
    $ticket = boundTicket(pingShare($token, $session)->assertOk()->json('signal_token'));
    expect((int) $ticket['exp'])->toBe(time() + ServerLink::SHARE_TICKET_TTL_SECONDS)
        ->and($ticket['target'])->toBe('123456789');
    Carbon::setTestNow();

    Livewire::actingAs($this->admin)->test(DeviceShares::class, ['deviceId' => $this->device->id])->call('revoke', $share->id);
    app('auth')->forgetGuards();
    pingShare($token, $session)->assertStatus(410);
    // A session key does not work with another link's token.
    pingShare(str_repeat('b', 64), $session)->assertStatus(410);
});

it('frees the slot when the page closes', function () {
    [, $token] = makeShare($this->admin, $this->device);
    $session = startShare($token)->json('session');

    $this->postJson('/s/end', ['token' => $token, 'session' => $session])->assertOk();
    startShare($token)->assertOk();
});

it('is off entirely when share links are disabled', function () {
    [, $token] = makeShare($this->admin, $this->device);
    config(['idesk.share_links' => false]);

    $this->get('/s')->assertNotFound();
    startShare($token)->assertNotFound();
});

it('serves the share page without caching or framing', function () {
    $this->get('/s')->assertOk()
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('Referrer-Policy', 'no-referrer')
        ->assertSee('/rdclient/app.js', false)
        ->assertSee('<title>'.e(__('shares.page_title')).' — iDesk</title>', false)
        ->assertDontSee('document.title', false);
});

it('keeps the expiry when the share row is saved again', function () {
    [$share] = makeShare($this->admin, $this->device);
    $expires = $share->expires_at->getTimestamp();

    Carbon::setTestNow(now()->addMinutes(5));
    $share->forceFill(['last_used_at' => now()])->save();
    Carbon::setTestNow();

    expect($share->fresh()->expires_at->getTimestamp())->toBe($expires);
});

it('warns when the device strategy allows password logins only', function () {
    $warning = __('shares.password_only', ['option' => __('labels.strategy_opt_approve_mode')]);
    $card = fn () => Livewire::actingAs($this->admin)->test(DeviceShares::class, ['deviceId' => $this->device->id]);
    $card()->assertDontSee($warning);

    $strategy = Strategy::create(['name' => 'Locked', 'enabled' => true, 'options' => ['approve-mode' => 'password']]);
    $this->device->forceFill(['strategy_id_resolved' => $strategy->id])->saveQuietly();
    $card()->assertSee($warning);

    // What the device last confirmed wins over what it was told.
    $this->device->forceFill(['strategy_acked_options' => ['approve-mode' => 'password-click']])->saveQuietly();
    $card()->assertDontSee($warning);
});

it('ends open viewers on an identity change but accepts an equivalent UUID encoding', function () {
    [$share, $token] = makeShare($this->admin, $this->device);
    $key = startShare($token)->assertOk()->json('session');
    [$other] = makeShare($this->admin, $this->other);
    $this->device->update(['uuid' => base64_encode('u-1')]);
    expect($share->refresh()->revoked_at)->toBeNull();
    $this->device->update(['uuid' => 'a-new-device']);
    expect($share->refresh()->revoked_at)->not->toBeNull()
        ->and($share->sessions()->sole()->ended_at)->not->toBeNull()
        ->and($other->refresh()->revoked_at)->toBeNull();
    pingShare($token, $key)->assertStatus(410);
});

it('rechecks an already loaded link inside the slot lock', function (string $field) {
    [$stale] = makeShare($this->admin, $this->device);
    DeviceShare::whereKey($stale->id)->update([$field => now()->subMinute()]);
    $controller = app(\App\Http\Controllers\ShareController::class);
    $session = new DeviceShareSession(['key_hash' => hash('sha256', 'viewer'), 'last_seen_at' => now()]);
    expect((new ReflectionMethod($controller, 'claimSlot'))->invoke($controller, $stale, $session))->toBe('ended')
        ->and($stale->sessions()->count())->toBe(0);
})->with(['revoked_at', 'expires_at']);

it('denies a stale slot while its device is trashed without revoking a restorable link', function () {
    [$stale, $token] = makeShare($this->admin, $this->device);
    $stale->load('device');
    $this->device->delete();
    $controller = app(\App\Http\Controllers\ShareController::class);
    $session = new DeviceShareSession(['key_hash' => hash('sha256', 'viewer'), 'last_seen_at' => now()]);
    expect((new ReflectionMethod($controller, 'claimSlot'))->invoke($controller, $stale, $session))->toBe('ended')
        ->and($stale->sessions()->count())->toBe(0)
        ->and($stale->fresh()->revoked_at)->toBeNull();
    $this->device->restore();
    startShare($token)->assertOk();
});

it('pauses share polling for creation and the one-time link, resuming after dismissal', function () {
    $component = Livewire::actingAs($this->admin)->test(DeviceShares::class, ['deviceId' => $this->device->id])
        ->assertSeeHtml('wire:poll.10s')
        ->call('startCreate')->assertDontSeeHtml('wire:poll.10s')
        ->set('label', 'Help')->call('create')->assertHasNoErrors()
        ->assertDontSeeHtml('wire:poll.10s');
    $link = $component->viewData('newLink');
    $component->assertSee($link)->call('dismissLink')->assertDontSee($link)->assertSeeHtml('wire:poll.10s');
});
