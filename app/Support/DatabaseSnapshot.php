<?php

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\DB;

/** Consume every cursor and page inside the callback, before the snapshot ends. */
final class DatabaseSnapshot
{
    public static function read(Closure $read): array
    {
        $db = DB::connection();
        $outer = $db->transactionLevel() === 0;
        $driver = $db->getDriverName();
        // MySQL and MariaDB set the isolation of the next transaction.
        // PostgreSQL sets it inside BEGIN. SQLite pins its snapshot on read.
        // A caller with an open transaction already owns its isolation level.
        if ($outer && in_array($driver, ['mysql', 'mariadb'], true)) {
            $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        }

        return $db->transaction(function () use ($db, $driver, $outer, $read) {
            if ($outer && $driver === 'pgsql') {
                $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            }

            return $read($db);
        });
    }
}
