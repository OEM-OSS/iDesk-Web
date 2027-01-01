<?php

use App\Contracts\TcpProbe;
use App\Models\RelayNode;
use App\Models\Setting;
use App\Services\AdvertisedRelays;
use App\Services\FleetDiagnostics;
use App\Services\RelayAddress;
use App\Services\RelayLimits;
use App\Services\RelayNodeManager;
use App\Services\RelayNodeMigration;
use App\Services\RelayPool;
use App\Services\ServerLink;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

beforeEach(function () {
    config([
        'idesk.embedded_hbbs' => true, 'idesk.embedded_hbbr' => false,
        'idesk.public_key' => base64_encode(str_repeat('A', 32)), 'idesk.server_secret' => Str::random(48),
        'idesk.id_server' => '', 'idesk.server_dir' => '', 'idesk.relay_server' => '',
        'idesk.web_relay_server' => '', 'idesk.ws_relay_url' => '',
    ]);
    $this->migration = app(RelayNodeMigration::class);
    $this->pool = app(RelayPool::class);
    $this->policyHeaders = ['Authorization' => 'Bearer '.config('idesk.server_secret'), 'X-IDesk-Relay-Capability' => '1'];
});

it('preserves order, regions and local limits, coalesces aliases and freezes all legacy writers', function () {
    config(['idesk.embedded_hbbr' => true, 'idesk.relay_server' => 'a.example:30017', 'idesk.hbbr_port' => 21117]);
    $old = json_encode([
        ['address' => 'B.Example.', 'geo' => 'North'], ['address' => 'b.example:21117'],
        ['address' => 'A.example:30017'], ['address' => '[2001:db8::1]:31117'],
    ]);
    Setting::put('relay_servers', $old);
    Setting::put('relay_server', 'ignored.example');
    Setting::put('relay_limits', '{"total":222}');
    $this->migration->migrate();
    $version = $this->pool->published()['version'];
    $this->migration->migrate();
    expect($this->pool->published()['version'])->toBe($version)
        ->and(RelayNode::count())->toBe(3)
        ->and(Setting::relayServers())->toBe([
            ['address' => 'b.example:21117', 'geo' => 'North'],
            ['address' => 'a.example:30017', 'geo' => ''],
            ['address' => '[2001:db8::1]:31117', 'geo' => ''],
        ]);
    $local = RelayNode::where('kind', 'embedded')->sole();
    expect($local->limits['total'])->toBe(222)->and($local->listen_port)->toBe(21117)
        ->and($local->probe_host)->toBe('127.0.0.1')->and($local->advertise_port)->toBe(30017)
        ->and(RelayNode::where('kind', 'legacy')->whereNotNull('limits')->exists())->toBeFalse();
    Setting::put('relay_servers', '[]');
    Setting::put('relay_server', '');
    expect(app(AdvertisedRelays::class)->apply())->toBeFalse()
        ->and(app(RelayLimits::class)->save(RelayLimits::DEFAULTS))->toBeFalse()
        ->and(Setting::get('relay_servers'))->toBe($old)
        ->and(Setting::get('relay_server'))->toBe('ignored.example')
        ->and(Setting::get('relay_limits'))->toBe('{"total":222}');
});

it('keeps an external hbbs on its own static list until explicit takeover and follows the environment', function () {
    config(['idesk.embedded_hbbs' => false, 'idesk.relay_server' => 'b.example']);
    $this->migration->migrate();
    expect(app(ServerLink::class)->policy())->not->toHaveKey('relay_pool');
    config(['idesk.relay_server' => 'C.example:30117']);
    $this->migration->migrate();
    $this->pool->takeOver();
    expect(app(ServerLink::class)->policy()['relay_pool']['nodes'][0]['host'])->toBe('c.example');
    $this->getJson('/api/server/policy', ['Authorization' => $this->policyHeaders['Authorization']])->assertOk();
    expect($this->pool->summary()['legacy_hbbs'])->toBeTrue()
        ->and($this->pool->summary()['applied_version'])->toBeNull();
});

