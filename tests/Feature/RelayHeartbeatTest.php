<?php

use App\Models\RelayNodeCredential;
use App\Models\Setting;
use App\Services\RelayCapacity;
use App\Services\RelayNodeManager;
use App\Services\RelayNodeMigration;
use App\Services\RelayRuntime;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

beforeEach(function () {
    config([
        'idesk.embedded_hbbs' => true, 'idesk.embedded_hbbr' => false,
        'idesk.public_key' => base64_encode(str_repeat('A', 32)),
        'idesk.relay_server' => '', 'idesk.web_relay_server' => '', 'idesk.ws_relay_url' => '',
    ]);
    app(RelayNodeMigration::class)->migrate();
    $this->manager = app(RelayNodeManager::class);
    [$this->node, $token] = $this->manager->create([
        'name' => 'B', 'advertise_host' => 'relay.example', 'advertise_port' => 32117,
        'capacity_mbps' => 100, 'capacity_pairs' => 20,
    ]);
    $this->runtime = app(RelayRuntime::class);
    $instance = (string) Str::uuid();
    $boot = (string) Str::uuid();
    $this->registration = [
        'instance_uid' => $instance, 'node_uid' => $this->node->node_uid,
        'version' => '1.5.3', 'platform' => 'linux-arm64', 'listen_host' => '0.0.0.0',
        'listen_port' => 21117, 'ws_listen_port' => 21119, 'applied_version' => 0,
    ];
    $this->headersForNode = ['Authorization' => 'Bearer '.$token, 'X-IDesk-Instance' => $instance];
    $this->registrationHeaders = $this->headersForNode + [
        'X-IDesk-Boot-Id' => $boot, 'X-IDesk-Heartbeat-Capability' => '1',
    ];
    $this->metricHeaders = $this->headersForNode + [
        'X-IDesk-Key-Fingerprint' => hash('sha256', str_repeat('A', 32)),
    ];
    $this->url = '/api/relay-node/heartbeat';
    $this->firstSample = [
        'schema' => 1, 'boot_id' => $boot, 'seq' => 1, 'uptime_ms' => 80, 'sample_ms' => 0,
        'applied_version' => 1, 'accepting_new_pairs' => true, 'active_pairs' => 0, 'waiting_pairs' => 0,
        'forwarded_bytes_total' => '18446744073709551615', 'throughput_bps' => null,
        'cpu_pct' => null, 'rss_bytes' => null,
    ];
    $this->postJson('/api/relay-node/register', $this->registration, $this->registrationHeaders)
        ->assertOk()->assertHeader('X-IDesk-Heartbeat', '1');
});

it('accepts a nullable first sample before config ACK and advertises support on both GET branches', function () {
    expect(RelayNodeCredential::sole()->boot_id)->toBe($this->firstSample['boot_id']);
    $this->postJson($this->url, $this->firstSample, $this->metricHeaders)
        ->assertOk()->assertJsonPath('accepted', true)->assertJsonPath('interval_seconds', 10);
    $node = $this->node->fresh();
    $status = $this->runtime->status($node);
    expect($node->applied_version)->toBeNull()->and($node->last_sync_at)->toBeNull()
        ->and($status['heartbeat'])->toBe('fresh')->and($status['throughput_bps'])->toBeNull()
        ->and($status['forwarded_bytes_total'])->toBe('18446744073709551615')
        ->and($this->runtime->trend($node)[0]['avg_bps'])->toBeNull();

    $headers = $this->metricHeaders + ['X-IDesk-Applied-Version' => '1'];
    $this->getJson('/api/relay-node/config', $headers)->assertOk()->assertHeader('X-IDesk-Heartbeat', '1');
    $this->getJson('/api/relay-node/config', ['If-None-Match' => '"node-1"'] + $headers)
        ->assertStatus(304)->assertHeader('X-IDesk-Heartbeat', '1');
});

it('writes zero DML and opens no transactions for 100 heartbeats with database as the default cache', function () {
    $dir = storage_path('framework/testing/relay-'.Str::uuid());
    config([
        'cache.default' => 'database',
        'cache.stores.relay_runtime' => ['driver' => 'file', 'path' => $dir, 'lock_path' => $dir],
    ]);
    app('cache')->forgetDriver('relay_runtime');
    app()->forgetInstance(\Illuminate\Cache\RateLimiter::class);
    RateLimiter::clearResolvedInstance(\Illuminate\Cache\RateLimiter::class);
    $before = RelayNodeCredential::sole()->getRawOriginal('last_used_at');
    $this->travel(5)->seconds();

    $writes = [];
    $reads = $transactions = 0;
    DB::listen(static function (QueryExecuted $query) use (&$writes, &$reads) {
        if (preg_match('/^\s*select\b/i', $query->sql)) {
            $reads++;
        } else {
            $writes[] = $query->sql;
        }
    });
    Event::listen(TransactionBeginning::class, static function () use (&$transactions) {
        $transactions++;
    });

    try {
        for ($seq = 1; $seq <= 100; $seq++) {
            $this->postJson($this->url, ['seq' => $seq] + $this->firstSample, $this->metricHeaders)->assertOk();
        }
        expect($reads)->toBeGreaterThan(0)->and($writes)->toBe([])->and($transactions)->toBe(0)
            ->and(RelayNodeCredential::sole()->getRawOriginal('last_used_at'))->toBe($before)
            ->and($this->runtime->status($this->node->fresh())['seq'])->toBe(100);
    } finally {
        File::deleteDirectory($dir);
    }
});

