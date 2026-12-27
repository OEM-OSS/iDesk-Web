<?php

namespace App\Console\Commands;

use App\Services\AdvertisedRelays;
use App\Services\RelayPool;
use Illuminate\Console\Command;

/**
 * Legacy console command. After migration only report pool state.
 */
class ApplyRelayServers extends Command
{
    protected $aliases = ['cortendesk:relay-servers'];

    protected $signature = 'idesk:relay-servers';

    protected $description = 'Give the bundled ID server the relay list saved in Settings';

    public function handle(AdvertisedRelays $relays): int
    {
        $pool = app(RelayPool::class);
        if ($pool->migrated()) {
            $summary = $pool->summary();
            $this->line(sprintf('[idesk] relay pool %s (%d/%d reachable)',
                $summary['status'], $summary['active'], $summary['published']));

            return self::SUCCESS;
        }
        if (! AdvertisedRelays::available()) {
            $this->line('The ID server does not run in this container; nothing to do.');

            return self::SUCCESS;
        }

        $relays->apply();
        $saved = $relays->saved();
        $this->line('[idesk] clients are told the relay is at '.(implode(', ', $relays->addresses()) ?: '(none)')
            .($saved === [] ? '' : ' (saved in Settings, Server)'));

        return self::SUCCESS;
    }
}
