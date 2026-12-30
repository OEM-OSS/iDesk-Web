<?php

use App\Models\RelayNode;
use App\Models\Setting;
use App\Services\RelayPool;
use App\Services\RelayWssProbe;
use Illuminate\Http\Request;

beforeEach(function () {
    $this->probe = new class extends RelayWssProbe
    {
        public int $clock = 0;
        public int $dnsMs = 200;
        public array $addresses = ['8.8.8.8'];
        public array $connections = [];
        public bool $success = false;

        protected function nowMs(): int
        {
            return $this->clock;
        }

        protected function resolve(string $host, int $deadline): array
        {
            $this->clock += $this->dnsMs;

            return $this->addresses;
        }

        protected function upgrade(string $url, string $ip, int $budgetMs): bool
        {
            $this->clock += $budgetMs;
            $this->connections[] = [$url, $ip, $budgetMs];

            return $this->success;
        }
    };
    $this->relay = RelayNode::create([
        'name' => 'A', 'kind' => 'legacy', 'advertise_host' => 'a.example',
        'ws_url' => 'wss://a.example:9443/ws/relay', 'wss_probe_enabled' => true,
    ])->refresh();
});

it('denies unsafe WSS destinations even for the embedded relay', function (string $ip) {
    expect(RelayWssProbe::allowed($ip, false))->toBeFalse()
        ->and(RelayWssProbe::allowed($ip, true))->toBeFalse();
})->with([
    '0.0.0.0', '::', '169.254.169.254', '100.100.100.200', '168.63.129.16', '169.254.1.2', 'fe80::42',
    '10.10.0.1', '172.16.0.1', '192.168.1.1', 'fd00::1', '224.0.0.1', 'ff02::1', '::ffff:127.0.0.1',
    '::ffff:8.8.8.8', '64:ff9b::a9fe:a9fe', 'invalid',
]);

it('allows loopback only for an embedded relay and rejects mixed public and private answers', function () {
    foreach (['127.0.0.1', '::1'] as $ip) {
        expect(RelayWssProbe::allowed($ip, false))->toBeFalse()
            ->and(RelayWssProbe::allowed($ip, true))->toBeTrue();
    }
    expect(RelayWssProbe::allowed('2606:4700:4700::1111', false))->toBeTrue();
    $this->probe->addresses[] = 'fd00::1';
    $this->probe->sweep([$this->relay]);
    expect($this->probe->connections)->toBeEmpty();
});

it('requires a valid WebSocket upgrade including the nonce response', function () {
    $key = 'dGhlIHNhbXBsZSBub25jZQ==';
    $headers = "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: keep-alive, Upgrade\r\n"
        ."Sec-WebSocket-Accept: s3pPLMBiTxaQ9kYGzzhZRbK+xOo=\r\n";
    expect(RelayWssProbe::accepted($headers, $key))->toBeTrue()
        ->and(RelayWssProbe::accepted(str_replace('101', '302', $headers), $key))->toBeFalse()
        ->and(RelayWssProbe::accepted(str_replace('websocket', 'h2c', $headers), $key))->toBeFalse()
        ->and(RelayWssProbe::accepted(str_replace(', Upgrade', ', X-Upgrade', $headers), $key))->toBeFalse()
        ->and(RelayWssProbe::accepted($headers, 'wrong-key'))->toBeFalse();
});

it('deduplicates WSS probes without skipping an early next round', function (int $seconds, int $expected) {
    $start = now()->startOfMinute();
    $this->travelTo($start);
    $this->probe->sweep([$this->relay]);
    $this->travelTo($start->copy()->addSeconds($seconds));
    $this->probe->sweep([$this->relay]);
    expect($this->probe->connections)->toHaveCount($expected);
})->with([[0, 1], [44, 1], [45, 2], [55, 2]]);

it('shares the round and node deadlines with DNS and rotates past slow nodes without penalizing skipped ones', function () {
    $nodes = [$this->relay];
    foreach (range(2, 7) as $n) {
        $node = clone $this->relay;
        $node->node_uid = (string) $n;
        $node->ws_url = "wss://node$n.example/relay";
        $nodes[] = $node;
    }
    $this->probe->sweep($nodes);
    expect($this->probe->clock)->toBeLessThanOrEqual(15000)
        ->and($this->probe->connections)->toHaveCount(5)
        ->and($this->probe->connections[0])->toBe(['https://a.example:9443/ws/relay', '8.8.8.8', 2700]);
    $this->travel(61)->seconds();
    $this->probe->sweep($nodes);
    expect($this->probe->connections[5][0])->toBe('https://node6.example:443/relay')
        ->and($this->probe->status($nodes[5]))->toBe('unknown')
        ->and($this->probe->status($nodes[0]))->toBe('down');
});

it('blocks only web routing after two failures, requires two successes and forgets old observations', function () {
    Setting::put(RelayPool::MANAGED, '1');
    Setting::put(RelayPool::VERSION, '123');
    Setting::put(RelayPool::WEB, $this->relay->node_uid);
    $pool = app(RelayPool::class);
    $published = $pool->published();
    foreach (['unknown', 'down', 'down', 'ok'] as $step => $status) {
        $this->travel(61)->seconds();
        $pool->acknowledge(Request::create('/api/server/policy', 'GET', server: [
            'HTTP_X_IDESK_RELAY_APPLIED_VERSION' => '123',
            'HTTP_X_IDESK_RELAY_PROBE_VERSION' => '123',
            'HTTP_X_IDESK_RELAY_PROBE_RESULT' => '1',
        ]), $published);
        $this->probe->success = $step > 1;
        $this->probe->sweep([$this->relay]);
        $this->probe->sweep([$this->relay]);
        expect($this->probe->status($this->relay))->toBe($status)
            ->and($pool->webRoute()['ws_relay_url'])->toBe($status === 'down' ? null : $this->relay->ws_url)
            ->and($pool->summary()['active'])->toBe(1);
    }
    expect($this->probe->connections)->toHaveCount(4);
    Setting::put('relay_runtime_epoch', 'restored');
    expect($this->probe->status($this->relay))->toBe('unknown');
    $this->relay->wss_probe_enabled = false;
    expect($this->probe->status($this->relay))->toBe('disabled');
});

it('retains failures across a complete rotation of a large slow pool', function () {
    $nodes = [$this->relay];
    foreach (range(2, 30) as $n) {
        $node = clone $this->relay;
        $node->node_uid = (string) $n;
        $node->ws_url = "wss://node$n.example/relay";
        $nodes[] = $node;
    }
    for ($round = 0; $round < 7; $round++) {
        $this->probe->sweep($nodes);
        $this->travel(61)->seconds();
    }
    expect($this->probe->status($nodes[0]))->toBe('down');
});
