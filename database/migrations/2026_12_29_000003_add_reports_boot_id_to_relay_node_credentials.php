<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('relay_node_credentials', function (Blueprint $table) {
            // Existing nodes may bind a boot for heartbeats only.
            $table->boolean('reports_boot_id')->default(false);
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('relay_node_credentials', 'reports_boot_id')) {
            Schema::table('relay_node_credentials', function (Blueprint $table) {
                $table->dropColumn('reports_boot_id');
            });
        }
    }
};
