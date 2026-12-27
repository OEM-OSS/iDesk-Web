<?php

use App\Livewire\RelayNodeManager;
use App\Livewire\RelayNodeMonitor;
use App\Models\ConsoleAudit;
use App\Models\RelayNode;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\RelayDeployment;
use App\Services\RelayNodeManager as Nodes;
use App\Services\RelayNodeMigration;
use App\Services\RelayPool;
use Livewire\Livewire;

beforeEach(function () {
    config([
        'app.url' => 'https://desk.example.test',
        'idesk.server_ref' => 'test',
        'idesk.embedded_hbbs' => false,
        'idesk.embedded_hbbr' => false,
        'idesk.id_server' => 'desk.example.test:31116',
        'idesk.relay_server' => '',
        'idesk.public_key' => base64_encode(str_repeat('k', 32)),
        'idesk.web_relay_server' => '',
        'idesk.ws_relay_url' => '',
    ]);
    $this->manager = User::factory()->admin()->create();
    app(RelayNodeMigration::class)->migrate();
    app(RelayPool::class)->takeOver();
});

it('validates capacity independently of rate limits and requires a WSS endpoint for probes', function () {
    $ui = Livewire::actingAs($this->manager)->test(RelayNodeManager::class)
        ->call('newNode')->set('form.name', 'East')->set('form.advertise_host', 'east.example.test')
        ->set('form.capacity_mbps', 0)->set('form.capacity_pairs', -1)
        ->set('form.recover_pct', 80)->set('form.wss_probe_enabled', true)
        ->call('save')->assertHasErrors(['form.capacity_mbps', 'form.capacity_pairs', 'form.recover_pct', 'form.ws_url'])
        ->set('form.capacity_mbps', 200)->set('form.capacity_pairs', 75)->set('form.limits.total', 150)
        ->set('form.warn_pct', 90)->set('form.ws_url', 'wss://east.example.test/ws/relay')
        ->call('save')->assertHasNoErrors();

    $node = RelayNode::sole();
    expect($node->capacity_mbps)->toBe(200)->and($node->capacity_pairs)->toBe(75)
        ->and($node->limits['total'])->toBe(150)->and($node->wss_probe_enabled)->toBeTrue()
        ->and($node->warn_pct)->toBe(90)->and($node->recover_pct)->toBe(80);
    $token = $ui->viewData('issuedToken');
    $templates = $ui->viewData('templates');
    expect(array_keys($templates))->toBe(['bash', 'compose', 'panel', 'token']);
    foreach ($templates as $key => $text) {
        $ui->assertSee(__('relays.tab_'.$key));
        expect($text)->not->toContain($token)->not->toContain($node->credential->token_hash)
            ->not->toContain('IDESK_NODE_TOKEN:')->not->toContain('IDESK_SERVER_SECRET');
    }
    $ui->assertSee($token)->call('deployment', $node->id)->assertDontSee($token)
        ->call('edit', $node->id)->assertSet('form.capacity_pairs', 75)
        ->set('form.capacity_pairs', '')->set('form.wss_probe_enabled', false)
        ->call('save')->assertHasNoErrors();
    expect($node->fresh()->capacity_pairs)->toBeNull()->and($node->fresh()->wss_probe_enabled)->toBeFalse();
});

it('isolates 1Panel paths by full UID and preserves existing Bash volumes and TCP to WS mappings', function () {
    $deployment = app(RelayDeployment::class);
    foreach (['aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 'aaaaaaaa-bbbb-4bbb-8bbb-bbbbbbbbbbbb'] as $uid) {
        $node = new RelayNode([
            'kind' => 'managed', 'node_uid' => $uid, 'listen_port' => 21117,
            'advertise_host' => '192.0.2.15', 'advertise_port' => 32117, 'native_ws_enabled' => true,
        ]);
        $templates = $deployment->templates($node);
        $dir = '/opt/idesk/relay-'.$uid;
        expect($templates['panel'])->toContain('name: idesk-'.$uid)
            ->toContain($dir.'/data:/root')->toContain('source: '.$dir.'/node_token')
            ->toContain('read_only: true')->toContain('create_host_path: false')
            ->toContain('"32117:21117"')->toContain('"32119:21119"')
            ->and($templates['compose'])->toContain('source: ./node_token')->toContain('relay-data:/root')
            ->and($templates['bash'])->toContain('$HOME/.config/idesk/relay-'.$uid)
            ->toContain('relay-data:/root')->toContain('--force-recreate')
            ->and($templates['token'])->toContain('dir='.$dir)->toContain('! -L "$dir/data"');
        foreach (['token', 'bash'] as $script) {
            expect($templates[$script])->toContain('set +x')->toContain('umask 077')->toContain('chmod 700')
                ->toContain('read -r -s')->toContain('== YES')->toContain('! -L node_token')
                ->toContain('mktemp ./node_token.')->toContain('chmod 600 "$tmp"')->toContain('mv -fT "$tmp" node_token');
        }
    }
});

it('gates scheduling and maintenance, records the operator and keeps audit entries out of read-only details', function () {
    [$node] = app(Nodes::class)->create(['name' => 'West', 'advertise_host' => 'west.example.test']);
    $role = Role::create(['name' => 'Observer', 'permissions' => Role::normalizePermissions(['setting' => 'r'])]);
    $viewer = User::factory()->create(['role_id' => $role->id]);
    foreach ([['scheduling', true], ['drain', $node->id, true]] as $call) {
        Livewire::actingAs($viewer)->test(RelayNodeManager::class)->call(...$call)->assertForbidden();
    }
    expect($node->fresh()->draining)->toBeFalse();
    $ui = Livewire::actingAs($this->manager)->test(RelayNodeManager::class)
        ->call('scheduling', true)->call('drain', $node->id, true)->assertHasNoErrors();
    expect(Setting::get('relay_capacity_scheduling'))->toBe('1')
        ->and($node->fresh()->draining)->toBeTrue()->and($node->fresh()->enabled)->toBeTrue();
    $ui->call('drain', $node->id, false)->assertHasNoErrors();
    expect($node->fresh()->draining)->toBeFalse();
    foreach (['relay.scheduling', 'relay.drain_started', 'relay.drain_cancelled'] as $action) {
        expect(ConsoleAudit::where('action', $action)->sole()->user_id)->toBe($this->manager->id);
    }

    ConsoleAudit::system('relay.high_load', 'Private relay event', 'relay_node', (string) $node->id);
    $params = ['ids' => [$node->id]];
    Livewire::actingAs($viewer)->test(RelayNodeMonitor::class, $params)
        ->assertSeeHtml('document.hidden')->assertSeeHtml('clearInterval(this.timer)')
        ->call('details', $node->id)->assertSee(__('relays.trend'))->assertDontSee('Private relay event')
        ->call('details', $node->id + 1)->assertStatus(404);
    Livewire::actingAs($this->manager)->test(RelayNodeMonitor::class, $params)
        ->call('details', $node->id)->assertSee('Private relay event')
        ->call('details', $node->id)->assertDontSee('Private relay event');
});
