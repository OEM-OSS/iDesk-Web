<?php

use App\Models\ConsoleAudit;
use App\Models\RelaySession;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\RelayHealth;
use App\Services\RelayNodeManager;
use App\Services\RelayNodeMigration;
use App\Services\RelayPool;
use App\Services\RelayRuntime;
use App\Services\RelayTraffic;
use App\Services\RelayWssProbe;
use App\Services\ServerLink;
use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    config([
        'idesk.embedded_hbbs' => true, 'idesk.embedded_hbbr' => false,
        'idesk.public_key' => base64_encode(str_repeat('A', 32)), 'idesk.server_secret' => Str::random(48),
        'idesk.id_server' => '', 'idesk.server_dir' => '', 'idesk.relay_server' => '',
        'idesk.web_relay_server' => '', 'idesk.ws_relay_url' => '',
    ]);
    app(RelayNodeMigration::class)->migrate();
    $this->pool = app(RelayPool::class);
    $this->manager = app(RelayNodeManager::class);
    $this->url = '/api/server/policy';
    $this->hbbs = [
        'Authorization' => 'Bearer '.config('idesk.server_secret'),
        'X-IDesk-Relay-Capability' => '1', 'X-IDesk-Relay-Runtime' => '1',
    ];
    [$node, $token] = $this->manager->create([
        'name' => 'B', 'advertise_host' => 'b.example', 'capacity_pairs' => 10, 'sort_order' => 20,
        'ws_url' => 'wss://b.example/ws/relay', 'wss_probe_enabled' => true,
    ]);
    $instance = (string) Str::uuid();
    $node->credential()->update(['instance_uid' => $instance, 'boot_id' => (string) Str::uuid()]);
    $this->hbbr = [
        'Authorization' => 'Bearer '.$token, 'X-IDesk-Instance' => $instance,
        'X-IDesk-Key-Fingerprint' => RelayNodeManager::fingerprint(),
    ];
    $this->getJson('/api/relay-node/config', $this->hbbr + ['X-IDesk-Applied-Version' => '1'])->assertOk();
    $this->node = $node->fresh('credential');
    $this->sample = function (int $seq, int $pairs, bool $accept = true) {
        $runtime = app(RelayRuntime::class);
        $node = $this->node->fresh('credential');
        $runtime->accept(Cache::store('relay_runtime'), $runtime->key($node), $node, [
            'seq' => $seq, 'applied_version' => $node->config_version, 'accepting_new_pairs' => $accept,
            'active_pairs' => $pairs, 'waiting_pairs' => 0, 'sample_ms' => 10000, 'throughput_bps' => 20,
            'rss_bytes' => null, 'cpu_pct' => null, 'forwarded_bytes_total' => '25', 'uptime_ms' => 10000,
        ]);
    };
});

it('negotiates ordered lowercase runtime rows and applies only fresh opt-in capacity weights', function () {
    $a = $this->manager->createLegacy(['name' => 'A', 'advertise_host' => 'a.example', 'sort_order' => 1]);
    $c = $this->manager->createLegacy(['name' => 'C', 'advertise_host' => 'c.example', 'sort_order' => 1]);
    DB::table('relay_nodes')->where('id', $a->id)->update(['node_uid' => strtoupper($a->node_uid)]);
    foreach ([1, 2, 3] as $seq) {
        ($this->sample)($seq, 9);
    }

    $first = $this->getJson($this->url, $this->hbbs)->assertOk();
    $pool = $first->json('relay_pool');
    $runtime = $first->json('relay_runtime');
    $uids = [$a->node_uid, $c->node_uid, $this->node->node_uid];
    expect(array_column($pool['nodes'], 'uid'))->toBe($uids)
        ->and(array_column($runtime['nodes'], 'uid'))->toBe($uids)
        ->and(array_column($runtime['nodes'], 'weight'))->toBe([100, 100, 100])
        ->and(array_column($runtime['nodes'], 'load_band'))->toBe(['unconfigured', 'unconfigured', 'high'])
        ->and($runtime['pool_version'])->toBe($pool['version'])->and($runtime['ttl_seconds'])->toBe(30);
    Setting::put('relay_capacity_scheduling', '1');
    $this->getJson($this->url, $this->hbbs + ['If-None-Match' => $first->headers->get('ETag')])
        ->assertOk()->assertJsonPath('relay_runtime.nodes.2.weight', 10);
    ($this->sample)(4, 11);
    $this->getJson($this->url, $this->hbbs)->assertJsonPath('relay_runtime.nodes.2.weight', 5)
        ->assertJsonPath('relay_runtime.nodes.2.load_band', 'saturated');
    $this->travel(31)->seconds();
    $this->getJson($this->url, $this->hbbs)->assertJsonPath('relay_runtime.nodes.2.weight', 100)
        ->assertJsonPath('relay_runtime.nodes.2.load_band', 'unknown');
});

