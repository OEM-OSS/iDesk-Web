<?php

namespace App\Console\Commands;

use App\Models\RelayNode;
use App\Services\RelayAlerts;
use App\Services\RelayHealth;
use App\Services\RelayPool;
use App\Services\RelayWssProbe;
use Illuminate\Console\Command;

class CheckRelayHealth extends Command
{
    protected $signature = 'idesk:check-relay-health';

    protected $description = 'Check optional web relay endpoints and report relay health transitions';

    public function handle(RelayPool $pool, RelayWssProbe $wss, RelayAlerts $alerts, RelayHealth $health): int
    {
        if (! $pool->managed() || $pool->pendingRestore()) {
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
        $joint = $alerts->observePool($summary);
        foreach (RelayNode::with('credential')->whereKey($nodes->modelKeys())->get() as $node) {
            if ($alerts->eligible($node)) {
                $alerts->observe($node, $summary, $health->status($node, $summary), $joint);
            }
        }

        return self::SUCCESS;
    }
}
