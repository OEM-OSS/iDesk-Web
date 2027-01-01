<?php

use App\Livewire\SettingsPage;
use App\Models\ConsoleAudit;
use App\Models\RelayNode;
use App\Models\RelayNodeCredential;
use App\Models\RelaySession;
use App\Models\Setting;
use App\Models\User;
use App\Services\RelayNodeManager;
use App\Services\RelayNodeMigration;
use App\Services\RelayPool;
use App\Services\ServerLink;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function () {
    config([
        'idesk.embedded_hbbs' => true, 'idesk.embedded_hbbr' => false,
        'idesk.public_key' => base64_encode(str_repeat('A', 32)), 'idesk.server_secret' => Str::random(48),
        'idesk.relay_server' => '', 'idesk.web_relay_server' => '', 'idesk.ws_relay_url' => '',
    ]);
    app(RelayNodeMigration::class)->migrate();
    $this->manager = app(RelayNodeManager::class);
    [$this->node, $this->token] = $this->manager->create([
        'name' => 'B', 'advertise_host' => 'B.example', 'advertise_port' => 32117, 'ws_url' => '',
    ]);
    $this->registration = [
        'instance_uid' => (string) Str::uuid(), 'node_uid' => $this->node->node_uid,
        'version' => '1.5.3', 'platform' => 'linux-amd64', 'listen_host' => '0.0.0.0',
        'listen_port' => 21117, 'ws_listen_port' => 21119, 'key_fingerprint' => null, 'applied_version' => 0,
    ];
    $this->authHeaders = [
        'Authorization' => 'Bearer '.$this->token, 'X-IDesk-Instance' => $this->registration['instance_uid'],
    ];
    $this->ackHeaders = $this->authHeaders + [
        'X-IDesk-Key-Fingerprint' => hash('sha256', str_repeat('A', 32)),
        'X-IDesk-Applied-Version' => '1', 'If-None-Match' => '"node-1"',
    ];
});

it('invalidates managed config ETags and updates embedded and external ticket modes together', function () {
    config(['idesk.embedded_hbbr' => true, 'idesk.relay_server' => 'local.example:21117']);
    app(RelayNodeMigration::class)->migrate();
    $embedded = RelayNode::where('kind', 'embedded')->sole();
    $before = $embedded->config_version;
    $embedded->update(['applied_version' => $before]);
    $this->postJson('/api/relay-node/register', $this->registration, $this->authHeaders)
        ->assertOk()->assertJsonPath('relay_ticket_mode', 'required')->assertJsonPath('config_version', 1);
    $this->getJson('/api/relay-node/config', $this->ackHeaders)->assertStatus(304);
    expect($this->node->refresh()->applied_version)->toBe(1)
        ->and($this->manager->configuration($embedded)['relay_ticket_mode'])->toBe('required');
    $version = (int) Setting::get(RelayPool::VERSION);
    $settings = Livewire::actingAs(User::factory()->admin()->create())->test(SettingsPage::class)
        ->assertSet('registerAuthMode', 'strict')->assertSet('relayTicketMode', 'required')
        ->assertSet('serverAccessMode', 'approved')
        ->set('registerAuthMode', 'approved')->set('relayTicketMode', 'optional')
        ->call('save')->assertHasNoErrors();
    expect((int) Setting::get(RelayPool::VERSION))->toBeGreaterThan($version)
        ->and(Setting::get('relay_ticket_mode'))->toBe('optional')
        ->and(ConsoleAudit::where('action', 'settings.relay-ticket')->count())->toBe(1)
        ->and($this->node->refresh()->applied_version)->toBeNull()
        ->and($embedded->refresh()->config_version)->toBe($before + 1)
        ->and($embedded->applied_version)->toBeNull()
        ->and($this->manager->configuration($embedded)['relay_ticket_mode'])->toBe('optional')
        ->and(ServerLink::registerAuthMode())->toBe('approved')
        ->and(ServerLink::mode())->toBe('approved');
    $this->getJson('/api/relay-node/config', $this->ackHeaders)->assertOk()
        ->assertJsonPath('relay_ticket_mode', 'optional')->assertJsonPath('config_version', 2);
    $ack = [
        'X-IDesk-Applied-Version' => '2', 'If-None-Match' => '"node-2"',
    ] + $this->ackHeaders;
    $this->getJson('/api/relay-node/config', $ack)->assertStatus(304);
    expect($this->node->refresh()->applied_version)->toBe(2);
    $embedded->update(['applied_version' => $before + 1]);
    $version = (int) Setting::get(RelayPool::VERSION);
    $settings->call('save')->assertHasNoErrors();
    expect($this->node->refresh()->config_version)->toBe(2)
        ->and($this->node->applied_version)->toBe(2)
        ->and($embedded->refresh()->applied_version)->toBe($before + 1)
        ->and(ConsoleAudit::where('action', 'settings.relay-ticket')->count())->toBe(1);
    $settings->set('registerAuthMode', 'strict')->set('relayTicketMode', 'required')
        ->call('save')->assertHasNoErrors();
    expect($this->node->refresh()->config_version)->toBe(3)
        ->and($this->node->applied_version)->toBeNull()
        ->and($embedded->refresh()->config_version)->toBe($before + 2)
        ->and($embedded->applied_version)->toBeNull()
        ->and($this->manager->configuration($embedded)['relay_ticket_mode'])->toBe('required')
        ->and(Setting::get('relay_ticket_mode'))->toBe('required')
        ->and(Setting::get('register_auth_mode'))->toBe('strict')
        ->and((int) Setting::get(RelayPool::VERSION))->toBeGreaterThan($version)
        ->and(ConsoleAudit::where('action', 'settings.relay-ticket')->count())->toBe(2);
    $this->getJson('/api/relay-node/config', $ack)->assertOk()
        ->assertJsonPath('relay_ticket_mode', 'required')->assertJsonPath('config_version', 3);
});

