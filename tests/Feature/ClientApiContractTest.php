<?php

/**
 * Contract tests for the RustDesk client API.
 * Oracle: docs/client-api.md §25 "Cross-cutting quirks checklist".
 */

use App\Http\Controllers\Api\AddressBookController;
use App\Models\AddressBook;
use App\Models\AddressBookRule;
use App\Models\AlarmLog;
use App\Models\AuditConnection;
use App\Models\AuditFileTransfer;
use App\Models\ClientToken;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\User;
use App\Models\UserGroup;
use App\Support\DeviceId;
use App\Support\DeviceUuid;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;

function apiUser(array $attrs = []): User
{
    static $n = 0;
    $n++;

    return User::create(array_merge([
        'username' => "client-user-$n",
        'password' => 'secret-password',
        'is_active' => true,
    ], $attrs));
}

function bearerFor(User $user): array
{
    [, $plain] = ClientToken::issue($user);

    return ['Authorization' => 'Bearer '.$plain];
}

// ---------------------------------------------------------------- auth ----

it('answers login-options with an empty provider list (GET and HEAD)', function () {
    $this->getJson('/api/login-options')->assertOk()->assertExactJson([]);
    $this->call('HEAD', '/api/login-options')->assertOk();
});

it('logs in with valid credentials and returns a complete AuthBody', function () {
    apiUser(['username' => 'alice']);

    $response = $this->postJson('/api/login', [
        'username' => 'alice',
        'password' => 'secret-password',
        'id' => '123456789',
        'uuid' => 'b64-uuid',
        'type' => 'account',
        'deviceInfo' => ['os' => 'windows', 'type' => 'client', 'name' => 'PC'],
    ]);

    // access_token, type and user are REQUIRED on success (spec §3).
    $response->assertOk()
        ->assertJsonStructure(['access_token', 'type', 'tfa_type', 'secret', 'user' => ['name', 'info']])
        ->assertJsonPath('type', 'access_token')
        ->assertJsonPath('user.name', 'alice')
        ->assertJsonPath('user.is_admin', false);

    $plain = $response->json('access_token');
    $token = ClientToken::sole();
    expect($plain)->toBeString()->toHaveLength(48)
        ->and($token->token)->toBeNull()
        ->and($token->token_hash)->toBe(hash('sha256', $plain))
        ->and($token->toArray())->not->toHaveKeys(['token', 'token_hash'])
        ->and(ClientToken::findValid($plain)?->id)->toBe($token->id)
        ->and(ClientToken::findValid($token->token_hash))->toBeNull();
    $response->assertJsonMissingPath('token_hash')->assertDontSee($token->token_hash);
});

it('rejects bad credentials with an error key, not an HTTP error (spec §0.4)', function () {
    apiUser(['username' => 'alice']);

    $this->postJson('/api/login', ['username' => 'alice', 'password' => 'wrong'])
        ->assertOk()
        ->assertJsonStructure(['error']);
});

it('rejects disabled users at login', function () {
    apiUser(['username' => 'off', 'is_active' => false]);

    $this->postJson('/api/login', ['username' => 'off', 'password' => 'secret-password'])
        ->assertOk()
        ->assertJsonStructure(['error']);
});

it('returns the UserPayload at top level from currentUser with an info object', function () {
    $user = apiUser(['username' => 'bob', 'is_admin' => true]);

    $this->postJson('/api/currentUser', ['id' => 'x', 'uuid' => 'y'], bearerFor($user))
        ->assertOk()
        ->assertJsonPath('name', 'bob')
        ->assertJsonPath('is_admin', true)
        ->assertJsonPath('status', 1)
        ->assertJsonPath('info', []);
});

it('rejects missing bearer tokens with 401 (triggers client logout only when real)', function () {
    $this->postJson('/api/currentUser', ['id' => 'x', 'uuid' => 'y'])->assertUnauthorized();
});

it('revokes the token on logout', function () {
    $user = apiUser();
    $headers = bearerFor($user);

    $this->postJson('/api/logout', ['id' => 'x', 'uuid' => 'y'], $headers)->assertOk();
    expect(ClientToken::count())->toBe(0);

    // The request guard memoizes per app instance; reset between simulated requests.
    app('auth')->forgetGuards();

    $this->postJson('/api/currentUser', [], $headers)->assertUnauthorized();
});

// ---------------------------------------------------- heartbeat/sysinfo ----

it('asks unknown devices for sysinfo via the heartbeat response (presence-only key)', function () {
    $this->postJson('/api/heartbeat', ['id' => '999999999', 'uuid' => 'u1', 'ver' => 1004090])
        ->assertOk()
        ->assertJsonStructure(['sysinfo']);
});

it('registers a device from sysinfo with the exact plain-text ack', function () {
    $response = $this->postJson('/api/sysinfo', [
        'id' => '111222333',
        'uuid' => 'u-abc',
        'cpu' => 'Apple M1, 3.2GHz, 8/8 cores',
        'memory' => '16GB',
        'os' => 'macos / macOS 14.5',
        'hostname' => 'mac-host',
        'username' => 'jsmith',
        'version' => '1.4.9',
    ]);

    // Exact string, not JSON (spec §9).
    expect($response->getContent())->toBe('SYSINFO_UPDATED');

    $device = Device::where('rustdesk_id', '111222333')->first();
    expect($device)->not->toBeNull()
        ->and($device->hostname)->toBe('mac-host')
        ->and($device->platform())->toBe('macos');
});