it('uses the legacy TCP checks after import until the external pool is managed', function (bool $reachable) {
    config(['idesk.embedded_hbbs' => false, 'idesk.embedded_server' => false, 'idesk.relay_server' => 'b.example:30117']);
    $this->migration->migrate();
    expect($this->pool->migrated())->toBeTrue()->and($this->pool->managed())->toBeFalse();
    $this->mock(TcpProbe::class)->shouldReceive('check')->twice()->with('b.example', 30117, 1.0)
        ->andReturn(['ok' => $reachable, 'latency_ms' => 1, 'error' => null]);
    $health = app(FleetDiagnostics::class);
    expect($health->readiness())->toBe([
        'ready' => $reachable, 'database' => true, 'id_server' => true, 'relay_server' => $reachable,
    ])->and($health->report()['services']['relay_server']['ok'])->toBe($reachable);
})->with([true, false]);

it('keeps a damaged pool for review and never substitutes the environment silently', function () {
    config(['idesk.relay_server' => 'a.example']);
    Setting::put('relay_servers', '[{"address":"0.0.0.0"}]');
    $this->migration->migrate();
    expect($this->pool->managed())->toBeFalse()->and(Setting::get('relay_migration_review'))->not->toBeNull()
        ->and(RelayNode::count())->toBe(0);
    $this->pool->takeOver();
    expect(Setting::get('relay_migration_review'))->toBeNull();
});

it('preserves an old ID directory list without assigning native sessions to a new local relay', function () {
    $dir = sys_get_temp_dir().'/relay-list-'.Str::uuid();
    mkdir($dir, 0700);
    try {
        file_put_contents($dir.'/.env', "RELAY_SERVERS=B.example,c.example:30117\n");
        config(['idesk.embedded_hbbr' => true, 'idesk.server_dir' => $dir,
            'idesk.relay_server' => 'a.example', 'app.url' => 'https://a.example']);
        $this->migration->migrate();
        $this->migration->migrate();
        $local = RelayNode::where('kind', 'embedded')->sole();
        expect($local->native_enabled)->toBeFalse()->and(Setting::get(RelayPool::WEB))->toBe($local->node_uid)
            ->and(array_column($this->pool->published()['nodes'], 'host'))->toBe(['b.example', 'c.example']);
    } finally {
        unlink($dir.'/.env');
        rmdir($dir);
    }
});

it('rejects non-routable declarations', function (string $address) {
    expect(fn () => RelayAddress::parse($address))->toThrow(InvalidArgumentException::class);
})->with(['::', '[::]:21117', '0.0.0.0', 'example:0', 'a:65536', 'relay/path']);

it('keeps a healthy published pool healthy with an additional unregistered node', function () {
    $this->migration->migrate();
    $manager = app(RelayNodeManager::class);
    $manager->createLegacy(['name' => 'B', 'advertise_host' => 'b.example']);
    $manager->create(['name' => 'C', 'advertise_host' => 'c.example']);
    $version = (string) $this->pool->published()['version'];
    $this->getJson('/api/server/policy', $this->policyHeaders + [
        'X-IDesk-Relay-Applied-Version' => $version, 'X-IDesk-Relay-Probe-Version' => $version,
        'X-IDesk-Relay-Probe-Result' => '1',
    ])->assertOk()->assertJsonCount(1, 'relay_pool.nodes');
    $health = app(FleetDiagnostics::class);
    expect($health->readiness()['relay_pool'])->toBe([
        'configured' => 2, 'enabled' => 2, 'published' => 1, 'reachable' => 1, 'available' => true, 'status' => 'healthy',
        'draining' => 0, 'high_load' => 0, 'heartbeat_timeout' => 0, 'web_available' => false, 'probe_degraded' => false,
    ])->and(array_column($health->report()['services']['relay_server']['targets'], 'ok'))->toBe([true, null]);
    $this->artisan('idesk:relay-servers')->expectsOutput('[idesk] relay pool healthy (1/1 reachable)')->assertSuccessful();
});

