<?php

/**
 * Admin automation REST API (PLAN B1): guard, permission matrix, and one happy
 * + one denied path per endpoint group. Envelope: {code,data,message}.
 */

use App\Models\AddressBook;
use App\Models\AddressBookEntry;
use App\Models\AddressBookRule;
use App\Models\ApiToken;
use App\Models\AuditConnection;
use App\Models\ConsoleAudit;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Role;
use App\Models\Tag;
use App\Models\TrustedDevice;
use App\Models\User;
use App\Models\UserGroup;
use Illuminate\Support\Facades\DB;

/** Create a token with the given permission matrix; return the plaintext. */
function apiTokenPlain(array $perms = [], ?User $creator = null): string
{
    $creator ??= User::factory()->admin()->create();
    [, $plain] = ApiToken::issue($creator, 'test-'.uniqid(), $perms);

    return $plain;
}

function apiHeaders(string $plain): array
{
    return ['Authorization' => "Bearer {$plain}", 'Accept' => 'application/json'];
}

function apiMakeDevice(array $attrs = []): Device
{
    static $n = 0;
    $n++;

    return Device::create(array_merge([
        'rustdesk_id' => (string) (100000000 + $n),
        'uuid' => 'uuid-'.$n,
        'hostname' => 'host-'.$n,
        'os' => 'Windows 10',
        'username' => 'u',
        'version' => '1.4.2',
    ], $attrs));
}

// ------------------------------------------------------------------ guard ---

it('rejects admin-api requests with no bearer token', function () {
    $this->getJson('/api/v1/users')->assertUnauthorized();
});

it('rejects an unknown bearer token', function () {
    $this->getJson('/api/v1/users', ['Authorization' => 'Bearer cdk_nope'])
        ->assertUnauthorized();
});

it('accepts the original bearer of a legacy token without replacing its prefix', function () {
    $legacy = 'cdk_'.\Illuminate\Support\Str::random(40);
    $token = ApiToken::create([
        'name' => 'legacy',
        'user_id' => User::factory()->admin()->create()->id,
        'token_hash' => hash('sha256', $legacy),
        'token_prefix' => substr($legacy, 0, 12),
        'permissions' => ['user' => 'r'],
        'is_active' => true,
    ]);

    $this->getJson('/api/v1/users', apiHeaders($legacy))->assertOk();
    expect($token->refresh()->token_prefix)->toBe(substr($legacy, 0, 12))
        ->and(ApiToken::findValid('idk_'.substr($legacy, 4)))->toBeNull();

    $token->update(['is_active' => false]);
    expect(ApiToken::findValid($legacy))->toBeNull();
});

it('rejects a revoked (inactive) token', function () {
    $creator = User::factory()->admin()->create();
    [$token, $plain] = ApiToken::issue($creator, 'revoked', ['user' => 'r']);
    $token->update(['is_active' => false]);

    $this->getJson('/api/v1/users', apiHeaders($plain))->assertUnauthorized();
});

it('rejects an expired token', function () {
    $creator = User::factory()->admin()->create();
    [, $plain] = ApiToken::issue($creator, 'exp', ['user' => 'r'], now()->subDay());

    $this->getJson('/api/v1/users', apiHeaders($plain))->assertUnauthorized();
});

it('rejects a token whose creator is disabled', function () {
    $creator = User::factory()->admin()->create();
    [, $plain] = ApiToken::issue($creator, 'orphan', ['user' => 'r']);
    $creator->update(['is_active' => false]);

    $this->getJson('/api/v1/users', apiHeaders($plain))->assertUnauthorized();
});

it('stamps last_used_at on a successful authenticated call', function () {
    $creator = User::factory()->admin()->create();
    [$token, $plain] = ApiToken::issue($creator, 'used', ['user' => 'r']);
    expect($token->last_used_at)->toBeNull();

    $this->getJson('/api/v1/users', apiHeaders($plain))->assertOk();

    expect($token->fresh()->last_used_at)->not->toBeNull();
});

// ----------------------------------------------------- permission matrix ---

it('ranks permission levels so rw covers r but r does not cover rw', function () {
    $creator = User::factory()->admin()->create();
    [$rw] = ApiToken::issue($creator, 'rw', ['device' => 'rw']);
    [$r] = ApiToken::issue($creator, 'r', ['device' => 'r']);
    [$none] = ApiToken::issue($creator, 'none', ['device' => 'none']);

    expect($rw->allows('device', 'r'))->toBeTrue()
        ->and($rw->allows('device', 'rw'))->toBeTrue()
        ->and($r->allows('device', 'r'))->toBeTrue()
        ->and($r->allows('device', 'rw'))->toBeFalse()
        ->and($none->allows('device', 'r'))->toBeFalse();
});

it('normalizes an unknown or partial permission map to none defaults', function () {
    $perms = ApiToken::normalizePermissions(['device' => 'rw', 'bogus' => 'rw']);

    expect($perms)->toHaveKeys(ApiToken::RESOURCES)
        ->and($perms['device'])->toBe('rw')
        ->and($perms['user'])->toBe('none')
        ->and($perms)->not->toHaveKey('bogus');
});

it('read token can GET but a write is forbidden with a 403 envelope', function () {
    $plain = apiTokenPlain(['user' => 'r']);

    $this->getJson('/api/v1/users', apiHeaders($plain))->assertOk();

    $this->postJson('/api/v1/users', [
        'username' => 'nope', 'password' => 'password123',
    ], apiHeaders($plain))
        ->assertForbidden()
        ->assertJsonPath('code', 403);
});

