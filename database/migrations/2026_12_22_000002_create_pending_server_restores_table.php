<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pending_server_restores', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->char('batch', 32);
            $table->text('hashes');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pending_server_restores');
    }
};
