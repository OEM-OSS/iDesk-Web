<?php

use App\Contracts\TcpProbe;
use App\Models\Device;
use App\Models\Setting;
use App\Models\User;
use App\Services\FleetDiagnostics;
use App\Services\ServerLink;
use Illuminate\Support\Facades\Cache;

/*
 * Fleet diagnostics. The export is meant to be pasted into a bug report, so
 * the assertions that matter most are the ones proving hosts, URLs and keys
 * are not in it.
 */

it('diagnostics is permission gated and uses bounded injected tcp probes', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create();
    Setting::put('id_server', '10.0.0.5:21116');
    Setting::put('relay_server', 'relay.secret.test:21117');

    $fake = new class implements TcpProbe
    {
        public array $calls = [];

        public function check(string $host, int $port, float $timeout): array
        {
            $this->calls[] = [$host, $port, $timeout];

            return ['ok' => true, 'latency_ms' => 3, 'error' => null];
        }
    };
    $this->app->instance(TcpProbe::class, $fake);

    $this->actingAs($admin)->get('/diagnostics')->assertOk()->assertSee('Fleet diagnostics');
    $this->actingAs($user)->get('/diagnostics')->assertRedirect('/');

    $this->assertSame([
        ['10.0.0.5', 21116, 1.0],
        ['relay.secret.test', 21117, 1.0],
    ], $fake->calls);
});

it('report includes fleet scheduler mail and version signals', function () {
    $this->assertNull(app(FleetDiagnostics::class)->report()['smtp']['healthy']);

    $admin = User::factory()->admin()->create();
    Setting::put('smtp_enabled', '1');
    Setting::put('smtp_host', 'smtp.secret.test');
    Setting::put('smtp_from_address', 'desk@example.test');
    Cache::forever('idesk:diagnostics:scheduler-heartbeat', now()->toIso8601String());

    Device::create(['rustdesk_id' => '1', 'uuid' => 'one', 'status' => Device::STATUS_ACTIVE, 'version' => '1.4.0', 'last_online_at' => now()]);
    Device::create(['rustdesk_id' => '2', 'uuid' => 'two', 'status' => Device::STATUS_ACTIVE, 'version' => '1.3.0', 'last_online_at' => now()->subDays(2)]);

    $this->actingAs($admin)->get('/diagnostics')
        ->assertOk()
        ->assertSee('Scheduler')
        ->assertSee('SMTP')
        ->assertSee('Configured, but no send result has been observed.')
        ->assertSee('1.4.0')
        ->assertSee('Behind newest fleet version');

    $report = app(FleetDiagnostics::class)->report();
    $this->assertNull($report['smtp']['healthy']);
    $this->assertSame(1, $report['fleet']['silent_over_24h']);
    $this->assertTrue($report['services']['websocket_bridge']['ok']);

    config(['app.url' => '', 'idesk.ws_id_url' => '', 'idesk.ws_relay_url' => '']);
    $this->assertFalse(app(FleetDiagnostics::class)->report()['services']['websocket_bridge']['ok']);
});

it('sanitized export excludes hosts ips urls and keys', function () {
    $admin = User::factory()->admin()->create();
    Setting::put('id_server', '10.0.0.5:21116');
    Setting::put('relay_server', 'relay.secret.test:21117');
    Setting::put('public_key', 'VERY_SECRET_PUBLIC_KEY');
    config([
        'app.url' => 'https://desk.secret.test', 'idesk.build_version' => '99.86.55',
        'idesk.build_channel' => 'private-channel', 'idesk.api_version' => 'private-api',
    ]);
    $this->app->instance(TcpProbe::class, new class implements TcpProbe
    {
        public function check(string $host, int $port, float $timeout): array
        {
            return ['ok' => false, 'latency_ms' => null, 'error' => 'private probe detail'];
        }
    });
    ServerLink::recordPull('agent-private/77.81.11');
    Device::create([
        'rustdesk_id' => '712084351', 'uuid' => 'private-uuid', 'status' => Device::STATUS_ACTIVE,
        'version' => '91.82.73', 'hostname' => 'workstation.private.test',
    ]);

    $response = $this->actingAs($admin)->get('/diagnostics/export')->assertOk();
    $response->assertHeader('Cache-Control', 'no-store, private');
    $json = $response->streamedContent();

    $this->assertStringNotContainsString('10.0.0.5', $json);
    $this->assertStringNotContainsString('relay.secret.test', $json);
    $this->assertStringNotContainsString('desk.secret.test', $json);
    $this->assertStringNotContainsString('VERY_SECRET_PUBLIC_KEY', $json);
    $this->assertStringContainsString('id_server', $json);
    $this->assertStringContainsString('configured', $json);
    $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    expect($data['application'])->toBe(['ok' => true])
        ->and($data['fleet']['total'])->toBe(1)
        ->and($json)->not->toContain(
            '99.86.55', 'private-channel', 'private-api', 'agent-private', '91.82.73', 'private-uuid',
            '712084351', 'workstation.private.test', 'version', 'channel', 'agent', 'note', 'error', 'private probe detail',
        );
});

