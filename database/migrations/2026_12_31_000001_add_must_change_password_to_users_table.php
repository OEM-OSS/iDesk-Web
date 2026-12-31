<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // MySQL may already have committed the DDL if an upgrade was interrupted.
        if (! Schema::hasColumn('users', 'must_change_password')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('must_change_password')->default(false);
            });
        }

        // Cover existing administrator sessions now. Other accounts are checked at sign-in.
        $admins = DB::table('users')->where('is_admin', true)->where('must_change_password', false)
            ->select('id', 'password')->lazyById();
        foreach ($admins as $admin) {
            if (password_verify(User::DEFAULT_PASSWORD, (string) $admin->password)) {
                DB::table('users')->where('id', $admin->id)->where('password', $admin->password)
                    ->update(['must_change_password' => true]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('must_change_password');
        });
    }
};
