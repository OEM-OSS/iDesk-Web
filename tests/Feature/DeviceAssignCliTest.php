<?php

/**
 * RustDesk client `--assign` support (PLAN B2) — POST /api/devices/cli.
 *
 * Contract: docs/assign-protocol.md. Auth: B1 API token (Device rw; AB fields
 * need address_book rw). Device matched/upserted by body id+uuid. Success = an
 * empty 200 body; errors return a non-empty body.
 */

use App\Models\AddressBook;
use App\Models\AddressBookEntry;
use App\Models\AddressBookRule;
use App\Models\ApiToken;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Role;
use App\Models\Setting;
use App\Models\Strategy;
use App\Models\Tag;
use App\Models\User;
use App\Services\DeviceEnrollment;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

function assignToken(array $perms = ['device' => 'rw']): string
{
    $creator = User::factory()->admin()->create();
    [, $plain] = ApiToken::issue($creator, 'assign-'.uniqid(), $perms);

    return $plain;
}

function assignHeaders(string $plain): array
{
    return ['Authorization' => "Bearer {$plain}", 'Accept' => 'application/json'];
}

function existingDevice(array $attrs = []): Device
{
    static $n = 0;
    $n++;

    return Device::create(array_merge([
        'rustdesk_id' => (string) (900000000 + $n),
        'uuid' => 'uuid-assign-'.$n,
        'hostname' => 'host-'.$n,
        'os' => 'Windows 10',
        'username' => 'reported-user',
        'version' => '1.4.2',
    ], $attrs));
}

// ------------------------------------------------------------------ auth ---

it('rejects an --assign with no token', function () {
    $this->postJson('/api/devices/cli', ['id' => '1', 'uuid' => 'u', 'user_name' => 'x'])
        ->assertUnauthorized();
});

it('rejects an --assign with an unknown token', function () {
    $this->postJson('/api/devices/cli', ['id' => '1', 'uuid' => 'u', 'user_name' => 'x'], [
        'Authorization' => 'Bearer cdk_nope', 'Accept' => 'application/json',
    ])->assertUnauthorized();
});

it('rejects a token without Device rw (read-only device token)', function () {
    $token = assignToken(['device' => 'r']);
    $device = existingDevice();
    $user = User::factory()->create(['username' => 'alice']);

    $this->postJson('/api/devices/cli', [
        'id' => $device->rustdesk_id, 'uuid' => $device->uuid, 'user_name' => 'alice',
    ], assignHeaders($token))->assertForbidden();

    expect($device->fresh()->user_id)->toBeNull();
});

// ---------------------------------------------------------------- params ---

it('assigns a device to a user by user_name', function () {
    $token = assignToken();
    $device = existingDevice();
    $user = User::factory()->create(['username' => 'alice']);

    $res = $this->postJson('/api/devices/cli', [
        'id' => $device->rustdesk_id, 'uuid' => $device->uuid, 'user_name' => 'alice',
    ], assignHeaders($token));

    $res->assertOk();
    expect($res->getContent())->toBe('');            // empty body = success
    expect($device->fresh()->user_id)->toBe($user->id);
});

it('requests three transaction attempts for a CLI assignment', function () {
    $headers = assignHeaders(assignToken());
    $device = existingDevice();
    $db = DB::getFacadeRoot();
    $probe = Mockery::mock($db);
    $probe->shouldReceive('transaction')->once()->with(Mockery::type(Closure::class), 3)
        ->andReturnUsing($db->connection()->transaction(...));
    DB::swap($probe);
    try {
        $this->postJson('/api/devices/cli', [
            'id' => $device->rustdesk_id, 'uuid' => $device->uuid, 'note' => 'assigned',
        ], $headers)->assertOk();
    } finally {
        DB::swap($db);
    }
    expect($device->fresh()->note)->toBe('assigned');
});

it('returns 404 for an unknown user_name and mutates nothing', function () {
    $token = assignToken();
    $device = existingDevice();

    $this->postJson('/api/devices/cli', [
        'id' => $device->rustdesk_id, 'uuid' => $device->uuid, 'user_name' => 'ghost',
    ], assignHeaders($token))->assertNotFound();

    expect($device->fresh()->user_id)->toBeNull();
});