it('omits the runtime key for old hbbs and unmanaged deployments', function () {
    $old = $this->hbbs;
    unset($old['X-IDesk-Relay-Runtime']);
    $this->getJson($this->url, $old)->assertOk()->assertJsonMissingPath('relay_runtime');
    Setting::put(RelayPool::MANAGED, '0');
    $this->getJson($this->url, $this->hbbs)->assertOk()
        ->assertJsonMissingPath('relay_pool')->assertJsonMissingPath('relay_runtime');
});

it('drops only the overlay when adding it would exceed the 16 MiB policy limit', function () {
    $policy = ['relay_pool' => $this->pool->published(), 'padding' => ''];
    $limit = 16 * 1024 * 1024;
    $policy['padding'] = str_repeat('x', $limit - strlen(json_encode($policy)) - 1);
    $this->mock(ServerLink::class)->shouldReceive('policy')->once()->andReturn($policy);
    $body = $this->getJson($this->url, $this->hbbs)->assertOk()->getContent();
    expect(strlen($body))->toBe($limit - 1)->and(str_contains($body, '"relay_runtime"'))->toBeFalse();
});

it('consumes protection bits on both 200 and exact 304 and distinguishes a cold probe', function () {
    $version = (string) $this->pool->published()['version'];
    $headers = $this->hbbs + [
        'X-IDesk-Relay-Applied-Version' => $version, 'X-IDesk-Relay-Probe-Version' => $version,
        'X-IDesk-Relay-Probe-Result' => '?', 'X-IDesk-Relay-Probe-Degraded' => '1',
    ];
    $etag = $this->getJson($this->url, $headers)->assertOk()->headers->get('ETag');
    expect($this->pool->summary()['probe_degraded'])->toBeTrue();
    $headers['If-None-Match'] = $etag;
    $cold = $headers;
    unset($cold['X-IDesk-Relay-Probe-Degraded']);
    $this->getJson($this->url, $cold)->assertStatus(304)->assertHeader('ETag', $etag);
    expect($this->pool->summary()['probe_degraded'])->toBeFalse();
    $this->getJson($this->url, $headers)->assertStatus(304);
    expect($this->pool->summary()['probe_degraded'])->toBeTrue();
    $this->getJson($this->url, ['X-IDesk-Relay-Probe-Version' => '0'] + $cold)->assertStatus(304);
    expect($this->pool->summary()['probe_degraded'])->toBeTrue();
    $this->getJson($this->url, ['If-None-Match' => 'W/'.$etag, 'X-IDesk-Relay-Probe-Result' => '1'] + $cold)
        ->assertOk();
    expect($this->pool->summary()['active'])->toBe(1)->and($this->pool->summary()['probe_degraded'])->toBeFalse();
});

