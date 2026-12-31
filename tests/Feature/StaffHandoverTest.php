<?php

use App\Livewire\UserList;
use App\Models\AddressBook;
use App\Models\ApiToken;
use App\Models\ClientToken;
use App\Models\ConsoleAudit;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\DeviceShare;
use App\Models\GroupAccess;
use App\Models\OidcAuthRequest;
use App\Models\TrustedDevice;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\StaffHandover;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    $this->admin = User::factory()->admin()->create();
    $this->source = User::factory()->create();
    $this->next = User::factory()->create();
    $this->personal = AddressBook::personalFor($this->source);
    $this->shared = AddressBook::create([
        'name' => 'Operators', 'owner_user_id' => $this->source->id,
        'default_password_enc' => Crypt::encryptString('change me'),
    ]);
    $this->device = Device::create(['rustdesk_id' => '10101', 'uuid' => 'one', 'user_id' => $this->source->id]);
    $this->deleted = Device::create(['rustdesk_id' => '20202', 'uuid' => 'two', 'user_id' => $this->source->id]);
    $this->deleted->delete();
    $this->url = '/api/v1/users/'.$this->source->id;
    [, $plain] = ApiToken::issue($this->admin, 'Staff', array_fill_keys(['user', 'group', 'address_book', 'device'], 'rw'));
    $this->headers = ['Authorization' => 'Bearer '.$plain];
});

it('transfers all devices and shared books atomically while retaining the private view and logins', function () {
    ClientToken::issue($this->source);
    $this->postJson($this->url.'/handover', ['successor_id' => $this->next->id], $this->headers)
        ->assertOk()->assertJsonPath('data.devices', 2)->assertJsonPath('data.books', 1)
        ->assertJsonPath('data.from', $this->source->id)->assertJsonPath('data.to', $this->next->id)
        ->assertJsonPath('data.rotate_book_ids', [$this->shared->id])->assertDontSee('change me');
    expect($this->device->fresh()->user_id)->toBe($this->next->id)
        ->and(Device::onlyTrashed()->findOrFail($this->deleted->id)->user_id)->toBe($this->next->id)
        ->and($this->shared->fresh()->owner_user_id)->toBe($this->next->id)
        ->and($this->personal->fresh()->owner_user_id)->toBe($this->source->id)
        ->and($this->source->clientTokens()->count())->toBe(1)
        ->and(ConsoleAudit::where('action', 'device.transfer')->count())->toBe(2)
        ->and(ConsoleAudit::where('action', 'user.handover')->sole()->user_id)->toBe($this->admin->id);
});

it('rolls back transfer and revocation together if the final audit write fails', function () {
    [$token] = ClientToken::issue($this->source);
    ConsoleAudit::creating(function (ConsoleAudit $event) {
        if ($event->action === 'user.offboard') {
            throw new RuntimeException('abort after transfer');
        }
    });
    expect(fn () => StaffHandover::run($this->admin, $this->source->id, $this->next->id, true))
        ->toThrow(RuntimeException::class, 'abort after transfer');
    expect($this->device->fresh()->user_id)->toBe($this->source->id)
        ->and($this->shared->fresh()->owner_user_id)->toBe($this->source->id)
        ->and($this->source->fresh()->is_active)->toBeTrue()
        ->and($token->fresh())->not->toBeNull()
        ->and(ConsoleAudit::whereIn('action', ['device.transfer', 'user.handover'])->count())->toBe(0);
});

it('refuses self revocation, inactive successors and tokens without all required scopes', function () {
    $this->postJson('/api/v1/users/'.$this->admin->id.'/offboard', [], $this->headers)->assertForbidden();
    $this->next->update(['is_active' => false]);
    $this->postJson($this->url.'/offboard', ['successor_id' => $this->next->id], $this->headers)->assertUnprocessable();
    [, $limited] = ApiToken::issue($this->admin, 'User-only', ['user' => 'rw']);
    $this->postJson($this->url.'/offboard', [], ['Authorization' => 'Bearer '.$limited])->assertForbidden();
    expect($this->source->fresh()->is_active)->toBeTrue();
    Livewire::actingAs($this->source, 'web')->test(UserList::class)->assertForbidden();
});

it('revokes client and browser sessions, teams, links, automation and pending logins in one action', function () {
    $user = $this->source;
    [$token, $plain] = ClientToken::issue($user);
    [, $api] = ApiToken::issue($user, 'Old access', ['device' => 'r']);
    $version = $user->browser_session_version;
    $trusted = TrustedDevice::remember($user, request());
    DB::table('sessions')->insert(['id' => 'staff-old-session', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);
    $oidc = OidcAuthRequest::start([]);
    $oidc->forceFill(['user_id' => $user->id])->save();
    $team = UserGroup::create(['name' => 'Team']);
    $user->groups()->attach($team->id);
    $folder = DeviceGroup::create(['name' => 'Devices']);
    $user->deviceGroups()->attach($folder->id);
    GroupAccess::create(['accessor_type' => 'user', 'accessor_id' => $user->id,
        'target_type' => 'device_group', 'target_id' => $folder->id]);
    $other = AddressBook::create(['name' => 'Other', 'owner_user_id' => $this->admin->id]);
    $other->rules()->create(['permission' => 1, 'subject_type' => 'user', 'subject_id' => $user->id]);
    $other->rules()->create(['permission' => 1, 'subject_type' => 'group', 'subject_id' => $team->id]);
    $share = DeviceShare::create([
        'device_id' => $this->device->id, 'user_id' => $user->id, 'label' => 'Delegated',
        'token_hash' => DeviceShare::newToken()['hash'], 'max_viewers' => 1, 'expires_at' => now()->addHour(),
    ]);
    $this->postJson($this->url.'/offboard', [], $this->headers)->assertOk()
        ->assertJsonPath('data.offboarded', true)->assertJsonPath('data.rules', 1)
        ->assertJsonPath('data.shares', 1)->assertJsonPath('data.memberships', 2);
    $user->refresh();
    expect($user->is_active)->toBeFalse()
        ->and($this->device->fresh()->user_id)->toBe($user->id)
        ->and($user->browser_session_version)->not->toBe($version)
        ->and(DB::table('sessions')->where('id', 'staff-old-session')->exists())->toBeFalse()
        ->and($trusted->fresh())->toBeNull()->and($oidc->fresh())->toBeNull()
        ->and($token->fresh())->toBeNull()->and(ApiToken::findValid($api))->toBeNull()
        ->and($user->userGroupIds())->toBeEmpty()->and($user->accessibleDeviceGroupIds())->toBeEmpty()
        ->and($other->rules()->sole()->subject_type)->toBe('group')
        ->and($share->fresh()->revoked_at)->not->toBeNull()
        ->and(ConsoleAudit::where('action', 'user.offboard')->sole()->summary)->not->toContain('change me');
    Auth::forgetGuards();
    $this->postJson('/api/ab/shared/profiles', [], ['Authorization' => 'Bearer '.$plain])->assertUnauthorized();
});

it('allows the console administrator to hand over and revoke with a credential rotation reminder', function () {
    Livewire::actingAs($this->admin)->test(UserList::class)
        ->call('openHandover', $this->source->id)->set('successor_id', $this->next->id)
        ->set('offboard', true)->call('applyHandover')->assertHasNoErrors()
        ->assertSee('Operators')->assertDontSee('change me')->assertSet('staffId', null);
    expect($this->source->fresh()->is_active)->toBeFalse()
        ->and($this->shared->fresh()->owner_user_id)->toBe($this->next->id);
});