it('does not assign to a disabled user or apply the accompanying device changes', function () {
    $token = assignToken();
    User::factory()->create(['username' => 'disabled', 'is_active' => false]);
    $device = existingDevice(['note' => 'original']);
    $this->postJson('/api/devices/cli', [
        'id' => $device->rustdesk_id, 'uuid' => 'replacement', 'user_name' => 'disabled', 'note' => 'changed',
    ], assignHeaders($token))->assertNotFound();

    $fresh = $device->fresh();
    expect($fresh->user_id)->toBeNull()->and($fresh->uuid)->toBe($device->uuid)->and($fresh->note)->toBe('original');
});

it('assigns a device to a device group by device_group_name', function () {
    $token = assignToken();
    $device = existingDevice();
    $group = DeviceGroup::create(['name' => 'Warehouse']);

    $this->postJson('/api/devices/cli', [
        'id' => $device->rustdesk_id, 'uuid' => $device->uuid, 'device_group_name' => 'Warehouse',
    ], assignHeaders($token))->assertOk();

    expect($device->fresh()->device_group_id)->toBe($group->id);
});

it('returns 404 for an unknown device_group_name', function () {
    $token = assignToken();
    $device = existingDevice();

    $this->postJson('/api/devices/cli', [
        'id' => $device->rustdesk_id, 'uuid' => $device->uuid, 'device_group_name' => 'Nope',
    ], assignHeaders($token))->assertNotFound();
});

it('sets note, device_name and device_username overrides', function () {
    $token = assignToken();
    $device = existingDevice();

    $this->postJson('/api/devices/cli', [
        'id' => $device->rustdesk_id,
        'uuid' => $device->uuid,
        'note' => 'Front desk PC',
        'device_name' => 'FRONTDESK',
        'device_username' => 'kiosk',
    ], assignHeaders($token))->assertOk();

    $fresh = $device->fresh();
    expect($fresh->note)->toBe('Front desk PC')
        ->and($fresh->hostname)->toBe('FRONTDESK')
        ->and($fresh->username)->toBe('kiosk');
});

// Was "accepts and ignores strategy_name" until PLAN C2 gave strategies a
// model: the flag now creates a real device-level assignment, and an unknown
// name is rejected like every other named lookup here (user_name,
// device_group_name, address_book_name) instead of being silently dropped.
it('applies strategy_name as a device-level assignment', function () {
    $token = assignToken(['device' => 'rw', 'strategy' => 'rw']);
    $device = existingDevice();
    $policy = Strategy::create(['name' => 'Locked down', 'options' => ['enable-audio' => 'N']]);

    $this->postJson('/api/devices/cli', [
        'id' => $device->rustdesk_id, 'uuid' => $device->uuid, 'strategy_name' => 'Locked down',
    ], assignHeaders($token))->assertOk();

    expect($device->fresh()->strategy_id_resolved)->toBe($policy->id);
});

it('denies a delegated CLI policy assignment even on an owned device with both grants', function () {
    $rights = ['device' => 'rw', 'strategy' => 'rw', 'token' => 'rw'];
    $role = Role::create(['name' => 'Deploy policies', 'permissions' => Role::normalizePermissions($rights)]);
    $actor = User::factory()->create(['role_id' => $role->id]);
    [, $plain] = ApiToken::issue($actor, 'deploy', $rights);
    $device = existingDevice(['user_id' => $actor->id, 'note' => 'untouched']);
    $policy = Strategy::create(['name' => 'Restricted']);
    foreach ([$policy->name, 'Unknown', ''] as $name) {
        $this->postJson('/api/devices/cli', [
            'id' => $device->rustdesk_id, 'uuid' => $device->uuid,
            'strategy_name' => $name, 'note' => 'changed',
        ], assignHeaders($plain))->assertForbidden();
    }
    expect($device->fresh()->assignedStrategyId())->toBeNull()
        ->and($device->fresh()->note)->toBe('untouched');
});

it('rejects an unknown strategy_name before mutating anything', function () {
    $token = assignToken(['device' => 'rw', 'strategy' => 'rw']);
    $device = existingDevice(['note' => 'untouched']);

    $this->postJson('/api/devices/cli', [
        'id' => $device->rustdesk_id, 'uuid' => $device->uuid,
        'strategy_name' => 'Does not exist', 'note' => 'changed',
    ], assignHeaders($token))->assertNotFound();

    expect($device->fresh()->note)->toBe('untouched');
});

