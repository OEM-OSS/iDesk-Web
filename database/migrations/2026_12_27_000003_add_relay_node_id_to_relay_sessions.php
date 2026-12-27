<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('relay_sessions', function (Blueprint $table) {
            $table->foreignId('relay_node_id')->nullable()->constrained()->nullOnDelete();
            $table->string('relay_node_name', 100)->nullable();
            $table->index(['relay_node_id', 'started_at']);
        });
    }

    public function down(): void
    {
        Schema::table('relay_sessions', function (Blueprint $table) {
            $table->dropForeign(['relay_node_id']);
            $table->dropIndex(['relay_node_id', 'started_at']);
            $table->dropColumn(['relay_node_id', 'relay_node_name']);
        });
    }
};
