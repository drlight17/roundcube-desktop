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
            $table->unsignedSmallInteger('imap_cache_message_limit')->default(15)->after('exclude_from_unread');
            $table->boolean('imap_cache_full')->default(false)->after('imap_cache_message_limit');
        });

        $globalLimit = DB::table('app_settings')->where('key', 'imap_cache_message_limit')->value('value');

        if ($globalLimit !== null) {
            $limit = max(1, min(100, (int) $globalLimit));

            DB::table('accounts')->update(['imap_cache_message_limit' => $limit]);
            DB::table('app_settings')->where('key', 'imap_cache_message_limit')->delete();
        }
    }

    public function down(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->dropColumn(['imap_cache_message_limit', 'imap_cache_full']);
        });
    }
};