it('bounds inventory by column size without truncating IDs or breaking unicode', function () {
    $id = str_repeat('x', 255);
    $this->postJson('/api/sysinfo', ['id' => $id.'x', 'uuid' => 'uuid'])->assertContent('ID_NOT_FOUND');
    $this->postJson('/api/sysinfo', ['id' => ['invalid'], 'uuid' => 'uuid'])->assertContent('ID_NOT_FOUND');
    foreach (['heartbeat', 'audit/conn', 'audit/file', 'audit/alarm'] as $endpoint) {
        $this->postJson('/api/'.$endpoint, ['id' => ['invalid'], 'uuid' => 'uuid'])->assertSuccessful();
    }
    expect(Device::count())->toBe(0);

    $this->postJson('/api/sysinfo', [
        'id' => $id, 'uuid' => 'uuid', 'cpu' => str_repeat('核', 270),
        'version' => str_repeat('v', 40), 'hostname' => ['invalid'],
    ])->assertOk()->assertContent('SYSINFO_UPDATED');

    $device = Device::sole();
    expect($device->rustdesk_id)->toBe($id)
        ->and($device->cpu)->toBe(str_repeat('核', 255))
        ->and($device->version)->toBe(str_repeat('v', 32))
        ->and($device->hostname)->toBe('');
});

it('updates presence on heartbeat for known devices and stops requesting sysinfo', function () {
    Device::create(['rustdesk_id' => '111', 'uuid' => 'u1', 'hostname' => 'known']);

    $response = $this->postJson('/api/heartbeat', ['id' => '111', 'uuid' => 'u1', 'ver' => 1004090]);

    $response->assertOk();
    expect($response->json())->not->toHaveKey('sysinfo')
        ->and(Device::first()->isOnline())->toBeTrue();
});

it('ignores heartbeats with a mismatched uuid (spoof guard)', function () {
    Device::create(['rustdesk_id' => '111', 'uuid' => 'real-uuid', 'hostname' => 'h']);

    $this->postJson('/api/heartbeat', ['id' => '111', 'uuid' => 'fake-uuid'])->assertOk();

    expect(Device::first()->last_online_at)->toBeNull();
});

it('leaves inventory, presence and sessions untouched without a valid UUID', function () {
    $device = Device::create(['rustdesk_id' => '111', 'uuid' => 'bound', 'hostname' => 'original']);
    $session = AuditConnection::create(['rustdesk_id' => '111', 'action' => 'new', 'conn_id' => 42, 'conn_type' => 0]);
    $session->forceFill(['created_at' => now()->subMinutes(10), 'disconnect_requested_at' => now()])->save();

    foreach ([[], ['uuid' => ''], ['uuid' => null], ['uuid' => '  '], ['uuid' => ['bound']], ['uuid' => 'other']] as $input) {
        $this->postJson('/api/sysinfo', ['id' => '111', 'hostname' => 'changed'] + $input)
            ->assertOk()->assertContent('SYSINFO_UPDATED');
        $this->postJson('/api/heartbeat', ['id' => '111'] + $input)->assertOk()->assertContent('{}');
        $this->postJson('/api/heartbeat', ['id' => '111', 'conns' => [42]] + $input)->assertOk()->assertContent('{}');
    }

    expect($device->refresh()->uuid)->toBe('bound')
        ->and($device->hostname)->toBe('original')
        ->and($device->last_online_at)->toBeNull()
        ->and($session->refresh()->closed_at)->toBeNull()
        ->and($session->disconnect_sent_at)->toBeNull();

    $this->postJson('/api/heartbeat', ['id' => '111', 'uuid' => 'bound', 'conns' => [42]])
        ->assertJsonPath('disconnect', [42]);
});

it('requires a UUID for first registration and pins an unbound import once', function () {
    $this->postJson('/api/sysinfo', ['id' => '111'])->assertOk()->assertContent('SYSINFO_UPDATED');
    $this->assertDatabaseMissing('devices', ['rustdesk_id' => '111']);

    $device = Device::create(['rustdesk_id' => '111', 'uuid' => '']);
    // Two requests both read the empty binding before either writes.
    $stale = $device->fresh();
    $this->postJson('/api/sysinfo', ['id' => '111', 'uuid' => 'winner', 'hostname' => 'known'])->assertOk();
    expect(DeviceUuid::bindForSync($stale, 'loser'))->toBeFalse()
        ->and($device->refresh()->uuid)->toBe('winner')
        ->and($device->hostname)->toBe('known');
});

it('normalizes a legacy UUID on heartbeat without overwriting a concurrent rebind', function () {
    $device = Device::create(['rustdesk_id' => '111', 'uuid' => '']);
    $this->postJson('/api/heartbeat', ['id' => '111', 'uuid' => 'legacy'])->assertJsonPath('sysinfo', 1);
    expect($device->refresh()->uuid)->toBe('legacy');

    $stale = $device->fresh();
    $device->update(['uuid' => 'LEGACY']);
    expect(DeviceUuid::bindForSync($stale, base64_encode('legacy')))->toBeFalse()
        ->and($device->refresh()->uuid)->toBe('LEGACY');
});

it('keeps recycled devices invisible: heartbeat swallowed, sysinfo acked without changes', function () {
    $device = Device::create(['rustdesk_id' => '222', 'uuid' => 'u2', 'hostname' => 'old-name']);
    $device->delete();

    $hb = $this->postJson('/api/heartbeat', ['id' => '222', 'uuid' => 'u2']);
    expect($hb->json())->not->toHaveKey('sysinfo');

    $si = $this->postJson('/api/sysinfo', ['id' => '222', 'uuid' => 'u2', 'hostname' => 'new-name']);
    expect($si->getContent())->toBe('SYSINFO_UPDATED')
        ->and(Device::withTrashed()->first()->hostname)->toBe('old-name');
});

// ------------------------------------------------------------- audits ----