it('isolates node identity, boot, restore epoch and revoked credentials', function () {
    $sample = $this->firstSample;
    $auth = $this->metricHeaders;
    $this->postJson($this->url, $sample)->assertUnauthorized();
    $this->postJson($this->url, $sample, ['X-IDesk-Instance' => (string) Str::uuid()] + $auth)->assertConflict();
    $this->postJson($this->url, $sample, ['X-IDesk-Key-Fingerprint' => str_repeat('b', 64)] + $auth)->assertConflict();
    $this->postJson($this->url, $sample, $auth)->assertOk();

    $boot = (string) Str::uuid();
    $this->postJson('/api/relay-node/register', $this->registration, ['X-IDesk-Boot-Id' => $boot] + $this->registrationHeaders)->assertOk();
    $this->postJson($this->url, $sample, $auth)->assertConflict()->assertHeader('X-IDesk-Boot-Superseded', '1');
    $this->postJson($this->url, ['boot_id' => $boot] + $sample, $auth)->assertOk();
    Setting::put('relay_runtime_epoch', (string) Str::uuid());
    expect($this->runtime->status($this->node->fresh())['heartbeat'])->toBe('unknown')
        ->and($this->runtime->trend($this->node->fresh()))->toBe([]);
    $this->manager->revoke($this->node);
    $this->postJson($this->url, ['boot_id' => $boot] + $sample, $auth)->assertForbidden();
});

it('rejects a missing or stale stored fingerprint before accepting samples or announcing boot replacement', function () {
    foreach ([null, str_repeat('b', 64)] as $fingerprint) {
        $this->node->refresh()->update(['key_fingerprint' => $fingerprint]);
        foreach ([$this->firstSample['boot_id'], (string) Str::uuid()] as $boot) {
            $this->postJson($this->url, ['boot_id' => $boot] + $this->firstSample, $this->metricHeaders)
                ->assertConflict()->assertHeaderMissing('X-IDesk-Boot-Superseded');
        }
    }
    $this->node->update(['key_fingerprint' => RelayNodeManager::fingerprint()]);
    $this->postJson($this->url, $this->firstSample, $this->metricHeaders)->assertOk()->assertJsonPath('accepted', true);
});

it('marks only a replaced boot and leaves upgrade and fingerprint conflicts recoverable', function () {
    $header = 'X-IDesk-Boot-Superseded';
    $older = ['boot_id' => (string) Str::uuid()] + $this->firstSample;
    $this->postJson($this->url, $older, $this->metricHeaders)->assertConflict()->assertHeader($header, '1');
    $badKey = ['X-IDesk-Key-Fingerprint' => str_repeat('b', 64)] + $this->metricHeaders;
    $this->postJson($this->url, $older, $badKey)->assertConflict()->assertHeaderMissing($header);
    $this->postJson($this->url, $this->firstSample, $this->metricHeaders)->assertOk()->assertHeaderMissing($header);
    $this->node->credential()->update(['boot_id' => null]);
    $this->postJson($this->url, $this->firstSample, $this->metricHeaders)
        ->assertConflict()->assertHeaderMissing($header);
});

it('rejects malformed wire types, unsigned overflow and oversized requests', function () {
    foreach ([
        ['schema' => '1'], ['seq' => 0], ['waiting_pairs' => -1], ['accepting_new_pairs' => 1],
        ['forwarded_bytes_total' => 42], ['forwarded_bytes_total' => '18446744073709551616'],
        ['forwarded_bytes_total' => '1e6'], ['forwarded_bytes_total' => '-5'], ['sample_ms' => -1],
        ['cpu_pct' => 101], ['rss_bytes' => '120'], ['throughput_bps' => -50],
    ] as $bad) {
        $this->postJson($this->url, $bad + $this->firstSample, $this->metricHeaders)->assertUnprocessable();
    }
    $this->postJson($this->url, ['extra' => str_repeat('a', 4097)] + $this->firstSample, $this->metricHeaders)
        ->assertStatus(413);
});