it('a token with none on a resource cannot even read it', function () {
    $plain = apiTokenPlain(['device' => 'rw']); // user = none

    $this->getJson('/api/v1/users', apiHeaders($plain))->assertForbidden();
});

// -------------------------------------------------------------- users -------

it('lists and creates users (happy) and denies create without rw', function () {
    User::factory()->create(['username' => 'findme']);
    $rw = apiTokenPlain(['user' => 'rw']);

    $this->getJson('/api/v1/users?name=findme', apiHeaders($rw))
        ->assertOk()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.0.username', 'findme');

    $this->postJson('/api/v1/users', [
        'username' => 'api-created', 'password' => 'password123', 'is_admin' => false,
    ], apiHeaders($rw))
        ->assertCreated()
        ->assertJsonPath('data.username', 'api-created');

    expect(User::where('username', 'api-created')->exists())->toBeTrue();

    // denied: read-only token
    $r = apiTokenPlain(['user' => 'r']);
    $this->postJson('/api/v1/users', [
        'username' => 'blocked', 'password' => 'password123',
    ], apiHeaders($r))->assertForbidden();
});

it('enables, disables, force-logs-out and deletes users', function () {
    $rw = apiTokenPlain(['user' => 'rw']);
    $user = User::factory()->create(['is_active' => true]);

    $this->postJson("/api/v1/users/{$user->id}/disable", [], apiHeaders($rw))->assertOk();
    expect($user->fresh()->is_active)->toBeFalse();
    $disabledVersion = $user->fresh()->browser_session_version;
    expect($disabledVersion)->toHaveLength(32);

    $this->postJson("/api/v1/users/{$user->id}/enable", [], apiHeaders($rw))->assertOk();
    expect($user->fresh()->is_active)->toBeTrue();

    $this->postJson("/api/v1/users/{$user->id}/force-logout", [], apiHeaders($rw))->assertOk();
    expect($user->fresh()->browser_session_version)->not->toBe($disabledVersion);

    $this->deleteJson("/api/v1/users/{$user->id}", [], apiHeaders($rw))->assertOk();
    expect(User::find($user->id))->toBeNull();
});

/*
 * Force-logout and disable must mean the same thing scripted as they do clicked
 * (PLAN A3 + D1). A trusted browser skips the emailed sign-in code, so leaving
 * that row behind lets a stolen laptop sign straight back in — the console path
 * deletes it, and the API path has to as well.
 */
it('drops trusted browsers on force-logout and on disable, like the console does', function () {
    $rw = apiTokenPlain(['user' => 'rw']);

    $user = User::factory()->create(['is_active' => true]);
    TrustedDevice::create([
        'user_id' => $user->id,
        'token_hash' => hash('sha256', 'stolen-laptop'),
        'label' => 'Chrome on the stolen laptop',
        'expires_at' => now()->addDays(30),
    ]);

    $this->postJson("/api/v1/users/{$user->id}/force-logout", [], apiHeaders($rw))->assertOk();

    expect(TrustedDevice::where('user_id', $user->id)->count())->toBe(0);

    // Same for disable, which revokes everything as a side effect.
    $other = User::factory()->create(['is_active' => true]);
    TrustedDevice::create([
        'user_id' => $other->id,
        'token_hash' => hash('sha256', 'another-browser'),
        'label' => 'Firefox',
        'expires_at' => now()->addDays(30),
    ]);

    $this->postJson("/api/v1/users/{$other->id}/disable", [], apiHeaders($rw))->assertOk();

    expect(TrustedDevice::where('user_id', $other->id)->count())->toBe(0);
});

// ------------------------------------------------------------ devices -------

it('lists, views and denies device writes without rw', function () {
    $device = apiMakeDevice(['alias' => 'reception-pc']);
    $r = apiTokenPlain(['device' => 'r']);

    $this->getJson('/api/v1/devices?name=reception', apiHeaders($r))
        ->assertOk()
        ->assertJsonPath('data.0.alias', 'reception-pc');

    $this->getJson("/api/v1/devices/{$device->id}", apiHeaders($r))
        ->assertOk()
        ->assertJsonPath('data.rustdesk_id', $device->rustdesk_id);

    // denied: read token cannot disable
    $this->postJson("/api/v1/devices/{$device->id}/disable", [], apiHeaders($r))
        ->assertForbidden();
});

it('carries the full device inventory in API payloads (issue #16)', function () {
    apiMakeDevice([
        'alias' => 'inventory-pc',
        'cpu' => 'AMD Ryzen 7 5800X, 8 cores',
        'memory' => '32 GB',
        'last_online_ip' => '198.51.100.7',
    ]);
    $r = apiTokenPlain(['device' => 'r']);

    $this->getJson('/api/v1/devices?name=inventory', apiHeaders($r))
        ->assertOk()
        ->assertJsonPath('data.0.cpu', 'AMD Ryzen 7 5800X, 8 cores')
        ->assertJsonPath('data.0.memory', '32 GB')
        ->assertJsonPath('data.0.last_online_ip', '198.51.100.7')
        ->assertJsonPath('data.0.status', 'active')
        ->assertJsonStructure(['data' => [0 => ['created_at', 'updated_at', 'note']]]);
});