// Pushing a policy is a strategy write, and a device-level one at that — the
// highest-precedence level there is. `device: rw` alone must not buy it: no
// other route reads the strategy permission, so this check is the whole of it.
it('rejects strategy_name when the token lacks strategy rw', function () {
    $token = assignToken(['device' => 'rw', 'strategy' => 'none']);
    $device = existingDevice();
    Strategy::create(['name' => 'Wide open', 'options' => ['access-mode' => 'full']]);

    $this->postJson('/api/devices/cli', [
        'id' => $device->rustdesk_id, 'uuid' => $device->uuid, 'strategy_name' => 'Wide open',
    ], assignHeaders($token))->assertForbidden();

    expect($device->fresh()->assignedStrategyId())->toBeNull();
});

it('refuses a read-only strategy token too, and leaves the device alone', function () {
    $token = assignToken(['device' => 'rw', 'strategy' => 'r']);
    $device = existingDevice(['note' => 'untouched']);
    Strategy::create(['name' => 'Read only please', 'options' => ['enable-audio' => 'N']]);

    $this->postJson('/api/devices/cli', [
        'id' => $device->rustdesk_id, 'uuid' => $device->uuid,
        'strategy_name' => 'Read only please', 'note' => 'changed',
    ], assignHeaders($token))->assertForbidden();

    expect($device->fresh()->note)->toBe('untouched');
});

it('combines user, group and note in one call', function () {
    $token = assignToken();
    $device = existingDevice();
    $user = User::factory()->create(['username' => 'bob']);
    $group = DeviceGroup::create(['name' => 'Floor 2']);

    $this->postJson('/api/devices/cli', [
        'id' => $device->rustdesk_id,
        'uuid' => $device->uuid,
        'user_name' => 'bob',
        'device_group_name' => 'Floor 2',
        'note' => 'combined',
    ], assignHeaders($token))->assertOk();

    $fresh = $device->fresh();
    expect($fresh->user_id)->toBe($user->id)
        ->and($fresh->device_group_id)->toBe($group->id)
        ->and($fresh->note)->toBe('combined');
});

// ------------------------------------------------------------- upsert ---

it('returns a conflict for a recycled device and leaves it in the recycle bin', function () {
    $token = assignToken(['device' => 'rw', 'address_book' => 'rw']);
    $device = existingDevice(['note' => 'original']);
    $device->delete();
    $book = AddressBook::create(['name' => 'Office', 'owner_user_id' => User::factory()->create()->id]);

    $this->postJson('/api/devices/cli', [
        'id' => $device->rustdesk_id, 'uuid' => 'replacement', 'note' => 'changed', 'address_book_name' => 'Office',
    ], assignHeaders($token))->assertStatus(409)->assertSee('recycle bin');

    $row = Device::withTrashed()->where('rustdesk_id', $device->rustdesk_id)->sole();
    expect($row->trashed())->toBeTrue()->and($row->uuid)->toBe($device->uuid)
        ->and($row->note)->toBe('original')->and($book->entries()->count())->toBe(0);
});

it('registers a new device when id+uuid are unknown (upsert)', function () {
    $token = assignToken();
    $user = User::factory()->create(['username' => 'carol']);

    $this->postJson('/api/devices/cli', [
        'id' => '999888777', 'uuid' => 'brand-new-uuid', 'user_name' => 'carol',
    ], assignHeaders($token))->assertOk();

    $device = Device::where('rustdesk_id', '999888777')->where('uuid', 'brand-new-uuid')->first();
    expect($device)->not->toBeNull()
        ->and($device->user_id)->toBe($user->id);
});