it('discovers only acknowledged published endpoints with an independent ETag and zero database writes', function () {
    config(['cache.default' => 'database']);
    $this->getJson('/api/relay-candidates')->assertOk()->assertJsonCount(0, 'nodes');
    $version = $this->pool->published()['version'];
    $ack = [
        'X-IDesk-Relay-Applied-Version' => (string) $version, 'X-IDesk-Relay-Probe-Version' => (string) $version,
        'X-IDesk-Relay-Probe-Result' => '1',
    ];
    $this->getJson($this->url, $this->hbbs + $ack)->assertOk()->assertJsonPath('relay_runtime.nodes.0.web_ready', true);
    DB::flushQueryLog();
    DB::enableQueryLog();
    $response = $this->getJson('/api/relay-candidates')->assertOk()->assertJsonPath('pool_version', $version)
        ->assertJsonCount(1, 'nodes')->assertJsonPath('nodes.0.uid', $this->node->node_uid)
        ->assertJsonPath('nodes.0.ws_url', $this->node->ws_url);
    expect(array_keys($response->json('nodes.0')))->toEqualCanonicalizing([
        'uid', 'host', 'port', 'native_enabled', 'native_ws_enabled', 'group', 'ws_url',
    ]);
    $etag = $response->headers->get('ETag');
    $this->getJson('/api/relay-candidates', ['If-None-Match' => $etag])->assertStatus(304)->assertHeader('ETag', $etag);
    $writes = collect(DB::getQueryLog())->filter(fn ($q) => preg_match('/^\s*(insert|update|replace|delete|merge)\b/i', $q['query']));
    DB::disableQueryLog();
    expect($writes->all())->toBeEmpty()
        ->and($this->pool->candidates(true)['nodes'][0]['relay_server'])->toBe('b.example:21117');
    $this->getJson($this->url, ['X-IDesk-Relay-Probe-Result' => '0'] + $this->hbbs + $ack)->assertOk();
    $this->getJson('/api/relay-candidates', ['If-None-Match' => $etag])->assertOk()->assertJsonCount(0, 'nodes');
});

it('backs off public discovery when its limiter is unavailable and resumes after recovery', function () {
    config(['cache.default' => 'database', 'cache.stores.relay_runtime' => ['driver' => 'missing-relay-driver']]);
    app('cache')->forgetDriver('relay_runtime');
    $this->getJson('/api/relay-candidates')->assertStatus(503)->assertDontSee('missing-relay-driver');

    config(['cache.stores.relay_runtime' => ['driver' => 'array']]);
    app('cache')->forgetDriver('relay_runtime');
    $this->getJson('/api/relay-candidates')->assertOk()->assertJsonCount(0, 'nodes');
});

it('keeps the public discovery limit distinct from cache outages', function () {
    $limiter = new RateLimiter(Cache::store('relay_runtime'));
    $limiter->increment('relay:discovery:'.hash('sha256', '127.0.0.1'), 60, 599);

    $this->getJson('/api/relay-candidates')->assertOk();
    $this->getJson('/api/relay-candidates')->assertStatus(429)->assertHeader('Retry-After', '60')
        ->assertExactJson(['error' => 'rate-limited']);
});

it('caps discovery after filtering failed and waiting nodes', function () {
    for ($i = 0; $i < 18; $i++) {
        $this->manager->createLegacy(['name' => 'edge'.$i, 'advertise_host' => 'edge'.$i.'.example', 'sort_order' => 1]);
    }
    $version = (string) $this->pool->published()['version'];
    $this->getJson($this->url, $this->hbbs + [
        'X-IDesk-Relay-Applied-Version' => $version, 'X-IDesk-Relay-Probe-Version' => $version,
        'X-IDesk-Relay-Probe-Result' => '?0'.str_repeat('1', 17),
    ])->assertOk();
    $this->getJson('/api/relay-candidates')->assertOk()->assertJsonCount(16, 'nodes')
        ->assertJsonPath('nodes.0.host', 'edge2.example')->assertJsonPath('nodes.15.host', 'edge17.example');
    expect($this->pool->candidates(true)['nodes'])->toHaveCount(1);
});

it('blocks a failed WSS endpoint without ejecting the reachable native node', function () {
    $this->manager->setWeb($this->node);
    $this->mock(RelayWssProbe::class)->shouldReceive('status')->andReturn('down');
    $version = (string) $this->pool->published()['version'];
    $this->getJson($this->url, $this->hbbs + [
        'X-IDesk-Relay-Applied-Version' => $version, 'X-IDesk-Relay-Probe-Version' => $version,
        'X-IDesk-Relay-Probe-Result' => '1',
    ])->assertOk()->assertJsonPath('relay_runtime.web_blocked', true)
        ->assertJsonPath('relay_pool.nodes.0.native_enabled', true);
    expect($this->pool->candidates(true)['nodes'])->toBeEmpty()
        ->and($this->pool->candidates()['nodes'][0]['ws_url'])->toBeNull()
        ->and($this->pool->webRoute()['ws_relay_url'])->toBeNull()
        ->and($this->pool->summary()['status'])->toBe('healthy')
        ->and($this->pool->summary()['web_available'])->toBeFalse();
});

