<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('devices', 'credential_rev')) {
            Schema::table('devices', function (Blueprint $table) {
                $table->unsignedInteger('credential_rev')->default(1);
            });
        }

        // A permanently deleted ID can be enrolled again before its last ticket expires.
        if (! Schema::hasTable('device_ticket_revocations')) {
            Schema::create('device_ticket_revocations', function (Blueprint $table) {
                $table->string('rustdesk_id')->primary();
                $table->unsignedInteger('credential_rev');
                $table->timestamp('expires_at')->index();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('device_ticket_revocations');
        Schema::table('devices', function (Blueprint $table) {
            $table->dropColumn('credential_rev');
        });
    }
};
