<?php

namespace App\Console\Commands;

use App\Models\Setting;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Read the actual Laravel connection before the container generates any keys. */
class InspectConsoleDatabase extends Command
{
    protected $signature = 'idesk:inspect-console-database {--with-target} {--initialize-id}';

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
                $state = $this->schemaState($connection, $tables);
                // Only the explicit post-migration step may issue an ID.
                // A database moved to a new host keeps the same ID.
                if ($this->option('initialize-id')) {
                    if ($state !== 'existing') {
                        return self::FAILURE;
                    }
                    Setting::firstOrCreate(['key' => Setting::INSTALLATION_ID], ['value' => bin2hex(random_bytes(32))]);
                }
                $id = $state === 'existing' ? Setting::get(Setting::INSTALLATION_ID) : null;
                if ($id !== null && ! preg_match('/\A[a-f0-9]{64}\z/', $id)) {
                    return self::FAILURE;
                }
                if ($this->option('initialize-id')) {
                    if ($id === null) {
                        return self::FAILURE;
                    }
                    $this->line($id);

                    return self::SUCCESS;
                }
                if ($this->option('with-target')) {
                    // Bind an interrupted install to Laravel's resolved target.
                    // Never persist DB_URL, credentials or a hash of them.
                    $target = [
                        $connection->getDriverName(), $connection->getDatabaseName(),
                        $connection->getConfig('host'), $connection->getConfig('port'),
                        $connection->getConfig('unix_socket'), $connection->getConfig('search_path'),
                    ];
                    $state .= ':'.hash('sha256', json_encode($target, JSON_THROW_ON_ERROR));
                    if ($id !== null) {
                        $state .= ':'.$id;
                    }
                }
                $this->line($state);
            }
        } catch (Throwable) {
            // Do not print a DSN or mistake an unavailable database for an empty one.
            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /** Distinguish a complete legacy schema from the early steps of a first boot. */
    private function schemaState(Connection $db, array $tables): string
    {
        if ($tables === []) {
            return 'empty';
        }
        if (! in_array('migrations', $tables, true) || ! $db->getSchemaBuilder()->hasColumn('migrations', 'migration')) {
            return 'foreign';
        }
        $ran = $db->table('migrations')->pluck('migration')->all();
        $core = [
            '2026_07_21_000001_create_core_domain_tables',
            '2026_07_21_000002_create_address_book_tables',
            '2026_07_21_000003_create_audit_and_settings_tables',
        ];
        if (! array_diff($core, $ran)) {
            foreach ([
                'users' => ['username', 'is_admin'],
                'devices' => ['rustdesk_id', 'uuid'],
                'address_books' => ['guid', 'owner_user_id'],
                'settings' => ['key', 'value'],
            ] as $table => $columns) {
                if (! in_array($table, $tables, true) || ! $db->getSchemaBuilder()->hasColumns($table, $columns)) {
                    return 'foreign';
                }
            }

            return 'existing';
        }

        // These tables can precede the first complete console schema. Only
        // a matching, unfinished installation may resume this state.
        $early = [
            '0001_01_01_000000_create_users_table',
            '0001_01_01_000001_create_cache_table',
            '0001_01_01_000002_create_jobs_table',
            ...$core,
        ];
        $initialTables = [
            'migrations', 'users', 'password_reset_tokens', 'sessions', 'cache', 'cache_locks',
            'jobs', 'job_batches', 'failed_jobs', 'user_groups', 'device_groups', 'devices',
            'client_tokens', 'address_books', 'address_book_rules', 'address_book_entries',
            'tags', 'audit_connections', 'audit_file_transfers', 'login_logs', 'settings',
        ];

        return array_diff($ran, $early) || array_diff($tables, $initialTables) ? 'foreign' : 'partial';
    }
}
