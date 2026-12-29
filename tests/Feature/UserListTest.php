<?php

use App\Livewire\UserList;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;

it('renders the users page for an admin', function () {
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)
        ->get('/users')
        ->assertOk()
        ->assertSeeLivewire(UserList::class);
});

it('creates a user from the modal', function () {
    $admin = User::factory()->admin()->create();

    Livewire::actingAs($admin)
        ->test(UserList::class)
        ->call('create')
        ->assertSet('showModal', true)
        ->set('username', 'jdoe')
        ->set('name', 'Jane Doe')
        ->set('email', 'jane@example.com')
        ->set('is_admin', false)
        ->set('is_active', true)
        ->set('password', 'supersecret')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('showModal', false);

    $user = User::where('username', 'jdoe')->first();
    expect($user)->not->toBeNull()
        ->and($user->name)->toBe('Jane Doe')
        ->and($user->email)->toBe('jane@example.com')
        ->and($user->is_admin)->toBeFalse()
        ->and($user->is_active)->toBeTrue()
        ->and(Hash::check('supersecret', $user->password))->toBeTrue();
});

it('requires a password when creating a user', function () {
    $admin = User::factory()->admin()->create();

    Livewire::actingAs($admin)
        ->test(UserList::class)
        ->call('create')
        ->set('username', 'nopass')
        ->set('password', '')
        ->call('save')
        ->assertHasErrors(['password' => 'required']);
});

it('prevents deleting yourself', function () {
    $admin = User::factory()->admin()->create();

    Livewire::actingAs($admin)
        ->test(UserList::class)
        ->call('deleteUser', $admin->id);

    expect(User::find($admin->id))->not->toBeNull();
});

it('prevents disabling yourself', function () {
    $admin = User::factory()->admin()->create();

    Livewire::actingAs($admin)
        ->test(UserList::class)
        ->call('setActive', $admin->id, false);

    expect($admin->fresh()->is_active)->toBeTrue();
});

it('keeps the password when editing with a blank password', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create(['password' => 'original-pass']);
    $originalHash = $user->fresh()->getAuthPassword();

    Livewire::actingAs($admin)
        ->test(UserList::class)
        ->call('edit', $user->id)
        ->assertSet('editing', $user->id)
        ->assertSet('username', $user->username)
        ->assertSet('password', '')
        ->set('name', 'Renamed Person')
        ->call('save')
        ->assertHasNoErrors();

    $user->refresh();
    expect($user->name)->toBe('Renamed Person')
        ->and($user->getAuthPassword())->toBe($originalHash)
        ->and(Hash::check('original-pass', $user->password))->toBeTrue();
});

it('force logout revokes client tokens, sessions and remember token', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create(['remember_token' => 'old-remember']);
    \App\Models\ClientToken::create([
        'user_id' => $user->id,
        'token' => 'tok-123',
        'device_id' => '111222333',
        'device_uuid' => 'uuid-1',
    ]);
    \Illuminate\Support\Facades\DB::table('sessions')->insert([
        'id' => 'sess-1', 'user_id' => $user->id, 'ip_address' => '127.0.0.1',
        'user_agent' => 't', 'payload' => base64_encode('x'), 'last_activity' => time(),
    ]);

    Livewire::actingAs($admin)->test(UserList::class)->call('forceLogout', $user->id);

    expect(\App\Models\ClientToken::where('user_id', $user->id)->count())->toBe(0)
        ->and(\Illuminate\Support\Facades\DB::table('sessions')->where('user_id', $user->id)->count())->toBe(0)
        ->and($user->fresh()->remember_token)->not->toBe('old-remember');
});

it('disabling a user revokes access immediately', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create();
    \App\Models\ClientToken::create([
        'user_id' => $user->id, 'token' => 'tok-456',
        'device_id' => '444555666', 'device_uuid' => 'uuid-2',
    ]);

    $list = Livewire::actingAs($admin)->test(UserList::class);
    $list->call('setActive', $user->id, false, $list->viewData('activeVersions')[$user->id])->assertHasNoErrors();

    expect($user->fresh()->is_active)->toBeFalse()
        ->and(\App\Models\ClientToken::where('user_id', $user->id)->count())->toBe(0);
});

