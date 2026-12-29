<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')->select('id')->whereNull('browser_session_version')
            ->chunkById(500, function ($users) {
                foreach ($users as $user) {
                    // A password change may already have supplied a fresh version.
                    DB::table('users')->where('id', $user->id)->whereNull('browser_session_version')->update([
                        'browser_session_version' => Str::random(32),
                        'remember_token' => null,
                    ]);
                }
            });
    }

    public function down(): void
    {
        // Keep valid session versions and never revive a previous login.
    }
};