it('binds once, checks both identities and invalidates a lost token before rebinding', function () {
    $url = '/api/relay-node/register';
    $body = $this->registration;
    $headers = $this->authHeaders;
    $this->postJson($url, $body)->assertUnauthorized();
    $this->postJson($url, $body, ['Authorization' => 'Bearer '.config('idesk.server_secret')])->assertUnauthorized();
    $this->postJson($url, ['key_fingerprint' => str_repeat('b', 64)] + $body, $headers)->assertConflict();
    $this->postJson($url, ['node_uid' => (string) Str::uuid()] + $body, $headers)->assertForbidden();
    $this->postJson($url, ['listen_port' => 31217] + $body, $headers)->assertUnprocessable();
    expect(RelayNodeCredential::sole()->instance_uid)->toBeNull();
    $this->postJson($url, $body, $headers)->assertOk()
        ->assertJsonPath('advertise.host', 'b.example')->assertJsonPath('advertise.port', 32117)
        ->assertJsonPath('advertise.ws_url', null)->assertJsonPath('listen.port', 21117)
        ->assertJsonPath('public_key', config('idesk.public_key'))->assertDontSee($this->token);
    $this->postJson($url, $body, $headers)->assertOk();
    $other = (string) Str::uuid();
    $this->postJson($url, ['instance_uid' => $other] + $body, ['X-IDesk-Instance' => $other] + $headers)->assertConflict();
    expect(RelayNodeCredential::sole()->token_hash)->toBe(hash('sha256', $this->token));
    $new = $this->manager->issue($this->node);
    expect(RelayNodeCredential::sole()->instance_uid)->toBeNull();
    $this->getJson('/api/relay-node/config', $this->ackHeaders)->assertUnauthorized();
    $newHeaders = ['Authorization' => 'Bearer '.$new, 'X-IDesk-Instance' => $other];
    $this->postJson($url, ['instance_uid' => $other] + $body, $newHeaders)->assertOk();
    $this->manager->revoke($this->node);
    $this->getJson('/api/relay-node/config', $newHeaders)->assertForbidden();
});

