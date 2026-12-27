<?php

namespace App\Console\Commands;

use App\Services\RelayNodeBootstrap;
use App\Services\RelayPool;
use Illuminate\Console\Command;
use Throwable;

class BootstrapRelayNodes extends Command
{
    protected $signature = 'idesk:bootstrap-relay-nodes {--print-deployment : Print pool mode and optional local node UUID}';

    protected $description = 'Import legacy relay settings and prepare the embedded relay before startup';

    public function handle(RelayNodeBootstrap $bootstrap, RelayPool $pool): int
    {
        try {
            $uid = $bootstrap->bootstrap();
            if ($this->option('print-deployment')) {
                $this->line(($pool->managed() ? 'managed:' : 'legacy:').$uid);
            }
        } catch (Throwable $e) {
            // Query exceptions can contain credential material. Do not print
            // the query, parameters or stack trace to the container log.
            $this->error('Relay bootstrap failed ('.class_basename($e).'). Check the database, node settings and data volume.');

            return self::FAILURE;
        }
        return self::SUCCESS;
    }
}