it('locks explicit bind transfer and unbind to the owner shown to the operator', function () {
    $admin = User::factory()->admin()->create();
    $headers = apiHeaders(apiTokenPlain(['device' => 'rw'], $admin));
    $device = apiMakeDevice();
    $a = User::factory()->create();
    $b = User::factory()->create();
    $inactive = User::factory()->create(['is_active' => false]);
    $uri = "/api/v1/devices/{$device->id}";
    $this->postJson($uri.'/bind', ['user_id' => $a->id], apiHeaders(apiTokenPlain(['device' => 'r'])))->assertForbidden();
    $this->postJson($uri.'/bind', ['user_id' => $a->id, 'user_name' => $b->username], $headers)->assertStatus(422);
    $this->postJson($uri.'/bind', ['user_id' => $inactive->id], $headers)->assertStatus(422);
    $this->postJson($uri.'/transfer', ['user_id' => $b->id], $headers)->assertConflict();
    $this->postJson($uri.'/bind', ['user_id' => $a->id], $headers)->assertOk();
    $this->postJson($uri.'/bind', ['user_id' => $b->id], $headers)->assertConflict();
    $this->postJson($uri.'/transfer', ['user_id' => $b->id, 'expected_user_id' => $a->id], $headers)->assertOk();
    $this->postJson($uri.'/unbind', ['expected_user_id' => $a->id], $headers)->assertConflict();
    expect($device->fresh()->user_id)->toBe($b->id);
    $this->postJson($uri.'/unbind', ['expected_user_id' => $b->id], $headers)->assertOk();
    $actions = ConsoleAudit::where('user_id', $admin->id)->where('target_type', 'device')
        ->where('target_id', $device->rustdesk_id)->orderBy('id')->get();
    expect($device->fresh()->user_id)->toBeNull()
        ->and($actions->pluck('action')->all())->toBe(['device.bind', 'device.transfer', 'device.unbind'])
        ->and($actions[1]->summary)->toContain($a->id.' -> '.$b->id);
});

it('checks the new owner before loading the device in the assignment transaction', function () {
    $headers = apiHeaders(apiTokenPlain(['device' => 'rw']));
    $owner = User::factory()->create();
    $device = apiMakeDevice();
    $level = DB::transactionLevel();
    $reads = [];
    User::retrieved(function (User $row) use ($owner, $level, &$reads) {
        if ($row->is($owner) && DB::transactionLevel() > $level) {
            $reads[] = 'owner';
        }
    });
    Device::retrieved(function (Device $row) use ($device, $level, &$reads) {
        if ($row->is($device) && DB::transactionLevel() > $level) {
            $reads[] = 'device';
        }
    });

    $this->postJson("/api/v1/devices/{$device->id}/bind", ['user_id' => $owner->id], $headers)->assertOk();
    expect(array_slice($reads, 0, 2))->toBe(['owner', 'device'])
        ->and($device->fresh()->user_id)->toBe($owner->id);
});

it('assigns a device to a user and a device group', function () {
    $rw = apiTokenPlain(['device' => 'rw']);
    $device = apiMakeDevice();
    $owner = User::factory()->create(['username' => 'owner-x']);
    $group = DeviceGroup::create(['name' => 'Warehouse']);

    $this->postJson("/api/v1/devices/{$device->id}/assign", [
        'user_name' => 'owner-x', 'device_group_name' => 'Warehouse',
    ], apiHeaders($rw))->assertOk();

    $device->refresh();
    expect($device->user_id)->toBe($owner->id)
        ->and($device->device_group_id)->toBe($group->id);
});

it('disables (soft-deletes) then re-enables a device', function () {
    $rw = apiTokenPlain(['device' => 'rw']);
    $device = apiMakeDevice();

    $this->postJson("/api/v1/devices/{$device->id}/disable", [], apiHeaders($rw))->assertOk();
    expect(Device::find($device->id))->toBeNull()
        ->and(Device::withTrashed()->find($device->id)->trashed())->toBeTrue();

    $this->postJson("/api/v1/devices/{$device->id}/enable", [], apiHeaders($rw))->assertOk();
    expect(Device::find($device->id))->not->toBeNull();
});

// -------------------------------------------------------- user groups -------

it('creates a user group and manages membership (happy) and denies without rw', function () {
    $rw = apiTokenPlain(['group' => 'rw', 'user' => 'rw']);
    $user = User::factory()->create();

    $id = $this->postJson('/api/v1/user-groups', ['name' => 'Support'], apiHeaders($rw))
        ->assertCreated()->assertJsonPath('data.users_count', 0)->json('data.id');

    $this->postJson("/api/v1/user-groups/{$id}/members", ['user_id' => $user->id], apiHeaders($rw))
        ->assertOk();
    expect(UserGroup::find($id)->users()->count())->toBe(1);

    $this->deleteJson("/api/v1/user-groups/{$id}/members", ['user_id' => $user->id], apiHeaders($rw))
        ->assertOk();
    expect(UserGroup::find($id)->users()->count())->toBe(0);

    // denied
    $r = apiTokenPlain(['group' => 'r']);
    $this->postJson('/api/v1/user-groups', ['name' => 'Nope'], apiHeaders($r))->assertForbidden();
});