it('rejects a delayed registration before it can replace a newer boot or end its sessions', function () {
    $url = '/api/relay-node/register';
    $revision = 'X-IDesk-Registration-Revision';
    $body = ['registration_protocol' => 1] + $this->registration;
    $old = ['X-IDesk-Boot-Id' => (string) Str::uuid()] + $this->authHeaders;
    $new = ['X-IDesk-Boot-Id' => (string) Str::uuid(), 'X-IDesk-Session-Boot-Capability' => '1'] + $this->authHeaders;
    $credential = RelayNodeCredential::sole();

    // A sent its commit, but timed out and released the volume before Web ran it.
    foreach ([$old, $new] as $headers) {
        $this->postJson($url, $body, $headers)->assertStatus(428)->assertHeader($revision, '0');
    }
    expect($credential->refresh()->instance_uid)->toBeNull()
        ->and($credential->last_used_at)->toBeNull()
        ->and($this->node->refresh()->registered_at)->toBeNull();
    $this->postJson($url, $body, [$revision => '0'] + $new)->assertOk();
    $this->getJson('/api/relay-node/config', $new + $this->ackHeaders)->assertStatus(304);
    $session = ['uuid' => (string) Str::uuid(), 'id' => '123456', 'bytes' => 42];
    $this->postJson('/api/relay-node/relay-sessions', ['sessions' => [$session]], $new)->assertOk();
    $current = $credential->refresh()->registration_revision;
    $used = $credential->getRawOriginal('last_used_at');
    expect(Str::isUuid($current))->toBeTrue()->and(RelaySession::sole()->ended_at)->toBeNull();
    $this->travel(2)->seconds();

    $this->postJson($url, ['version' => 'stale'] + $body, [$revision => '0'] + $old)->assertStatus(412);
    $this->postJson($url, $this->registration, $old)->assertStatus(428);
    $this->postJson($url, $body, $old)->assertStatus(428)->assertHeader($revision, $current);
    expect($credential->refresh()->boot_id)->toBe($new['X-IDesk-Boot-Id'])
        ->and($credential->registration_revision)->toBe($current)
        ->and($credential->reports_boot_id)->toBeTrue()
        ->and($credential->getRawOriginal('last_used_at'))->toBe($used)
        ->and($this->node->refresh()->server_version)->toBe($body['version'])
        ->and(RelaySession::sole()->ended_at)->toBeNull();
    $this->getJson('/api/relay-node/config', $new + $this->ackHeaders)->assertStatus(304);

    // Even a re-registration by B itself invalidates every outstanding commit.
    $this->postJson($url, $body, [$revision => $current] + $new)->assertOk();
    $this->postJson($url, $body, [$revision => $current] + $old)->assertStatus(412);
    expect($credential->refresh()->registration_revision)->not->toBe($current)
        ->and($credential->boot_id)->toBe($new['X-IDesk-Boot-Id'])
        ->and(RelaySession::sole()->ended_at)->toBeNull();

    $token = $this->manager->issue($this->node);
    $this->postJson($url, $body, [$revision => $current] + $old)->assertUnauthorized();
    $this->postJson($url, $body, ['Authorization' => 'Bearer '.$token] + $new)
        ->assertStatus(428)->assertHeader($revision, '0');
});

