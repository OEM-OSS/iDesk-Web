<?php

use App\Services\RelayNodeManager;
use App\Services\RelayNodeMigration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('keeps credential issuance and snooze expiry fixed when unrelated fields change', function () {
    config([
        'idesk.embedded_hbbs' => true, 'idesk.embedded_hbbr' => false,
        'idesk.server_dir' => '', 'idesk.relay_server' => '', 'idesk.web_relay_server' => '', 'idesk.ws_relay_url' => '',
    ]);
    app(RelayNodeMigration::class)->migrate();
    [$node] = app(RelayNodeManager::class)->create(['name' => 'Edge', 'advertise_host' => 'edge.example']);
    $issued = '2024-02-01 12:00:00';
    $expires = '2029-03-01 12:00:00';
    $credentials = DB::table('relay_node_credentials')->where('relay_node_id', $node->id);
    $credentials->update(['issued_at' => $issued]);
    $credentials->update(['last_used_at' => now()]);
    $snoozes = DB::table('device_presence_snoozes');
    $snoozes->insert(['target_type' => 'device', 'target_id' => 42, 'expires_at' => $expires]);
    $snoozes->where('target_id', 42)->update(['target_id' => 43]);
    expect($credentials->value('issued_at'))->toBe($issued)
        ->and(DB::table('device_presence_snoozes')->where('target_id', 43)->value('expires_at'))->toBe($expires);
});

it('repairs existing implicit timestamp updates without changing rows or indexes', function () {
    // MySQL DDL commits implicitly. Use another connection and private names
    // so the test suite transaction and the real tables remain untouched.
    $original = DB::getDefaultConnection();
    $name = 'relay_timestamp_probe';
    $config = config("database.connections.$original");
    $prefix = 'rt_'.bin2hex(random_bytes(4)).'_';
    $config['prefix'] = $prefix;
    $config['prefix_indexes'] = true;
    config(["database.connections.$name" => $config]);
    DB::setDefaultConnection($name);
    Schema::clearResolvedInstance('db.schema');
    $created = [];

    try {
        $db = DB::connection($name);
        $schema = $db->getSchemaBuilder();
        expect($db->getTablePrefix())->toBe($prefix)
            ->and($db->getPdo())->not->toBe(DB::connection($original)->getPdo());
        $mysql = in_array($db->getDriverName(), ['mysql', 'mariadb'], true);
        $columns = ['relay_node_credentials' => 'issued_at', 'device_presence_snoozes' => 'expires_at'];
        $fixed = '2024-02-01 12:00:00';
        foreach ($columns as $table => $column) {
            $schema->create($table, function (Blueprint $t) use ($column, $mysql) {
                $t->id();
                $t->integer('revision');
                $timestamp = $t->timestamp($column)->useCurrent()->index();
                if ($mysql) {
                    $timestamp->useCurrentOnUpdate();
                }
            });
            $created[] = $table;
            $db->table($table)->insert(['revision' => 1, $column => $fixed]);
        }
        $migration = require database_path('migrations/2026_12_29_000002_fix_implicit_timestamp_updates.php');
        $migration->up();
        $migration->up();
        $migration->down();
        foreach ($columns as $table => $column) {
            expect($db->table($table)->value($column))->toBe($fixed)
                ->and($schema->hasIndex($table, [$column]))->toBeTrue();
            $db->table($table)->update(['revision' => 2]);
            expect($db->table($table)->value($column))->toBe($fixed);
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
