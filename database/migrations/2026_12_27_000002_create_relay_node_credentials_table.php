<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('relay_node_credentials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('relay_node_id')->unique()->constrained()->cascadeOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->string('token_prefix', 16);
            $table->uuid('instance_uid')->nullable();
            $table->unsignedBigInteger('generation')->default(1);
            $table->timestamp('issued_at')->useCurrent();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('relay_node_credentials');
    }
};
