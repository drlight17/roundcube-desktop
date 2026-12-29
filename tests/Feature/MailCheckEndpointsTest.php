<?php

namespace Tests\Feature;

use App\Jobs\PollAccountsJob;
use App\Models\Account;
use App\Models\Setting;
use App\Services\Desktop\TrayManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class MailCheckEndpointsTest extends TestCase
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
        ]);
    }

    public function test_check_account_endpoint_dispatches_poll_job(): void
    {
        Queue::fake();
        $account = $this->account();

        $this->postJson(route('desktop.account.check', ['account' => $account]))
            ->assertOk()
            ->assertJson(['ok' => true]);

        Queue::assertPushed(PollAccountsJob::class, fn (PollAccountsJob $job) => $job->accountId === $account->getKey());
    }

    public function test_check_all_endpoint_dispatches_poll_job_for_all_accounts(): void
    {
        Queue::fake();
        $this->account();

        $this->postJson(route('desktop.check_all'))
            ->assertOk()
            ->assertJson(['ok' => true]);

        Queue::assertPushed(PollAccountsJob::class, fn (PollAccountsJob $job) => $job->accountId === null);
    }

    public function test_test_notification_uses_the_payload_account_without_a_session_account(): void
    {
        Http::fake();
        Setting::set('tab_sender_icons', '0');

        $this->mock(TrayManager::class, function ($mock) {
            $mock->shouldReceive('refreshFromAccounts')->once();
        });

        $account = $this->account();

        $this->postJson(route('desktop.test_notification'), [
            'uid' => 42,
            'account_id' => $account->getKey(),
            'mailbox' => 'INBOX',
            'subject' => 'Hello',
            'sender' => 'Sender',
            'sender_email' => '',
        ])->assertNoContent();

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/notification'));
        $this->assertNotNull(Setting::get('notification.latest.' . $account->getKey()));
    }
}