it('requires both acknowledgements and two empty samples before drain and rechecks admission on resume', function () {
    $status = fn () => app(RelayHealth::class)->status($this->node->fresh('credential'), $this->pool->summary())['drain'];
    $ack = fn (int $v) => $this->getJson('/api/relay-node/config', $this->hbbr + ['X-IDesk-Applied-Version' => (string) $v]);
    $this->manager->drain($this->node, true);
    $ack(1)->assertJsonPath('enabled', false);
    expect($this->pool->published()['nodes'])->toBe([])->and($status())->toBe('unknown');
    ($this->sample)(1, 0, false);
    ($this->sample)(2, 0, false);
    expect($status())->toBe('pending');
    $ack(2)->assertOk();
    expect($status())->toBe('pending');
    $version = (string) $this->pool->published()['version'];
    $this->getJson($this->url, $this->hbbs + ['X-IDesk-Relay-Applied-Version' => $version])->assertOk();
    expect($status())->toBe('drained');
    ($this->sample)(3, 1, false);
    ($this->sample)(4, 0, false);
    expect($status())->toBe('pending');
    ($this->sample)(5, 0, false);
    expect($status())->toBe('drained');
    $this->travel(31)->seconds();
    expect($status())->toBe('unknown');
    $this->manager->drain($this->node, false);
    $ack(2)->assertJsonPath('enabled', true);
    expect($this->pool->published()['nodes'])->toBe([])->and($status())->toBe('off');
    $ack(3)->assertOk();
    expect($this->pool->published()['nodes'])->toHaveCount(1)->and($this->pool->summary()['active'])->toBe(0);
});

it('aggregates local calendar days as half-open UTC intervals by completed session start', function () {
    config(['app.timezone' => 'Asia/Shanghai']);
    $this->travelTo(now('UTC')->setDate(2026, 12, 28)->setTime(10, 0));
    $add = function (string $start, int $bytes, ?int $id, bool $closed = true) {
        DB::table('relay_sessions')->insert([
            'uuid' => (string) Str::uuid(), 'rustdesk_id' => '100', 'relay_node_id' => $id,
            'started_at' => $start, 'ended_at' => $closed ? '2026-12-28 16:01:00' : null, 'bytes' => $bytes,
        ]);
    };
    $id = $this->node->id;
    $add('2026-11-28 15:59:59', 1000, $id);
    $add('2026-11-28 16:00:00', 30, $id);
    $add('2026-12-21 16:00:00', 7, $id);
    $add('2026-12-27 15:59:59', 3, $id);
    $add('2026-12-27 16:00:00', 1, $id);
    $add('2026-12-28 15:59:59', 2, null);
    $add('2026-12-28 16:00:00', 1000, $id);
    $add('2026-12-28 00:00:00', 1000, $id, false);
    $traffic = app(RelayTraffic::class);
    $totals = $traffic->totals();
    expect($totals['all'][1])->toBe(['bytes' => 3, 'sessions' => 2])
        ->and($totals[0][1]['bytes'])->toBe(2)->and($totals[$id][7]['bytes'])->toBe(11)
        ->and($totals['all'][30])->toBe(['bytes' => 43, 'sessions' => 5]);
    $add('2026-12-28 02:00:00', 5, $id);
    expect($traffic->totals())->toBe($totals);
    $this->travel(301)->seconds();
    expect($traffic->totals()['all'][1]['bytes'])->toBe(8);
});

it('restricts paged node events to auditors and omits private audit columns', function () {
    $url = '/relay-nodes/'.$this->node->id.'/events';
    $role = Role::create(['name' => 'Observer', 'permissions' => Role::normalizePermissions(['setting' => 'r'])]);
    $this->actingAs(User::factory()->create(['role_id' => $role->id]))->get($url)->assertRedirect(route('overview'));
    foreach (range(1, 51) as $i) {
        ConsoleAudit::system('relay.online', 'Event '.$i, 'relay_node', (string) $this->node->id);
    }
    ConsoleAudit::system('relay.online', 'Other node', 'relay_node', '999999');
    $page = $this->actingAs(User::factory()->admin()->create())->getJson($url)->assertOk()
        ->assertJsonCount(50, 'events')->assertJsonPath('events.0.summary', 'Event 51')
        ->assertJsonMissingPath('events.0.ip')->assertJsonMissingPath('events.0.username');
    $this->getJson($url.'?before_id='.$page->json('next_before_id'))->assertOk()
        ->assertJsonCount(1, 'events')->assertJsonPath('events.0.summary', 'Event 1')->assertJsonPath('next_before_id', null);
});

