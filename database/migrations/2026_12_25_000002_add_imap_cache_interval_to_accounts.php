<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->unsignedSmallInteger('imap_cache_sync_interval')->default(15)->after('imap_cache_full');
        });

        $globalInterval = DB::table('app_settings')->where('key', 'imap_cache_sync_interval')->value('value');

        if ($globalInterval !== null) {
            $interval = max(1, min(1440, (int) $globalInterval));

            DB::table('accounts')->update(['imap_cache_sync_interval' => $interval]);
            DB::table('app_settings')->where('key', 'imap_cache_sync_interval')->delete();
        }
    }

    public function down(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->dropColumn('imap_cache_sync_interval');
        });
    }
};
