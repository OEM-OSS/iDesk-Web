<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('address_book_entries', function (Blueprint $table) {
            $table->foreignId('device_id')->nullable()->constrained()->nullOnDelete();
            $table->index('device_id');
            // NULL after deletion must not mean "awaiting first registration".
            $table->boolean('device_linked')->default(false);
        });
        Schema::table('address_book_rules', function (Blueprint $table) {
            $table->boolean('can_view')->default(true);
            $table->boolean('can_connect')->default(false);
            $table->boolean('can_use_credential')->default(false);
            $table->boolean('can_manage_credential')->default(false);
            $table->boolean('can_delegate')->default(false);
        });

        DB::table('address_book_entries')->select('id', 'rustdesk_id')->chunkById(250, function ($rows) {
            $devices = DB::table('devices')->whereIn('rustdesk_id', $rows->pluck('rustdesk_id'))
                ->pluck('id', 'rustdesk_id');
            foreach ($rows as $row) {
                $device = $devices->get($row->rustdesk_id);
                if ($device !== null) {
                    DB::table('address_book_entries')->where('id', $row->id)
                        ->update(['device_id' => $device, 'device_linked' => true]);
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('address_book_rules', function (Blueprint $table) {
            $table->dropColumn(['can_view', 'can_connect', 'can_use_credential', 'can_manage_credential', 'can_delegate']);
        });
        Schema::table('address_book_entries', function (Blueprint $table) {
            $table->dropForeign(['device_id']);
            $table->dropIndex(['device_id']);
            $table->dropColumn(['device_id', 'device_linked']);
        });
    }
};
