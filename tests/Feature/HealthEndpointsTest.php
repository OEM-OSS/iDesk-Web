<?php

use App\Contracts\TcpProbe;
use App\Services\FleetDiagnostics;
use Illuminate\Support\Facades\Cache;

/*
 * Public health probes (PR #51). Boolean-only bodies, no session, and the
 * container healthcheck points at liveness — readiness depends on the relay,
 * and an external relay outage must not restart-loop the console.
 */

beforeEach(function () {
    // The limiter deliberately uses the persistent file store so probes work
    // through a database outage — which also means buckets survive between
    // tests unless cleared.
    Cache::store('file')->flush();
});

function fakeProbe(bool $ok): void
{
    app()->instance(TcpProbe::class, new class($ok) implements TcpProbe
    {
        public function __construct(private bool $ok) {}

        public function check(string $host, int $port, float $timeout): array
        {
            return ['ok' => $this->ok, 'latency_ms' => 1, 'error' => $this->ok ? null : 'refused'];
        }
    });
}

it('liveness answers with a boolean and nothing else', function () {
    $response = $this->getJson('/health/live')->assertOk();

    expect($response->json())->toBe(['live' => true]);
});

it('readiness returns 200 with dependency booleans when everything answers', function () {
    config(['idesk.id_server' => 'id.example.test:21116', 'idesk.relay_server' => 'relay.example.test:21117']);
    fakeProbe(true);

    $response = $this->getJson('/health/ready')->assertOk();

    expect($response->json())->toBe([
        'ready' => true, 'database' => true, 'id_server' => true, 'relay_server' => true,
    ]);
});

it('readiness returns 503 when a dependency is down, with booleans only', function () {
    config(['idesk.id_server' => 'id.example.test:21116']);
    fakeProbe(false);

    $response = $this->getJson('/health/ready')->assertStatus(503);

    expect($response->json('ready'))->toBeFalse()
        ->and($response->json())->not->toHaveKeys(['hosts', 'errors', 'version']);
});

it('readiness is not blocked by an absent relay configuration', function () {
    config(['idesk.id_server' => '', 'idesk.relay_server' => '']);
    fakeProbe(true);

    $this->getJson('/health/ready')->assertOk();
});

it('sets no session cookie on health responses', function () {
    $response = $this->getJson('/health/live');

    expect(collect($response->headers->getCookies())->pluck('name')->all())->toBe([]);
});

it('rate limits and keeps the body boolean-only at 429', function () {
    $limit = (int) config('health.probe_limits.live', 1);

    for ($i = 0; $i < $limit; $i++) {
        $this->getJson('/health/live')->assertOk();
    }

    $this->getJson('/health/live')
        ->assertStatus(429)
        ->assertHeader('Retry-After');
});

it('reserves a separate health budget for direct container probes', function (string $endpoint) {
    config(['health.probe_limits.'.$endpoint => 1]);
    fakeProbe(true);
    $path = '/health/'.$endpoint;
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.5'])
        ->getJson($path, ['X-Forwarded-For' => '127.0.0.1'])->assertOk();
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.6'])
        ->getJson($path)->assertStatus(429);

    $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);
    $this->getJson($path, ['X-Forwarded-For' => '127.0.0.1'])->assertStatus(429);
    $this->getJson($path, ['Forwarded' => 'for=127.0.0.1'])->assertStatus(429);
    $this->getJson($path, ['X-Forwarded-Proto' => 'https'])->assertStatus(429);
    $this->getJson($path)->assertOk();
    $this->getJson($path)->assertStatus(429);
})->with(['live', 'ready']);

it('restricts pool and control-plane details to direct loopback readiness', function (bool $ready) {
    $public = ['ready' => $ready, 'database' => $ready, 'id_server' => $ready, 'relay_server' => false];
    $internal = $public + ['control_plane' => ['ready' => $ready], 'relay_pool' => ['enabled' => 2, 'draining' => 1]];
    $this->mock(FleetDiagnostics::class)->shouldReceive('readiness')->andReturn($internal);
    $status = $ready ? 200 : 503;

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.5'])
        ->getJson('/health/ready')->assertStatus($status)->assertExactJson($public);
    $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);
    $this->getJson('/health/ready', ['X-Real-IP' => '127.0.0.1'])->assertStatus($status)->assertExactJson($public);
    $this->getJson('/health/ready', ['X-Forwarded-For' => '127.0.0.1'])->assertStatus($status)->assertExactJson($public);
    $this->getJson('/health/ready')->assertStatus($status)->assertExactJson($internal);
    $this->withServerVariables(['REMOTE_ADDR' => '::1'])
        ->getJson('/health/ready')->assertStatus($status)->assertExactJson($internal);
    $this->getJson('http://console.example.test/health/ready')->assertStatus($status)->assertExactJson($public);
})->with([true, false]);

it('resets the probe window instead of sliding it (issue #74)', function () {
    // A container healthcheck every 30 s must never exhaust a per-minute
    // limit: the bucket expires one minute after it was created, no matter
    // how many probes land inside that minute.
    config(['health.probe_limits.live' => 3]);

    $this->getJson('/health/live')->assertOk();
    $this->travel(30)->seconds();
    $this->getJson('/health/live')->assertOk();
    $this->travel(31)->seconds();           // 61 s after the bucket was created
    $this->getJson('/health/live')->assertOk();
    $this->getJson('/health/live')->assertOk();
    $this->getJson('/health/live')->assertOk();
    $this->getJson('/health/live')->assertStatus(429);   // 4th inside the new window
});

it('keeps the container healthcheck on liveness, not readiness', function () {
    // Readiness probes the relay; with external servers a relay outage would
    // mark the container unhealthy and restart-loop the console.
    expect(file_get_contents(base_path('Dockerfile')))
        ->toContain('http://127.0.0.1:${IDESK_HTTP_PORT:-${CORTENDESK_HTTP_PORT:-8080}}/health/live')
        ->not->toContain('8080}}/health/ready');
});

it('probes the container health without a proxy (#186)', function () {
    // BusyBox wget sends a loopback request to http_proxy even when no_proxy
    // lists 127.0.0.1, so the probe uses curl and opts out of proxies.
    $dockerfile = file_get_contents(base_path('Dockerfile'));
    preg_match('/^HEALTHCHECK.*\n\s+CMD (.*)$/m', $dockerfile, $m);

    expect($m[1] ?? '')->toStartWith('curl ')
        ->toContain("--noproxy '*'")
        ->and($dockerfile)->toMatch('/apk add --no-cache [^\n]*\bcurl\b/');
});

it('refuses to build on a PHP or nginx older than the last security release (#188)', function () {
    $dockerfile = file_get_contents(base_path('Dockerfile'));

    expect($dockerfile)
        ->toContain('version_compare(PHP_VERSION, "8.5.13", ">=")')
        ->toContain('apk version -t "$v" 1.30.7');
});