it('reports an empty pool when the only enabled node drains and unknown when another awaits admission', function () {
    $this->migration->migrate();
    $manager = app(RelayNodeManager::class);
    [$node] = $manager->create(['name' => 'B', 'advertise_host' => 'b.example']);
    $manager->drain($node, true);
    $summary = $this->pool->summary();
    expect($summary['status'])->toBe('empty')->and($summary['enabled'])->toBe(1)
        ->and($summary['draining'])->toBe(1)->and($summary['published'])->toBe(0);

    $manager->create(['name' => 'C', 'advertise_host' => 'c.example']);
    expect($this->pool->summary()['status'])->toBe('unknown');
});

it('reports unknown with only pending nodes even after hbbs confirms the empty published list', function () {
    $this->migration->migrate();
    app(RelayNodeManager::class)->create(['name' => 'B', 'advertise_host' => 'b.example']);
    $version = $this->pool->published()['version'];
    $this->getJson('/api/server/policy', $this->policyHeaders + [
        'X-IDesk-Relay-Applied-Version' => (string) $version,
    ])->assertOk()->assertJsonPath('relay_pool.nodes', []);
    $health = app(FleetDiagnostics::class);
    $report = $health->report()['services']['relay_server'];
    expect($this->pool->summary()['applied_version'])->toBe($version)
        ->and($health->readiness()['relay_pool'])->toBe([
            'configured' => 1, 'enabled' => 1, 'published' => 0, 'reachable' => 0, 'available' => false, 'status' => 'unknown',
            'draining' => 0, 'high_load' => 0, 'heartbeat_timeout' => 0, 'web_available' => false, 'probe_degraded' => false,
        ])->and($report['ok'])->toBeNull()->and($report['targets'][0]['ok'])->toBeNull();
});

it('uses an ordered full bitmap on 304, invalidates it on change and keeps health independent', function () {
    $this->migration->migrate();
    $health = app(FleetDiagnostics::class);
    $pending = $health->readiness();
    expect($pending['ready'])->toBeFalse()->and($pending['relay_pool']['status'])->toBe('unknown');
    $url = '/api/server/policy';
    $this->getJson($url, $this->policyHeaders)->assertOk()->assertJsonPath('relay_pool.nodes', []);
    expect(ServerLink::status()['legacy_hbbs'])->toBeFalse();
    expect($health->readiness()['relay_pool']['status'])->toBe('empty');
    $manager = app(RelayNodeManager::class);
    $c = $manager->createLegacy(['name' => 'C', 'advertise_host' => 'c.example', 'sort_order' => 5]);
    $a = $manager->createLegacy(['name' => 'A', 'advertise_host' => 'a.example', 'sort_order' => 2,
        'native_enabled' => false, 'ws_url' => 'wss://a.example/ws/relay']);
    $b = $manager->createLegacy(['name' => 'B', 'advertise_host' => 'b.example', 'sort_order' => 2]);
    $manager->setWeb($a);
    $response = $this->getJson($url, $this->policyHeaders)->assertOk();
    expect(array_column($response->json('relay_pool.nodes'), 'uid'))->toBe([$a->node_uid, $b->node_uid, $c->node_uid])
        ->and($this->pool->webRoute()['ws_relay_url'])->toBeNull();
    $v = $response->json('relay_pool.version');
    $ack = $this->policyHeaders + [
        'If-None-Match' => $response->headers->get('ETag'), 'X-IDesk-Relay-Applied-Version' => (string) $v,
        'X-IDesk-Relay-Probe-Version' => (string) $v, 'X-IDesk-Relay-Probe-Result' => '101',
    ];
    $this->getJson($url, ['X-IDesk-Relay-Probe-Result' => '10'] + $ack)->assertStatus(304);
    expect($this->pool->summary()['status'])->toBe('unknown');
    $this->getJson($url, $ack)->assertStatus(304);
    expect($this->pool->summary()['probes'])->toBe([$a->node_uid => '1', $b->node_uid => '0', $c->node_uid => '1'])
        ->and($this->pool->webRoute()['relay_server'])->toBe('a.example:21117')
        ->and($health->readiness()['relay_pool'])->toBe([
            'configured' => 3, 'enabled' => 3, 'published' => 3, 'reachable' => 2, 'available' => true, 'status' => 'degraded',
            'draining' => 0, 'high_load' => 0, 'heartbeat_timeout' => 0, 'web_available' => true, 'probe_degraded' => false,
        ]);
    $this->getJson($url, ['X-IDesk-Relay-Probe-Result' => '000'] + $ack)->assertStatus(304);
    $ready = $health->readiness();
    expect($ready['ready'])->toBeTrue()->and($ready['relay_server'])->toBeFalse()
        ->and($ready['relay_pool']['status'])->toBe('unavailable')
        ->and(json_encode($ready))->not->toContain('a.example');
    $manager->enable($a, false);
    $this->getJson($url, $ack)->assertOk()->assertJsonCount(2, 'relay_pool.nodes');
    expect($this->pool->summary()['applied_version'])->toBeNull()
        ->and($this->pool->webRoute()['ws_relay_url'])->toBeNull();
    $manager->delete($c);
    $manager->delete($b);
    $this->getJson($url, $this->policyHeaders)->assertJsonPath('relay_pool.nodes', []);
});

