<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $db = DB::connection();
        if (! in_array($db->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        foreach (['relay_node_credentials' => 'issued_at', 'device_presence_snoozes' => 'expires_at'] as $table => $column) {
            // MariaDB with explicit_defaults_for_timestamp off may have
            // silently attached ON UPDATE to the first required TIMESTAMP.
            $extra = $db->scalar(
                'SELECT EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
                [$db->getTablePrefix().$table, $column]
            );
            if (str_contains(strtolower((string) $extra), 'on update current_timestamp')) {
                Schema::table($table, function (Blueprint $table) use ($column) {
                    $table->timestamp($column)->useCurrent()->change();
                });
            }
        }
    }

    public function down(): void
    {
        // Never reintroduce an engine-dependent automatic timestamp update.
    }
};
