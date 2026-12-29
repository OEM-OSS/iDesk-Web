<?php

namespace App\Services;

use App\Models\RelayNode;
use App\Models\Setting;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/** Runs after schema migration and identity adoption, and on import of a pre-pool backup. */
class RelayNodeMigration
{
    public function __construct(private RelayPool $pool) {}

    /** Runs in the restore transaction. Presence in the manifest matters even for zero rows. */
    public function restore(bool $hasNodes, int $oldVersion): void
    {
        // Never trust a cache namespace from an archive, even on this same host.
        Setting::put('relay_runtime_epoch', (string) \Illuminate\Support\Str::uuid());
        DB::table('relay_nodes')->update(RelayNode::RESET);
        if (! $hasNodes) {
            Setting::whereIn('key', [RelayPool::VERSION, RelayPool::MANAGED, RelayPool::WEB,
                'relay_migration_review', 'relay_deployment', 'relay_local_bridge'])->delete();
            $this->migrate(restoring: true);
        } elseif (! $this->pool->migrated()) {
            Setting::put(RelayPool::MANAGED, config('idesk.embedded_hbbs') ? '1' : '0');
        }
        // The previous probe cache is keyed by version. The local bootstrap
        // replaces the token, instance and snapshot before starting hbbr.
        $this->pool->bump($oldVersion);
    }

    public function migrate(bool $restoring = false): void
    {
        DB::transaction(function () use ($restoring) {
            $first = ! $this->pool->lock();
            if ($first || ! Setting::get('relay_runtime_epoch')) {
                Setting::put('relay_runtime_epoch', (string) \Illuminate\Support\Str::uuid());
            }
            $embedded = (bool) config('idesk.embedded_hbbr');
            $id = (bool) config('idesk.embedded_hbbs');
            $deployment = implode(':', [(int) $id, (int) $embedded, RelayNodeManager::fingerprint()]);
            $previous = Setting::get('relay_deployment');
            $changed = $previous !== $deployment;
            $newLocal = $embedded && ! RelayNode::where('kind', 'embedded')->exists();
            if ($first) {
                $this->pool->bump();
                $this->import($restoring);
            }
            if ($embedded) {
                $changed = $this->ensureLocal($restoring) || $changed;
            } else {
                $changed = $this->followEnvironment() || $changed;
            }
            if ($first || ($newLocal && ! Setting::get(RelayPool::WEB))) {
                $this->bridge();
            }
            if ($first || ($id && str_starts_with((string) $previous, '0:'))) {
                Setting::put(RelayPool::MANAGED, $id && ! Setting::get('relay_migration_review') ? '1' : '0');
            }
            // The public ID port can also change through the environment.
            $port = RelayNodeValidation::idPort();
            $disabled = RelayNode::where('native_ws_enabled', true)
                ->whereIn('advertise_port', [$port, $port - 1])->update(['native_ws_enabled' => false]);
            $changed = $changed || $disabled > 0;
            // Use publication order, but don't discard any configured routes
            // while every candidate on a domain is still waiting to recover.
            $domains = $duplicates = [];
            $key = RelayNodeManager::fingerprint();
            $nodes = RelayNode::where('native_ws_enabled', true)->orderBy('sort_order')
                ->orderBy('id')->lockForUpdate()->get();
            foreach ($nodes as $node) {
                $domain = RelayNodeValidation::nativeWsDomain($node->advertise_host);
                if ($domain !== null) {
                    $domains[$domain][] = $node;
                }
            }
            foreach ($domains as $routes) {
                if (count($routes) < 2) {
                    continue;
                }
                $winner = collect($routes)->first(fn (RelayNode $node) => $this->pool->isPublishable($node, $key));
                if ($winner === null) {
                    continue;
                }
                foreach ($routes as $route) {
                    if ($route->id !== $winner->id) {
                        $duplicates[] = $route->id;
                    }
                }
            }
            if ($duplicates) {
                RelayNode::whereIntegerInRaw('id', $duplicates)->update(['native_ws_enabled' => false]);
                $changed = true;
            }
            if ($first || $changed) {
                Setting::put('relay_deployment', $deployment);
                $this->pool->bump();
            }
        }, 3);
    }

    private function review(string $reason): void
    {
        Setting::put('relay_migration_review', $reason);
    }