it('rejects private loopback and ambiguous browser relay addresses', function (string $host) {
    $this->migration->migrate();
    expect(fn () => app(RelayNodeManager::class)->createLegacy([
        'name' => 'A', 'advertise_host' => 'a.example', 'ws_url' => 'wss://'.$host.'/relay',
    ]))->toThrow(\Illuminate\Validation\ValidationException::class);
})->with(['LOCALHOST.', 'node.localhost', '127.0.0.2', '0.0.0.0', '[::1]', '[::]',
    '[::ffff:127.0.0.1]', '[::ffff:0.0.0.0]', '0x7f000001', '127.1']);

it('reserves native WebSockets by canonical domain on create and edit but not by IP', function () {
    $this->migration->migrate();
    $manager = app(RelayNodeManager::class);
    $a = $manager->createLegacy([
        'name' => 'A', 'advertise_host' => 'edge.example', 'advertise_port' => 31117, 'native_ws_enabled' => true,
    ]);
    $manager->update($a, ['name' => 'Renamed']);
    $data = ['name' => 'B', 'advertise_host' => 'EDGE.EXAMPLE.', 'advertise_port' => 32117];
    expect(fn () => $manager->create($data + ['native_ws_enabled' => true]))
        ->toThrow(\Illuminate\Validation\ValidationException::class);
    $b = $manager->createLegacy($data + ['native_ws_enabled' => false]);
    expect(fn () => $manager->update($b, ['native_ws_enabled' => true]))
        ->toThrow(\Illuminate\Validation\ValidationException::class);
    expect($b->fresh()->native_ws_enabled)->toBeFalse();
    foreach ([33117, 34117] as $port) {
        $manager->createLegacy([
            'name' => 'IP '.$port, 'advertise_host' => '203.0.113.42',
            'advertise_port' => $port, 'native_ws_enabled' => true,
        ]);
    }
    expect(array_column($this->pool->published()['nodes'], 'native_ws_enabled'))->toBe([true, false, true, true]);
});