it('requires authority over every shared book when a delegate changes group membership', function () {
    $rights = ['token' => 'rw', 'group' => 'rw', 'user' => 'rw', 'address_book' => 'rw'];
    $role = Role::create(['name' => 'Group manager', 'permissions' => Role::normalizePermissions($rights)]);
    $actor = User::factory()->create(['role_id' => $role->id]);
    $member = User::factory()->create();
    $group = UserGroup::create(['name' => 'Project']);
    // Visibility alone must not confer authority to grant the group's books.
    $group->users()->attach($actor->id);
    $mine = AddressBook::create(['name' => 'Mine', 'owner_user_id' => $actor->id]);
    $other = AddressBook::create(['name' => 'Other', 'owner_user_id' => $member->id]);
    foreach ([$mine, $other] as $book) {
        $book->rules()->create([
            'subject_type' => 'group', 'subject_id' => $group->id, 'permission' => AddressBookRule::PERM_READ,
        ]);
    }
    $grant = $other->rules()->create([
        'subject_type' => 'user', 'subject_id' => $actor->id, 'permission' => AddressBookRule::PERM_READ_WRITE,
    ]);
    $url = "/api/v1/user-groups/{$group->id}/members";
    $body = ['user_id' => $member->id];
    $headers = apiHeaders(apiTokenPlain($rights, $actor));
    $limited = apiHeaders(apiTokenPlain(['group' => 'rw', 'user' => 'rw'], $actor));

    $this->postJson($url, $body, $headers)->assertForbidden();
    $grant->update(['permission' => AddressBookRule::PERM_FULL]);
    $this->postJson($url, $body, $headers)->assertForbidden();
    $adminWithoutBooks = apiHeaders(apiTokenPlain(['group' => 'rw', 'user' => 'rw']));
    $this->postJson($url, $body, $adminWithoutBooks)->assertForbidden();
    $grant->update(['can_delegate' => true]);
    $this->postJson($url, $body, $limited)->assertForbidden();
    expect($member->userGroupIds())->toBe([]);
    $this->postJson($url, $body, $headers)->assertOk();
    $grant->delete();
    $this->deleteJson($url, $body, $headers)->assertForbidden();
    expect($member->userGroupIds())->toBe([$group->id]);
});

it('retains delegated group creators and requires both user write grants to change other members', function () {
    $rights = ['token' => 'rw', 'group' => 'rw', 'user' => 'rw'];
    $role = Role::create(['name' => 'Group editor', 'permissions' => Role::normalizePermissions($rights)]);
    $actor = User::factory()->create(['role_id' => $role->id]);
    $member = User::factory()->create();
    $full = apiHeaders(apiTokenPlain($rights, $actor));
    $read = apiHeaders(apiTokenPlain(['group' => 'rw', 'user' => 'r'], $actor));
    $groups = apiHeaders(apiTokenPlain(['group' => 'rw'], $actor));
    $url = '/api/v1/user-groups';
    $id = $this->postJson($url, ['name' => 'Created by delegate'], $groups)
        ->assertCreated()->assertJsonPath('data.users_count', 1)->json('data.id');
    expect($actor->userGroupIds())->toBe([$id]);
    $this->getJson("$url/$id", $groups)->assertOk()->assertJsonMissingPath('data.members');
    $this->getJson("$url/$id", $read)->assertOk()->assertJsonPath('data.members.0.id', $actor->id);
    $members = "$url/$id/members";
    $this->postJson($members, ['user_id' => $member->id], $read)->assertForbidden();
    expect($member->userGroupIds())->toBe([]);
    $this->postJson($members, ['user_name' => $member->username], $full)->assertOk()->assertJsonCount(2, 'data.members');
    $this->deleteJson($members, ['user_id' => $member->id], $groups)->assertForbidden();

    $role->update(['permissions' => Role::normalizePermissions(['user' => 'r'] + $rights)]);
    $this->deleteJson($members, ['user_name' => $member->username], $full)->assertForbidden();
    $this->postJson($members, ['user_id' => User::factory()->create()->id], $full)->assertForbidden();
    expect($member->userGroupIds())->toBe([$id]);
    $role->update(['permissions' => Role::normalizePermissions($rights)]);
    $this->deleteJson($members, ['user_id' => $member->id], $full)->assertOk();
    expect($member->userGroupIds())->toBe([]);
});

// ------------------------------------------------------ device groups -------

it('creates a device group and adds a device member (happy) and denies without rw', function () {
    $rw = apiTokenPlain(['group' => 'rw', 'device' => 'rw']);
    $device = apiMakeDevice();

    $id = $this->postJson('/api/v1/device-groups', ['name' => 'Kiosks'], apiHeaders($rw))
        ->assertCreated()->json('data.id');

    $limited = apiHeaders(apiTokenPlain(['group' => 'rw']));
    $this->postJson("/api/v1/device-groups/{$id}/members", ['device_id' => $device->id], $limited)->assertForbidden();
    $this->postJson("/api/v1/device-groups/{$id}/members", ['device_id' => $device->id], apiHeaders($rw))
        ->assertOk();
    $this->deleteJson("/api/v1/device-groups/{$id}/members", ['device_id' => $device->id], $limited)->assertForbidden();
    expect($device->fresh()->device_group_id)->toBe($id);
    $this->deleteJson("/api/v1/device-groups/{$id}/members", ['device_id' => $device->id], apiHeaders($rw))->assertOk();
    expect($device->fresh()->device_group_id)->toBeNull();

    // read token denied
    $r = apiTokenPlain(['group' => 'r']);
    $this->getJson('/api/v1/device-groups', apiHeaders($r))->assertOk();
    $this->postJson('/api/v1/device-groups', ['name' => 'X'], apiHeaders($r))->assertForbidden();
});

