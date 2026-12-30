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

function relayDeploymentNode(array $overrides = []): RelayNode
{
    return new RelayNode($overrides + [
        'kind' => 'managed', 'node_uid' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
        'advertise_host' => 'east.example.test', 'advertise_port' => 32117, 'listen_port' => 21117,
    ]);
}

it('validates capacity independently of rate limits and requires a WSS endpoint for probes', function () {
    $ui = Livewire::actingAs($this->manager)->test(RelayNodeManager::class)
        ->call('newNode')->assertSeeHtml('id="relay-form-title"')
        ->set('form.name', 'East')->set('form.advertise_host', 'east.example.test')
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
    $ui->call('edit', $node->id)->assertSet('form.capacity_pairs', 75)
        ->set('form.capacity_pairs', '')->set('form.wss_probe_enabled', false)
        ->call('save')->assertHasNoErrors();
    expect($node->fresh()->capacity_pairs)->toBeNull()->and($node->fresh()->wss_probe_enabled)->toBeFalse();
});

it('keeps all six copy targets and keyboard navigation local to the issuing response', function () {
    [$node] = app(Nodes::class)->create(['name' => 'East', 'advertise_host' => 'east.example.test']);
    $ui = Livewire::actingAs($this->manager)->test(RelayNodeManager::class)
        ->call('issue', $node->id)->assertHasNoErrors()
        ->assertSeeHtml('x-on:keydown.left.prevent')->assertSeeHtml('x-on:keydown.right.prevent')
        ->assertSee(__('relays.wss_setup'))->assertSee(__('relays.wss_bridge', ['port' => $node->listen_port + 2]))
        ->assertSee(__('relays.uninstall_warning', ['project' => 'idesk-'.$node->node_uid]))
        ->assertSeeHtml('data-copy-target="relay-issued-token"');
    $token = $ui->viewData('issuedToken');
    $templates = $ui->viewData('templates');
    $tabs = [
        'bash' => __('relays.tab_bash'), 'compose' => __('relays.tab_compose'),
        'panel' => __('relays.tab_panel'), 'token' => __('relays.tab_token'),
        'wss' => __('relays.tab_wss'), 'uninstall' => __('relays.tab_uninstall'),
    ];
    preg_match_all('/<button\b[^>]*\bid="relay-tab-([a-z]+)"[^>]*>/', $ui->html(), $matches);
    expect(array_keys($templates))->toBe(array_keys($tabs))->and($matches[1])->toBe(array_keys($tabs))
        ->and(implode('', $matches[0]))->not->toContain('wire:')
        ->and(substr_count($ui->html(), e(__('relays.token_prefilled'))))->toBe(2)
        ->and(substr_count($ui->html(), e(__('relays.key_conflict'))))->toBeGreaterThanOrEqual(6)
        ->and($templates['compose'])->toContain('409', 'node_snapshot.json', 'instance_uid');
    $credential = $node->fresh()->credential;
    foreach ($tabs as $key => $label) {
        $ui->assertSee($label)->assertSeeHtml('aria-controls="relay-panel-'.$key.'"')
            ->assertSeeHtml("x-on:click=\"tab = '".$key."'\"")
            ->assertSeeHtml('data-copy-target="relay-command-'.$key.'"')->assertSeeHtml('id="relay-command-'.$key.'"');
        expect($templates[$key])->not->toContain($credential->token_hash)
            ->not->toContain('IDESK_NODE_TOKEN:')->not->toContain('IDESK_SERVER_SECRET');
    }
    $ui->assertSee($token)->assertDontSee(__('relays.token_manual'))
        ->call('deployment', $node->id)->assertDontSee($token)->assertDontSeeHtml('id="relay-issued-token"')
        ->assertDontSee(__('relays.token_prefilled'))->assertSee(__('relays.token_manual'))
        ->assertSee($credential->token_prefix)->assertDontSee($credential->token_hash);
});

it('embeds only bounded URL-safe tokens and treats any malformed input as absent', function () {
    $node = relayDeploymentNode();
    $deployment = app(RelayDeployment::class);
    $interactive = $deployment->templates($node);
    $minimum = str_repeat('Az0_', 7).'9_b-';
    foreach ([$minimum, str_repeat($minimum, 8)] as $token) {
        $issued = $deployment->templates($node, $token);
        foreach (['bash', 'token'] as $key) {
            expect($issued[$key])->toContain("\n".$token."\nIDESK_NODE_TOKEN_EOF\n")
                ->not->toContain('stty -echo')->not->toContain('Type YES')->toContain('chmod 600 "$tmp"', 'reuse=no');
        }
        foreach (['compose', 'panel', 'wss', 'uninstall'] as $key) {
            expect($issued[$key])->toBe($interactive[$key]);
        }
    }
    foreach (['', substr($minimum, 1), str_repeat('x', 257), $minimum."\n",
        $minimum."\nIDESK_NODE_TOKEN_EOF\n", $minimum.'$(id)', $minimum."'", $minimum.'/'] as $invalid) {
        expect($deployment->templates($node, $invalid))->toBe($interactive);
    }
});