it('acknowledges malformed audit fields without storing a record or claiming a nonce', function () {
    Device::create(['rustdesk_id' => '111', 'uuid' => 'u']);
    $sender = ['id' => '111', 'uuid' => 'u', 'conn_id' => 5, 'nonce' => 'retry'];
    foreach ([
        'file' => [
            ['info' => ['invalid']], ['info' => (object) ['name' => 'nested']],
            ['peer_id' => ['222']], ['path' => ['/tmp']],
            ['info' => '{"name":[]}'], ['info' => '{"ip":{}}'], ['info' => '{"num":[]}'],
        ],
        'conn' => [
            ['action' => ['close'], 'peer' => ['222', 'Desk']], ['action' => 'new', 'ip' => ['127.0.0.1']],
            ['action' => 'new', 'uuid' => ['u']], ['action' => 'new', 'session_id' => [1]],
            ['action' => 'new', 'conn_id' => [5]], ['peer' => [['222'], 'Desk']],
            ['peer' => ['222', ['Desk']]], ['peer' => ['222', 'Desk'], 'type' => [0]],
        ],
        'alarm' => [
            ['typ' => 1, 'info' => ['bad']], ['typ' => [1]], ['conn_id' => [5]],
        ],
    ] as $endpoint => $cases) {
        foreach ($cases as $fields) {
            $this->postJson('/api/audit/'.$endpoint, $fields + $sender)->assertOk()->assertContent('');
        }
    }
    expect(AuditConnection::count())->toBe(0)
        ->and(AuditFileTransfer::count())->toBe(0)
        ->and(AlarmLog::count())->toBe(0);

    $this->postJson('/api/audit/conn', $sender + ['action' => 'new'])->assertOk()->assertContent('');
    $this->postJson('/api/audit/file', $sender + ['info' => '{}'])->assertOk()->assertContent('');
    $this->postJson('/api/audit/alarm', $sender + ['typ' => 2])->assertOk()->assertContent('');
    expect(AuditConnection::count())->toBe(1)
        ->and(AuditFileTransfer::count())->toBe(1)
        ->and(AlarmLog::count())->toBe(1);
});

it('ignores all pending device audits and accepts the same reports after approval', function () {
    $device = Device::create(['rustdesk_id' => '111', 'uuid' => 'u', 'status' => Device::STATUS_PENDING]);
    $sender = ['id' => '111', 'uuid' => 'u', 'conn_id' => 5, 'nonce' => 'pending'];
    $report = function () use ($sender) {
        $this->postJson('/api/audit/conn', $sender + ['action' => 'new'])->assertOk()->assertContent('');
        $this->postJson('/api/audit/file', $sender + ['info' => '{}'])->assertOk()->assertContent('');
        $this->postJson('/api/audit/alarm', $sender + ['typ' => 2])->assertOk()->assertContent('');
    };

    $report();
    expect(AuditConnection::count())->toBe(0)
        ->and(AuditFileTransfer::count())->toBe(0)
        ->and(AlarmLog::count())->toBe(0);

    $device->update(['status' => Device::STATUS_ACTIVE]);
    $report();
    expect(AuditConnection::count())->toBe(1)
        ->and(AuditFileTransfer::count())->toBe(1)
        ->and(AlarmLog::count())->toBe(1);
});

it('records the full connection audit lifecycle: new, authorized (peer tuple), close', function () {
    Device::create(['rustdesk_id' => '111', 'uuid' => 'u']);
    $this->postJson('/api/audit/conn', [
        'action' => 'new', 'ip' => '1.2.3.4', 'id' => '111', 'uuid' => 'u',
        'conn_id' => 5, 'session_id' => 1234567890,
    ])->assertOk();

    // Authorized posts have NO action key; peer is a [id, name] tuple (spec §21).
    $this->postJson('/api/audit/conn', [
        'peer' => ['999888777', 'Front Desk'], 'type' => 0,
        'id' => '111', 'uuid' => 'u', 'conn_id' => 5, 'session_id' => 1234567890,
    ])->assertOk();

    $this->postJson('/api/audit/conn', [
        'action' => 'close', 'id' => '111', 'uuid' => 'u',
        'conn_id' => 5, 'session_id' => 1234567890,
    ])->assertOk();

    $audit = AuditConnection::sole();
    expect($audit->from_peer)->toBe('999888777')
        ->and($audit->from_name)->toBe('Front Desk')
        ->and($audit->conn_type)->toBe(0)
        ->and($audit->closed_at)->not->toBeNull();
});

it('stores file audits with the JSON-string info field parsed for metadata', function () {
    Device::create(['rustdesk_id' => '111', 'uuid' => 'u']);
    $this->postJson('/api/audit/file', [
        'id' => '111', 'uuid' => 'u', 'peer_id' => '222', 'conn_id' => 5,
        'type' => 0, 'path' => '/tmp/dir', 'is_file' => false,
        'info' => json_encode(['ip' => '1.2.3.4', 'name' => 'ctrl', 'num' => 3, 'files' => [['a.txt', 12]]]),
    ])->assertOk();

    $row = AuditFileTransfer::sole();
    expect($row->from_name)->toBe('ctrl')->and($row->file_count)->toBe(3);
});

// ------------------------------------------------------- address books ----

it('negotiates new-AB mode: personal probe returns a guid and creates the book', function () {
    $user = apiUser();

    $this->postJson('/api/ab/personal', [], bearerFor($user))
        ->assertOk()
        ->assertJsonStructure(['guid']);

    expect(AddressBook::where('owner_user_id', $user->id)->where('is_personal', true)->exists())->toBeTrue();
});

it('accepts the POST-as-read endpoints with empty bodies (Content-Length: 0)', function () {
    $user = apiUser();
    $headers = bearerFor($user);

    $this->call('POST', '/api/ab/settings', [], [], [], $this->transformHeadersToServerVars($headers))
        ->assertOk()
        ->assertJsonPath('max_peer_one_ab', 0);

    $this->call('POST', '/api/ab/shared/profiles?current=1&pageSize=100', [], [], [], $this->transformHeadersToServerVars($headers))
        ->assertOk()
        ->assertJsonStructure(['total', 'data']);
});

it('signals mutation success with an EMPTY 200 body (spec §25.3)', function () {
    $user = apiUser();
    $headers = bearerFor($user);
    $guid = $this->postJson('/api/ab/personal', [], $headers)->json('guid');

    $add = $this->postJson("/api/ab/tag/add/$guid", ['name' => 'work', 'color' => 4278238420], $headers);
    $add->assertOk();
    expect($add->getContent())->toBe('');

    $peer = $this->postJson("/api/ab/peer/add/$guid", [
        'id' => '123456789', 'alias' => 'office', 'tags' => ['work'], 'hash' => 'h1',
    ], $headers);
    expect($peer->getContent())->toBe('');
});

