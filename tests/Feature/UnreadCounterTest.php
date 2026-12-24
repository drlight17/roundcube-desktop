<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Setting;
use App\Services\Imap\ImapAccountClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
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

    public function test_recounts_unread_from_imap_for_all_folders_scope(): void
    {
        $account = $this->account();
        Setting::set('unread_scope', 'all');

        $imap = Mockery::mock(ImapAccountClient::class);
        $imap->shouldReceive('countUnreadNow')->once()
            ->with(Mockery::on(fn ($a) => $a->getKey() === $account->getKey()), true)
            ->andReturn(2);
        $this->app->instance(ImapAccountClient::class, $imap);

        $this->postJson(route('desktop.account.unread', ['account' => $account]), [
            'changes' => [
                ['mailbox' => 'INBOX', 'old' => 5, 'new' => 4],
            ],
        ])->assertOk()->assertJson(['ok' => true, 'unread' => 2]);

        $this->assertSame(2, (int) $account->fresh()->unread_count);
    }

    public function test_recounts_unread_from_imap_for_inbox_scope(): void
    {
        $account = $this->account();
        Setting::set('unread_scope', 'inbox');

        $imap = Mockery::mock(ImapAccountClient::class);
        $imap->shouldReceive('countUnreadNow')->once()
            ->with(Mockery::on(fn ($a) => $a->getKey() === $account->getKey()), false)
            ->andReturn(1);
        $this->app->instance(ImapAccountClient::class, $imap);

        $this->postJson(route('desktop.account.unread', ['account' => $account]), [
            'recount' => true,
        ])->assertOk()->assertJson(['ok' => true, 'unread' => 1]);

        $this->assertSame(1, (int) $account->fresh()->unread_count);
    }
}