it('matches an existing device by rustdesk_id and refreshes its uuid', function () {
    $token = assignToken();
    $device = existingDevice(['rustdesk_id' => '111222333', 'uuid' => 'old-uuid']);
    $user = User::factory()->create(['username' => 'dave']);

    // Same id, a rotated uuid (e.g. OS reinstall) → same device, not a dup.
    $this->postJson('/api/devices/cli', [
        'id' => '111222333', 'uuid' => 'new-uuid', 'user_name' => 'dave',
    ], assignHeaders($token))->assertOk();

    $fresh = $device->fresh();
    expect($fresh->user_id)->toBe($user->id)
        ->and($fresh->uuid)->toBe('new-uuid');
    expect(Device::where('rustdesk_id', '111222333')->count())->toBe(1);
});

// ------------------------------------------------------- address book ---

it('excludes personal books even when a shared book has the same name', function () {
    $headers = assignHeaders(assignToken(['device' => 'rw', 'address_book' => 'rw']));
    $owner = User::factory()->create();
    $personal = AddressBook::personalFor($owner);
    $body = ['id' => '777', 'uuid' => 'uuid', 'address_book_name' => $personal->name];

    $this->postJson('/api/devices/cli', $body, $headers)->assertNotFound();
    $this->assertDatabaseMissing('devices', ['rustdesk_id' => '777']);

    $shared = AddressBook::create(['name' => $personal->name, 'owner_user_id' => $owner->id, 'is_personal' => false]);
    $this->postJson('/api/devices/cli', $body, $headers)->assertOk()->assertContent('');
    expect($shared->entries()->sole()->rustdesk_id)->toBe('777')->and($personal->entries()->count())->toBe(0);
});

it('fails ambiguous assignments atomically and accepts a unique shared GUID', function () {
    $headers = assignHeaders(assignToken(['device' => 'rw', 'address_book' => 'rw']));
    $owner = User::factory()->create();
    $first = AddressBook::create(['name' => 'Twin', 'owner_user_id' => $owner->id]);
    $second = AddressBook::create(['name' => 'Twin', 'owner_user_id' => $owner->id]);
    $body = ['id' => '77123', 'uuid' => 'device-77123', 'address_book_tag' => 'local', 'address_book_password' => 'example'];
    $this->postJson('/api/devices/cli', $body + ['address_book_name' => 'Twin'], $headers)->assertStatus(409);
    $this->postJson('/api/devices/cli', $body + ['address_book_guid' => 'bad'], $headers)->assertStatus(400);
    $this->postJson('/api/devices/cli', $body + ['address_book_guid' => $second->guid], assignHeaders(assignToken()))->assertForbidden();
    $this->postJson('/api/devices/cli', $body + ['address_book_name' => 'Twin', 'address_book_guid' => $second->guid], $headers)->assertStatus(400);
    $this->assertDatabaseMissing('devices', ['rustdesk_id' => '77123']);
    foreach ([$first, $second] as $book) {
        expect($book->tags()->count())->toBe(0)->and($book->entries()->count())->toBe(0);
    }
    $this->postJson('/api/devices/cli', $body + ['address_book_guid' => $second->guid], $headers)->assertOk();
    expect($second->entries()->sole()->rustdesk_id)->toBe('77123')->and($first->entries()->count())->toBe(0);
});

it('adds the device to an address book (device + address_book rw)', function () {
    $token = assignToken(['device' => 'rw', 'address_book' => 'rw']);
    $device = existingDevice();
    $owner = User::factory()->create();
    $book = AddressBook::create(['name' => 'Shared AB', 'owner_user_id' => $owner->id]);

    $this->postJson('/api/devices/cli', [
        'id' => $device->rustdesk_id,
        'uuid' => $device->uuid,
        'address_book_name' => 'Shared AB',
        'address_book_alias' => 'Kiosk 1',
        'address_book_password' => 's3cret',
        'address_book_tag' => 'lobby',
        'address_book_note' => 'Lobby kiosk',
    ], assignHeaders($token))->assertOk();

    $entry = AddressBookEntry::where('address_book_id', $book->id)
        ->where('rustdesk_id', $device->rustdesk_id)->first();

    expect($entry)->not->toBeNull()
        ->and($entry->alias)->toBe('Kiosk 1')
        ->and($entry->platform)->toBe('Windows')
        ->and($entry->note)->toBe('Lobby kiosk')
        ->and(Crypt::decryptString($entry->password_enc))->toBe('s3cret');

    $tag = Tag::where('address_book_id', $book->id)->where('name', 'lobby')->first();
    expect($tag)->not->toBeNull()
        ->and($entry->tag_ids)->toContain($tag->id);
});