it('does not renew stale samples and needs two fresh sequences to recover from timeout', function () {
    $node = $this->node->fresh();
    $this->postJson($this->url, $this->firstSample, $this->metricHeaders)->assertOk();
    $this->travel(31)->seconds();
    $this->postJson($this->url, $this->firstSample, $this->metricHeaders)->assertNoContent();
    expect($this->runtime->status($node)['heartbeat'])->toBe('delayed');
    $this->travel(30)->seconds();
    expect($this->runtime->status($node)['heartbeat'])->toBe('timeout')
        ->and($this->runtime->status($node)['active_pairs'])->toBeNull();
    foreach ([2 => 'timeout', 3 => 'fresh'] as $seq => $state) {
        $this->postJson($this->url, ['seq' => $seq] + $this->firstSample, $this->metricHeaders)->assertOk();
        expect($this->runtime->status($node)['heartbeat'])->toBe($state);
    }
});

it('applies three and five consecutive thresholds and resets draining counters on version changes', function () {
    $node = $this->node->fresh();
    for ($seq = 1; $seq <= 8; $seq++) {
        $sample = ['seq' => $seq, 'active_pairs' => $seq <= 3 ? 18 : 2] + $this->firstSample;
        $this->postJson($this->url, $sample, $this->metricHeaders)->assertOk();
        $status = $this->runtime->status($node);
        $high = $seq >= 3 && $seq <= 7;
        expect($status['load_band'])->toBe($high ? 'high' : 'normal')
            ->and($status['weight'])->toBe($high ? 10 : 100);
    }

    $this->manager->drain($node, true);
    $node->refresh();
    foreach ([9 => 1, 10 => 2] as $seq => $count) {
        $sample = ['seq' => $seq, 'applied_version' => $node->config_version, 'accepting_new_pairs' => false] + $this->firstSample;
        $this->postJson($this->url, $sample, $this->metricHeaders)->assertOk();
        expect($this->runtime->status($node)['drain_samples'])->toBe($count);
    }
    $this->manager->drain($node, false);
    $this->manager->drain($node, true);
    expect($this->runtime->status($node->refresh())['drain_samples'])->toBe(0);
});

it('uses the higher measured load and the smaller of decimal capacity and the binary hard limit', function () {
    $node = $this->node->fresh();
    $node->limits = ['total' => 50];
    $sample = ['sample_ms' => 10000, 'throughput_bps' => 50 * 1048576, 'active_pairs' => 2];
    $value = [];
    foreach (range(1, 3) as $i) {
        $value = RelayCapacity::sample($node, $sample, $value);
    }
    expect($value['load_pct'])->toEqual(100)->and($value['load_band'])->toBe('saturated')
        ->and($value['weight'])->toBe(5);
    $node->capacity_pairs = null;
    $gap = RelayCapacity::sample($node, $this->firstSample, $value);
    expect($gap['load_band'])->toBe('unknown')->and($gap['weight'])->toBe(100);
    $node->capacity_pairs = 20;
    $node->capacity_mbps = 10;
    $next = RelayCapacity::sample($node, ['throughput_bps' => 5000000] + $sample, $value);
    expect($next['load_pct'])->toEqual(50)->and($next['weight'])->toBe(100);
    $next = RelayCapacity::sample($node, ['throughput_bps' => 5000000, 'active_pairs' => 12] + $sample, $next);
    expect($next['load_pct'])->toEqual(60);
    $node->capacity_pairs = null;
    $high = [];
    foreach (range(1, 3) as $i) {
        $high = RelayCapacity::sample($node, ['throughput_bps' => 9000000] + $sample, $high);
    }
    $gap = RelayCapacity::sample($node, $this->firstSample, $high);
    $recovering = RelayCapacity::sample($node, ['throughput_bps' => 2000000] + $sample, $gap);
    expect($gap['load_band'])->toBe('unknown')->and($recovering['weight'])->toBe(10)
        ->and($recovering['load_band'])->toBe('high');
});

it('weights throughput by elapsed milliseconds, skips missing rates and rolls at 288 five-minute windows', function () {
    $this->travelTo(now()->startOfHour());
    $node = $this->node->fresh();
    $key = $this->runtime->key($node);
    $cache = Cache::store('relay_runtime');
    $seq = 0;
    foreach ([[0, null], [10000, 100], [20000, 400], [0, 1000], [1000, null]] as [$ms, $bps]) {
        $sample = ['seq' => ++$seq, 'sample_ms' => $ms, 'throughput_bps' => $bps] + $this->firstSample;
        $this->runtime->accept($cache, $key, $node, $sample);
    }
    $first = $this->runtime->trend($node)[0];
    expect($first['avg_bps'])->toBe(300)->and($first['peak_bps'])->toBe(400)->and($first['samples'])->toBe(5);
    for ($i = 1; $i <= 288; $i++) {
        $this->travel(5)->minutes();
        $this->runtime->accept($cache, $key, $node, ['seq' => ++$seq] + $this->firstSample);
    }
    $points = $this->runtime->trend($node);
    expect($points)->toHaveCount(288)->and($points[0]['time'])->toBe($first['time'] + 300);
    $this->travel(25)->hours();
    expect($this->runtime->trend($node))->toBe([]);
});
