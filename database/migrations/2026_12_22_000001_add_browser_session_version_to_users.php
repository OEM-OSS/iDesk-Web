<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->char('browser_session_version', 32)->nullable();
        });

        // Existing browsers must authenticate once. Their sessions predate
        // revocation tracking, including on installations using file sessions.
        DB::table('users')->update([
            'browser_session_version' => Str::random(32),
            'remember_token' => null,
        ]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('browser_session_version');
        });
    }
};
