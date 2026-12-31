<?php

namespace App\Console\Commands;

use App\Services\ClientTokenUpgrade;
use Illuminate\Console\Command;

class RehashClientTokens extends Command
{
    protected $signature = 'idesk:rehash-client-tokens';

    protected $description = 'Protect credentials issued during a temporary rollback to an older Web image';

    public function handle(): int
    {
        ClientTokenUpgrade::run();
        $this->info('Client credential upgrade complete.');

        return self::SUCCESS;
    }
}