it('rejects a nonempty peer id containing malformed UTF-8 before inserting it', function () {
    $user = apiUser();
    $book = AddressBook::personalFor($user);
    $id = "peer\xC3\x28";

    // Preserve the raw form bytes. JSON encoding would reject them before peerAdd.
    $request = Request::create("/api/ab/peer/add/{$book->guid}", 'POST', ['id' => $id]);
    $request->setUserResolver(fn () => $user);
    expect(trim(DeviceId::fromInput($request->input('id'))))->toBe($id);

    $response = app(AddressBookController::class)->peerAdd($request, $book->guid);
    expect($response->getStatusCode())->toBe(200)
        ->and($response->getData(true))->toBe(['error' => 'id is required'])
        ->and($book->entries()->count())->toBe(0);
});

it('returns a client conflict when the same peer is inserted twice without overwriting its credentials', function () {
    $user = apiUser();
    $headers = bearerFor($user);
    $book = AddressBook::personalFor($user);
    $url = "/api/ab/peer/add/{$book->guid}";
    $this->postJson($url, ['id' => "bad\nid"], $headers)->assertOk()->assertJsonStructure(['error']);
    $this->postJson($url, ['id' => '123456789', 'alias' => 'original', 'hash' => 'one'], $headers)
        ->assertOk()->assertContent('');
    $this->postJson($url, ['id' => '123456789', 'alias' => 'changed', 'hash' => 'two'], $headers)
        ->assertStatus(409)->assertJsonPath('error', 'Peer already exists');
    $entry = $book->entries()->sole();
    expect($entry->alias)->toBe('original')->and($entry->hash)->toBe('one');
});

it('lists tags as a bare array with color always an int (spec §25.14)', function () {
    $user = apiUser();
    $headers = bearerFor($user);
    $guid = $this->postJson('/api/ab/personal', [], $headers)->json('guid');
    $this->postJson("/api/ab/tag/add/$guid", ['name' => 'work', 'color' => 4278238420], $headers);

    $tags = $this->postJson("/api/ab/tags/$guid", [], $headers)->assertOk()->json();

    expect($tags)->toBe([['name' => 'work', 'color' => 4278238420]]);
});

it('validates new tag names by Unicode character on add and rename using the client error envelope', function () {
    $user = apiUser();
    $headers = bearerFor($user);
    $book = AddressBook::personalFor($user);
    $guid = $book->guid;
    $name = str_repeat('签', 64);
    $renamed = str_repeat('🧭', 64);
    $this->postJson("/api/ab/tag/add/$guid", ['name' => $name, 'color' => 42], $headers)
        ->assertOk()->assertContent('');
    $tag = $book->tags()->sole();

    foreach ([$name.'签', $renamed.'x', '', '   ', null, 0, ['nested']] as $invalid) {
        $this->postJson("/api/ab/tag/add/$guid", ['name' => $invalid], $headers)
            ->assertOk()->assertJsonStructure(['error']);
        $this->putJson("/api/ab/tag/rename/$guid", ['old' => $name, 'new' => $invalid], $headers)
            ->assertOk()->assertJsonStructure(['error']);
    }
    expect($book->tags()->sole()->name)->toBe($name);

    $this->putJson("/api/ab/tag/rename/$guid", ['old' => $name, 'new' => $renamed], $headers)
        ->assertOk()->assertContent('');
    expect($tag->fresh()->name)->toBe($renamed);
});

it('keeps tag add retries idempotent and rejects conflicting renames within the same book', function () {
    [$book, $headers] = sharedBookWithTier(AddressBookRule::PERM_FULL);
    $guid = $book->guid;
    $this->postJson("/api/ab/tag/add/$guid", ['name' => 'work', 'color' => 42], $headers)
        ->assertOk()->assertContent('');
    expect($book->tags()->sole()->color)->toBe(0);

    $book->tags()->create(['name' => 'other']);
    $this->putJson("/api/ab/tag/rename/$guid", ['old' => 'work', 'new' => 'other'], $headers)
        ->assertOk()->assertExactJson(['error' => 'Tag already exists']);
    expect($book->tags()->orderBy('name')->pluck('name')->all())->toBe(['other', 'work']);
});

it('updates and deletes a tag named zero without dropping it or disturbing other tags', function () {
    $user = apiUser();
    $headers = bearerFor($user);
    $book = AddressBook::personalFor($user);
    $guid = $book->guid;
    $keep = $book->tags()->create(['name' => 'keep']);
    $this->postJson("/api/ab/tag/add/$guid", ['name' => '0'], $headers)->assertOk()->assertContent('');
    $this->putJson("/api/ab/tag/update/$guid", ['name' => '0', 'color' => 17], $headers)
        ->assertOk()->assertContent('');
    $zero = $book->tags()->where('name', '0')->firstOrFail();
    expect($zero->color)->toBe(17);
    $entry = $book->entries()->create(['rustdesk_id' => '42', 'tag_ids' => [$zero->id, $keep->id]]);

    $this->deleteJson("/api/ab/tag/$guid", ['0', ['invalid']], $headers)
        ->assertOk()->assertJsonStructure(['error']);
    expect($book->tags()->count())->toBe(2);
    $this->deleteJson("/api/ab/tag/$guid", ['0'], $headers)->assertOk()->assertContent('');
    expect($book->tags()->sole()->id)->toBe($keep->id)
        ->and($entry->fresh()->tag_ids)->toBe([$keep->id]);
});

it('serializes peers with forceAlwaysRelay as a STRING (spec §25.15)', function () {
    $user = apiUser();
    $headers = bearerFor($user);
    $guid = $this->postJson('/api/ab/personal', [], $headers)->json('guid');
    $this->postJson("/api/ab/peer/add/$guid", ['id' => '42', 'alias' => 'x', 'hash' => 'h'], $headers);

    $data = $this->postJson("/api/ab/peers?current=1&pageSize=100&ab=$guid", [], $headers)->json('data');

    expect($data[0]['forceAlwaysRelay'])->toBeString()->toBe('false')
        ->and($data[0]['hash'])->toBe('h');
});

