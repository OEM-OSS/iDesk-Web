<?php

use App\Livewire\ConnectionLog;
use App\Livewire\RelayNodeManager;
use App\Livewire\SettingsPage;
use App\Models\AuditConnection;
use App\Models\ConsoleAudit;
use App\Models\Device;
use App\Models\RelayNode;
use App\Models\RelaySession;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\RelayDeployment;
use App\Services\RelayNodeManager as Nodes;
use App\Services\RelayNodeMigration;
use App\Services\RelayPool;
use App\Services\ServerLink;
use Illuminate\Http\Request;
use Livewire\Livewire;

beforeEach(function () {
    config([
        'app.url' => 'https://desk.example.test',
        'idesk.server_ref' => 'test@sha256:'.str_repeat('a', 64),
        'idesk.embedded_hbbs' => false,
        'idesk.embedded_hbbr' => false,
        'idesk.id_server' => 'desk.example.test:31116',
        'idesk.relay_server' => '',
        'idesk.public_key' => base64_encode(str_repeat('k', 32)),
        'idesk.web_relay_server' => '',
        'idesk.ws_relay_url' => '',
    ]);
    $this->manager = User::factory()->admin()->create();
});

function expectIssuedRelayScripts(object $ui, RelayNode $node): string
{
    $token = $ui->viewData('issuedToken');
    $templates = $ui->viewData('templates');
    $node = $node->fresh();
    $credential = $node->credential;
    expect($token)->toBeString()->toStartWith('idn_')
        ->and($credential->token_hash)->toBe(hash('sha256', $token))
        ->and(json_encode($credential->getAttributes(), JSON_THROW_ON_ERROR))->not->toContain($token)
        ->and(ConsoleAudit::all()->toJson())->not->toContain($token)
        ->and($ui->viewData('command'))->toBe(app(RelayDeployment::class)->command($node))->not->toContain($token);
    foreach (['bash', 'token'] as $key) {
        expect(substr_count($templates[$key], $token))->toBe(1)
            ->and($templates[$key])->toContain("cat <<'IDESK_NODE_TOKEN_EOF' > \"\$tmp\"\n".$token."\nIDESK_NODE_TOKEN_EOF\n")
            ->not->toContain('stty -echo')->not->toContain('Type YES');
    }
    foreach (['compose', 'panel', 'wss', 'uninstall'] as $key) {
        expect($templates[$key])->not->toContain($token);
    }
    $ui->assertSee($token)->assertDontSee($credential->token_hash);

    return $token;
}

it('gates the route, deployment and every write behind settings permissions', function () {
    app(RelayNodeMigration::class)->migrate();
    $this->actingAs(User::factory()->create())->get(route('relay-nodes'))->assertRedirect(route('overview'));
    $role = Role::create(['name' => 'Observer', 'permissions' => Role::normalizePermissions(['setting' => 'r'])]);
    $viewer = User::factory()->create(['role_id' => $role->id]);
    $this->actingAs($viewer)->get(route('relay-nodes'))->assertOk()->assertSeeLivewire(RelayNodeManager::class);
    foreach ([
        ['migrate'], ['takeOver', 1], ['newNode'], ['edit', 1], ['save'], ['delete', 1],
        ['enable', 1, false], ['issue', 1], ['revoke', 1], ['deployment', 1], ['setWeb', null],
    ] as $call) {
        Livewire::actingAs($viewer)->test(RelayNodeManager::class)
            ->assertDontSee(__('relays.add'))->call(...$call)->assertForbidden();
    }
    expect(RelayNode::count())->toBe(0);
});