it('publishes native WebSockets only for the first eligible historical domain in pool order', function () {
    $this->migration->migrate();
    $manager = app(RelayNodeManager::class);
    $later = $manager->createLegacy([
        'name' => 'Later', 'advertise_host' => 'shared.example', 'sort_order' => 20, 'native_ws_enabled' => true,
    ]);
    $first = $manager->createLegacy([
        'name' => 'First', 'advertise_host' => 'shared.example', 'sort_order' => 1, 'advertise_port' => 32117,
    ]);
    RelayNode::whereKey($first->id)->update(['advertise_host' => 'SHARED.EXAMPLE.', 'native_ws_enabled' => true]);
    $nodes = $this->pool->published()['nodes'];
    expect(array_column($nodes, 'uid'))->toBe([$first->node_uid, $later->node_uid])
        ->and(array_column($nodes, 'native_ws_enabled'))->toBe([true, false])
        ->and(array_column($nodes, 'native_enabled'))->toBe([true, true])
        ->and($later->fresh()->native_ws_enabled)->toBeTrue();
    $manager->enable($first, false);
    expect(array_column($this->pool->published()['nodes'], 'native_ws_enabled'))->toBe([true]);
});

it('repairs historical native WebSocket collisions once in publication order and preserves IP routes', function () {
    $this->migration->migrate();
    $manager = app(RelayNodeManager::class);
    $later = $manager->createLegacy([
        'name' => 'Later', 'advertise_host' => 'edge.example', 'sort_order' => 8, 'native_ws_enabled' => true,
    ]);
    foreach ([32117, 33117] as $port) {
        $node = $manager->createLegacy([
            'name' => 'Tied', 'advertise_host' => 'edge.example', 'advertise_port' => $port, 'sort_order' => 2,
        ]);
        RelayNode::whereKey($node->id)->update(['advertise_host' => 'EDGE.example.', 'native_ws_enabled' => true]);
        $manager->createLegacy([
            'name' => 'IP', 'advertise_host' => '192.0.2.1', 'advertise_port' => $port,
            'native_ws_enabled' => true, 'sort_order' => 9,
        ]);
    }
    $before = $this->pool->published()['version'];
    $this->migration->migrate();
    $after = $this->pool->published()['version'];
    expect($after)->toBeGreaterThan($before)
        ->and($later->fresh()->native_ws_enabled)->toBeFalse()
        ->and(RelayNode::orderBy('sort_order')->orderBy('id')->get()->pluck('native_ws_enabled')->all())
        ->toBe([true, false, false, true, true]);
    $this->migration->migrate();
    expect($this->pool->published()['version'])->toBe($after);
});

it('preserves the publishable native WS route over an earlier unavailable duplicate on upgrade', function (string $reason) {
    $this->migration->migrate();
    $manager = app(RelayNodeManager::class);
    $early = $manager->createLegacy([
        'name' => 'First', 'advertise_host' => 'edge.example', 'advertise_port' => 32117, 'sort_order' => 1,
    ]);
    $live = $manager->createLegacy([
        'name' => 'Live', 'advertise_host' => 'edge.example', 'advertise_port' => 33117,
        'native_ws_enabled' => true, 'sort_order' => 5,
    ]);
    $unavailable = match ($reason) {
        'disabled' => ['enabled' => false],
        'draining' => ['draining' => true],
        'unready' => ['kind' => 'managed', 'applied_version' => null],
        'old-key' => ['kind' => 'managed', 'applied_version' => 1, 'key_fingerprint' => str_repeat('f', 64)],
    };
    RelayNode::whereKey($early->id)->update($unavailable + [
        'advertise_host' => 'EDGE.example.', 'native_ws_enabled' => true,
    ]);
    $before = $this->pool->published();
    expect(array_column($before['nodes'], 'uid'))->toBe([$live->node_uid]);
    $this->migration->migrate();
    $after = $this->pool->published();
    expect($early->refresh()->native_ws_enabled)->toBeFalse()
        ->and($live->refresh()->native_ws_enabled)->toBeTrue()
        ->and($after['nodes'])->toBe($before['nodes'])
        ->and($after['version'])->toBeGreaterThan($before['version']);
    $this->migration->migrate();
    expect($this->pool->published())->toBe($after);
})->with(['disabled', 'draining', 'unready', 'old-key']);