it('limits device group details and membership responses to readable approved devices', function () {
    $rights = ['token' => 'rw', 'group' => 'rw', 'device' => 'rw'];
    $role = Role::create(['name' => 'Fleet editor', 'permissions' => Role::normalizePermissions($rights)]);
    $actor = User::factory()->create(['role_id' => $role->id]);
    $group = DeviceGroup::create(['name' => 'Fleet']);
    $actor->deviceGroups()->attach($group->id);
    $inside = apiMakeDevice(['device_group_id' => $group->id]);
    $pending = apiMakeDevice(['device_group_id' => $group->id, 'status' => Device::STATUS_PENDING]);
    $mine = apiMakeDevice(['user_id' => $actor->id]);
    $outside = apiMakeDevice();
    $full = apiHeaders(apiTokenPlain($rights, $actor));
    $read = apiHeaders(apiTokenPlain(['group' => 'r', 'device' => 'r'], $actor));
    $groups = apiHeaders(apiTokenPlain(['group' => 'rw'], $actor));
    $url = "/api/v1/device-groups/{$group->id}";

    $this->getJson($url, $groups)->assertOk()->assertJsonMissingPath('data.devices');
    $this->getJson($url, $read)->assertOk()->assertJsonCount(1, 'data.devices')
        ->assertJsonPath('data.devices_count', 1)->assertJsonPath('data.devices.0.id', $inside->id);
    foreach ([$outside, $pending] as $hidden) {
        $this->postJson("$url/members", ['device_id' => $hidden->id], $full)->assertNotFound();
    }
    $added = $this->postJson("$url/members", ['device_id' => $mine->id], $full)
        ->assertOk()->assertJsonPath('data.devices_count', 2)->json('data.devices');
    expect(array_column($added, 'id'))->toEqualCanonicalizing([$inside->id, $mine->id]);
    $this->getJson('/api/v1/device-groups', $full)->assertOk()->assertJsonPath('data.0.devices_count', 2);
    unset($rights['device']);
    $role->update(['permissions' => Role::normalizePermissions($rights)]);
    $this->getJson($url, $full)->assertOk()->assertJsonMissingPath('data.devices');
    $this->postJson("$url/members", ['device_id' => $mine->id], $full)->assertForbidden();
});

// ------------------------------------------------------ address books -------

it('CRUDs address books, peers, tags and rules (happy) and denies without rw', function () {
    $rw = apiTokenPlain(['address_book' => 'rw']);

    $abId = $this->postJson('/api/v1/address-books', ['name' => 'Shared AB'], apiHeaders($rw))
        ->assertCreated()->json('data.id');

    // peer
    $this->postJson("/api/v1/address-books/{$abId}/peers", [
        'rustdesk_id' => '900900900', 'alias' => 'server1', 'note' => 'Rack 3',
    ], apiHeaders($rw))->assertCreated()->assertJsonPath('data.note', 'Rack 3');
    expect(AddressBookEntry::where('address_book_id', $abId)->count())->toBe(1);

    // tag
    $this->postJson("/api/v1/address-books/{$abId}/tags", [
        'name' => 'prod', 'color' => '#ff0000',
    ], apiHeaders($rw))->assertCreated()->assertJsonPath('data.color', '#FF0000');
    expect(Tag::where('address_book_id', $abId)->count())->toBe(1)
        // stored as the client's u32 ARGB, not the string (500 on MySQL)
        ->and((int) Tag::where('address_book_id', $abId)->value('color'))->toBe(0xFFFF0000);
    $this->getJson("/api/v1/address-books/{$abId}/tags", apiHeaders($rw))
        ->assertOk()->assertJsonPath('data.0.color', '#FF0000');
    $this->postJson("/api/v1/address-books/{$abId}/tags", ['name' => 'bad', 'color' => 'red'], apiHeaders($rw))
        ->assertUnprocessable();
    $tags = "/api/v1/address-books/{$abId}/tags";
    $tagId = Tag::where('address_book_id', $abId)->value('id');
    $tooLong = ['name' => str_repeat('界', 65)];
    $this->postJson($tags, $tooLong, apiHeaders($rw))->assertUnprocessable();
    $this->postJson($tags, ['name' => 'prod'], apiHeaders($rw))->assertUnprocessable();
    $this->putJson("$tags/$tagId", $tooLong, apiHeaders($rw))->assertUnprocessable();
    $this->putJson("$tags/$tagId", ['name' => 'prod'], apiHeaders($rw))->assertOk();

    // rule
    $this->postJson("/api/v1/address-books/{$abId}/rules", [
        'subject_type' => 'everyone', 'permission' => AddressBookRule::PERM_READ,
    ], apiHeaders($rw))->assertCreated();
    expect(AddressBookRule::where('address_book_id', $abId)->count())->toBe(1);

    $this->getJson("/api/v1/address-books/{$abId}/peers", apiHeaders($rw))
        ->assertOk()->assertJsonPath('data.0.alias', 'server1');

    // denied: read token cannot add a peer
    $r = apiTokenPlain(['address_book' => 'r']);
    $this->getJson('/api/v1/address-books', apiHeaders($r))->assertOk();
    $this->postJson("/api/v1/address-books/{$abId}/peers", [
        'rustdesk_id' => '111',
    ], apiHeaders($r))->assertForbidden();
});