it('requires an explicit review of the current version even before publishing an empty external pool', function () {
    Setting::put('relay_servers', 'invalid-list');
    $ui = Livewire::actingAs($this->manager)->test(RelayNodeManager::class)
        ->call('migrate')->assertSee(__('relays.unmanaged'))->assertSee(__('relays.review'))->assertViewHas('publishCount', 0);
    $pool = app(RelayPool::class);
    $version = $pool->published()['version'];
    $ui->call('takeOver', $version)->assertHasErrors('confirmed');
    $pool->bump();
    $ui->set('confirmed', true)->call('takeOver', $version)->assertHasErrors('confirmed');
    expect($pool->managed())->toBeFalse();

    $ui->set('confirmed', true)->call('takeOver', $pool->published()['version'])
        ->assertHasNoErrors()->assertSee(__('relays.waiting'))->assertDontSee(__('relays.review'));
    expect($pool->managed())->toBeTrue();

    config(['idesk.server_secret' => 'test-server-link']);
    ServerLink::recordPull('old-hbbs', '30');
    $ui->call('$refresh')->assertSee(__('relays.legacy_hbbs'))->assertDontSee(__('relays.confirmed'));
});

it('prefills only the issuing scripts and keeps reopened deployments and reusable commands free of credentials', function () {
    app(RelayNodeMigration::class)->migrate();
    $ui = Livewire::actingAs($this->manager)->test(RelayNodeManager::class)
        ->call('newNode')->set('form.name', 'East')
        ->set('form.advertise_host', 'EAST.example.test.')->set('form.advertise_port', 32117)
        ->set('form.ws_url', 'wss://east.example.test/ws/relay')
        ->set('form.limits.total', 789)->call('save')->assertHasNoErrors();
    $node = RelayNode::sole();
    $token = expectIssuedRelayScripts($ui, $node);
    $command = $ui->viewData('command');
    expect($node->advertise_host)->toBe('east.example.test')
        ->and($node->limits['total'])->toBe(789)
        ->and($command)->toContain('oemoss/idesk-server:'.config('idesk.server_ref'))
        ->toContain('https://desk.example.test')->toContain($node->node_uid)
        ->toContain('32117:21117')->toContain('127.0.0.1:21119:21119')
        ->toContain('stty -echo')->toContain('chmod 600')->toContain('IDESK_NODE_TOKEN_FILE')
        ->not->toContain($token)->not->toContain('IDESK_SERVER_SECRET');
    $ui->call('deployment', $node->id)->assertDontSee($token)
        ->assertSee($node->credential->token_prefix)->assertDontSee($node->credential->token_hash);
    expect($ui->viewData('issuedToken'))->toBeNull()
        ->and($ui->viewData('templates')['bash'])->toBe($command)
        ->and($ui->viewData('templates')['token'])->toContain('stty -echo', 'YES');

    $ui->call('issue', $node->id)->assertHasNoErrors()->assertDontSee($token);
    $replacement = expectIssuedRelayScripts($ui, $node);
    expect($replacement)->not->toBe($token)
        ->and(ConsoleAudit::all()->toJson())->not->toContain($token)
        ->and(ConsoleAudit::where('action', 'relay.rotate')->sole()->user_id)->toBe($this->manager->id);
    $ui->call('closePanel')->assertDontSee($replacement)
        ->call('deployment', $node->id)->assertDontSee($replacement)->assertDontSee($token)
        ->call('revoke', $node->id)->assertSee(__('relays.reauthorize'));
    expect($node->fresh()->credential->revoked_at)->not->toBeNull();

    config(['app.url' => 'https://desk.example.test/console/']);
    expect(app(RelayDeployment::class)->command($node))->toContain('https://desk.example.test/console');
    foreach (['http://desk.example.test', 'https://user:pw@desk.example.test', "https://desk.example.test/\nexit"] as $url) {
        config(['app.url' => $url]);
        expect(app(RelayDeployment::class)->command($node))->toBeNull();
    }
});

