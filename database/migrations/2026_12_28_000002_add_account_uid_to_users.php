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
        // The public identity survives renames and restores, unlike a local
        // row number or a login name. Never recycle it for a new account.
        Schema::table('users', function (Blueprint $table) {
            $table->uuid('account_uid')->nullable()->unique();
        });
        DB::table('users')->select('id')->whereNull('account_uid')->chunkById(250, function ($rows) {
            foreach ($rows as $row) {
                DB::table('users')->where('id', $row->id)->whereNull('account_uid')
                    ->update(['account_uid' => (string) Str::uuid()]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['account_uid']);
        });
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('account_uid');
        });
    }
};