it('keeps delegated rule listing, creation and partial changes inside the same directory scope', function () {
    $rights = ['token' => 'rw', 'address_book' => 'rw'];
    $role = Role::create(['name' => 'Share books', 'permissions' => Role::normalizePermissions($rights)]);
    $actor = User::factory()->create(['role_id' => $role->id]);
    $headers = apiHeaders(apiTokenPlain(['address_book' => 'rw'], $actor));
    $book = AddressBook::create(['name' => 'Scoped', 'owner_user_id' => $actor->id]);
    $hidden = User::factory()->create();
    $outside = ['subject_type' => 'user', 'subject_id' => $hidden->id, 'permission' => AddressBookRule::PERM_READ];
    $existing = $book->rules()->create($outside);
    $url = "/api/v1/address-books/{$book->id}/rules";

    $this->getJson($url, $headers)->assertOk()->assertJsonCount(0, 'data');
    $this->postJson($url, $outside, $headers)->assertUnprocessable();
    $this->deleteJson($url.'/'.$existing->id, [], $headers)->assertNotFound();
    $id = $this->postJson($url, ['subject_id' => $actor->id] + $outside, $headers)
        ->assertCreated()->json('data.id');
    $this->putJson($url.'/'.$id, ['subject_id' => $hidden->id], $headers)->assertUnprocessable();
    $this->putJson($url.'/'.$id, ['permission' => AddressBookRule::PERM_READ_WRITE], $headers)->assertOk();
    $this->getJson($url, $headers)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.subject_id', $actor->id);
    expect($book->rules()->count())->toBe(2);
});

// ------------------------------------------------------------- audits -------

it('queries audit logs with the audit permission and denies without it', function () {
    AuditConnection::create([
        'action' => 'new', 'rustdesk_id' => '555', 'from_peer' => '777', 'ip' => '1.2.3.4',
    ]);
    $r = apiTokenPlain(['audit' => 'r']);

    $this->getJson('/api/v1/audits/conn', apiHeaders($r))
        ->assertOk()
        ->assertJsonPath('data.0.rustdesk_id', '555');

    $this->getJson('/api/v1/audits/console', apiHeaders($r))->assertForbidden();
    $this->getJson('/api/v1/audits/console', apiHeaders(apiTokenPlain(['audit' => 'rw'])))->assertOk();

    // denied: token without audit permission
    $noAudit = apiTokenPlain(['device' => 'rw']);
    $this->getJson('/api/v1/audits/conn', apiHeaders($noAudit))->assertForbidden();
});

// --- security regressions (workflow security-review findings #2, #3) ---------

it('rejects an admin-API token whose owner is no longer an admin', function () {
    $creator = User::factory()->admin()->create();
    [, $plain] = ApiToken::issue($creator, 'demote-me', ['user' => 'rw']);

    // Works while the owner is an admin.
    $this->withHeaders(apiHeaders($plain))->getJson('/api/v1/users')->assertOk();

    // Demote the owner -> the token dies with the privilege.
    $creator->update(['is_admin' => false]);
    $this->withHeaders(apiHeaders($plain))->getJson('/api/v1/users')->assertUnauthorized();
});

it('rejects a token whose owner has been disabled', function () {
    $creator = User::factory()->admin()->create();
    [, $plain] = ApiToken::issue($creator, 'disable-me', ['user' => 'rw']);
    $creator->update(['is_active' => false]);

    $this->withHeaders(apiHeaders($plain))->getJson('/api/v1/users')->assertUnauthorized();
});

it('cannot create a console admin through the users API', function () {
    $plain = apiTokenPlain(['user' => 'rw']);

    $this->withHeaders(apiHeaders($plain))
        ->postJson('/api/v1/users', [
            'username' => 'sneaky-admin',
            'password' => 'password123',
            'is_admin' => true,          // must be ignored
            'is_active' => true,
        ])
        ->assertStatus(201);

    expect(User::where('username', 'sneaky-admin')->first()->is_admin)->toBeFalse();
});

