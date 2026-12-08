<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->text('imap_password')->nullable()->change();
            $table->text('smtp_password')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Reverting could fail if keytar-only accounts have no local password.
    }
};