it('consumes confirmations on 304 and keeps error reports scoped to previously offered versions', function () {
    $pool = app(RelayPool::class);
    $url = '/api/relay-node/config';
    $headers = $this->ackHeaders;
    $node = $this->node;
    $this->postJson('/api/relay-node/register', $this->registration, $this->authHeaders)->assertOk();
    expect($pool->published()['nodes'])->toBe([]);
    $this->getJson($url, ['X-IDesk-Key-Fingerprint' => str_repeat('a', 64)] + $headers)->assertConflict();
    $this->getJson($url, $headers)->assertStatus(304);
    expect($node->refresh()->applied_version)->toBe(1)->and($node->last_sync_at)->not->toBeNull()
        ->and($pool->published()['nodes'][0]['uid'])->toBe($node->node_uid);
    $seen = $node->last_sync_at;
    $this->travel(2)->seconds();
    $this->getJson($url, ['X-IDesk-Node-Error' => 'unavailable'] + $headers)->assertStatus(304);
    expect($node->refresh()->last_error)->toBe('unavailable')->and($node->last_sync_at->gt($seen))->toBeTrue();
    $this->manager->update($node, ['limits' => ['total' => 300]]);
    $this->getJson($url, ['X-IDesk-Node-Error' => 'invalid-config'] + $headers)->assertOk()
        ->assertJsonPath('config_version', 2)->assertJsonPath('limits.total', 300);
    expect($node->refresh()->last_error)->toBe('unavailable');
    $this->getJson($url, ['X-IDesk-Node-Error' => 'storage-failure'] + $headers)->assertOk();
    $this->getJson($url, $headers)->assertOk();
    expect($node->refresh()->last_error)->toBe('storage-failure');
    $next = ['X-IDesk-Applied-Version' => '2', 'If-None-Match' => '"node-2"'] + $headers;
    $this->getJson($url, $next)->assertStatus(304);
    expect($node->refresh()->last_error)->toBeNull()->and($node->applied_version)->toBe(2);
    $this->manager->enable($node, false);
    $this->getJson($url, $next)->assertOk()->assertJsonPath('enabled', false);
    expect($pool->published()['nodes'])->toBe([]);
    $this->manager->enable($node, true);
    $this->getJson($url, $next)->assertOk()->assertJsonPath('enabled', true);
    expect($pool->published()['nodes'])->toBe([]);
});

it('rejects a late config ACK from the previous boot before updating sync state or returning 304', function () {
    $url = '/api/relay-node/config';
    $old = ['X-IDesk-Boot-Id' => (string) Str::uuid()];
    $new = ['X-IDesk-Boot-Id' => (string) Str::uuid()];
    $this->postJson('/api/relay-node/register', $this->registration, $old + $this->authHeaders)->assertOk();
    $this->getJson($url, $old + $this->ackHeaders)->assertStatus(304);
    $this->manager->update($this->node, ['limits' => ['total' => 300]]);
    $this->postJson('/api/relay-node/register', $this->registration, $new + $this->authHeaders)->assertOk();
    $v2 = ['X-IDesk-Applied-Version' => '2', 'If-None-Match' => '"node-2"'] + $this->ackHeaders;
    $this->getJson($url, $new + $v2)->assertStatus(304);
    $node = $this->node->refresh();
    expect($node->applied_version)->toBe(2);
    $synced = $node->last_sync_at;
    $used = RelayNodeCredential::sole()->getRawOriginal('last_used_at');
    $this->travel(2)->seconds();

    foreach ([$this->ackHeaders, $v2] as $headers) {
        $this->getJson($url, $old + ['X-IDesk-Node-Error' => 'storage-failure'] + $headers)
            ->assertConflict()->assertHeader('X-IDesk-Boot-Superseded', '1');
        expect($node->refresh()->applied_version)->toBe(2)
            ->and($node->last_sync_at->eq($synced))->toBeTrue()
            ->and($node->last_error)->toBeNull()
            ->and(RelayNodeCredential::sole()->getRawOriginal('last_used_at'))->toBe($used);
    }
    $this->getJson($url, ['X-IDesk-Key-Fingerprint' => str_repeat('b', 64)] + $old + $v2)
        ->assertConflict()->assertHeaderMissing('X-IDesk-Boot-Superseded');
    $this->getJson($url, ['X-IDesk-Boot-Id' => 'invalid'] + $v2)
        ->assertUnprocessable()->assertHeaderMissing('X-IDesk-Boot-Superseded');
    $this->getJson($url, $new + $v2)->assertStatus(304);
    expect($node->refresh()->last_sync_at->gt($synced))->toBeTrue()
        ->and(RelayNodeCredential::sole()->last_used_at->eq($node->last_sync_at))->toBeTrue();
});