it('allows an entry editor to reuse a tag in the selected book but not create one', function () {
    $rights = ['device' => 'rw', 'token' => 'rw', 'address_book' => 'rw'];
    $role = Role::create(['name' => 'Assign entries', 'permissions' => Role::normalizePermissions($rights)]);
    $actor = User::factory()->create(['role_id' => $role->id]);
    [, $plain] = ApiToken::issue($actor, 'assign entries', $rights);
    $device = existingDevice(['user_id' => $actor->id, 'note' => 'Original']);
    $owner = User::factory()->create();
    $hidden = AddressBook::create(['name' => 'Shared', 'owner_user_id' => $owner->id]);
    $this->postJson('/api/devices/cli', [
        'id' => $device->rustdesk_id, 'uuid' => $device->uuid, 'address_book_name' => 'Shared',
    ], assignHeaders($plain))->assertForbidden();
    $book = AddressBook::create(['name' => 'Shared', 'owner_user_id' => $owner->id]);
    $book->rules()->create(['subject_type' => 'user', 'subject_id' => $actor->id, 'permission' => AddressBookRule::PERM_READ_WRITE]);
    $other = AddressBook::create(['name' => 'Other', 'owner_user_id' => $owner->id]);
    $other->tags()->create(['name' => 'remote']);
    $tag = $book->tags()->create(['name' => 'local']);
    $body = ['id' => $device->rustdesk_id, 'uuid' => $device->uuid, 'address_book_name' => $book->name, 'note' => 'Changed'];

    $this->postJson('/api/devices/cli', [
        'id' => $device->rustdesk_id, 'uuid' => $device->uuid,
        'address_book_guid' => $hidden->guid, 'note' => 'Changed',
    ], assignHeaders($plain))->assertForbidden();
    expect($hidden->entries()->count())->toBe(0)
        ->and($book->entries()->count())->toBe(0)
        ->and($device->fresh()->note)->toBe('Original');

    $this->postJson('/api/devices/cli', $body + ['address_book_tag' => 'remote'], assignHeaders($plain))->assertForbidden();
    expect($device->fresh()->note)->toBe('Original')
        ->and($book->tags()->count())->toBe(1)
        ->and($book->entries()->count())->toBe(0);

    $this->postJson('/api/devices/cli', $body + ['address_book_tag' => 'local'], assignHeaders($plain))->assertOk();
    expect($book->entries()->sole()->tag_ids)->toBe([$tag->id]);
});

it('validates the CLI tag length in characters before registering the device', function () {
    $headers = assignHeaders(assignToken(['device' => 'rw', 'address_book' => 'rw']));
    $book = AddressBook::create(['name' => 'Shared', 'owner_user_id' => User::factory()->create()->id]);
    $body = ['id' => '723460123', 'uuid' => 'cli-tag-limit', 'address_book_name' => $book->name];
    $limit = str_repeat('新', 64);

    $this->postJson('/api/devices/cli', $body + ['address_book_tag' => $limit.'x'], $headers)->assertStatus(400);
    $this->postJson('/api/devices/cli', $body + ['address_book_tag' => ['invalid']], $headers)->assertStatus(400);
    expect(Device::where('rustdesk_id', $body['id'])->exists())->toBeFalse()
        ->and($book->tags()->count())->toBe(0);
    $this->postJson('/api/devices/cli', $body + ['address_book_tag' => $limit], $headers)->assertOk();
    expect($book->tags()->sole()->name)->toBe($limit);
});

it('rejects address_book_* fields when the token lacks address_book rw', function () {
    $token = assignToken(['device' => 'rw', 'address_book' => 'r']);
    $device = existingDevice();
    $owner = User::factory()->create();
    $book = AddressBook::create(['name' => 'RO AB', 'owner_user_id' => $owner->id]);

    $this->postJson('/api/devices/cli', [
        'id' => $device->rustdesk_id,
        'uuid' => $device->uuid,
        'address_book_name' => 'RO AB',
        'address_book_alias' => 'nope',
    ], assignHeaders($token))->assertForbidden();

    expect(AddressBookEntry::where('address_book_id', $book->id)->count())->toBe(0);
});

