<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('relay_nodes', function (Blueprint $table) {
            $table->id();
            $table->uuid('node_uid')->unique();
            $table->string('name', 100);
            $table->string('kind', 20);
            // Nullable slots are released on retirement, keeping historical sessions intact.
            $table->unsignedTinyInteger('embedded_slot')->nullable()->unique();
            $table->char('address_key', 64)->nullable()->unique();
            $table->string('relay_group', 64)->default('default');
            $table->string('region', 64)->nullable();
            $table->boolean('enabled')->default(true);
            $table->boolean('native_enabled')->default(true);
            $table->boolean('native_ws_enabled')->default(false);
            $table->integer('sort_order')->default(0);
            $table->text('note')->nullable();
            $table->string('advertise_host');
            $table->unsignedInteger('advertise_port')->default(21117);
            $table->string('listen_host')->nullable();
            $table->unsignedInteger('listen_port')->default(21117);
            $table->string('ws_url', 2048)->nullable();
            $table->string('probe_host')->nullable();
            $table->unsignedInteger('probe_port')->nullable();
            $table->string('address_source', 20)->default('manual');
            $table->json('limits')->nullable();
            $table->unsignedBigInteger('config_version')->default(1);
            $table->unsignedBigInteger('offered_version')->nullable();
            $table->unsignedBigInteger('applied_version')->nullable();
            $table->timestamp('registered_at')->nullable();
            $table->timestamp('last_sync_at')->nullable();
            $table->string('server_version', 64)->nullable();
            $table->char('key_fingerprint', 64)->nullable();
            $table->string('last_error')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['enabled', 'sort_order', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('relay_nodes');
    }
};