it('partially updates peers leaving absent fields unchanged (spec §16)', function () {
    $user = apiUser();
    $headers = bearerFor($user);
    $guid = $this->postJson('/api/ab/personal', [], $headers)->json('guid');
    $this->postJson("/api/ab/peer/add/$guid", ['id' => '42', 'alias' => 'before', 'hash' => 'h'], $headers);

    $this->putJson("/api/ab/peer/update/$guid", ['id' => '42', 'username' => 'osuser'], $headers);

    $data = $this->postJson("/api/ab/peers?ab=$guid", [], $headers)->json('data');
    expect($data[0]['alias'])->toBe('before')->and($data[0]['username'])->toBe('osuser');
});

it('keeps the note the client sets on an entry (#167)', function () {
    $user = apiUser();
    $headers = bearerFor($user);
    $guid = $this->postJson('/api/ab/personal', [], $headers)->json('guid');
    $this->postJson("/api/ab/peer/add/$guid", ['id' => '42', 'alias' => 'x', 'hash' => 'h'], $headers);
    $this->postJson("/api/ab/peer/add/$guid", ['id' => '43', 'note' => 'added with a note', 'hash' => 'h'], $headers);

    $peers = fn () => collect($this->postJson("/api/ab/peers?ab=$guid", [], $headers)->json('data'))->keyBy('id');
    expect($peers()['42']['note'])->toBe('')
        ->and($peers()['43']['note'])->toBe('added with a note');

    // The client sends only the id and the changed field.
    $this->putJson("/api/ab/peer/update/$guid", ['id' => '42', 'note' => 'Server room, rack 3'], $headers)->assertOk();
    expect($peers()['42']['note'])->toBe('Server room, rack 3')
        ->and($peers()['42']['alias'])->toBe('x');

    // Another field changes: the note stays.
    $this->putJson("/api/ab/peer/update/$guid", ['id' => '42', 'alias' => 'y'], $headers)->assertOk();
    expect($peers()['42']['note'])->toBe('Server room, rack 3');

    // An empty note clears it.
    $this->putJson("/api/ab/peer/update/$guid", ['id' => '42', 'note' => ''], $headers)->assertOk();
    expect($peers()['42']['note'])->toBe('');

    // A huge note is cut, not refused: a refused sync would loop in the client.
    $this->putJson("/api/ab/peer/update/$guid", ['id' => '42', 'note' => str_repeat('n', 5000)], $headers)->assertOk();
    expect(strlen($peers()['42']['note']))->toBe(2000);
});

it('deletes peers via a bare JSON array body', function () {
    $user = apiUser();
    $headers = bearerFor($user);
    $guid = $this->postJson('/api/ab/personal', [], $headers)->json('guid');
    $this->postJson("/api/ab/peer/add/$guid", ['id' => '42', 'hash' => 'h'], $headers);

    $response = $this->call(
        'DELETE', "/api/ab/peer/$guid", [], [], [],
        $this->transformHeadersToServerVars($headers + ['CONTENT_TYPE' => 'application/json']),
        json_encode(['42'])
    );

    $response->assertOk();
    expect(AddressBook::where('guid', $guid)->first()->entries()->count())->toBe(0);
});

it('round-trips the legacy triple-encoded address book (spec §25.1)', function () {
    $user = apiUser();
    $headers = bearerFor($user);

    $inner = [
        'tags' => ['work'],
        'peers' => [[
            'id' => '123', 'username' => 'u', 'hostname' => 'h', 'platform' => 'Windows',
            'alias' => 'al', 'note' => 'legacy note', 'tags' => ['work'], 'hash' => 'hh',
        ]],
        'tag_colors' => json_encode(['work' => 4278238420]),
    ];

    $this->postJson('/api/ab', ['data' => json_encode($inner)], $headers)->assertOk();

    $pull = $this->getJson('/api/ab', $headers)->assertOk()->json();
    $decoded = json_decode($pull['data'], true);
    $colors = json_decode($decoded['tag_colors'], true);

    expect($pull['data'])->toBeString()
        ->and($decoded['tags'])->toBe(['work'])
        ->and($decoded['peers'][0]['id'])->toBe('123')
        ->and($decoded['peers'][0]['note'])->toBe('legacy note')
        ->and($decoded['peers'][0]['tags'])->toBe(['work'])
        ->and($colors)->toBe(['work' => 4278238420]);

    // Sciter pull alias.
    $this->postJson('/api/ab/get', [], $headers)->assertOk()->assertJsonStructure(['data']);
});

it('retains per-peer connection fields when a legacy snapshot edits a single alias', function () {
    $user = apiUser();
    $headers = bearerFor($user);
    $book = AddressBook::personalFor($user);
    foreach (['123', '456'] as $id) {
        $book->entries()->create([
            'rustdesk_id' => $id, 'force_always_relay' => true, 'rdp_port' => $id,
            'rdp_username' => 'rdp'.$id, 'login_name' => 'login'.$id,
        ]);
    }
    $data = json_decode($this->getJson('/api/ab', $headers)->assertOk()->json('data'), true);
    $data['peers'][0]['alias'] = 'Edited';
    $this->postJson('/api/ab', ['data' => json_encode($data)], $headers)->assertOk()->assertContent('{}');
    expect($book->entries()->where('alias', 'Edited')->count())->toBe(1);
    foreach (['123', '456'] as $id) {
        $entry = $book->entries()->where('rustdesk_id', $id)->sole();
        expect((bool) $entry->force_always_relay)->toBeTrue()
            ->and($entry->rdp_port)->toBe($id)->and($entry->rdp_username)->toBe('rdp'.$id)
            ->and($entry->login_name)->toBe('login'.$id);
    }
});

