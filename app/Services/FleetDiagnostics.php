<?php

namespace App\Services;

use App\Contracts\TcpProbe;
use App\Models\Device;
use App\Models\RelayNode;
use App\Models\Setting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class FleetDiagnostics
{
    public function __construct(private TcpProbe $tcp) {}

    public function readiness(): array
    {
        $database = $this->databaseIsAvailable();
        $idServer = $database && $this->serviceIsAvailable('id_server');
        $pool = app(RelayPool::class);
        if (! $database || $pool->managed()) {
            $ready = $idServer && ServerLink::status()['ok'] !== false;
            $summary = $ready ? $pool->summary() : null;
            $reachable = $summary['active'] ?? 0;

            return [
                'ready' => $ready, 'database' => $database, 'id_server' => $idServer,
                'relay_server' => $reachable > 0,
                'control_plane' => ['ready' => $ready],
                'relay_pool' => [
                    'configured' => $summary['configured'] ?? 0,
                    'enabled' => $summary['enabled'] ?? 0,
                    'published' => $summary['published'] ?? 0,
                    'reachable' => $reachable, 'available' => $reachable > 0,
                    'status' => $summary['status'] ?? 'unknown',
                    'draining' => $summary['draining'] ?? 0,
                    'high_load' => $summary['high_load'] ?? 0,
                    'heartbeat_timeout' => $summary['heartbeat_timeout'] ?? 0,
                    'web_available' => $summary['web_available'] ?? false,
                    'probe_degraded' => $summary['probe_degraded'] ?? false,
                ],
            ];
        }
        $relayServer = $this->serviceIsAvailable('relay_server');

        return [
            'ready' => $database && $idServer && $relayServer,
            'database' => $database,
            'id_server' => $idServer,
            'relay_server' => $relayServer,
        ];
    }

    public function report(): array
    {
        $database = $this->databaseIsAvailable();

        $versions = Device::query()->approved()
            ->selectRaw("COALESCE(NULLIF(version, ''), 'unknown') as v, COUNT(*) as count")
            ->groupBy('v')->orderByDesc('count')->get()
            ->map(fn ($row) => ['version' => (string) $row->v, 'count' => (int) $row->count])->all();
        $known = array_values(array_filter(array_column($versions, 'version'), fn ($version) => $version !== 'unknown'));
        usort($known, 'version_compare');
        $newest = $known === [] ? null : end($known);

        $schedulerAt = Cache::get('idesk:diagnostics:scheduler-heartbeat');
        try {
            $schedulerFresh = is_string($schedulerAt) && now()->diffInMinutes($schedulerAt, true) <= 3;
        } catch (Throwable) {
            $schedulerFresh = false;
            $schedulerAt = null;
        }

        $appHostConfigured = filter_var((string) config('app.url'), FILTER_VALIDATE_URL) !== false
            && parse_url((string) config('app.url'), PHP_URL_HOST) !== null;
        $websocketIdConfigured = trim((string) config('idesk.ws_id_url')) !== '' || $appHostConfigured;
        $websocketRelayConfigured = trim((string) config('idesk.ws_relay_url')) !== '' || $appHostConfigured;
        $pool = app(RelayPool::class);
        if ($pool->managed()) {
            $websocketRelayConfigured = (bool) $pool->webRoute()['ws_relay_url'];
        }
        $mail = app(MailSettings::class);
        $smtpConfigured = $mail->isConfigured();
        $smtpObserved = trim((string) Setting::get('smtp_ok_at', '')) !== ''
            || trim((string) Setting::get('smtp_failed_at', '')) !== '';

        return [
            'generated_at' => now()->toIso8601String(),
            'application' => [
                'ok' => true,
                'version' => (string) config('idesk.build_version'),
                'channel' => config('idesk.build_channel'),
                'api_version' => config('idesk.api_version'),
            ],
            'database' => ['ok' => $database],
            'services' => [
                'id_server' => $this->probeService('id_server', true),
                'relay_server' => $pool->managed() ? $this->poolReport($pool) : $this->probeService('relay_server', true),
                'api' => ['ok' => true, 'mode' => 'local route', 'version_route' => '/api/version'],
                'websocket_bridge' => [
                    'ok' => (bool) config('idesk.native_webclient') && $websocketIdConfigured && $websocketRelayConfigured,
                    'id_configured' => $websocketIdConfigured,
                    'relay_configured' => $websocketRelayConfigured,
                    'note' => 'Readiness only; explicit endpoints or the APP_URL same-origin fallback are accepted. Remote endpoints are not contacted.',
                ],
            ],
            'scheduler' => ['ok' => $schedulerFresh, 'last_seen_at' => $schedulerAt],
            // Whether hbbs is following this console's device policy (#81, #82).
            'server_link' => ServerLink::status() + ['mode' => ServerLink::mode()],
            'fleet' => [
                'total' => Device::query()->approved()->count(),
                'online' => Device::query()->approved()->online()->count(),
                'offline' => Device::query()->approved()->offline()->count(),
                'pending' => Device::query()->pending()->count(),
                'possible_duplicates' => DuplicateDevices::in(Device::query()->approved())->count(),
                'silent_over_24h' => Device::query()->approved()
                    ->where(fn ($query) => $query->whereNull('last_online_at')->orWhere('last_online_at', '<', now()->subDay()))
                    ->count(),
                'latest_heartbeat_at' => Device::query()->approved()->max('last_online_at'),
                'versions' => array_map(fn ($row) => $row + [
                    'status' => $newest !== null && $row['version'] !== 'unknown' && version_compare($row['version'], $newest, '<')
                        ? 'Behind newest fleet version' : 'Newest or unknown',
                ], $versions),
                'newest_reported_version' => $newest,
            ],
            'smtp' => [
                'configured' => $smtpConfigured,
                'enabled' => $mail->isEnabled(),
                'healthy' => $smtpConfigured && $smtpObserved ? $mail->isHealthy() : null,
                'note' => match (true) {
                    ! $smtpConfigured => 'SMTP is not configured. No message is sent automatically.',
                    ! $smtpObserved => 'Configured, but no send result has been observed. No message is sent automatically.',
                    default => 'Health reflects the last observed send. No message is sent automatically.',
                },
            ],
        ];
    }

    public function sanitized(): array
    {
        $report = $this->report();

        $services = [];
        foreach (['id_server', 'relay_server'] as $name) {
            $service = $report['services'][$name];
            $services[$name] = [
                'configured' => $service['configured'],
                'port' => $service['port'],
                'ok' => $service['ok'],
                'latency_ms' => $service['latency_ms'],
                'targets' => array_map(static fn (array $target) => array_intersect_key($target, array_flip([
                    'port', 'bundled', 'ok', 'latency_ms', 'advertised_port', 'advertised_ok',
                ])), $service['targets']),
            ];
        }

        $services['api'] = ['ok' => $report['services']['api']['ok']];
        $services['websocket_bridge'] = array_intersect_key($report['services']['websocket_bridge'], array_flip([
            'ok', 'id_configured', 'relay_configured',
        ]));

        return [
            'generated_at' => $report['generated_at'],
            'application' => ['ok' => $report['application']['ok']],
            'database' => ['ok' => $report['database']['ok']],
            'services' => $services,
            'scheduler' => ['ok' => $report['scheduler']['ok']],
            'server_link' => array_intersect_key($report['server_link'], array_flip(['ok', 'configured', 'fresh', 'needed'])),
            'fleet' => array_intersect_key($report['fleet'], array_flip([
                'total', 'online', 'offline', 'pending', 'possible_duplicates', 'silent_over_24h',
            ])),
            'smtp' => array_intersect_key($report['smtp'], array_flip(['configured', 'enabled', 'healthy'])),
        ];
    }

    private function databaseIsAvailable(): bool
    {
        try {
            DB::select('select 1');

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    private function serviceIsAvailable(string $key): bool
    {
        $service = $this->probeService($key, false);

        return ! $service['configured'] || $service['ok'];
    }

    /** Reuse hbbs results. The console must not run one blocking probe per node. */
    private function poolReport(RelayPool $pool): array
    {
        $summary = $pool->summary();
        $targets = [];
        foreach (RelayNode::where('enabled', true)->with('credential')->orderBy('sort_order')->orderBy('id')->get() as $node) {
            if ($node->kind === 'embedded' && ! config('idesk.embedded_hbbr')) {
                continue;
            }
            $state = app(RelayHealth::class)->status($node, $summary);
            $ok = match ($state['tcp']) {
                '1' => true,
                '0' => false,
                default => null,
            };
            $targets[] = [
                'port' => $node->probe_port ?? $node->advertise_port,
                'host_label' => $this->hostLabel($node->advertise_host),
                'bundled' => $node->kind === 'embedded', 'ok' => $ok, 'latency_ms' => null,
                'advertised_port' => $node->advertise_port,
                'heartbeat' => $state['heartbeat'], 'wss' => $state['wss'],
                'drain' => $state['drain'], 'load_band' => $state['load_band'],
                'advertised_ok' => $node->probe_host || $node->probe_port ? null : $ok,
            ];
        }

        return [
            'configured' => $targets !== [], 'port' => $targets[0]['port'] ?? 21117,
            'host_label' => $targets[0]['host_label'] ?? '',
            'ok' => $summary['status'] === 'unknown' ? null : $summary['active'] > 0,
            'latency_ms' => null, 'targets' => $targets,
        ];
    }

    /**
     * Readiness and the console use the same ordered pool, including the
     * single-address fallback when Settings has saved an empty row (#217).
     * Only the console also checks the routes advertised to clients.
     */
    private function probeService(string $key, bool $diagnostic): array
    {
        $id = $key === 'id_server';
        $defaultPort = $id ? 21116 : 21117;
        $listener = (int) config($id ? 'idesk.hbbs_port' : 'idesk.hbbr_port');
        $addresses = $id ? [Setting::server($key)] : array_column(Setting::relayServers(), 'address');
        $endpoints = [];
        foreach ($addresses as $address) {
            if (trim($address) !== '') {
                [$host, $port] = $this->parseServer($address, $defaultPort);
                $endpoints[] = [strtolower($host), $port];
            }
        }
        if ($endpoints === []) {
            return ['configured' => false, 'port' => $defaultPort, 'ok' => false, 'latency_ms' => null, 'targets' => []];
        }

        [$localHost, $localPort] = $this->parseServer((string) config('idesk.'.$key), $defaultPort);
        $localHost = strtolower($localHost);
        $localPorts = [];
        foreach ($endpoints as [$host, $port]) {
            if ($host === $localHost) {
                $localPorts[$port] = true;
            }
        }

        $targets = [];
        $ok = true;
        foreach ($endpoints as [$host, $port]) {
            // Keep a single saved NAT mapping (#114). With multiple ports on
            // one host only the declared endpoint can represent this listener.
            $valid = $host !== '' && $port > 0 && $port <= 65535;
            $bundled = $valid && config($id ? 'idesk.embedded_hbbs' : 'idesk.embedded_hbbr') && $host === $localHost
                && ($port === $localPort || ($localPort === $listener && count($localPorts) === 1));
            $probePort = $bundled ? $listener : $port;
            $result = $valid
                ? $this->tcp->check($bundled ? '127.0.0.1' : $host, $probePort, 1.0)
                : ['ok' => false, 'latency_ms' => null];

            // Docker may not route a published port back into the container.
            // A failed self-connection cannot decide local service readiness.
            $advertised = $result;
            if ($diagnostic && $bundled && ($host !== '127.0.0.1' || $port !== $listener)) {
                $advertised = $this->tcp->check($host, $port, 1.0);
            }
            $targets[] = [
                'port' => $probePort,
                'host_label' => $bundled ? 'bundled server over loopback' : $this->hostLabel($host),
                'bundled' => $bundled,
                'ok' => $result['ok'],
                'latency_ms' => $result['latency_ms'],
                'advertised_port' => $port,
                'advertised_ok' => $advertised['ok'],
            ];
            $ok = $ok && $result['ok'];
            if (! $diagnostic && ! $ok) {
                break;
            }
        }

        // Preserve existing fields for single-server report consumers.
        return [
            'configured' => true,
            'port' => $targets[0]['port'],
            'host_label' => $targets[0]['host_label'],
            'ok' => $ok,
            'latency_ms' => $targets[0]['latency_ms'],
            'targets' => $targets,
        ];
    }

    private function parseServer(string $value, int $defaultPort): array
    {
        $value = trim($value);
        if ($value === '') {
            return ['', $defaultPort];
        }
        if (str_contains($value, '://')) {
            $parts = parse_url($value);
            $value = ($parts['host'] ?? '').(isset($parts['port']) ? ':'.$parts['port'] : '');
        }
        try {
            return RelayAddress::parse($value, $defaultPort);
        } catch (\InvalidArgumentException) {
            return ['', $defaultPort];
        }
    }

    private function hostLabel(string $host): string
    {
        return filter_var($host, FILTER_VALIDATE_IP) ? 'configured IP address' : 'configured hostname';
    }
}