it('keeps delegated automation inside the current operator scope', function () {
    $rights = ['audit' => 'r', 'user' => 'rw', 'device' => 'rw', 'address_book' => 'rw', 'token' => 'rw', 'group' => 'rw'];
    $role = Role::create(['name' => 'Operator', 'permissions' => Role::normalizePermissions($rights)]);
    $actor = User::factory()->create(['role_id' => $role->id]);
    $admin = User::factory()->admin()->create();
    $other = User::factory()->create(['role_id' => $role->id]);
    $headers = apiHeaders(apiTokenPlain($rights, $actor));
    foreach ([$admin, $other] as $protected) {
        $url = '/api/v1/users/'.$protected->id;
        $this->postJson($url.'/disable', [], $headers)->assertForbidden();
        $this->postJson($url.'/force-logout', [], $headers)->assertForbidden();
        $this->deleteJson($url, [], $headers)->assertForbidden();
        expect($protected->fresh()->is_active)->toBeTrue();
    }

    $book = AddressBook::personalFor($admin);
    $url = '/api/v1/address-books/'.$book->id;
    $this->getJson($url.'/peers', $headers)->assertForbidden();
    $this->putJson($url, ['owner_user_id' => $actor->id], $headers)->assertForbidden();
    $this->deleteJson($url, [], $headers)->assertForbidden();
    expect($book->fresh()->owner_user_id)->toBe($admin->id);

    $outside = apiMakeDevice(['user_id' => $admin->id]);
    $mine = apiMakeDevice(['user_id' => $actor->id]);
    $this->getJson('/api/v1/devices', $headers)->assertOk()->assertJsonPath('total', 1);
    $this->getJson('/api/v1/devices/'.$mine->id, $headers)->assertOk();
    $groupId = $this->postJson('/api/v1/device-groups', ['name' => 'New folder'], $headers)
        ->assertCreated()->json('data.id');
    $folder = '/api/v1/device-groups/'.$groupId;
    $this->getJson($folder, $headers)->assertOk();
    $this->postJson($folder.'/members', ['device_id' => $mine->id], $headers)->assertOk();
    $this->postJson($folder.'/members', ['device_id' => $outside->id], $headers)->assertNotFound();
    expect($other->accessibleDeviceGroupIds())->not->toContain($groupId);
    $this->postJson('/api/v1/devices/'.$mine->id.'/assign', ['user_id' => $actor->id], $headers)->assertOk();
    $this->postJson('/api/v1/devices/'.$mine->id.'/assign', ['user_id' => $admin->id], $headers)->assertForbidden();
    $owned = AddressBook::create(['name' => 'Team', 'owner_user_id' => $actor->id, 'is_personal' => false]);
    $this->putJson('/api/v1/address-books/'.$owned->id, ['name' => 'Team 2', 'owner_user_id' => $actor->id], $headers)->assertOk();
    foreach ([$mine, $outside] as $device) {
        AuditConnection::create(['action' => 'new', 'rustdesk_id' => $device->rustdesk_id, 'ip' => '127.0.0.1']);
    }
    $this->getJson('/api/v1/audits/conn', $headers)->assertOk()
        ->assertJsonPath('total', 1)->assertJsonPath('data.0.rustdesk_id', $mine->rustdesk_id);
    $url = '/api/v1/devices/'.$outside->id;
    $this->getJson($url, $headers)->assertForbidden();
    $this->postJson($url.'/assign', ['user_id' => $actor->id], $headers)->assertForbidden();
    $this->deleteJson($url, [], $headers)->assertForbidden();
    expect($outside->fresh()->user_id)->toBe($admin->id);
    $role->update(['permissions' => Role::normalizePermissions(['token' => 'rw'])]);
    $this->getJson('/api/v1/devices/'.$mine->id, $headers)->assertForbidden();
});

it('lists orphaned personal books for cleanup but not those of other active users', function () {
    $admin = User::factory()->admin()->create();
    $headers = apiHeaders(apiTokenPlain(['address_book' => 'r'], $admin));
    $orphan = AddressBook::create(['name' => 'Orphan', 'owner_user_id' => 999999, 'is_personal' => true]);
    AddressBook::personalFor(User::factory()->create());
    $this->getJson('/api/v1/address-books?name=Orphan', $headers)
        ->assertOk()->assertJsonPath('data.0.id', $orphan->id);
    $this->getJson('/api/v1/address-books', $headers)->assertOk()->assertJsonPath('total', 1);
});

it('purges both kinds of group access when a group is deleted through the API', function (string $type) {
    $headers = apiHeaders(apiTokenPlain(['group' => 'rw', 'device' => 'rw', 'user' => 'rw', 'address_book' => 'rw']));
    $user = UserGroup::create(['name' => 'Deployers']);
    $device = DeviceGroup::create(['name' => 'Fleet']);
    \App\Models\GroupAccess::syncAccessors('device_group', $device->id, [$user->id]);
    expect(\App\Models\GroupAccess::count())->toBe(1);
    $id = $type === 'user' ? $user->id : $device->id;
    $this->deleteJson("/api/v1/{$type}-groups/{$id}", [], $headers)->assertOk();
    expect(\App\Models\GroupAccess::count())->toBe(0);
})->with(['user', 'device']);

it('only accepts integer tag IDs owned by the selected book on create and update', function () {
    $admin = User::factory()->admin()->create();
    $headers = apiHeaders(apiTokenPlain(['address_book' => 'rw'], $admin));
    $book = AddressBook::create(['name' => 'One', 'owner_user_id' => $admin->id]);
    $other = AddressBook::create(['name' => 'Two', 'owner_user_id' => $admin->id]);
    $local = $book->tags()->create(['name' => 'local']);
    $foreign = $other->tags()->create(['name' => 'foreign']);
    $path = "/api/v1/address-books/{$book->id}/peers";
    $peer = ['rustdesk_id' => '123456'];
    $this->postJson($path, $peer + ['tag_ids' => [$foreign->id]], $headers)->assertUnprocessable();
    $id = $this->postJson($path, $peer + ['tag_ids' => [$local->id]], $headers)->assertCreated()->json('data.id');
    foreach ([$foreign->id, 'bad', ['x'], true] as $bad) {
        $this->putJson("$path/$id", ['tag_ids' => [$bad]], $headers)->assertUnprocessable();
    }
    expect($book->entries()->sole()->tag_ids)->toBe([$local->id]);
    $this->deleteJson("$path/$id", [], $headers)->assertOk();
    $this->deleteJson("$path/$id", [], $headers)->assertNotFound();
    expect(\App\Models\ConsoleAudit::where('action', 'address-book.peer-delete')->count())->toBe(1);
});