it('replaces a case-only ID change before inserting its new spelling without carrying over credentials', function () {
    $user = apiUser();
    $book = AddressBook::personalFor($user);
    $book->entries()->create(['rustdesk_id' => 'DeskAA', 'password_enc' => 'old', 'login_name' => 'old-user']);
    $data = json_encode(['peers' => [['id' => 'deskaa', 'alias' => 'New']]]);

    $this->postJson('/api/ab', ['data' => $data], bearerFor($user))->assertOk()->assertContent('{}');

    $entry = $book->entries()->sole();
    expect($entry->rustdesk_id)->toBe('deskaa')
        ->and($entry->alias)->toBe('New')
        ->and($entry->password_enc)->toBeNull()
        ->and($entry->login_name)->toBeNull();
});

it('rolls back a failed full replacement of peers and tags and accepts an explicit clear', function () {
    $user = apiUser();
    $headers = bearerFor($user);
    $book = AddressBook::personalFor($user);
    $tag = $book->tags()->create(['name' => 'work', 'color' => 12]);
    $peer = $book->entries()->create(['rustdesk_id' => '111', 'tag_ids' => [$tag->id], 'hash' => 'original']);

    foreach ([
        '{}',
        '{"peers":{}}',
        '{"tags":["new"],"peers":[{"id":"222"},{}]}',
        // Duplicate IDs must still fail the whole replacement.
        '{"tags":["new"],"peers":[{"id":"222"},{"id":"222"}]}',
    ] as $payload) {
        $this->postJson('/api/ab', ['data' => $payload], $headers)->assertOk()->assertJsonStructure(['error']);
        expect($book->tags()->sole()->id)->toBe($tag->id)
            ->and($book->entries()->sole()->id)->toBe($peer->id)
            ->and($peer->fresh()->hash)->toBe('original')
            ->and($peer->fresh()->tag_ids)->toBe([$tag->id]);
    }

    $this->postJson('/api/ab', ['data' => '{"tags":[],"peers":[]}'], $headers)->assertOk()->assertContent('{}');
    expect($book->entries()->count())->toBe(0)->and($book->tags()->count())->toBe(0);
});

it('enforces share permissions: read-only members cannot mutate', function () {
    $owner = apiUser();
    $member = apiUser();

    $book = AddressBook::create(['name' => 'Team', 'owner_user_id' => $owner->id, 'is_personal' => false]);
    $book->rules()->create(['subject_type' => 'everyone', 'permission' => AddressBookRule::PERM_READ]);

    $headers = bearerFor($member);

    // Visible in profiles with rule 1…
    $profiles = $this->postJson('/api/ab/shared/profiles', [], $headers)->json('data');
    expect($profiles[0]['rule'])->toBe(1);

    // …but mutations come back as an error body.
    $this->postJson("/api/ab/peer/add/{$book->guid}", ['id' => '1'], $headers)
        ->assertOk()
        ->assertJsonStructure(['error']);
});

/*
|--------------------------------------------------------------------------
| B4 — ro / rw / full tiers enforced across every write endpoint.
| Pro-shaped rejection = HTTP 200 with a JSON {error} body.
|--------------------------------------------------------------------------
*/

/** Build a shared book granting $member the given tier, return [$book, $headers]. */
function sharedBookWithTier(int $permission): array
{
    $owner = apiUser();
    $member = apiUser();
    $book = AddressBook::create(['name' => 'Team', 'owner_user_id' => $owner->id, 'is_personal' => false]);
    $book->rules()->create(['subject_type' => 'everyone', 'permission' => $permission]);

    // Seed a tag + peer so update/delete/rename targets exist.
    $book->tags()->create(['name' => 'work', 'color' => 0]);
    $book->entries()->create(['rustdesk_id' => '42']);

    return [$book, bearerFor($member)];
}

it('rejects every AB write for a READ-ONLY member with the Pro-shaped error body', function () {
    [$book, $headers] = sharedBookWithTier(AddressBookRule::PERM_READ);
    $g = $book->guid;

    // Entry endpoints (would need RW).
    $this->postJson("/api/ab/peer/add/$g", ['id' => '1'], $headers)->assertOk()->assertJsonStructure(['error']);
    $this->putJson("/api/ab/peer/update/$g", ['id' => '42', 'alias' => 'x'], $headers)->assertOk()->assertJsonStructure(['error']);
    $this->call('DELETE', "/api/ab/peer/$g", [], [], [],
        $this->transformHeadersToServerVars($headers + ['CONTENT_TYPE' => 'application/json']), json_encode(['42']))
        ->assertOk()->assertJsonStructure(['error']);

    // Tag endpoints (would need FULL).
    $this->postJson("/api/ab/tag/add/$g", ['name' => 'n', 'color' => 0], $headers)->assertOk()->assertJsonStructure(['error']);
    $this->putJson("/api/ab/tag/rename/$g", ['old' => 'work', 'new' => 'w2'], $headers)->assertOk()->assertJsonStructure(['error']);
    $this->putJson("/api/ab/tag/update/$g", ['name' => 'work', 'color' => 1], $headers)->assertOk()->assertJsonStructure(['error']);
    $this->call('DELETE', "/api/ab/tag/$g", [], [], [],
        $this->transformHeadersToServerVars($headers + ['CONTENT_TYPE' => 'application/json']), json_encode(['work']))
        ->assertOk()->assertJsonStructure(['error']);

    // Nothing changed.
    expect($book->fresh()->entries()->count())->toBe(1)
        ->and($book->fresh()->tags()->pluck('name')->all())->toBe(['work']);
});

it('lets a READ/WRITE member manage entries but NOT tags (tags need FULL)', function () {
    [$book, $headers] = sharedBookWithTier(AddressBookRule::PERM_READ_WRITE);
    $g = $book->guid;

    // Entries: allowed → empty 200 body.
    $add = $this->postJson("/api/ab/peer/add/$g", ['id' => '99', 'alias' => 'ok'], $headers)->assertOk();
    expect($add->getContent())->toBe('');
    expect($book->fresh()->entries()->where('rustdesk_id', '99')->exists())->toBeTrue();

    // Tags: rejected with the Pro-shaped error.
    $this->postJson("/api/ab/tag/add/$g", ['name' => 'nope', 'color' => 0], $headers)
        ->assertOk()->assertJsonStructure(['error']);
    $this->putJson("/api/ab/tag/rename/$g", ['old' => 'work', 'new' => 'x'], $headers)
        ->assertOk()->assertJsonStructure(['error']);

    expect($book->fresh()->tags()->pluck('name')->all())->toBe(['work']);
});