it('re-enabling a user does not touch tokens', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create(['is_active' => false]);

    $list = Livewire::actingAs($admin)->test(UserList::class);
    $list->call('setActive', $user->id, true, $list->viewData('activeVersions')[$user->id])->assertHasNoErrors();

    expect($user->fresh()->is_active)->toBeTrue();
});

it('treats duplicate disables from two open lists as a single revocation', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create();
    $first = Livewire::actingAs($admin)->test(UserList::class);
    $second = Livewire::actingAs($admin)->test(UserList::class);
    $version = $second->viewData('activeVersions')[$user->id];
    $first->call('setActive', $user->id, false, $version)->assertHasNoErrors();
    $revoked = $user->fresh()->browser_session_version;
    $second->call('setActive', $user->id, false, $version)->assertHasNoErrors();
    expect($user->fresh()->is_active)->toBeFalse()
        ->and($user->fresh()->browser_session_version)->toBe($revoked)
        ->and(\App\Models\ConsoleAudit::where('action', 'user.disable')->count())->toBe(1);
});

it('will not replay a stale enable after offboarding an already disabled account', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create(['is_active' => false]);
    $list = Livewire::actingAs($admin)->test(UserList::class);
    $version = $list->viewData('activeVersions')[$user->id];
    \App\Services\StaffHandover::run($admin, $user->id, null, true);
    $list->call('setActive', $user->id, true, $version)->assertHasErrors('activation');
    $list->call('setActive', $user->id, true)->assertHasErrors('activation');
    $list->call('setActive', $user->id, false, $version)->assertHasNoErrors();
    expect($user->fresh()->is_active)->toBeFalse()
        ->and(\App\Models\ConsoleAudit::where('action', 'user.enable')->exists())->toBeFalse();
});

it('kicks a disabled user out of a live console session', function () {
    $user = User::factory()->create();
    $this->actingAs($user)->get('/')->assertOk();

    $user->update(['is_active' => false]);

    $this->actingAs($user)->get('/')
        ->assertRedirect(route('login'));
    $this->assertGuest();
});

it('cannot force logout yourself', function () {
    $admin = User::factory()->admin()->create(['remember_token' => 'keep-me']);

    Livewire::actingAs($admin)->test(UserList::class)->call('forceLogout', $admin->id);

    expect($admin->fresh()->remember_token)->toBe('keep-me');
});

it('bulk-assigns selected devices to a user and releases the rest', function () {
    $admin = User::factory()->admin()->create();
    $target = User::factory()->create();
    $other = User::factory()->create();

    $keep = \App\Models\Device::create(['rustdesk_id' => '100000001', 'uuid' => 'u1']);
    $add = \App\Models\Device::create(['rustdesk_id' => '100000002', 'uuid' => 'u2']);
    // Currently owned by target but NOT reselected -> should be released.
    $drop = \App\Models\Device::create(['rustdesk_id' => '100000003', 'uuid' => 'u3', 'user_id' => $target->id]);

    \Livewire\Livewire::actingAs($admin)
        ->test(\App\Livewire\UserList::class)
        ->call('openAssign', $target->id)
        ->set('assignDeviceIds', [$keep->id, $add->id])
        ->call('saveAssign');

    expect($keep->fresh()->user_id)->toBe($target->id)
        ->and($add->fresh()->user_id)->toBe($target->id)
        ->and($drop->fresh()->user_id)->toBeNull()
        ->and(\App\Models\ConsoleAudit::where('action', 'user.assign-devices')->count())->toBe(1);
});