it('isolates 1Panel paths by full UID and preserves existing Bash volumes and TCP to WS mappings', function () {
    $deployment = app(RelayDeployment::class);
    foreach (['aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 'aaaaaaaa-bbbb-4bbb-8bbb-bbbbbbbbbbbb'] as $uid) {
        $node = relayDeploymentNode(['node_uid' => $uid, 'advertise_host' => '192.0.2.15', 'native_ws_enabled' => true]);
        $templates = $deployment->templates($node);
        $dir = '/opt/idesk/relay-'.$uid;
        expect($templates['panel'])->toContain('name: idesk-'.$uid)
            ->toContain($dir.'/data:/root')->toContain('source: '.$dir.'/node_token')
            ->toContain('read_only: true')->toContain('create_host_path: false')
            ->toContain('"32117:21117"')->toContain('"32119:21119"')
            ->and($templates['compose'])->toContain('source: ./node_token')->toContain('relay-data:/root')
            ->and($templates['bash'])->toContain('$HOME/.config/idesk/relay-'.$uid)
            ->toContain('relay-data:/root')->toContain('--force-recreate')
            ->and($templates['token'])->toContain($dir)->toContain('! -L "$dir/data"')
            ->and($templates['wss'])->toContain('proxy_pass http://127.0.0.1:32119/;');
    }
});

it('produces POSIX shell entry points with private atomic writes and distinct rerun policies', function () {
    $templates = app(RelayDeployment::class)->templates(relayDeploymentNode());
    foreach (['bash' => 'IDESK_DEPLOY', 'token' => 'IDESK_TOKEN', 'uninstall' => 'IDESK_UNINSTALL'] as $key => $end) {
        expect($templates[$key])->toStartWith("sh <<'".$end."'\n")->toEndWith("\n".$end)
            ->toContain('command -v sudo', 'command -v doas', '/dev/tty')
            ->not->toMatch('/\[\[\s|=~|\bread\s+(-\w+\s+)*-\w*s|\bmv -fT|\becho -e\b/');
    }
    foreach (['bash', 'token'] as $key) {
        expect($templates[$key])->toContain('set +x', 'umask 077', 'chmod 700', 'stty -echo', 'trap')
            ->toContain('! -L ./node_token', 'mktemp ./node_token.XXXXXX', 'chmod 600 "$tmp"')
            ->toContain('[ ! -d ./node_token ] && mv -f "$tmp" ./node_token');
    }
    expect($templates['bash'])->toContain('reuse=yes', '-s ./node_token', '! -L ./compose.yaml')->not->toContain('Type YES')
        ->and($templates['token'])->toContain('reuse=no', 'Type YES', '[ "$confirm" = YES ]');
});

it('requires installation consent and offers official and Aliyun Docker sources without replacing daemon settings', function () {
    $script = app(RelayDeployment::class)->command(relayDeploymentNode());
    expect($script)->toContain('command -v docker', '$SUDO docker compose version', 'docker info', '[y/N]', 'y|Y|yes|YES')
        ->toContain('1) Official', '2) Aliyun', "''|1) source_id=1", 'read -r source_id </dev/tty')
        ->toContain('https://get.docker.com', 'curl -fsSL', 'wget -qO-', '--mirror Aliyun')
        ->toContain('apk add --no-cache docker docker-cli-compose', '/etc/alpine-release', 'https://mirrors.aliyun.com/alpine/')
        ->toContain('pacman -Sy --noconfirm docker docker-compose', 'https://mirrors.aliyun.com/docker-ce')
        ->toContain('apt-get', 'signed-by=', 'gpg', 'dnf', 'yum', 'fedora/docker-ce.repo', 'centos/docker-ce.repo', 'zypper')
        ->toContain('docker-ce docker-ce-cli containerd.io docker-compose-plugin')
        ->toContain('rc-service docker start', 'systemctl enable --now docker', 'service docker start')
        ->not->toContain('/etc/docker/daemon.json');
});

it('routes known Aliyun distributions directly and makes both APT installation steps noninteractive', function () {
    $script = app(RelayDeployment::class)->command(relayDeploymentNode());
    $download = strpos($script, 'https://get.docker.com');
    expect($download)->not->toBeFalse();
    $beforeDownload = (string) str(substr($script, 0, $download))->squish();
    expect($beforeDownload)
        ->toContain('if [ "$source_id" = 2 ]; then case "$ID" in '
            .'debian|ubuntu) aliyun_apt; exit ;; '
            .'centos|rhel|rocky|almalinux|fedora) install_rpm; exit ;; esac fi')
        ->toContain('$SUDO env DEBIAN_FRONTEND=noninteractive apt-get install -y ca-certificates curl')
        ->toContain('$SUDO env DEBIAN_FRONTEND=noninteractive apt-get install -y docker-ce docker-ce-cli containerd.io docker-compose-plugin');
    expect(substr_count($script, 'apt-get install -y'))->toBe(2)
        ->and(substr($script, $download))->toContain('--mirror Aliyun');
});

it('shares one Docker start and bounds readiness polling on both install and stopped-service paths', function () {
    $script = app(RelayDeployment::class)->command(relayDeploymentNode());
    expect((string) str($script)->squish())
        ->toContain('wait_engine() { attempt=0 while [ "$attempt" -lt 10 ]; do sleep 1 '
            .'if select_engine; then return 0; fi attempt=$((attempt + 1)) done fail ')
        ->toContain('needs_start=no if ! compose_available; then')
        ->toContain('needs_start=yes elif ! select_engine; then needs_start=yes fi')
        ->toContain('if [ "$needs_start" = yes ]; then start_docker wait_engine fi');
    expect(preg_match_all('/^\h*start_docker\h*$/m', $script))->toBe(1);
});

it('maps a safe WSS location to the actual published WebSocket port even when the public TCP port collides', function () {
    $deployment = app(RelayDeployment::class);
    $node = relayDeploymentNode(['ws_url' => 'wss://east.example.test:9443/edge-v2/hbbr_1///?ignored=1']);
    foreach ([[21117, 32117, 21119], [22117, 22119, 22117]] as [$listen, $public, $proxy]) {
        $node->listen_port = $listen;
        $node->advertise_port = $public;
        $templates = $deployment->templates($node);
        foreach (['compose', 'panel'] as $key) {
            expect($templates[$key])->toContain('"'.$public.':'.$listen.'"', '"127.0.0.1:'.$proxy.':'.($listen + 2).'"');
        }
        expect($templates['wss'])->toContain('location ^~ /edge-v2/hbbr_1 {', 'proxy_pass http://127.0.0.1:'.$proxy.'/;')
            ->toContain('proxy_http_version 1.1;', 'proxy_set_header Upgrade $http_upgrade;', 'proxy_set_header Connection "upgrade";')
            ->toContain('proxy_set_header Host $host;', 'proxy_set_header X-Real-IP $remote_addr;')
            ->toContain('proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;', 'proxy_set_header X-Forwarded-Proto $scheme;')
            ->toContain('proxy_read_timeout 3600s;', 'proxy_send_timeout 3600s;', 'proxy_buffering off;');
    }
});

it('matches only the root location for a bare WSS domain with or without a trailing slash', function (string $url) {
    $node = relayDeploymentNode();
    $node->ws_url = $url;
    expect(app(RelayDeployment::class)->templates($node)['wss'])->toContain('location = / {')
        ->not->toContain('location ^~ /ws/relay {', 'location / {');
})->with(['wss://east.example.test', 'wss://east.example.test/']);

it('falls back to the default location for absent and unsafe WSS paths', function () {
    $deployment = app(RelayDeployment::class);
    $node = relayDeploymentNode();
    $defaults = $deployment->templates($node);
    expect($defaults['compose'])->toContain('"127.0.0.1:21119:21119"');
    expect($defaults['compose'])->toContain('--trusted-proxies', 'X-Forwarded-For');
    $fallback = $defaults['wss'];
    expect($fallback)->toContain('location ^~ /ws/relay {', 'proxy_pass http://127.0.0.1:21119/;');
    foreach (['/evil;return', '/evil{', '/evil}', "/evil\nline", '/evil$host', '/evil\\test', '/../admin', '/evil%0a'] as $path) {
        $node->ws_url = 'wss://east.example.test'.$path;
        expect($deployment->templates($node)['wss'])->toBe($fallback);
    }
});

it('requires confirmation and confines uninstall to the selected Compose project and its two directories', function () {
    $node = relayDeploymentNode();
    $script = app(RelayDeployment::class)->templates($node)['uninstall'];
    $confirmation = 'case "$consent" in y|Y|yes|YES) ;; *) exit 0 ;; esac';
    expect(app(RelayDeployment::class)->command($node))->toContain($confirmation);
    expect($script)->toContain('[y/N]', $confirmation, 'project=idesk-'.$node->node_uid)
        ->toContain('$HOME/.config/idesk/relay-'.$node->node_uid, '/opt/idesk/relay-'.$node->node_uid)
        ->toContain('! -L "$home_dir"', '! -L "$panel_dir"', 'rmdir "$HOME/.config/idesk"', 'rmdir /opt/idesk')
        ->toContain('label="com.docker.compose.project=$project"', 'docker stop "$container"', 'docker rm "$container"')
        ->toContain('network rm "$network"', 'volume rm "$volume"', '1Panel', 'iDesk')
        ->not->toMatch('/\bprune\b|\b(systemctl|rc-service|service)\b.*\b(stop|disable)\b|relay-\*/');
    foreach (['$home_dir', '$panel_dir'] as $dir) {
        expect($script)->toContain('docker compose -f "'.$dir.'/compose.yaml" -p "$project" down -v --remove-orphans');
    }
    foreach (['ps', 'network ls', 'volume ls'] as $command) {
        expect($script)->toMatch('/docker '.$command.' [^\n]*--filter "label=\$label"/');
    }
    expect(strpos($script, $confirmation))->toBeLessThan(strpos($script, 'down -v --remove-orphans'));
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
        ->assertSeeHtml("querySelector('.dropdown-menu.show')")->assertDontSeeHtml('$parent.edit(')
        ->call('details', $node->id)->assertSee(__('relays.trend'))->assertDontSee('Private relay event')
        ->assertSee(__('relays.detail_config'))->assertDontSee(__('relays.detail_events'))
        ->assertDontSee(__('relays.capacity_capped'))
        ->call('details', $node->id + 1)->assertStatus(404);
    Livewire::actingAs($this->manager)->test(RelayNodeMonitor::class, $params)
        ->assertSeeHtml('$parent.edit(')->assertSeeHtml('data-bs-toggle="dropdown"')
        ->call('details', $node->id)->assertSee('Private relay event')
        ->assertSee(__('relays.detail_events'))
        ->call('details', $node->id)->assertDontSee('Private relay event');
});

it('refreshes monitor rows for same-second metadata and credential changes without exposing a secret', function () {
    $this->freezeTime();
    [$node, $token] = app(Nodes::class)->create(['name' => 'East', 'advertise_host' => 'east.example.test']);
    $ui = Livewire::actingAs($this->manager)->test(RelayNodeManager::class)
        ->assertSee('East')->assertDontSee($token);
    $initial = $ui->viewData('monitorKey');
    $ui->call('edit', $node->id)->set('form.region', 'East region')
        ->call('save')->assertHasNoErrors()->assertSee('East region');
    $edited = $ui->viewData('monitorKey');
    expect($edited)->not->toBe($initial);
    $ui->call('revoke', $node->id)->assertSee(__('relays.reauthorize'));
    $revoked = $ui->viewData('monitorKey');
    expect($revoked)->not->toBe($edited);
    $ui->call('issue', $node->id)->assertSee(__('relays.token_once'))->assertDontSee($token);
    expect($ui->viewData('monitorKey'))->not->toBe($revoked);
    $rotated = $ui->viewData('issuedToken');
    $ui->call('closePanel')->call('refreshNodes')->assertDontSee($rotated)
        ->assertDontSee($node->fresh()->credential->token_hash)->assertSee(__('relays.pending'));
});

it('filters only the mounted page and keeps the log link separate from private audit details', function () {
    [$idle] = app(Nodes::class)->create(['name' => 'Idle', 'advertise_host' => 'idle.example.test']);
    [$drain] = app(Nodes::class)->create(['name' => 'Drain', 'advertise_host' => 'drain.example.test']);
    [$off] = app(Nodes::class)->create(['name' => 'Off', 'advertise_host' => 'off.example.test']);
    app(Nodes::class)->drain($drain, true);
    app(Nodes::class)->enable($off, false);
    $role = Role::create(['name' => 'Log reader', 'permissions' => Role::normalizePermissions(['setting' => 'r', 'audit' => 'r'])]);
    $viewer = User::factory()->create(['role_id' => $role->id]);
    $ui = Livewire::actingAs($viewer)->test(RelayNodeMonitor::class, ['ids' => [$idle->id, $drain->id]])
        ->assertSee(route('logs.connections', ['relayNode' => $idle->id]))
        ->assertDontSee('off.example.test')->assertDontSeeHtml('$parent.issue(')
        ->call('details', $idle->id)->assertDontSee(__('relays.detail_events'));
    expect($ui->viewData('counts')->sortKeys()->all())->toBe(['attention' => 1, 'draining' => 1]);
});