it('returns 404 for an unknown address_book_name', function () {
    $token = assignToken(['device' => 'rw', 'address_book' => 'rw']);
    $device = existingDevice();

    $this->postJson('/api/devices/cli', [
        'id' => $device->rustdesk_id, 'uuid' => $device->uuid, 'address_book_name' => 'Missing',
    ], assignHeaders($token))->assertNotFound();
});

// ------------------------------------------------------------- guards ---

it('rejects a request missing id/uuid', function () {
    $token = assignToken();

    $this->postJson('/api/devices/cli', ['user_name' => 'x'], assignHeaders($token))
        ->assertStatus(400);
});

it('rejects a request with no assignment parameters', function () {
    $token = assignToken();
    $device = existingDevice();

    $this->postJson('/api/devices/cli', [
        'id' => $device->rustdesk_id, 'uuid' => $device->uuid,
    ], assignHeaders($token))->assertStatus(400);
});

it('allows delegated enrollment of matching pending devices and new devices in granted default folders', function () {
    $rights = ['device' => 'rw', 'token' => 'rw'];
    $role = Role::create(['name' => 'Deploy', 'permissions' => Role::normalizePermissions($rights)]);
    $operator = User::factory()->create(['role_id' => $role->id]);
    [, $plain] = ApiToken::issue($operator, 'enrollment', $rights);
    $headers = assignHeaders($plain);
    $pending = existingDevice(['user_id' => $operator->id, 'status' => Device::STATUS_PENDING]);
    $this->postJson('/api/devices/cli', [
        'id' => $pending->rustdesk_id, 'uuid' => $pending->uuid, 'note' => 'Approved',
    ], $headers)->assertOk();
    expect($pending->fresh()->status)->toBe(Device::STATUS_ACTIVE);

    $group = DeviceGroup::create(['name' => 'Deployment']);
    Setting::put(DeviceEnrollment::SETTING_DEFAULT_GROUP, (string) $group->id);
    $body = ['id' => '880099881', 'uuid' => 'new-deployment', 'note' => 'New'];
    $this->postJson('/api/devices/cli', $body, $headers)->assertForbidden();
    $operator->deviceGroups()->attach($group->id);
    $this->postJson('/api/devices/cli', $body, $headers)->assertOk();
    expect(Device::where('rustdesk_id', $body['id'])->sole()->device_group_id)->toBe($group->id);
});

it('allows a first registration for self without claiming an existing ownerless peer', function () {
    $rights = ['device' => 'rw', 'token' => 'rw'];
    $role = Role::create(['name' => 'Deployer', 'permissions' => Role::normalizePermissions($rights)]);
    $actor = User::factory()->create(['role_id' => $role->id]);
    $group = DeviceGroup::create(['name' => 'Field']);
    $actor->deviceGroups()->attach($group->id);
    $entry = existingDevice(['device_group_id' => $group->id]);
    [, $token] = ApiToken::issue($actor, 'deploy', $rights);
    $headers = assignHeaders($token);
    $this->postJson('/api/devices/cli', [
        'id' => $entry->rustdesk_id, 'uuid' => $entry->uuid, 'user_name' => $actor->username,
    ], $headers)->assertForbidden();
    expect($entry->fresh()->user_id)->toBeNull();
    $this->postJson('/api/devices/cli', [
        'id' => '733333333', 'uuid' => 'fresh-device', 'user_name' => $actor->username,
    ], $headers)->assertOk();
    expect(Device::where('rustdesk_id', '733333333')->sole()->user_id)->toBe($actor->id);
});

it('rejects a structured CLI field before any mutation', function (string $field) {
    $token = assignToken(['device' => 'rw', 'strategy' => 'rw', 'address_book' => 'rw']);
    $this->postJson('/api/devices/cli', [$field => ['nested']] + [
        'id' => '55555555', 'uuid' => 'fresh-device', 'note' => 'register',
    ], assignHeaders($token))->assertStatus(400);
    expect(Device::count())->toBe(0);
})->with(['device_name', 'device_username', 'user_name', 'device_group_name', 'strategy_name',
    'note', 'address_book_name', 'address_book_guid', 'address_book_note', 'address_book_password',
    'address_book_alias', 'address_book_tag']);