it('sends an issued token in the HTML only and excludes it from the signed Livewire snapshot', function () {
    app(RelayNodeMigration::class)->migrate();
    [$node] = app(Nodes::class)->create(['name' => 'West', 'advertise_host' => 'west.example.test']);
    $html = $this->actingAs($this->manager)->get(route('relay-nodes'))->assertOk()->getContent();
    $snapshot = (string) str($html)->betweenFirst('wire:snapshot="', '"');
    $component = $this->postJson(Livewire::getUpdateUri(), ['components' => [[
        'snapshot' => htmlspecialchars_decode($snapshot, ENT_QUOTES | ENT_SUBSTITUTE),
        'calls' => [['method' => 'issue', 'params' => [$node->id]]],
        'updates' => [],
    ]]], ['X-Livewire' => 'true'])->assertOk()->json('components.0');

    preg_match('/\bidn_[a-zA-Z0-9_-]{32,}/', $component['effects']['html'], $match);
    expect($match)->not->toBeEmpty()
        ->and(hash('sha256', $match[0]))->toBe($node->fresh()->credential->token_hash)
        ->and(json_encode($component['snapshot'], JSON_THROW_ON_ERROR))
        ->toContain('deploymentId')->not->toContain('issuedToken')->not->toContain($match[0])
        ->and((new ReflectionProperty(RelayNodeManager::class, 'issuedToken'))->isPrivate())->toBeTrue();
});

it('distinguishes ID and ID-1 from native WebSocket relay ports on create and edit', function () {
    app(RelayNodeMigration::class)->migrate();
    $ui = Livewire::actingAs($this->manager)->test(RelayNodeManager::class)
        ->call('newNode')->set('form.name', 'Relay')
        ->set('form.advertise_host', '203.0.113.10')->set('form.native_ws_enabled', true);
    foreach ([31116, 31115, 65534] as $port) {
        $ui->set('form.advertise_port', $port)->call('save')->assertHasErrors('form.advertise_port');
    }
    $ui->set('form.native_ws_enabled', false)->set('form.advertise_port', 31115)
        ->call('save')->assertHasNoErrors();
    $node = RelayNode::sole();
    Setting::put('id_server', '[2001:db8::1]:32116');
    $ui->call('edit', $node->id)->set('form.native_ws_enabled', true)
        ->set('form.advertise_port', 32115)->call('save')->assertHasErrors('form.advertise_port')
        ->set('form.advertise_port', 32117)->call('save')->assertHasNoErrors();
    expect($node->fresh()->native_ws_enabled)->toBeTrue()
        ->and(app(RelayDeployment::class)->command($node->fresh()))->toContain('32119:21119');
    Livewire::test(SettingsPage::class)->set('idServer', 'other.example.test:32118')
        ->call('save')->assertHasErrors('idServer');
    expect(Setting::server('id_server'))->toBe('[2001:db8::1]:32116');
});

it('validates listener, probe and WSS fields and rejects a duplicate canonical endpoint', function () {
    app(RelayNodeMigration::class)->migrate();
    $ui = Livewire::actingAs($this->manager)->test(RelayNodeManager::class)
        ->call('newNode')->set('form.name', 'West')->set('form.advertise_host', 'west.example.test');
    foreach ([
        ['listen_port', 65534, 21117], ['listen_host', 'bad-host', '0.0.0.0'],
        ['probe_host', 'http://wrong', '10.1.1.1'], ['probe_port', 0, 21117],
        ['ws_url', 'ws://wrong', ''], ['ws_url', 'wss://secret@west.example.test', ''],
        ['ws_url', 'wss://west.example.test#bad', 'wss://west.example.test/ws/relay'],
    ] as [$key, $bad, $fixed]) {
        $ui->set('form.'.$key, $bad)->call('save')->assertHasErrors('form.'.$key)->set('form.'.$key, $fixed);
    }
    $ui->call('save')->assertHasNoErrors()
        ->call('newNode', true)->set('form.name', 'Same')
        ->set('form.advertise_host', 'WEST.EXAMPLE.TEST.')->call('save')->assertHasErrors('advertise_host');
    expect(RelayNode::count())->toBe(1);
});