it('keeps untagged config GETs and the first GET after a console upgrade compatible', function () {
    $url = '/api/relay-node/config';
    $boot = ['X-IDesk-Boot-Id' => (string) Str::uuid()];
    $this->postJson('/api/relay-node/register', $this->registration, $this->authHeaders)->assertOk();
    $this->getJson($url, $boot + $this->ackHeaders)->assertStatus(304)->assertHeader('X-IDesk-Heartbeat', '1');
    expect(RelayNodeCredential::sole()->boot_id)->toBeNull();
    $this->postJson('/api/relay-node/register', $this->registration, $boot + $this->authHeaders)->assertOk();
    $this->getJson($url, $this->ackHeaders)->assertStatus(304);
    expect(RelayNodeCredential::sole()->boot_id)->toBe($boot['X-IDesk-Boot-Id']);
});

it('attributes reports from authentication, keeps old reports nullable and rejects ownership changes', function () {
    $this->postJson('/api/relay-node/register', $this->registration, $this->authHeaders)->assertOk();
    $url = '/api/relay-node/relay-sessions';
    $legacy = '/api/server/relay-sessions';
    $session = ['uuid' => (string) Str::uuid(), 'id' => '123456', 'bytes' => 90, 'ended_at' => time()];
    $this->postJson($url, ['sessions' => [$session + ['relay_node_id' => 999]]], $this->authHeaders)->assertOk();
    $this->postJson($url, ['sessions' => [['bytes' => 4] + $session]], $this->authHeaders)->assertOk();
    $headers = ['Authorization' => 'Bearer '.config('idesk.server_secret')];
    $this->postJson($legacy, ['sessions' => [$session]], $headers)->assertUnprocessable();
    $this->postJson($legacy, ['sessions' => [['uuid' => 'legacy'] + $session]], $headers)->assertOk();
    $this->manager->delete($this->node);
    $row = RelaySession::where('uuid', $session['uuid'])->sole();
    expect($row->relay_node_id)->toBe($this->node->id)->and($row->relay_node_name)->toBe('B')
        ->and($row->bytes)->toBe(90)->and(RelaySession::where('uuid', 'legacy')->sole()->relay_node_id)->toBeNull();
});

it('pins the first response through drain and rejects a changed controller until explicit reset', function () {
    $url = '/api/relay-node/register';
    $this->postJson($url, $this->registration, $this->authHeaders)->assertOk();
    $old = $this->node->refresh()->key_fingerprint;
    expect($old)->toBe($this->ackHeaders['X-IDesk-Key-Fingerprint']);
    $this->manager->drain($this->node, true);
    $this->manager->drain($this->node, false);
    config(['idesk.public_key' => base64_encode(str_repeat('B', 32))]);
    $new = hash('sha256', str_repeat('B', 32));
    foreach ([null, $old, $new] as $sent) {
        $this->postJson($url, ['key_fingerprint' => $sent] + $this->registration, $this->authHeaders)
            ->assertConflict()->assertJsonPath('message', __('relays.key_conflict'));
    }
    $this->getJson('/api/relay-node/config', ['X-IDesk-Key-Fingerprint' => $new] + $this->ackHeaders)->assertConflict();
    expect($this->node->refresh()->key_fingerprint)->toBe($old);
    $token = $this->manager->issue($this->node);
    $instance = (string) Str::uuid();
    $auth = ['Authorization' => 'Bearer '.$token, 'X-IDesk-Instance' => $instance];
    $body = ['instance_uid' => $instance] + $this->registration;
    $this->postJson($url, ['key_fingerprint' => $old] + $body, $auth)->assertConflict();
    $this->postJson($url, $body, $auth)->assertOk();
    expect($this->node->refresh()->key_fingerprint)->toBe($new);
});