it('lets a FULL-control member manage entries AND tags', function () {
    [$book, $headers] = sharedBookWithTier(AddressBookRule::PERM_FULL);
    $g = $book->guid;

    $this->postJson("/api/ab/peer/add/$g", ['id' => '99'], $headers)->assertOk();
    $this->postJson("/api/ab/tag/add/$g", ['name' => 'urgent', 'color' => 0], $headers)->assertOk();

    expect($book->fresh()->entries()->where('rustdesk_id', '99')->exists())->toBeTrue()
        ->and($book->fresh()->tags()->pluck('name')->sort()->values()->all())->toBe(['urgent', 'work']);
});

it('matches group share rules for every group a multi-group user belongs to', function () {
    $owner = apiUser();
    $member = apiUser();

    $engineering = UserGroup::create(['name' => 'Engineering']);
    $accounting = UserGroup::create(['name' => 'Accounting']);
    $sales = UserGroup::create(['name' => 'Sales']);
    $member->groups()->sync([$engineering->id, $accounting->id]);

    $engBook = AddressBook::create(['name' => 'Eng Book', 'owner_user_id' => $owner->id, 'is_personal' => false]);
    $engBook->rules()->create(['subject_type' => 'group', 'subject_id' => $engineering->id, 'permission' => AddressBookRule::PERM_READ]);

    $acctBook = AddressBook::create(['name' => 'Acct Book', 'owner_user_id' => $owner->id, 'is_personal' => false]);
    $acctBook->rules()->create(['subject_type' => 'group', 'subject_id' => $accounting->id, 'permission' => AddressBookRule::PERM_READ_WRITE]);

    $salesBook = AddressBook::create(['name' => 'Sales Book', 'owner_user_id' => $owner->id, 'is_personal' => false]);
    $salesBook->rules()->create(['subject_type' => 'group', 'subject_id' => $sales->id, 'permission' => AddressBookRule::PERM_FULL]);

    // Client API: both group-rule books are visible with the right permission,
    // the third group's book is not.
    $profiles = collect($this->postJson('/api/ab/shared/profiles', [], bearerFor($member))->json('data'));
    expect($profiles->pluck('rule', 'name')->all())->toBe([
        'Acct Book' => AddressBookRule::PERM_READ_WRITE,
        'Eng Book' => AddressBookRule::PERM_READ,
    ]);

    // Console side agrees (scopeVisibleTo).
    expect(AddressBook::visibleTo($member)->where('is_personal', false)->pluck('name')->sort()->values()->all())
        ->toBe(['Acct Book', 'Eng Book']);
});

// ----------------------------------------------------------- group tab ----

it('serves the group tab with pagination shape and info as an object (spec §20)', function () {
    $user = apiUser(['username' => 'grouper']);
    $owner = apiUser(['username' => 'owner1']);
    $group = DeviceGroup::create(['name' => 'HQ']);
    $user->deviceGroups()->attach($group); // non-admins only see granted folders
    Device::create([
        'rustdesk_id' => '77', 'uuid' => 'u', 'hostname' => 'PC-1', 'alias' => 'Reception PC',
        'os' => 'windows / Windows 11 - 22631', 'username' => 'winuser',
        'user_id' => $owner->id, 'device_group_id' => $group->id,
        'last_online_at' => now(),
    ]);

    $headers = bearerFor($user);

    $this->getJson('/api/device-group/accessible?current=1&pageSize=100', $headers)
        ->assertOk()->assertJsonPath('data.0.name', 'HQ');

    $this->getJson('/api/users?current=1&pageSize=100&accessible=&status=1', $headers)
        ->assertOk()->assertJsonStructure(['total', 'data' => [['name', 'info']]]);

    $peers = $this->getJson('/api/peers?current=1&pageSize=100&accessible=&status=1', $headers)
        ->assertOk()->json('data');

    expect($peers[0]['info'])->toBeArray()
        ->and($peers[0]['info']['device_name'])->toBe('PC-1')
        ->and($peers[0]['alias'])->toBe('Reception PC')
        ->and($peers[0]['status'])->toBe(1)
        ->and($peers[0]['user_name'])->toBe('owner1')
        ->and($peers[0]['device_group_name'])->toBe('HQ');
});

it('filters inactive users out of the group tab when status=1', function () {
    $user = apiUser(['username' => 'active-one']);
    $disabled = apiUser(['username' => 'disabled-one', 'is_active' => false]);

    // Same user group, so only the status=1 filter hides the disabled one.
    $team = UserGroup::create(['name' => 'Team']);
    $team->users()->attach([$user->id, $disabled->id]);

    $names = collect($this->getJson('/api/users?status=1', bearerFor($user))->json('data'))->pluck('name');

    expect($names)->toContain('active-one')->not->toContain('disabled-one');
});

// ------------------------------------------------------------- version ----

it('reports the api version as plain text', function () {
    $this->get('/api/version')->assertOk();
});

it('accepts heartbeats whose uuid is the base64 form of the stored plain uuid, and self-heals', function () {
    // lejianwen imports can hold the PLAIN uuid while clients send base64(uuid).
    Device::create(['rustdesk_id' => '888', 'uuid' => 'cad215e8-9a8a-483a-b0e9-07eb83d28162', 'hostname' => 'h']);

    $b64 = base64_encode('cad215e8-9a8a-483a-b0e9-07eb83d28162');
    $this->postJson('/api/heartbeat', ['id' => '888', 'uuid' => $b64])->assertOk();

    $device = Device::first();
    expect($device->isOnline())->toBeTrue()
        // uuid is re-pinned to the exact form the client sends.
        ->and($device->uuid)->toBe($b64);

    // A genuinely different machine is still rejected.
    $device->update(['last_online_at' => null]);
    $this->postJson('/api/heartbeat', ['id' => '888', 'uuid' => base64_encode('totally-different-uuid')])->assertOk();
    expect(Device::first()->last_online_at)->toBeNull();
});

