<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('relay_nodes', function (Blueprint $table) {
            $table->unsignedInteger('capacity_mbps')->nullable();
            $table->unsignedInteger('capacity_pairs')->nullable();
            $table->unsignedSmallInteger('warn_pct')->default(80);
            $table->unsignedSmallInteger('recover_pct')->default(70);
            $table->boolean('draining')->default(false);
            $table->boolean('wss_probe_enabled')->default(false);
        });
        Schema::table('relay_node_credentials', function (Blueprint $table) {
            $table->uuid('boot_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('relay_node_credentials', fn (Blueprint $table) => $table->dropColumn('boot_id'));
        Schema::table('relay_nodes', fn (Blueprint $table) => $table->dropColumn([
            'capacity_mbps', 'capacity_pairs', 'warn_pct', 'recover_pct', 'draining', 'wss_probe_enabled',
        ]));
    }
};
