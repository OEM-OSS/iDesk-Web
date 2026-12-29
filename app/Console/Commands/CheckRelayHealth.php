<?php

namespace App\Console\Commands;

use App\Models\RelayNode;
use App\Models\RelaySession;
use App\Services\RelayAlerts;
use App\Services\RelayHealth;
use App\Services\RelayPool;
use App\Services\RelayWssProbe;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class CheckRelayHealth extends Command
{
    protected $signature = 'idesk:check-relay-health';

    protected $description = 'Check optional web relay endpoints and report relay health transitions';

    public function handle(RelayPool $pool, RelayWssProbe $wss, RelayAlerts $alerts, RelayHealth $health): int
    {
        if ($pool->pendingRestore()) {
            return self::SUCCESS;
        }
        // Pre-node reports have no credential or heartbeat to consult.
        RelaySession::whereNull('ended_at')->whereNull('relay_node_id')
            ->whereRaw('COALESCE(started_at, created_at) < ?', [now()->subDays(7)])
            ->update(['ended_at' => now()]);
        if (! $pool->managed()) {
            return self::SUCCESS;
        }

        $nodes = RelayNode::query()->with('credential')->where('enabled', true)->orderBy('id')
            ->get()->filter($alerts->eligible(...));
        $wss->sweep($nodes);

        // A restore, revocation or drain may have started during network I/O.
        if (! $pool->managed() || $pool->pendingRestore()) {
            return self::SUCCESS;
        }
        $summary = $pool->summary();
        $this->closeOrphans($pool, $health, $summary);
        $joint = $alerts->observePool($summary);
        foreach (RelayNode::with('credential')->whereKey($nodes->modelKeys())->get() as $node) {
            if ($alerts->eligible($node)) {
                $alerts->observe($node, $summary, $health->status($node, $summary), $joint);
            }
        }

        return self::SUCCESS;
    }

    private function closeOrphans(RelayPool $pool, RelayHealth $health, array $summary): void
    {
        $open = RelaySession::whereNull('ended_at')->whereNotNull('relay_node_id')->select('relay_node_id');
        $nodes = RelayNode::withTrashed()->with('credential')->whereIn('id', $open)->get();
        foreach ($nodes as $node) {
            if (! $this->bootless($node) && ! $this->orphaned($node, $health, $summary)) {
                continue;
            }
            // Only lock candidates. Recheck in the same order as node registration and reports.
            DB::transaction(function () use ($node, $pool, $health, $summary) {
                if ($pool->lock() !== $summary['version'] || $pool->pendingRestore()) {
                    return;
                }
                $current = RelayNode::withTrashed()->lockForUpdate()->find($node->id);
                if (! $current) {
                    return;
                }
                $current->setRelation('credential', $current->credential()->lockForUpdate()->first());
                $open = RelaySession::where('relay_node_id', $current->id)->whereNull('ended_at');
                if ($this->orphaned($current, $health, $summary)) {
                    $open->update(['ended_at' => now()]);
                } elseif ($this->bootless($current)) {
                    // Older managed relays cannot signal a restart. Age each
                    // session separately, even while fresh reports arrive.
                    $open->whereRaw('COALESCE(started_at, created_at) < ?', [now()->subDays(7)])
                        ->update(['ended_at' => now()]);
                }
            }, 3);
        }
    }

    private function bootless(RelayNode $node): bool
    {
        return ! $node->draining && $node->kind !== 'legacy'
            && $node->credential && $node->credential->boot_id === null;
    }

    private function orphaned(RelayNode $node, RelayHealth $health, array $summary): bool
    {
        if ($node->trashed()) {
            return true;
        }
        // Legacy endpoints never had a node credential. A live drain has no deadline.
        if ($node->draining || $node->kind === 'legacy') {
            return false;
        }
        if (! $node->credential || $node->credential->revoked_at) {
            return true;
        }
        $cutoff = now()->subDay();
        $lastSync = $node->last_sync_at ?? $node->registered_at ?? $node->created_at;
        if (! $lastSync?->lt($cutoff) || $node->credential->last_used_at?->gte($cutoff)) {
            return false;
        }

        // Heartbeat samples expire after a day. A cache miss alone never proves an outage.
        $state = $health->status($node, $summary);

        return ($state['received_at'] ?? 0) < $cutoff->timestamp
            && (! $node->enabled || ($state['tcp'] === '0' && ! $summary['probe_degraded']));
    }
}
