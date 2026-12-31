<?php

use App\Services\ClientTokenUpgrade;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // MySQL commits DDL independently. A restart may find a partial schema.
        if (! Schema::hasColumn('client_tokens', 'token_hash')) {
            Schema::table('client_tokens', function (Blueprint $table) {
                $table->string('token', 64)->nullable()->change();
            });
            Schema::table('client_tokens', function (Blueprint $table) {
                $table->char('token_hash', 64)->nullable();
            });
        }
        if (! Schema::hasIndex('client_tokens', ['token_hash'], 'unique')) {
            Schema::table('client_tokens', function (Blueprint $table) {
                $table->unique('token_hash');
            });
        }

        if (! Schema::hasColumn('oidc_auth_requests', 'client_token_id')) {
            Schema::table('oidc_auth_requests', function (Blueprint $table) {
                $table->text('access_token')->nullable()->change();
            });
            Schema::table('oidc_auth_requests', function (Blueprint $table) {
                $table->foreignId('client_token_id')->nullable();
            });
        }
        if (! collect(Schema::getForeignKeys('oidc_auth_requests'))->contains(
            fn (array $key) => $key['columns'] === ['client_token_id'],
        )) {
            Schema::table('oidc_auth_requests', function (Blueprint $table) {
                $table->foreign('client_token_id')->references('id')->on('client_tokens')->nullOnDelete();
            });
        }

        ClientTokenUpgrade::run();
    }

    public function down(): void
    {
        // Hashes are irreversible. A schema downgrade signs these clients out
        // and cancels outstanding encrypted approvals without exposing secrets.
        DB::table('oidc_auth_requests')->whereNotNull('access_token')->delete();
        Schema::table('oidc_auth_requests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('client_token_id');
        });
        Schema::table('oidc_auth_requests', function (Blueprint $table) {
            $table->string('access_token', 64)->nullable()->change();
        });
        DB::table('client_tokens')->whereNull('token')->delete();
        Schema::table('client_tokens', function (Blueprint $table) {
            $table->dropUnique(['token_hash']);
        });
        Schema::table('client_tokens', function (Blueprint $table) {
            $table->dropColumn('token_hash');
        });
        Schema::table('client_tokens', function (Blueprint $table) {
            $table->string('token', 64)->nullable(false)->change();
        });
    }
};
