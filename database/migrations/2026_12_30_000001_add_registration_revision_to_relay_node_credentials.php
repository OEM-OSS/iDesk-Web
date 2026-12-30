<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('relay_node_credentials', function (Blueprint $table) {
            $table->uuid('registration_revision')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('relay_node_credentials', function (Blueprint $table) {
            $table->dropColumn('registration_revision');
        });
    }
};