    private function import(bool $restoring): void
    {
        $raw = trim((string) Setting::get('relay_servers'));
        $entries = $raw === '' ? [] : json_decode($raw, true);
        if (! is_array($entries) || ! array_is_list($entries)) {
            $this->review('invalid-list');

            return;
        }
        $source = 'manual';
        if (! $entries) {
            $single = trim((string) Setting::get('relay_server'));
            // Old installations may have only the hbbs .env list. Never
            // import a destination machine's list into a restored archive.
            $dir = (string) config('idesk.server_dir');
            if (! $restoring && config('idesk.embedded_hbbs') && $single === '' && $dir !== ''
                && is_file($dir.'/.env')) {
                foreach (file($dir.'/.env', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
                    if (preg_match('/^\s*relay[-_]servers\s*=\s*(.+)$/iD', $line, $match)) {
                        $list = trim($match[1], " \t'\"");
                        $entries = array_map(fn ($value) => ['address' => trim($value)], explode(',', $list));
                    }
                }
            }
            if (! $entries && $single === '') {
                $source = 'environment';
                $single = trim((string) config('idesk.relay_server'));
            }
            if ($single !== '') {
                $entries[] = ['address' => $single];
            }
        }
        $seen = [];
        foreach ($entries as $order => $entry) {
            try {
                if (! is_string($entry['address'] ?? null) || ! is_string($entry['geo'] ?? '')) {
                    throw new InvalidArgumentException();
                }
                [$host, $port] = $source === 'environment'
                    ? $this->environment()
                    : RelayAddress::parse($entry['address']);
            } catch (InvalidArgumentException) {
                $this->review('invalid-address');

                continue;
            }
            $address = RelayAddress::format($host, $port);
            if (isset($seen[$address])) {
                continue;
            }
            if (count($seen) >= RelayPool::MAX_NODES) {
                throw new RuntimeException('Too many relay nodes to migrate.');
            }
            $seen[$address] = true;
            RelayNode::create([
                'kind' => 'legacy', 'name' => mb_substr($address, 0, 100),
                'region' => mb_substr(trim($entry['geo'] ?? ''), 0, 64) ?: null,
                'advertise_host' => $host, 'advertise_port' => $port,
                'address_source' => $source, 'sort_order' => $order,
            ]);
        }
    }

    private function environment(): array
    {
        $address = trim((string) config('idesk.relay_server'));
        if ($address === '') {
            $host = RelayAddress::host((string) parse_url(config('app.url'), PHP_URL_HOST));
            $address = RelayAddress::format($host, (int) config('idesk.hbbr_port'));
        }

        return RelayAddress::parse($address, (int) config('idesk.hbbr_port', 21117));
    }

    private function followEnvironment(): bool
    {
        $node = RelayNode::where('kind', 'legacy')->where('address_source', 'environment')->first();
        if (! $node || ! config('idesk.relay_server')) {
            return false;
        }
        try {
            [$host, $port] = $this->environment();
        } catch (InvalidArgumentException) {
            $this->review('invalid-environment');

            return false;
        }
        $node->fill(['advertise_host' => $host, 'advertise_port' => $port]);
        if ($port > 65533 && filter_var($host, FILTER_VALIDATE_IP)) {
            $node->native_ws_enabled = false;
        }
        if (! $node->isDirty()) {
            return false;
        }
        $node->config_version++;
        $node->save();

        return true;
    }

    private function ensureLocal(bool $restoring): bool
    {
        [$host, $port] = $this->environment();
        $node = RelayNode::where('kind', 'embedded')->first();
        $listener = (int) config('idesk.hbbr_port');
        if (! $node) {
            $node = RelayNode::where('advertise_host', $host)->where('advertise_port', $port)->first();
            if ($node && $node->kind !== 'legacy') {
                throw new RuntimeException('Local relay conflicts with a managed endpoint.');
            }
            if (! $node) {
                if (RelayNode::count() >= RelayPool::MAX_NODES) {
                    throw new RuntimeException('No space for local relay.');
                }
                $node = new RelayNode([
                    'native_enabled' => ! RelayNode::exists() && ! Setting::get('relay_migration_review'),
                    'advertise_host' => $host, 'advertise_port' => $port, 'address_source' => 'environment',
                ]);
            }
            $node->kind = 'embedded';
            $node->name = 'Local relay';
            $node->limits = $this->localLimits($restoring);
            $node->native_ws_enabled = ! RelayNodeValidation::conflictsWithId($port)
                && (! filter_var($host, FILTER_VALIDATE_IP) || $port <= 65533);
            $node->ws_url = $this->localBridge($node);
            Setting::put('relay_local_bridge', $node->ws_url);
        } elseif ($node->ws_url === Setting::get('relay_local_bridge')) {
            $node->ws_url = $this->localBridge($node);
            Setting::put('relay_local_bridge', $node->ws_url);
            if ($node->ws_url === null && Setting::get(RelayPool::WEB) === $node->node_uid) {
                Setting::put(RelayPool::WEB, null);
            }
        }
        if ($node->address_source === 'environment') {
            $node->advertise_host = $host;
            $node->advertise_port = $port;
        }
        if (RelayNodeValidation::conflictsWithId($node->advertise_port)
            || ($node->advertise_port > 65533 && filter_var($node->advertise_host, FILTER_VALIDATE_IP))) {
            $node->native_ws_enabled = false;
        }
        $node->listen_host = '0.0.0.0';
        $node->listen_port = $listener;
        $node->probe_host = '127.0.0.1';
        $node->probe_port = $listener;
        if (! $node->isDirty()) {
            return false;
        }
        if ($node->exists) {
            $node->config_version++;
        }
        $node->save();

        return true;
    }

    private function localBridge(RelayNode $node): ?string
    {
        $url = parse_url((string) config('app.url'));
        if (strtolower($url['scheme'] ?? '') !== 'https' || empty($url['host'])) {
            return null;
        }
        $port = $url['port'] ?? 443;
        $ws = 'wss://'.$url['host'].($port === 443 ? '' : ':'.$port).'/ws/relay';

        $key = RelayNodeValidation::wssKey($ws);

        return $key !== null && ! RelayNodeValidation::wssTaken($key, $node) ? $ws : null;
    }

    private function bridge(): void
    {
        $tcp = trim((string) config('idesk.web_relay_server'));
        $ws = trim((string) config('idesk.ws_relay_url'));
        $local = RelayNode::where('kind', 'embedded')->first();
        if ($tcp === '' && ($ws === '' || $ws === $local?->ws_url)) {
            Setting::put(RelayPool::WEB, $local?->ws_url ? $local->node_uid : null);

            return;
        }
        try {
            [$host, $port] = RelayAddress::parse($tcp);
            $node = RelayNode::where('advertise_host', $host)->where('advertise_port', $port)->first();
        } catch (InvalidArgumentException) {
            $node = null;
        }
        $key = RelayNodeValidation::wssKey($ws);
        if (! $node || $key === null || RelayNodeValidation::wssTaken($key, $node)) {
            $this->review('check-web-bridge');

            return;
        }
        $node->ws_url = $ws;
        $node->save();
        Setting::put(RelayPool::WEB, $node->node_uid);
    }

    private function localLimits(bool $restoring): array
    {
        $stored = json_decode((string) Setting::get('relay_limits'), true);
        if (is_array($stored)) {
            $values = RelayLimits::normalize($stored);
        } else {
            $values = RelayLimits::DEFAULTS;
            $dir = (string) config('idesk.server_dir');
            $file = $dir.'/.env';
            if (! $restoring && $dir !== '' && is_file($file)) {
                foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
                    if (! preg_match('/^\s*([a-z_-]+)\s*=\s*([0-9]+(?:\.[0-9]+)?)\s*(?:[;#].*)?$/iD', $line, $m)
                        || (float) $m[2] <= 0) {
                        continue;
                    }
                    $value = (float) $m[2];
                    switch (strtoupper(str_replace('-', '_', $m[1]))) {
                        case 'TOTAL_BANDWIDTH': $values['total'] = (int) round($value); break;
                        case 'SINGLE_BANDWIDTH': $values['single'] = (int) round($value); break;
                        case 'LIMIT_SPEED': $values['slowTo'] = (int) round($value); break;
                        case 'DOWNGRADE_THRESHOLD': $values['slowAbove'] = (int) round(100 * $value); break;
                        case 'DOWNGRADE_START_CHECK':
                            $values['slowDown'] = $value < 315360000;
                            if ($values['slowDown']) {
                                $values['slowAfter'] = max(1, (int) round($value / 60));
                            }
                            break;
                    }
                }
            }
        }
        if (validator($values, RelayLimits::RULES)->fails()) {
            throw new RuntimeException('Review existing relay limits before adoption.');
        }

        return $values;
    }
}
