<?php

namespace App\Console\Commands;

use App\Services\Backups\ServerRestore;
use App\Services\ServerLink;
use Illuminate\Console\Command;

class ApplyServerRestore extends Command
{
    protected $signature = 'idesk:apply-server-restore {--print-policy-mode}';

    protected $description = 'Apply a committed restore before starting the stopped ID and relay servers';

    protected $hidden = true;

    public function handle(): int
    {
        if (config('idesk.embedded_server') && getenv('IDESK_RESTORE_AT_BOOT') !== '1') {
            $this->error('Restart the container to apply the restore before the embedded server starts.');

            return self::FAILURE;
        }

        ServerRestore::adopt();
        if ($this->option('print-policy-mode')) {
            $this->line(ServerLink::mode());
        }

        return self::SUCCESS;
    }
}
