<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UnreadCounterTest extends TestCase
{
    use RefreshDatabase;

    protected function account(): Account
    {
        return Account::create([
            'name' => 'Work', 'email' => 'work@example.com',
            'imap_host' => 'imap.example.com', 'imap_port' => 993, 'imap_encryption' => 'ssl',
            'imap_username' => 'work@example.com', 'imap_verify_tls' => true,
            'smtp_host' => 'smtp.example.com', 'smtp_port' => 465, 'smtp_encryption' => 'ssl',
            'smtp_username' => 'work@example.com', 'smtp_verify_tls' => true,
            'unread_count' => 5,
        ]);
    }

    public function test_delta_updates_unread_for_counted_folders_only(): void
    {
        $account = $this->account();
        Setting::set('unread_scope', 'all');

        $this->postJson(route('desktop.account.unread', ['account' => $account]), [
            'changes' => [
                ['mailbox' => 'INBOX', 'old' => 5, 'new' => 4],
                ['mailbox' => 'Projects', 'old' => 1, 'new' => 2],
                ['mailbox' => 'Trash', 'old' => 0, 'new' => 3],
            ],
        ])->assertOk()->assertJson(['ok' => true, 'unread' => 5]);

        $this->assertSame(5, (int) $account->fresh()->unread_count);
    }

    public function test_inbox_scope_ignores_other_folders(): void
    {
        $account = $this->account();
        Setting::set('unread_scope', 'inbox');

        $this->postJson(route('desktop.account.unread', ['account' => $account]), [
            'changes' => [
                ['mailbox' => 'INBOX', 'old' => 5, 'new' => 3],
                ['mailbox' => 'Projects', 'old' => 1, 'new' => 2],
            ],
        ])->assertOk()->assertJson(['ok' => true, 'unread' => 3]);

        $this->assertSame(3, (int) $account->fresh()->unread_count);
    }
}