it('keeps bootless reports open for a relay that tags only heartbeats', function () {
    $headers = [
        'X-IDesk-Boot-Id' => (string) Str::uuid(),
        'X-IDesk-Heartbeat-Capability' => '1',
    ] + $this->authHeaders;
    expect(RelayNodeCredential::sole()->reports_boot_id)->toBeFalse();
    $this->postJson('/api/relay-node/register', $this->registration, $headers)->assertOk();
    $credential = RelayNodeCredential::sole();
    expect($credential->boot_id)->toBe($headers['X-IDesk-Boot-Id'])
        ->and($credential->reports_boot_id)->toBeFalse();

    $report = '/api/relay-node/relay-sessions';
    $session = ['uuid' => (string) Str::uuid(), 'id' => '123456', 'bytes' => 16];
    $this->postJson($report, ['sessions' => [$session]], $this->authHeaders)->assertOk();
    $row = RelaySession::sole();
    expect($row->ended_at)->toBeNull();
    $this->postJson('/api/relay-node/register', $this->registration, $headers)->assertOk();
    $this->postJson($report, ['sessions' => [['id' => 'other'] + $session]], $headers)->assertUnprocessable();
    expect($credential->refresh()->reports_boot_id)->toBeFalse();
    $this->postJson($report, ['sessions' => [['bytes' => 32] + $session]], $this->authHeaders)->assertOk();
    expect($row->refresh()->ended_at)->toBeNull()->and($row->bytes)->toBe(32);
    $this->postJson($report, ['sessions' => [['ended_at' => time()] + $session]], $this->authHeaders)->assertOk();
    expect($row->refresh()->ended_at)->not->toBeNull()->and($row->bytes)->toBe(32);
});

it('closes missing or mismatched boot reports after the relay declares session boot support', function () {
    $url = '/api/relay-node/relay-sessions';
    $registration = '/api/relay-node/register';
    $row = ['id' => '123456', 'uuid' => (string) Str::uuid(), 'bytes' => 37];
    $this->postJson($registration, $this->registration, $this->authHeaders)->assertOk();
    $this->postJson($url, ['sessions' => [$row]], $this->authHeaders)->assertOk();
    expect(RelaySession::sole()->ended_at)->toBeNull();

    $bound = [
        'X-IDesk-Boot-Id' => (string) Str::uuid(),
        'X-IDesk-Heartbeat-Capability' => '1',
        'X-IDesk-Session-Boot-Capability' => '1',
    ] + $this->authHeaders;
    $this->postJson($registration, $this->registration, $bound)->assertOk();
    expect(RelayNodeCredential::sole()->reports_boot_id)->toBeTrue();
    $row['uuid'] = (string) Str::uuid();
    $this->postJson($url, ['sessions' => [$row]], $this->authHeaders)->assertOk();
    $late = RelaySession::where('uuid', $row['uuid'])->sole();
    expect($late->ended_at)->not->toBeNull()->and($late->bytes)->toBe(37);
    $this->postJson($url, ['sessions' => [['bytes' => 99] + $row]], $this->authHeaders)->assertOk();
    expect($late->refresh()->ended_at)->not->toBeNull()->and($late->bytes)->toBe(99);

    $row['uuid'] = (string) Str::uuid();
    $wrong = ['X-IDesk-Boot-Id' => (string) Str::uuid()] + $this->authHeaders;
    $this->postJson($url, ['sessions' => [$row]], $wrong)->assertOk();
    expect(RelaySession::where('uuid', $row['uuid'])->sole()->ended_at)->not->toBeNull();
    $row['uuid'] = (string) Str::uuid();
    $this->postJson($url, ['sessions' => [$row]], $bound)->assertOk();
    expect(RelaySession::where('uuid', $row['uuid'])->sole()->ended_at)->toBeNull();
});

