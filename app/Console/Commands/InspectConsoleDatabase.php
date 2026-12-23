<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Read the actual Laravel connection before the container generates any keys. */
class InspectConsoleDatabase extends Command
{
    protected $signature = 'idesk:inspect-console-database';

    protected $description = 'Check for an existing console before initializing external storage';

    protected $hidden = true;

    public function handle(): int
    {
        try {
            $connection = DB::connection();
            if ($connection->getDriverName() === 'sqlite') {
                $this->line('sqlite');
            } else {
                // A shared SQL account may see tables in other applications' databases.
                $schema = in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)
                    ? $connection->getDatabaseName()
                    : null;
                if ($schema === '') {
                    return self::FAILURE;
                }
                $tables = $connection->getSchemaBuilder()->getTableListing(schema: $schema, schemaQualified: false);
                $this->line($tables === [] ? 'empty' : 'existing');
            }
        } catch (Throwable) {
            // Do not print a DSN or mistake an unavailable database for an empty one.
            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