it('checks the bundled server over loopback, and other relays as configured (#114)', function () {
    config([
        'idesk.embedded_server' => true, 'idesk.embedded_hbbs' => true, 'idesk.embedded_hbbr' => true,
        'idesk.id_server' => 'relay.example.com:21116',
        'idesk.relay_server' => 'relay.example.com:21117',
        'app.url' => 'https://desk.example.com',
    ]);
    Setting::put('id_server', 'relay.example.com:31116');
    Setting::put('relay_servers', json_encode([
        ['address' => 'RELAY.example.com:31117'],
        ['address' => 'far.example.net:21117'],
    ]));

    $fake = new class implements TcpProbe
    {
        public array $calls = [];

        public function check(string $host, int $port, float $timeout): array
        {
            $this->calls[] = [$host, $port];

            return ['ok' => $host === '127.0.0.1' || $host === 'far.example.net', 'latency_ms' => 0, 'error' => null];
        }
    };
    $this->app->instance(TcpProbe::class, $fake);

    expect(app(FleetDiagnostics::class)->readiness())->toMatchArray(['ready' => true, 'id_server' => true, 'relay_server' => true])
        ->and($fake->calls)->toBe([['127.0.0.1', 21116], ['127.0.0.1', 21117], ['far.example.net', 21117]]);

    $report = app(FleetDiagnostics::class)->report();
    expect($report['services']['id_server']['host_label'])->toBe('bundled server over loopback')
        ->and($report['services']['id_server']['port'])->toBe(21116)
        ->and($report['services']['id_server']['targets'][0])->toMatchArray([
            'ok' => true, 'advertised_port' => 31116, 'advertised_ok' => false,
        ])
        ->and($report['services']['relay_server']['targets'][0])->toMatchArray([
            'ok' => true, 'advertised_port' => 31117, 'advertised_ok' => false,
        ]);
    $this->actingAs(User::factory()->admin()->create(['locale' => 'zh']))->get('/diagnostics')
        ->assertOk()->assertSee('容器内 TCP 监听端口为 21116')
        ->assertSee('Web 未连通对外公告的 31117 端口')->assertSee('公网可达性需在外部网络验证');
});

it('checks every relay port and never treats the ID or console hostname as a relay mapping', function () {
    config([
        'idesk.embedded_server' => true, 'idesk.embedded_hbbs' => true, 'idesk.embedded_hbbr' => true,
        'idesk.hbbr_port' => 22317,
        'idesk.id_server' => 'id.example.test:21116',
        'idesk.relay_server' => 'relay.example.test:31317',
        'app.url' => 'https://desk.example.test',
    ]);
    Setting::put('relay_servers', json_encode([
        ['address' => 'RELAY.example.test:31317'],
        ['address' => 'relay.example.test:31318'],
        ['address' => 'id.example.test:32317'],
        ['address' => 'desk.example.test:33317'],
    ]));
    $fake = new class implements TcpProbe
    {
        public array $calls = [];

        public function check(string $host, int $port, float $timeout): array
        {
            $this->calls[] = [$host, $port];

            return ['ok' => $port !== 31318, 'latency_ms' => 1, 'error' => 'private probe message'];
        }
    };
    $this->app->instance(TcpProbe::class, $fake);
    $diagnostics = app(FleetDiagnostics::class);
    expect($diagnostics->readiness())->toBe([
        'ready' => false, 'database' => true, 'id_server' => true, 'relay_server' => false,
    ])->and($fake->calls)->toBe([['127.0.0.1', 21116], ['127.0.0.1', 22317], ['relay.example.test', 31318]]);

    $fake->calls = [];
    $report = $diagnostics->sanitized();
    $relay = $report['services']['relay_server'];
    expect($fake->calls)->toBe([
        ['127.0.0.1', 21116], ['id.example.test', 21116],
        ['127.0.0.1', 22317], ['relay.example.test', 31317],
        ['relay.example.test', 31318], ['id.example.test', 32317], ['desk.example.test', 33317],
    ])->and($relay['ok'])->toBeFalse()
        ->and(array_column($relay['targets'], 'ok'))->toBe([true, false, true, true])
        ->and(array_column($relay['targets'], 'bundled'))->toBe([true, false, false, false])
        ->and(json_encode($report))->not->toContain('example.test', '127.0.0.1', 'private probe message', 'host_label');

    $this->actingAs(User::factory()->admin()->create())->get('/diagnostics')
        ->assertOk()->assertSee('Relay server #2')->assertSee('31318')->assertSee('33317')
        ->assertSee('Web reached the advertised address on port 31317');
});

