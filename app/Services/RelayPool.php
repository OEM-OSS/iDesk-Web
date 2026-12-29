<?php

namespace App\Services;

use App\Models\RelayNode;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RelayPool
{
    public const VERSION = 'relay_pool_version';
    public const WEB = 'relay_web_node_uid';
    public const MANAGED = 'relay_pool_managed';
    public const MAX_NODES = 1024;

    public function migrated(): bool
    {
        return (int) Setting::get(self::VERSION) > 0;
    }

    public function managed(): bool
    {
        return $this->migrated() && Setting::get(self::MANAGED) === '1';
    }

    // Serialize changes to pool membership and version on the same row.
    public function lock(): int
    {
        return (int) Setting::query()->whereKey(self::VERSION)->lockForUpdate()->value('value');
    }

    public function bump(int $floor = 0): void
    {
        DB::transaction(function () use ($floor) {
            $version = max($this->lock(), $floor, (int) floor(microtime(true) * 1000)) + 1;
            Setting::put(self::VERSION, (string) $version);
        });
    }

    public function pendingRestore(): bool
    {
        return DB::table('pending_server_restores')->exists();
    }

    public function takeOver(?int $expectedVersion = null): void
    {
        DB::transaction(function () use ($expectedVersion) {
            $current = $this->lock();
            if (! $current) {
                throw ValidationException::withMessages(['pool' => __('relays.not_initialized')]);
            }
            if ($expectedVersion !== null && $current !== $expectedVersion) {
                throw ValidationException::withMessages(['pool' => __('relays.changed')]);
            }
            Setting::put(self::MANAGED, '1');
            Setting::put('relay_migration_review', null);
            $this->bump();
        });
    }

    /** Shared with upgrade-time deduplication, before picking one native WS port per domain. */
    public function isPublishable(RelayNode $node, ?string $key): bool
    {
        return $node->enabled && ! $node->draining
            && ($node->kind !== 'embedded' || config('idesk.embedded_hbbr'))
            && ($node->kind === 'legacy'
                || ($node->applied_version && $key && $node->key_fingerprint === $key));
    }

    /** Stable order is part of the probe bitmap protocol, including web-only nodes. */
    public function published(): array
    {
        return DB::transaction(function () {
            $version = (int) Setting::query()->whereKey(self::VERSION)->sharedLock()->value('value');
            $web = strtolower((string) Setting::get(self::WEB));
            $nodes = [];
            $key = RelayNodeManager::fingerprint();
            $candidates = RelayNode::query()->where('enabled', true)->where('draining', false)
                ->orderBy('sort_order')->orderBy('id')->get();
            $nativeDomains = [];
            foreach ($candidates as $node) {
                if (! $this->isPublishable($node, $key)) {
                    continue;
                }
                $nativeWs = $node->native_ws_enabled;
                $domain = $nativeWs ? RelayNodeValidation::nativeWsDomain($node->advertise_host) : null;
                if ($domain !== null) {
                    $nativeWs = ! isset($nativeDomains[$domain]);
                    $nativeDomains[$domain] = true;
                }
                $nodes[] = array_filter([
                    'uid' => strtolower($node->node_uid),
                    'host' => $node->advertise_host,
                    'port' => $node->advertise_port,
                    'native_enabled' => $node->native_enabled,
                    'native_ws_enabled' => $nativeWs,
                    'group' => $node->relay_group,
                    'probe_host' => $node->probe_host,
                    'probe_port' => $node->probe_port,
                ], static fn ($value) => $value !== null);
            }

            return [
                'schema' => 1, 'version' => $version,
                'web_node_uid' => in_array($web, array_column($nodes, 'uid'), true) ? $web : null,
                'nodes' => $nodes,
            ];
        });
    }

    /** Only a healthy published endpoint can reserve a canonical browser URL. */
    private function webNodes(array $pool, Collection $nodes, array $probes, ?array $wss = null): array
    {
        $ready = $seen = [];
        $epoch = $wss === null ? Setting::get('relay_runtime_epoch', '0') : null;
        $probe = app(RelayWssProbe::class);
        // published() orders by sort_order, id. Never use database retrieval order here.
        foreach ($pool['nodes'] as $entry) {
            $uid = $entry['uid'];
            $node = $nodes->get($uid);
            if (! $node || ($probes[$uid] ?? null) !== '1') {
                continue;
            }
            $key = RelayNodeValidation::wssKey((string) $node->ws_url);
            if ($key === null || isset($seen[$key]) || ($wss[$uid] ?? $probe->status($node, $epoch)) === 'down') {
                continue;
            }
            $seen[$key] = true;
            $ready[$uid] = $node;
        }

        return $ready;
    }

    /** A runtime may only describe the exact ordered publication in this response. */
    public function runtime(array $pool): array
    {
        $nodes = RelayNode::with('credential')->get()->keyBy(fn ($node) => strtolower($node->node_uid));
        $context = $this->context();
        $context['probes'] = $this->probes($pool['version'])['probes'] ?? [];
        $health = app(RelayHealth::class);
        $states = [];
        foreach ($pool['nodes'] as $entry) {
            $uid = $entry['uid'];
            $node = $nodes->get($uid);
            $states[$uid] = $node ? $health->status($node, $context) : [];
        }
        $ready = $this->webNodes($pool, $nodes, $context['probes'], array_map(fn ($state) => $state['wss'] ?? null, $states));
        $rows = [];
        foreach ($states as $uid => $state) {
            $rows[] = [
                'uid' => $uid, 'load_band' => $state['load_band'] ?? 'unknown',
                'weight' => $state['weight'] ?? 100,
                'web_ready' => isset($ready[$uid]),
            ];
        }

        return [
            'schema' => 1, 'pool_version' => $pool['version'], 'ttl_seconds' => 30,
            'web_blocked' => $pool['web_node_uid'] !== null && ! isset($ready[$pool['web_node_uid']]), 'nodes' => $rows,
        ];
    }

    private function context(): array
    {
        return [
            'epoch' => Setting::get('relay_runtime_epoch', '0'),
            'scheduling' => Setting::get('relay_capacity_scheduling') === '1',
        ];
    }

    private function probeKey(int $version): string
    {
        return 'idesk:relay:'.Setting::get('relay_runtime_epoch', '0').':'.$version;
    }

    private function probes(int $version): ?array
    {
        try {
            return Cache::store('relay_runtime')->get($this->probeKey($version));
        } catch (\Throwable) {
            return null;
        }
    }

    public function acknowledge(Request $request, array $pool): void
    {
        $version = (string) $pool['version'];
        if ($request->header('X-IDesk-Relay-Applied-Version') !== $version) {
            return;
        }
        $bits = (string) $request->header('X-IDesk-Relay-Probe-Result', '');
        $uids = array_column($pool['nodes'], 'uid');
        if (strlen($bits) !== count($uids) || strspn($bits, '01?') !== strlen($bits)
            || ($uids && $request->header('X-IDesk-Relay-Probe-Version') !== $version)) {
            return;
        }
        $ttl = max(60, min(300, (int) $request->header('X-IDesk-Policy-Interval')) + 30);
        $degraded = $request->header('X-IDesk-Relay-Probe-Degraded') === '1' && str_contains($bits, '?');
        try {
            Cache::store('relay_runtime')->put($this->probeKey($pool['version']), [
                'probes' => array_combine($uids, str_split($bits)), 'degraded' => $degraded,
            ], $ttl);
            if ($degraded) {
                app(RelayAlerts::class)->noteDegraded($pool['version']);
            }
        } catch (\Throwable) {
            // A missing ACK is unknown. Continue serving the static access policy.
        }
    }

    public function browserSnapshot(): array
    {
        return DB::transaction(function () {
            // Establish the version lock before any non-locking snapshot read.
            Setting::query()->whereKey(self::VERSION)->sharedLock()->value('value');

            return [$this->candidates(true), $this->webRoute()];
        }, 3);
    }

    /** No service addresses, tokens or probe overrides leave the control plane. */
    public function candidates(bool $browser = false): array
    {
        return DB::transaction(function () use ($browser) {
            $empty = ['pool_version' => 0, 'nodes' => []];
            if (! $this->managed() || $this->pendingRestore() || ServerLink::status()['legacy_hbbs']) {
                return $empty;
            }

            $pool = $this->published();
            $probes = $this->probes($pool['version'])['probes'] ?? [];
            $result = ['pool_version' => $pool['version'], 'nodes' => []];
            if (! $probes) {
                return $result;
            }

            $nodes = RelayNode::all()->keyBy(fn ($node) => strtolower($node->node_uid));
            $ready = $this->webNodes($pool, $nodes, $probes);
            foreach ($pool['nodes'] as $row) {
                $uid = $row['uid'];
                $node = $nodes->get($uid);
                if (($probes[$uid] ?? null) !== '1' || ! $node) {
                    continue;
                }
                $ws = $ready[$uid]->ws_url ?? null;
                if ($browser && ! $ws) {
                    continue;
                }
                $result['nodes'][] = $browser
                    ? ['uid' => $uid, 'relay_server' => $node->endpoint(), 'ws_url' => $ws]
                    : [
                        'uid' => $uid, 'host' => $row['host'], 'port' => $row['port'],
                        'native_enabled' => $row['native_enabled'], 'native_ws_enabled' => $row['native_ws_enabled'],
                        'group' => $row['group'], 'ws_url' => $ws,
                    ];
                if (count($result['nodes']) === 16) {
                    break;
                }
            }

            return $result;
        });
    }

    public function summary(): array
    {
        $pool = $this->published();
        $legacy = ServerLink::status()['legacy_hbbs'];
        $ack = $this->managed() && ! $legacy && ! $this->pendingRestore()
            ? $this->probes($pool['version']) : null;
        $probes = $ack['probes'] ?? null;
        $nodes = RelayNode::with('credential')->get()->keyBy(fn ($node) => strtolower($node->node_uid));
        $configured = $nodes->count();
        $enabledNodes = $nodes->filter(fn ($node) => $node->enabled
            && ($node->kind !== 'embedded' || config('idesk.embedded_hbbr')));
        $published = count($pool['nodes']);
        $active = count(array_filter($probes ?? [], fn ($v) => $v === '1'));
        $status = match (true) {
            $enabledNodes->every(fn ($node) => $node->draining) => 'empty',
            $published === 0 => 'unknown',
            $active === $published => 'healthy',
            $active > 0 => 'degraded',
            $probes === null || in_array('?', $probes, true) => 'unknown',
            default => 'unavailable',
        };

        $summary = $this->context() + [
            'status' => $status, 'version' => $pool['version'], 'legacy_hbbs' => $legacy,
            'applied_version' => $probes === null ? null : $pool['version'],
            'configured' => $configured, 'enabled' => $enabledNodes->count(), 'published' => $published, 'active' => $active,
            'probes' => $probes ?? [], 'web_node_uid' => Setting::get(self::WEB),
            'probe_degraded' => $ack['degraded'] ?? false,
            'draining' => 0, 'high_load' => 0, 'heartbeat_timeout' => 0, 'web_available' => false,
            'sampled_nodes' => 0, 'active_pairs' => null, 'waiting_pairs' => null, 'throughput_bps' => null,
        ];
        $health = app(RelayHealth::class);
        $wss = [];
        foreach ($nodes as $uid => $node) {
            if ($node->kind === 'embedded' && ! config('idesk.embedded_hbbr')) {
                continue;
            }
            $state = $health->status($node, $summary);
            $wss[$uid] = $state['wss'];
            $summary['draining'] += (int) $node->draining;
            if ($node->enabled && ! $node->draining) {
                $summary['heartbeat_timeout'] += (int) ($state['heartbeat'] === 'timeout');
                $summary['high_load'] += (int) in_array($state['load_band'], ['high', 'saturated'], true);
            }
            // Keep existing connections visible during maintenance.
            if ($state['heartbeat'] === 'fresh') {
                $summary['sampled_nodes']++;
                foreach (['active_pairs', 'waiting_pairs', 'throughput_bps'] as $metric) {
                    if (isset($state[$metric])) {
                        $summary[$metric] = ($summary[$metric] ?? 0) + $state[$metric];
                    }
                }
            }
        }

        $ready = $this->webNodes($pool, $nodes, $summary['probes'], $wss);
        $summary['web_available'] = $pool['web_node_uid'] !== null && isset($ready[$pool['web_node_uid']]);

        return $summary;
    }

    /** null permits only the pre-takeover bridge. A managed empty pool has no fallback. */
    public function webRoute(): ?array
    {
        $unavailable = ['ws_relay_url' => null, 'relay_node_uid' => null,
            'relay_server' => null, 'relay_pool_version' => null];
        if (! $this->managed()) {
            if (config('idesk.embedded_hbbs') && ! config('idesk.embedded_hbbr')
                && ! config('idesk.ws_relay_url')) {
                return $unavailable;
            }

            return null;
        }

        return DB::transaction(function () use ($unavailable) {
            $pool = $this->published();
            $uid = $pool['web_node_uid'];
            $probes = $this->probes($pool['version'])['probes'] ?? [];
            if (! $uid || $this->pendingRestore() || ServerLink::status()['legacy_hbbs'] || ($probes[$uid] ?? null) !== '1') {
                return $unavailable;
            }
            $nodes = RelayNode::all()->keyBy(fn ($node) => strtolower($node->node_uid));
            $node = $this->webNodes($pool, $nodes, $probes)[$uid] ?? null;
            if (! $node) {
                return $unavailable;
            }

            return [
                'ws_relay_url' => $node->ws_url, 'relay_node_uid' => $uid,
                'relay_server' => $node->endpoint(), 'relay_pool_version' => $pool['version'],
            ];
        });
    }
}
