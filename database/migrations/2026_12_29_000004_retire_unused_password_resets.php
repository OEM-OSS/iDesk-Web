<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Older versions did not invalidate links issued to a previous mailbox.
        DB::table('password_resets')->whereNull('used_at')->delete();
    }

    public function down(): void
    {
        // Rolling back must never restore a previously valid link.
    }
};