it('closes delayed untagged reports when a boot-aware replacement takes over the same instance', function () {
    $register = '/api/relay-node/register';
    $report = '/api/relay-node/relay-sessions';
    $old = [
        'X-IDesk-Boot-Id' => (string) Str::uuid(),
        'X-IDesk-Heartbeat-Capability' => '1',
    ] + $this->authHeaders;
    $new = [
        'X-IDesk-Boot-Id' => (string) Str::uuid(),
        'X-IDesk-Session-Boot-Capability' => '1',
    ] + $old;
    $this->postJson($register, $this->registration, $old)->assertOk();
    $row = ['uuid' => (string) Str::uuid(), 'id' => '123456', 'bytes' => 20];
    $this->postJson($report, ['sessions' => [$row]], $this->authHeaders)->assertOk();
    $previous = RelaySession::sole();
    expect($previous->ended_at)->toBeNull();

    $this->postJson($register, $this->registration, $new)->assertOk();
    expect($previous->refresh()->ended_at)->not->toBeNull()
        ->and(RelayNodeCredential::sole()->reports_boot_id)->toBeTrue();
    $late = ['uuid' => (string) Str::uuid()] + $row;
    $this->postJson($report, ['sessions' => [['bytes' => 60] + $row, $late]], $this->authHeaders)->assertOk();
    expect($previous->refresh()->bytes)->toBe(60)->and($previous->ended_at)->not->toBeNull()
        ->and(RelaySession::where('uuid', $late['uuid'])->sole()->ended_at)->not->toBeNull();

    $current = ['uuid' => (string) Str::uuid()] + $row;
    $headers = ['X-IDesk-Boot-Id' => $new['X-IDesk-Boot-Id']] + $this->authHeaders;
    $this->postJson($report, ['sessions' => [$current]], $headers)->assertOk();
    $this->postJson($register, $this->registration, $new)->assertOk();
    expect(RelaySession::whereNull('ended_at')->sole()->uuid)->toBe($current['uuid']);
});

it('closes only prior boots and merges late totals without resurrecting old sessions', function () {
    $register = '/api/relay-node/register';
    $report = '/api/relay-node/relay-sessions';
    $old = ['X-IDesk-Boot-Id' => (string) Str::uuid()] + $this->authHeaders;
    $new = ['X-IDesk-Boot-Id' => (string) Str::uuid()] + $this->authHeaders;
    $session = ['uuid' => (string) Str::uuid(), 'id' => '123456', 'bytes' => 90];
    $this->postJson($register, $this->registration, $old)->assertOk();
    $this->postJson($report, ['sessions' => [$session]], $old)->assertOk();
    expect(RelayNodeCredential::sole()->reports_boot_id)->toBeTrue();
    $this->postJson($register, $this->registration, $old)->assertOk();
    expect(RelaySession::sole()->ended_at)->toBeNull();
    $other = RelaySession::create(['uuid' => (string) Str::uuid(), 'rustdesk_id' => '7654321']);
    $this->postJson($register, $this->registration, $new)->assertOk();
    $row = RelaySession::where('uuid', $session['uuid'])->sole();
    expect($row->ended_at)->not->toBeNull()->and($other->refresh()->ended_at)->toBeNull();
    $this->postJson($report, ['sessions' => [
        ['bytes' => 900] + $session, ['uuid' => (string) Str::uuid()] + $session,
    ]], $old)->assertOk();
    expect($row->refresh()->bytes)->toBe(900)->and(RelaySession::whereNull('ended_at')->count())->toBe(1);
    expect(RelayNodeCredential::sole()->reports_boot_id)->toBeFalse();
    $this->postJson($report, ['sessions' => [['uuid' => (string) Str::uuid()] + $session]], $new)->assertOk();
    expect(RelaySession::whereNull('ended_at')->count())->toBe(2);
    expect(RelayNodeCredential::sole()->reports_boot_id)->toBeTrue();
    $this->postJson($report, ['sessions' => [['uuid' => (string) Str::uuid()] + $session]], $this->authHeaders)->assertOk();
    expect(RelaySession::whereNull('ended_at')->count())->toBe(2);
});
