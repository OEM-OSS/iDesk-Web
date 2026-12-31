<?php

namespace App\Console\Commands;

use App\Services\Backups\ServerRestore;
use App\Services\ServerLink;
use Illuminate\Console\Command;

class ApplyServerRestore extends Command
{
    protected $signature = 'idesk:apply-server-restore {--print-policy-mode} {--print-startup-modes} {--check-peer-restore}';

    protected $description = 'Apply a committed restore before starting the stopped ID and relay servers';

    protected $hidden = true;

    public function handle(): int
    {
        if ($this->option('check-peer-restore')) {
            return ServerRestore::hasStagedPeers() ? self::SUCCESS : self::FAILURE;
        }

        if (config('idesk.embedded_server') && getenv('IDESK_RESTORE_AT_BOOT') !== '1') {
            $this->error('Restart the container to apply the restore before the embedded server starts.');

            return self::FAILURE;
        }

        ServerRestore::adopt();
        if ($this->option('print-startup-modes')) {
            $this->line(ServerLink::mode().':'.ServerLink::registerAuthMode());
        } elseif ($this->option('print-policy-mode')) {
            $this->line(ServerLink::mode());
        }

        return self::SUCCESS;
    }
}