/*
 * Alias backfill on client adds (issue #28). The client's group tab has no
 * alias to send, so an add from the client arrives blank even when the
 * console names the device.
 */

it('fills a blank alias from the fleet when the client adds a peer', function () {
    $user = apiUser();
    $headers = bearerFor($user);
    Device::create(['rustdesk_id' => '123456789', 'uuid' => 'u-1', 'alias' => 'Front Desk PC', 'user_id' => $user->id]);
    $guid = $this->postJson('/api/ab/personal', [], $headers)->json('guid');

    $this->postJson("/api/ab/peer/add/$guid", ['id' => '123456789', 'hash' => 'h'], $headers)->assertOk();

    expect(AddressBook::personalFor($user)->entries()->sole()->alias)->toBe('Front Desk PC');
});

it('keeps an alias the client actually typed', function () {
    $user = apiUser();
    $headers = bearerFor($user);
    Device::create(['rustdesk_id' => '123456789', 'uuid' => 'u-2', 'alias' => 'Console name', 'user_id' => $user->id]);
    $guid = $this->postJson('/api/ab/personal', [], $headers)->json('guid');

    $this->postJson("/api/ab/peer/add/$guid", ['id' => '123456789', 'alias' => 'My name', 'hash' => 'h'], $headers)->assertOk();

    expect(AddressBook::personalFor($user)->entries()->sole()->alias)->toBe('My name');
});

it('does not leak an alias from a device the user cannot see', function () {
    $user = apiUser();
    $headers = bearerFor($user);
    // Someone else's device, in no group the user can reach.
    Device::create(['rustdesk_id' => '123456789', 'uuid' => 'u-3', 'alias' => 'Server room rack 4']);
    $guid = $this->postJson('/api/ab/personal', [], $headers)->json('guid');

    $this->postJson("/api/ab/peer/add/$guid", ['id' => '123456789', 'hash' => 'h'], $headers)->assertOk();

    expect(AddressBook::personalFor($user)->entries()->sole()->alias)->toBe('');
});

it('lists shared credential availability without passwords even for the owner (#162)', function () {
    $user = apiUser();
    $headers = bearerFor($user);
    $book = AddressBook::create([
        'name' => 'Shops', 'owner_user_id' => $user->id, 'is_personal' => false,
        'default_password_enc' => Crypt::encryptString('shop-default'),
    ]);
    $book->entries()->create(['rustdesk_id' => '111']);
    $book->entries()->create(['rustdesk_id' => '222', 'password_enc' => Crypt::encryptString('own')]);

    $data = collect($this->postJson("/api/ab/peers?ab={$book->guid}", [], $headers)->assertOk()->json('data'))->keyBy('id');

    expect($data['111']['has_credential'])->toBeTrue()
        ->and($data['222']['has_credential'])->toBeTrue()
        ->and($data['111']['has_override'])->toBeFalse()
        ->and($data['222']['has_override'])->toBeTrue()
        ->and($data['111'])->not->toHaveKey('password')
        ->and($data['222'])->not->toHaveKey('password')
        ->and($data['111'])->not->toHaveKey('hash')
        ->and($data['222'])->not->toHaveKey('hash')
        ->and($book->entries()->first()->sharedPassword($book)['password'])->toBe('shop-default')
        ->and($book->entries()->orderByDesc('id')->first()->sharedPassword($book)['password'])->toBe('own')
        ->and($book->toArray())->not->toHaveKey('default_password_enc');
});

it('preserves an omitted shared password and restores inheritance when explicitly cleared', function () {
    $user = apiUser();
    $headers = bearerFor($user);
    $book = AddressBook::create([
        'name' => 'Support', 'owner_user_id' => $user->id, 'is_personal' => false,
        'default_password_enc' => Crypt::encryptString('default'),
    ]);
    $peer = $book->entries()->create(['rustdesk_id' => '111']);
    $url = "/api/ab/peer/update/{$book->guid}";

    foreach (['', null] as $empty) {
        $this->putJson($url, ['id' => '111', 'password' => 'override'], $headers)->assertOk()->assertContent('');
        $this->putJson($url, ['id' => '111', 'alias' => 'renamed'], $headers)->assertOk();
        expect(Crypt::decryptString($peer->fresh()->password_enc))->toBe('override');

        $this->putJson($url, ['id' => '111', 'password' => $empty], $headers)->assertOk()->assertContent('');
        expect($peer->fresh()->password_enc)->toBeNull();
        expect($peer->fresh()->sharedPassword($book)['password'])->toBe('default');
        $this->postJson("/api/ab/peers?ab={$book->guid}", [], $headers)
            ->assertJsonMissingPath('data.0.password')->assertJsonPath('data.0.has_credential', true)
            ->assertJsonPath('data.0.has_override', false);
    }
});

it('inherits only a successfully decrypted legacy empty override without rewriting the record', function () {
    $owner = apiUser();
    $reader = apiUser();
    $book = AddressBook::create([
        'name' => 'Fleet', 'owner_user_id' => $owner->id, 'is_personal' => false,
        'default_password_enc' => Crypt::encryptString('fleet-default'),
    ]);
    $book->rules()->create(['subject_type' => 'user', 'subject_id' => $reader->id, 'permission' => AddressBookRule::PERM_READ]);
    $blank = Crypt::encryptString('');
    $peer = $book->entries()->create(['rustdesk_id' => '111', 'password_enc' => $blank]);
    $book->entries()->create(['rustdesk_id' => '222', 'password_enc' => 'damaged']);

    $this->postJson("/api/ab/peers?ab={$book->guid}", [], bearerFor($reader))
        ->assertOk()->assertJsonMissingPath('data.0.password')->assertJsonMissingPath('data.1.password');
    expect($peer->sharedPassword($book)['password'])->toBe('fleet-default')
        ->and($book->entries()->where('rustdesk_id', '222')->first()->sharedPassword($book))->toBeNull();
    expect($peer->fresh()->password_enc)->toBe($blank);
});