it('keeps every native WS route while an entire domain is unavailable and resolves it after recovery', function () {
    $this->migration->migrate();
    $manager = app(RelayNodeManager::class);
    $first = $manager->createLegacy([
        'name' => 'First', 'advertise_host' => 'edge.example', 'advertise_port' => 32117, 'sort_order' => 1,
    ]);
    $later = $manager->createLegacy([
        'name' => 'Later', 'advertise_host' => 'edge.example', 'advertise_port' => 33117,
        'native_ws_enabled' => true, 'sort_order' => 2,
    ]);
    RelayNode::whereKey($first->id)->update([
        'advertise_host' => 'EDGE.example.', 'native_ws_enabled' => true, 'enabled' => false,
    ]);
    RelayNode::whereKey($later->id)->update(['draining' => true]);
    $before = $this->pool->published();
    expect($before['nodes'])->toBe([]);
    $this->migration->migrate();
    $this->migration->migrate();
    expect($this->pool->published())->toBe($before)
        ->and($first->refresh()->native_ws_enabled)->toBeTrue()
        ->and($later->refresh()->native_ws_enabled)->toBeTrue();

    RelayNode::whereKey($later->id)->update(['draining' => false]);
    expect(array_column($this->pool->published()['nodes'], 'native_ws_enabled'))->toBe([true]);
    RelayNode::whereKey($first->id)->update(['enabled' => true]);
    $recovered = $this->pool->published();
    expect(array_column($recovered['nodes'], 'native_ws_enabled'))->toBe([true, false])
        ->and($later->refresh()->native_ws_enabled)->toBeTrue();
    $this->migration->migrate();
    expect($this->pool->published()['nodes'])->toBe($recovered['nodes'])
        ->and($this->pool->published()['version'])->toBeGreaterThan($recovered['version'])
        ->and($first->refresh()->native_ws_enabled)->toBeTrue()
        ->and($later->refresh()->native_ws_enabled)->toBeFalse();
});

it('does not claim a canonical local browser bridge already owned by another relay', function () {
    $this->migration->migrate();
    $manager = app(RelayNodeManager::class);
    $other = $manager->createLegacy([
        'name' => 'Remote', 'advertise_host' => 'edge.example', 'ws_url' => 'wss://WEB.example.:443/ws/relay',
    ]);
    config([
        'idesk.embedded_hbbr' => true, 'idesk.hbbr_port' => 21117, 'idesk.relay_server' => 'local.example',
        'app.url' => 'https://web.example',
    ]);
    $this->migration->migrate();
    $local = RelayNode::where('kind', 'embedded')->sole();
    expect($local->ws_url)->toBeNull()->and(Setting::get(RelayPool::WEB))->toBeNull()
        ->and($other->fresh()->ws_url)->toBe('wss://WEB.example.:443/ws/relay');
    $manager->update($other, ['ws_url' => null]);
    $this->migration->migrate();
    expect($local->fresh()->ws_url)->toBe('wss://web.example/ws/relay');
});

it('filters TCP and WSS failures before resolving duplicate browser endpoints on every path', function () {
    $this->migration->migrate();
    $manager = app(RelayNodeManager::class);
    $b = $manager->createLegacy(['name' => 'B', 'advertise_host' => 'b.example', 'sort_order' => 20]);
    $a = $manager->createLegacy([
        'name' => 'A', 'advertise_host' => 'a.example', 'ws_url' => 'wss://entry.example', 'wss_probe_enabled' => true,
    ]);
    $b->update(['ws_url' => 'wss://ENTRY.example.:443/']);
    $manager->setWeb($b);
    $version = (string) $this->pool->published()['version'];
    $headers = $this->policyHeaders + [
        'X-IDesk-Relay-Runtime' => '1', 'X-IDesk-Relay-Applied-Version' => $version,
        'X-IDesk-Relay-Probe-Version' => $version,
    ];
    foreach (['01', '?1', '11', '11'] as $index => $bits) {
        if ($index === 3) {
            $key = 'relay:wss:'.Setting::get('relay_runtime_epoch').':'.$a->node_uid.':'.hash('sha256', $a->ws_url);
            Cache::store('relay_runtime')->put($key, ['status' => 'down'], 60);
        }
        $runtime = $this->getJson('/api/server/policy', $headers + ['X-IDesk-Relay-Probe-Result' => $bits])
            ->assertOk()->json('relay_runtime');
        $first = $bits === '11' && $index !== 3;
        expect(array_column($runtime['nodes'], 'web_ready'))->toBe([$first, ! $first])
            ->and($runtime['web_blocked'])->toBe($first)
            ->and($this->pool->summary()['web_available'])->toBe(! $first)
            ->and($this->pool->webRoute()['relay_node_uid'])->toBe($first ? null : $b->node_uid)
            ->and(array_column($this->pool->candidates()['nodes'], 'ws_url'))
            ->toBe($bits === '11' ? ($first ? [$a->ws_url, null] : [null, $b->ws_url]) : [$b->ws_url])
            ->and(array_column($this->pool->candidates(true)['nodes'], 'uid'))
            ->toBe([$first ? $a->node_uid : $b->node_uid]);
    }
});