it('preselects the devices a user already owns when opening assign', function () {
    $admin = User::factory()->admin()->create();
    $target = User::factory()->create();
    $owned = \App\Models\Device::create(['rustdesk_id' => '100000004', 'uuid' => 'u4', 'user_id' => $target->id]);
    \App\Models\Device::create(['rustdesk_id' => '100000005', 'uuid' => 'u5']);

    \Livewire\Livewire::actingAs($admin)
        ->test(\App\Livewire\UserList::class)
        ->call('openAssign', $target->id)
        ->assertSet('assignDeviceIds', [$owned->id]);
});

it('refuses demotion and deactivation of the last approved active super-admin', function () {
    $admin = User::factory()->admin()->create();
    User::factory()->admin()->create(['is_active' => false]);
    User::factory()->admin()->create()->forceFill(['oidc_status' => 'pending'])->save();
    foreach (['is_admin', 'is_active'] as $field) {
        Livewire::actingAs($admin)->test(UserList::class)->call('edit', $admin->id)
            ->set($field, false)->call('save')->assertHasErrors('is_admin');
    }
    expect($admin->fresh()->is_admin)->toBeTrue()->and($admin->fresh()->is_active)->toBeTrue();
});

it('rejects an editor left open during offboarding and a same-second membership change', function () {
    $admin = User::factory()->admin()->create();
    $target = User::factory()->create();
    $editor = Livewire::actingAs($admin)->test(UserList::class)->call('edit', $target->id);
    $target->deviceGroups()->attach(\App\Models\DeviceGroup::create(['name' => 'new grant'])->id);
    $editor->call('save')->assertHasErrors('username');
    expect($target->deviceGroups()->count())->toBe(1);

    $editor->call('edit', $target->id);
    \App\Services\StaffHandover::run($admin, $target->id, null, true);
    $editor->call('save')->assertHasErrors('username');
    expect($target->fresh()->is_active)->toBeFalse()->and($target->deviceGroups()->count())->toBe(0);
});

it('invalidates browser logins on demotion and on a role change', function () {
    $admin = User::factory()->admin()->create();
    $target = User::factory()->admin()->create();
    $role = \App\Models\Role::create(['name' => 'Reader', 'permissions' => ['device' => 'r']]);
    $editor = Livewire::actingAs($admin)->test(UserList::class);
    $editor->call('edit', $target->id)->set('is_admin', false)->call('save')->assertHasNoErrors();
    $version = $target->fresh()->browser_session_version;
    expect($version)->not->toBe($target->browser_session_version);
    $editor->call('edit', $target->id)->set('role_id', $role->id)->call('save')->assertHasNoErrors();
    expect($target->fresh()->browser_session_version)->not->toBe($version);
});

it('ends API access and guest links and viewers on forced logout or disable', function (string $action) {
    $admin = User::factory()->admin()->create();
    $target = User::factory()->create();
    [$token] = \App\Models\ApiToken::issue($target, 'Old', ['device' => 'r']);
    $device = \App\Models\Device::create(['rustdesk_id' => '123450001', 'uuid' => 'logout', 'user_id' => $target->id]);
    $share = \App\Models\DeviceShare::create([
        'user_id' => $target->id, 'device_id' => $device->id, 'label' => 'Guest',
        'token_hash' => \App\Models\DeviceShare::newToken()['hash'], 'max_viewers' => 1, 'expires_at' => now()->addHour(),
    ]);
    $viewer = $share->sessions()->create([
        'key_hash' => hash('sha256', 'old-session'), 'started_at' => now(), 'last_seen_at' => now(),
        'ip' => '127.0.0.1', 'user_agent' => 'Guest',
    ]);
    $list = Livewire::actingAs($admin)->test(UserList::class);
    $args = $action === 'setActive' ? [false, $list->viewData('activeVersions')[$target->id]] : [];
    $list->call($action, $target->id, ...$args)->assertHasNoErrors();
    expect($token->fresh())->toBeNull()->and($share->fresh()->revoked_at)->not->toBeNull()
        ->and($viewer->fresh()->ended_at)->not->toBeNull();
})->with(['logout' => ['forceLogout'], 'disable' => ['setActive']]);
