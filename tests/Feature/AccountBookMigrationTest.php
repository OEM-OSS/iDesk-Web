<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

it('round trips account and team migrations with pre-existing rows on the current engine', function () {
    // DDL commits implicitly on MySQL. Keep the suite transaction intact on
    // its original connection and run the real migrations on isolated tables.
    $original = DB::getDefaultConnection();
    $config = config("database.connections.$original");
    $name = 'account_book_probe';
    $prefix = $original === 'sqlite' ? '' : 'ab_'.bin2hex(random_bytes(4)).'_';
    $config['prefix'] = $prefix;
    $config['prefix_indexes'] = true;
    config(["database.connections.$name" => $config]);
    DB::setDefaultConnection($name);
    Schema::clearResolvedInstance('db.schema');
    $created = [];

    try {
        $connection = DB::connection($name);
        $schema = $connection->getSchemaBuilder();
        expect($connection)->not->toBe(DB::connection($original))
            ->and($connection->getTablePrefix())->toBe($prefix)
            ->and($connection->getPdo())->not->toBe(DB::connection($original)->getPdo())
            ->and(DB::connection())->toBe($connection)
            ->and(Schema::hasTable('users'))->toBeFalse();
        $tables = ['users', 'devices', 'address_book_entries', 'address_book_rules'];
        foreach ($tables as $table) {
            $schema->create($table, function (Blueprint $t) use ($table) {
                $t->id();
                if (in_array($table, ['devices', 'address_book_entries'], true)) {
                    $t->string('rustdesk_id');
                } elseif ($table === 'address_book_rules') {
                    $t->unsignedTinyInteger('permission');
                }
            });
            $created[] = $table;
        }
        $connection->table('users')->insert([['id' => 1], ['id' => 2]]);
        $connection->table('devices')->insert(['id' => 41, 'rustdesk_id' => '00123']);
        $connection->table('address_book_entries')->insert([
            ['id' => 1, 'rustdesk_id' => '00123'], ['id' => 2, 'rustdesk_id' => 'unknown'],
        ]);
        $connection->table('address_book_rules')->insert(['id' => 7, 'permission' => 3]);

        $users = require database_path('migrations/2026_12_28_000002_add_account_uid_to_users.php');
        $team = require database_path('migrations/2026_12_28_000003_link_address_books_and_add_capabilities.php');
        $caps = ['can_view', 'can_connect', 'can_use_credential', 'can_manage_credential', 'can_delegate'];
        for ($round = 1; $round <= 2; $round++) {
            $users->up();
            $team->up();
            $uids = $connection->table('users')->pluck('account_uid');
            expect($uids->unique())->toHaveCount(2);
            foreach ($uids as $uid) {
                expect(Str::isUuid($uid))->toBeTrue();
            }
            $rule = $connection->table('address_book_rules')->find(7);
            expect((int) $rule->permission)->toBe(3);
            foreach ($caps as $column) {
                expect((bool) $rule->{$column})->toBe($column === 'can_view');
            }
            $entries = fn () => $connection->table('address_book_entries');
            expect((int) $entries()->find(1)->device_id)->toBe(41)
                ->and((bool) $entries()->find(1)->device_linked)->toBeTrue()
                ->and($entries()->find(2)->device_id)->toBeNull()
                ->and((bool) $entries()->find(2)->device_linked)->toBeFalse();
            if ($round === 2) {
                $connection->table('devices')->where('id', 41)->delete();
                expect($entries()->find(1)->device_id)->toBeNull()
                    ->and((bool) $entries()->find(1)->device_linked)->toBeTrue();
            }
            $team->down();
            $users->down();
            expect($schema->hasColumn('users', 'account_uid'))->toBeFalse()
                ->and($schema->hasColumn('address_book_entries', 'device_id'))->toBeFalse()
                ->and($schema->hasColumn('address_book_entries', 'device_linked'))->toBeFalse()
                ->and($entries()->find(1)->rustdesk_id)->toBe('00123')
                ->and($entries()->count())->toBe(2);
            foreach ($caps as $column) {
                expect($schema->hasColumn('address_book_rules', $column))->toBeFalse();
            }
        }
    } finally {
        DB::setDefaultConnection($original);
        Schema::clearResolvedInstance('db.schema');
        try {
            foreach (array_reverse($created) as $table) {
                $schema->dropIfExists($table);
            }
        } finally {
            DB::purge($name);
        }
    }
});