it('probes custom local listeners independently of advertised ports', function () {
    config([
        'idesk.embedded_server' => true, 'idesk.embedded_hbbs' => true, 'idesk.embedded_hbbr' => true,
        'idesk.hbbs_port' => 22116,
        'idesk.hbbr_port' => 22317,
        'idesk.id_server' => 'desk.example.com:31116',
        'idesk.relay_server' => 'desk.example.com:31317',
    ]);
    Setting::put('relay_servers', json_encode([
        ['address' => 'desk.example.com:31317'],
        ['address' => 'other.example.com:32317'],
    ]));

    $fake = new class implements TcpProbe
    {
        public array $calls = [];

        public function check(string $host, int $port, float $timeout): array
        {
            $this->calls[] = [$host, $port];

            return ['ok' => true, 'latency_ms' => 0, 'error' => null];
        }
    };
    $this->app->instance(TcpProbe::class, $fake);

    expect(app(FleetDiagnostics::class)->readiness()['ready'])->toBeTrue()
        ->and($fake->calls)->toBe([['127.0.0.1', 22116], ['127.0.0.1', 22317], ['other.example.com', 32317]]);

    $report = app(FleetDiagnostics::class)->report();
    expect($report['services']['id_server']['port'])->toBe(22116)
        ->and($report['services']['relay_server']['port'])->toBe(22317);
});

it('probes the configured address when the server is not bundled', function () {
    config(['idesk.embedded_server' => false, 'idesk.embedded_hbbs' => false, 'idesk.embedded_hbbr' => false, 'idesk.hbbs_port' => 22116, 'idesk.id_server' => 'relay.example.com:21116']);
    Setting::put('id_server', 'relay.example.com:21116');

    $fake = new class implements TcpProbe
    {
        public array $calls = [];

        public function check(string $host, int $port, float $timeout): array
        {
            $this->calls[] = [$host, $port];

            return ['ok' => true, 'latency_ms' => 0, 'error' => null];
        }
    };
    $this->app->instance(TcpProbe::class, $fake);

    app(FleetDiagnostics::class)->readiness();
    expect($fake->calls[0])->toBe(['relay.example.com', 21116]);
});

it('falls back to the environment when the saved server is blank (#217)', function () {
    config([
        'idesk.embedded_server' => true, 'idesk.embedded_hbbs' => true, 'idesk.embedded_hbbr' => true,
        'idesk.id_server' => 'relay.example.com:21116',
        'idesk.relay_server' => 'relay.example.com:21117',
    ]);
    // What Settings stores when the relay field equals the environment's.
    Setting::put('relay_server', '');
    Setting::put('id_server', '');

    $fake = new class implements TcpProbe
    {
        public array $calls = [];

        public function check(string $host, int $port, float $timeout): array
        {
            $this->calls[] = [$host, $port];

            return ['ok' => false, 'latency_ms' => null, 'error' => 'refused'];
        }
    };
    $this->app->instance(TcpProbe::class, $fake);

    $report = app(FleetDiagnostics::class)->report();
    expect($report['services']['relay_server']['configured'])->toBeTrue()
        ->and($report['services']['id_server']['configured'])->toBeTrue()
        ->and(Setting::relayServers())->toBe([['address' => 'relay.example.com:21117', 'geo' => '']]);

    // Readiness probes the relay again, so a dead hbbr is not reported ready.
    $fake->calls = [];
    expect(app(FleetDiagnostics::class)->readiness()['relay_server'])->toBeFalse()
        ->and($fake->calls)->toContain(['127.0.0.1', 21117]);
});

it('probes each embedded role independently and brackets only the socket address', function (bool $id) {
    config([
        'idesk.embedded_server' => $id, 'idesk.embedded_hbbs' => $id, 'idesk.embedded_hbbr' => ! $id,
        'idesk.id_server' => '2001:db8::1', 'idesk.relay_server' => '[2001:db8::2]:31117',
        'idesk.hbbs_port' => 21116, 'idesk.hbbr_port' => 31117,
    ]);
    $tcp = new class implements TcpProbe
    {
        public array $calls = [];

        public function check(string $host, int $port, float $timeout): array
        {
            $this->calls[] = \App\Services\RelayAddress::format($host, $port);

            return ['ok' => true, 'latency_ms' => 1, 'error' => null];
        }
    };
    (new FleetDiagnostics($tcp))->readiness();
    expect($tcp->calls)->toBe($id
        ? ['127.0.0.1:21116', '[2001:db8::2]:31117']
        : ['[2001:db8::1]:21116', '127.0.0.1:31117']);
})->with([true, false]);
