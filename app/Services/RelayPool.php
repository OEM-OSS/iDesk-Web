<?php

namespace App\Services;

use App\Models\RelayNode;
use App\Models\Setting;
use Illuminate\Http\Request;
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

    /** Stable order is part of the probe bitmap protocol, including web-only nodes. */
    public function published(): array
    {
        return DB::transaction(function () {
            $version = (int) Setting::query()->whereKey(self::VERSION)->sharedLock()->value('value');
            $web = Setting::get(self::WEB);
            $nodes = [];
            $key = RelayNodeManager::fingerprint();
            $candidates = RelayNode::query()->where('enabled', true)
                ->orderBy('sort_order')->orderBy('id')->get();
            foreach ($candidates as $node) {
                if ($node->kind === 'embedded' && ! config('idesk.embedded_hbbr')) {
                    continue;
                }
                if ($node->kind !== 'legacy' && (! $node->applied_version
                    || ! $key || $node->key_fingerprint !== $key)) {
                    continue;
                }
                $nodes[] = array_filter([
                    'uid' => $node->node_uid,
                    'host' => $node->advertise_host,
                    'port' => $node->advertise_port,
                    'native_enabled' => $node->native_enabled,
                    'native_ws_enabled' => $node->native_ws_enabled,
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
        Cache::put('idesk:relay:'.$version, array_combine($uids, str_split($bits)), $ttl);
    }

    public function summary(): array
    {
        $pool = $this->published();
        $legacy = ServerLink::status()['legacy_hbbs'];
        $probes = $this->managed() && ! $legacy && ! $this->pendingRestore()
            ? Cache::get('idesk:relay:'.$pool['version']) : null;
        $configured = RelayNode::count();
        $enabled = RelayNode::where('enabled', true)
            ->when(! config('idesk.embedded_hbbr'), fn ($q) => $q->where('kind', '!=', 'embedded'))->count();
        $published = count($pool['nodes']);
        $active = count(array_filter($probes ?? [], fn ($v) => $v === '1'));
        $status = match (true) {
            ! $enabled => 'empty',
            $published === 0 => 'unknown',
            $active === $published => 'healthy',
            $active > 0 => 'degraded',
            $probes === null || in_array('?', $probes, true) => 'unknown',
            default => 'unavailable',
        };

        return [
            'status' => $status, 'version' => $pool['version'], 'legacy_hbbs' => $legacy,
            'applied_version' => $probes === null ? null : $pool['version'],
            'configured' => $configured, 'enabled' => $enabled, 'published' => $published, 'active' => $active,
            'probes' => $probes ?? [], 'web_node_uid' => Setting::get(self::WEB),
        ];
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
            $probes = Cache::get('idesk:relay:'.$pool['version'], []);
            $node = $uid && ! $this->pendingRestore() && ! ServerLink::status()['legacy_hbbs']
                && ($probes[$uid] ?? null) === '1'
                ? RelayNode::where('node_uid', $uid)->first() : null;
            if (! $node?->ws_url) {
                return $unavailable;
            }

            return [
                'ws_relay_url' => $node->ws_url, 'relay_node_uid' => $uid,
                'relay_server' => $node->endpoint(), 'relay_pool_version' => $pool['version'],
            ];
        });
    }
}