function relayHealthSession(?int $nodeId, int $days = 0): RelaySession
{
    return RelaySession::create([
        'uuid' => (string) Str::uuid(), 'rustdesk_id' => '123456789',
        'relay_node_id' => $nodeId, 'started_at' => now()->subDays($days),
    ]);
}

it('closes only open sessions for the node on administrative removal', function (string $action) {
    $open = relayHealthSession($this->node->id);
    $closed = relayHealthSession($this->node->id, 2);
    $closed->update(['ended_at' => now()->subDay()]);
    $oldEnd = $closed->fresh()->ended_at->timestamp;
    $other = relayHealthSession(null);

    $this->manager->{$action}($this->node);

    expect($open->fresh()->ended_at)->not->toBeNull()
        ->and($closed->fresh()->ended_at->timestamp)->toBe($oldEnd)
        ->and($other->fresh()->ended_at)->toBeNull();
})->with(['delete', 'revoke', 'issue']);

it('ages only old managed sessions without a boot identifier and leaves drains open', function (bool $draining) {
    $this->node->update(['wss_probe_enabled' => false, 'draining' => $draining]);
    $this->node->credential()->update(['boot_id' => null]);
    $recent = relayHealthSession($this->node->id, 6);
    $old = relayHealthSession($this->node->id, 8);
    $undated = relayHealthSession($this->node->id);
    $undated->forceFill(['started_at' => null, 'created_at' => now()->subDays(8)])->save();
    $this->artisan('idesk:check-relay-health')->assertSuccessful();
    expect($recent->fresh()->ended_at)->toBeNull()
        ->and($old->fresh()->ended_at !== null)->toBe(! $draining)
        ->and($undated->fresh()->ended_at !== null)->toBe(! $draining);
})->with([true, false]);

it('recovers orphaned sessions after node loss and respects the seven day legacy grace', function (string $reason) {
    $this->node->update(['wss_probe_enabled' => false]);
    $open = relayHealthSession($this->node->id);
    $recent = relayHealthSession(null, 6);
    $abandoned = relayHealthSession(null, 8);

    match ($reason) {
        'deleted' => $this->node->delete(),
        'missing' => $this->node->credential()->delete(),
        'revoked' => $this->node->credential()->update(['revoked_at' => now()]),
    };

    $this->artisan('idesk:check-relay-health')->assertSuccessful();
    expect($open->fresh()->ended_at)->not->toBeNull()
        ->and($recent->fresh()->ended_at)->toBeNull()
        ->and($abandoned->fresh()->ended_at)->not->toBeNull();
})->with(['deleted', 'missing', 'revoked']);

it('requires prolonged loss and offline evidence before expiring a registered node session', function (
    string $probe, string $condition, bool $expired
) {
    $this->node->update(['wss_probe_enabled' => false]);
    $open = relayHealthSession($this->node->id, 8);
    if ($condition !== 'recent') {
        $this->travel(25)->hours();
    }
    if ($condition === 'heartbeat') {
        ($this->sample)(1, 1);
    }
    if ($condition === 'draining' || $condition === 'disabled') {
        $this->node->update(['enabled' => false, 'draining' => $condition === 'draining']);
    } else {
        $version = (string) $this->pool->published()['version'];
        $this->getJson($this->url, $this->hbbs + [
            'X-IDesk-Relay-Applied-Version' => $version, 'X-IDesk-Relay-Probe-Version' => $version,
            'X-IDesk-Relay-Probe-Result' => $probe,
        ])->assertOk();
    }

    $this->artisan('idesk:check-relay-health')->assertSuccessful();
    expect($open->fresh()->ended_at !== null)->toBe($expired);
})->with([
    'offline' => ['0', 'stale', true],
    'reachable' => ['1', 'stale', false],
    'unknown' => ['?', 'stale', false],
    'healthy heartbeat' => ['0', 'heartbeat', false],
    'recent sync' => ['0', 'recent', false],
    'disabled' => ['?', 'disabled', true],
    'draining' => ['?', 'draining', false],
]);
