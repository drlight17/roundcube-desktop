<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accounts', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->nullable();
            $table->string('imap_host');
            $table->unsignedInteger('imap_port')->default(993);
            $table->string('imap_encryption', 16)->default('ssl');
            $table->string('imap_username');
            $table->text('imap_password');
            $table->boolean('imap_verify_tls')->default(true);
            $table->string('smtp_host');
            $table->unsignedInteger('smtp_port')->default(465);
            $table->string('smtp_encryption', 16)->default('ssl');
            $table->string('smtp_username');
            $table->text('smtp_password');
            $table->boolean('smtp_verify_tls')->default(true);
            $table->string('desktop_token', 64)->unique();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->unsignedInteger('unread_count')->default(0);
            $table->timestamp('last_polled_at')->nullable();
            $table->text('last_poll_error')->nullable();
            $table->timestamps();
        });

        Schema::create('app_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->text('value')->nullable();
            $table->timestamps();
        });

        Schema::create('seen_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->string('mailbox')->default('INBOX');
            $table->unsignedBigInteger('uid');
            $table->timestamp('notified_at')->nullable();
            $table->timestamps();

            $table->unique(['account_id', 'mailbox', 'uid']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seen_messages');
        Schema::dropIfExists('app_settings');
        Schema::dropIfExists('accounts');
    }
};