it('rejects WSS aliases on save and isolates legacy duplicates and invalid endpoints at discovery', function () {
    $this->migration->migrate();
    $manager = app(RelayNodeManager::class);
    $a = $manager->createLegacy(['name' => 'A', 'advertise_host' => 'a.example', 'ws_url' => 'wss://a.example']);
    $b = $manager->createLegacy(['name' => 'B', 'advertise_host' => 'b.example']);
    $c = $manager->createLegacy(['name' => 'C', 'advertise_host' => 'c.example']);
    $d = $manager->createLegacy(['name' => 'D', 'advertise_host' => 'd.example', 'ws_url' => 'wss://d.example']);
    $alias = 'wss://A.example.:443/';
    expect(fn () => $manager->update($b, ['ws_url' => $alias]))->toThrow(\Illuminate\Validation\ValidationException::class);
    $b->update(['ws_url' => $alias]);
    $c->update(['ws_url' => 'wss://127.0.0.1/']);
    $version = (string) $this->pool->published()['version'];
    $this->getJson('/api/server/policy', $this->policyHeaders + [
        'X-IDesk-Relay-Applied-Version' => $version, 'X-IDesk-Relay-Probe-Version' => $version,
        'X-IDesk-Relay-Probe-Result' => '1111',
    ])->assertOk();
    expect(array_column($this->pool->candidates(true)['nodes'], 'uid'))->toBe([$a->node_uid, $d->node_uid])
        ->and($this->pool->candidates()['nodes'])->toHaveCount(4);
});

it('assigns a stable runtime epoch and imports one local node with the actual listener port', function () {
    config(['idesk.embedded_hbbr' => true, 'idesk.hbbr_port' => 32117, 'idesk.relay_server' => 'edge.example']);
    $this->migration->migrate();
    $epoch = Setting::get('relay_runtime_epoch');
    expect(Str::isUuid($epoch))->toBeTrue()
        ->and(RelayNode::sole()->endpoint())->toBe('edge.example:32117');
    $this->migration->migrate();
    expect(Setting::get('relay_runtime_epoch'))->toBe($epoch);
});

it('reads candidates and the default route under one outer snapshot', function () {
    $level = \Illuminate\Support\Facades\DB::transactionLevel();
    $pool = new class extends RelayPool
    {
        public array $levels = [];

        public function candidates(bool $browser = false): array
        {
            $this->levels[] = [$browser, \Illuminate\Support\Facades\DB::transactionLevel()];

            return ['pool_version' => 44, 'nodes' => []];
        }

        public function webRoute(): ?array
        {
            $this->levels[] = [true, \Illuminate\Support\Facades\DB::transactionLevel()];

            return ['relay_pool_version' => 44];
        }
    };
    [$candidates, $route] = $pool->browserSnapshot();
    expect($pool->levels)->toBe([[true, $level + 1], [true, $level + 1]])
        ->and($route['relay_pool_version'])->toBe($candidates['pool_version']);
});