it('manages a legacy endpoint, web routing, disablement, upgrade and removal', function () {
    app(RelayNodeMigration::class)->migrate();
    $ui = Livewire::actingAs($this->manager)->test(RelayNodeManager::class)
        ->call('newNode', true)->set('form.name', 'North')
        ->set('form.advertise_host', '[2001:db8::a]')->set('form.ws_url', 'wss://north.example.test/ws/relay')
        ->call('save')->assertHasNoErrors()->assertSee('[2001:db8::a]:21117');
    $node = RelayNode::sole();
    $ui->call('setWeb', $node->id)->assertSee(__('relays.web_default'));
    expect(Setting::get(RelayPool::WEB))->toBe($node->node_uid);
    $pool = app(RelayPool::class);
    $pool->takeOver();
    $published = $pool->published();
    $ack = Request::create('/api/server/policy');
    $ack->headers->set('X-IDesk-Relay-Applied-Version', (string) $published['version']);
    $ack->headers->set('X-IDesk-Relay-Probe-Version', (string) $published['version']);
    $ack->headers->set('X-IDesk-Relay-Probe-Result', '1');
    $pool->acknowledge($ack, $published);
    $ui->call('$refresh')->assertSee(__('relays.reachable'))->assertSee(__('relays.confirmed'));
    $ui->call('enable', $node->id, false);
    $ui->assertDontSee(__('relays.reachable'))->assertSee(__('relays.unprobed'));
    expect($pool->published()['nodes'])->toBe([]);
    $ui->call('enable', $node->id, true);
    expect($pool->published()['nodes'])->toHaveCount(1);
    $ui->call('issue', $node->id)->assertSee(__('relays.token_once'));
    $upgraded = expectIssuedRelayScripts($ui, $node);
    expect($pool->published()['nodes'])->toBe([])
        ->and($node->fresh()->kind)->toBe('managed');
    $ui->call('$refresh')->assertDontSee($upgraded)->call('delete', $node->id);
    expect(RelayNode::count())->toBe(0)->and(RelayNode::onlyTrashed()->count())->toBe(1)
        ->and(Setting::get(RelayPool::WEB))->toBeNull();
});

it('retains embedded lifecycle control in the deployment and allows speed limits', function () {
    config(['idesk.embedded_hbbr' => true, 'idesk.hbbr_port' => 21117]);
    app(RelayNodeMigration::class)->migrate();
    $node = RelayNode::sole();
    foreach (['delete', 'issue'] as $action) {
        Livewire::actingAs($this->manager)->test(RelayNodeManager::class)
            ->call($action, $node->id)->assertForbidden();
    }
    Livewire::actingAs($this->manager)->test(RelayNodeManager::class)
        ->call('edit', $node->id)->set('form.listen_port', 1234)->set('form.limits.single', 77)
        ->call('save')->assertHasNoErrors();
    expect($node->fresh()->listen_port)->toBe(21117)->and($node->fresh()->limits['single'])->toBe(77);
});

it('filters and exports session snapshots only for visible devices, even after a node is retired', function () {
    $viewer = User::factory()->create();
    $nodes = [];
    foreach (['East', 'South', 'Hidden'] as $index => $name) {
        $id = '90909'.$index;
        Device::create(['rustdesk_id' => $id, 'uuid' => 'peer-'.$index, 'user_id' => $index < 2 ? $viewer->id : null]);
        $node = RelayNode::create(['kind' => 'managed', 'name' => $name, 'advertise_host' => $name.'.test']);
        $nodes[] = $node;
        $session = RelaySession::create([
            'uuid' => 'session-'.$index, 'rustdesk_id' => $id, 'started_at' => now(),
            'relay_node_id' => $node->id, 'relay_node_name' => $name.' snapshot',
        ]);
        $row = AuditConnection::create(['rustdesk_id' => $id, 'action' => 'close', 'from_peer' => '8888', 'conn_type' => 0]);
        $row->relaySession()->associate($session)->save();
    }
    $nodes[0]->delete();
    $log = Livewire::actingAs($viewer)->test(ConnectionLog::class)
        ->assertSee('East snapshot')->assertSee('South snapshot')->assertDontSee('Hidden snapshot')
        ->set('relayNode', (string) $nodes[0]->id)->assertSee('909090')->assertDontSee('909091')
        ->call('export')->assertFileDownloaded('connection-log.csv');
    expect(base64_decode($log->effects['download']['content']))->toContain('East snapshot')
        ->not->toContain('South snapshot')->not->toContain('Hidden snapshot');
    $log->set('relayNode', (string) $nodes[2]->id)->assertDontSee('909092')->assertDontSee('Hidden snapshot')
        ->call('resetFilters')->assertSet('relayNode', '');
});
