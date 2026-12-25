<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Read the actual Laravel connection before the container generates any keys. */
class InspectConsoleDatabase extends Command
{
    protected $signature = 'idesk:inspect-console-database {--with-target}';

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
                $state = $tables === [] ? 'empty' : 'existing';
                if ($this->option('with-target')) {
                    // Bind an interrupted install to Laravel's resolved target.
                    // Never persist DB_URL, credentials or a hash of them.
                    $target = [
                        $connection->getDriverName(), $connection->getDatabaseName(),
                        $connection->getConfig('host'), $connection->getConfig('port'),
                        $connection->getConfig('unix_socket'), $connection->getConfig('search_path'),
                    ];
                    $state .= ':'.hash('sha256', json_encode($target, JSON_THROW_ON_ERROR));
                }
                $this->line($state);
            }
        } catch (Throwable) {
            // Do not print a DSN or mistake an unavailable database for an empty one.
            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