it('limits delegated group reads and writes to visible groups and gates membership on both user grants', function () {
    $rights = ['token' => 'rw', 'group' => 'rw', 'user' => 'r'];
    $role = Role::create(['name' => 'Directory', 'permissions' => Role::normalizePermissions($rights)]);
    $actor = User::factory()->create(['role_id' => $role->id]);
    $visible = UserGroup::create(['name' => 'Team']);
    $hidden = UserGroup::create(['name' => 'Elsewhere']);
    $visible->users()->attach($actor->id);
    $full = apiHeaders(apiTokenPlain($rights, $actor));
    $groups = apiHeaders(apiTokenPlain(['group' => 'rw'], $actor));
    $url = '/api/v1/user-groups';

    $this->getJson($url, $groups)->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $visible->id);
    $this->getJson($url.'/'.$hidden->id, $full)->assertForbidden();
    $this->putJson($url.'/'.$hidden->id, ['name' => 'Changed'], $full)->assertForbidden();
    $this->getJson($url.'/'.$visible->id, $groups)->assertOk()->assertJsonMissingPath('data.members');
    $this->getJson($url.'/'.$visible->id, $full)->assertOk()->assertJsonPath('data.members.0.id', $actor->id);
    $this->postJson($url.'/'.$visible->id.'/members', ['user_id' => User::factory()->create()->id], $groups)
        ->assertForbidden()->assertJsonMissingPath('data.members');
    expect($visible->users()->count())->toBe(1);
    unset($rights['user']);
    $role->update(['permissions' => Role::normalizePermissions($rights)]);
    $this->getJson($url.'/'.$visible->id, $full)->assertOk()->assertJsonMissingPath('data.members');
});

it('returns a conflict on a duplicate address-book peer without replacing the first entry', function () {
    $admin = User::factory()->admin()->create();
    $headers = apiHeaders(apiTokenPlain(['address_book' => 'rw'], $admin));
    $book = AddressBook::create(['name' => 'Shared', 'owner_user_id' => $admin->id]);
    $path = "/api/v1/address-books/{$book->id}/peers";
    $this->postJson($path, ['rustdesk_id' => '34567', 'alias' => 'First'], $headers)->assertCreated();
    $this->postJson($path, ['rustdesk_id' => '34567', 'alias' => 'Next'], $headers)
        ->assertStatus(409)->assertJsonPath('code', 409);
    expect($book->entries()->sole()->alias)->toBe('First');
});

it('rejects conflicting peer renames and control characters on both address-book writes', function () {
    $admin = User::factory()->admin()->create();
    $headers = apiHeaders(apiTokenPlain(['address_book' => 'rw'], $admin));
    $book = AddressBook::create(['name' => 'Peer editor', 'owner_user_id' => $admin->id]);
    $first = $book->entries()->create(['rustdesk_id' => '123', 'alias' => 'First']);
    $second = $book->entries()->create(['rustdesk_id' => '456', 'alias' => 'Second']);
    $path = "/api/v1/address-books/{$book->id}/peers";
    $this->putJson("$path/{$second->id}", ['rustdesk_id' => '123', 'alias' => 'Taken'], $headers)
        ->assertStatus(409)->assertJsonPath('code', 409);
    foreach (["a\0b", "a\nb", "a\x7fb", "a\u{2028}b", "a\u{2029}b"] as $id) {
        $this->postJson($path, ['rustdesk_id' => $id], $headers)->assertUnprocessable();
        $this->putJson("$path/{$second->id}", ['rustdesk_id' => $id], $headers)->assertUnprocessable();
    }
    expect($book->entries()->count())->toBe(2)
        ->and($first->fresh()->alias)->toBe('First')
        ->and($second->fresh()->only('rustdesk_id', 'alias'))->toBe(['rustdesk_id' => '456', 'alias' => 'Second'])
        ->and(ConsoleAudit::where('action', 'address-book.peer-update')->count())->toBe(0);
});

it('deletes every reference to a tag only in its own address book', function () {
    $admin = User::factory()->admin()->create();
    $headers = apiHeaders(apiTokenPlain(['address_book' => 'rw'], $admin));
    $book = AddressBook::create(['name' => 'One', 'owner_user_id' => $admin->id]);
    $other = AddressBook::create(['name' => 'Two', 'owner_user_id' => $admin->id]);
    $drop = $book->tags()->create(['name' => 'Old']);
    $keep = $book->tags()->create(['name' => 'Keep']);
    $first = $book->entries()->create(['rustdesk_id' => '123', 'tag_ids' => [$drop->id, $keep->id, (string) $drop->id]]);
    $second = $book->entries()->create(['rustdesk_id' => '456', 'tag_ids' => [$drop->id]]);
    $foreign = $other->entries()->create(['rustdesk_id' => '123', 'tag_ids' => [$drop->id]]);

    $this->deleteJson("/api/v1/address-books/{$other->id}/tags/{$drop->id}", [], $headers)->assertNotFound();
    $this->deleteJson("/api/v1/address-books/{$book->id}/tags/{$drop->id}", [], $headers)->assertOk();
    expect($book->tags()->sole()->id)->toBe($keep->id)
        ->and($first->fresh()->tag_ids)->toBe([$keep->id])
        ->and($second->fresh()->tag_ids)->toBe([])
        ->and($foreign->fresh()->tag_ids)->toBe([$drop->id])
        ->and(ConsoleAudit::where('action', 'address-book.tag-delete')->count())->toBe(1);
});
