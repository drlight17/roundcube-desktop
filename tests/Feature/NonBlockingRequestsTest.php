<?php

namespace Tests\Feature;

use App\Jobs\ResolveTabSenderJob;
use App\Models\Account;
use App\Models\WindowTab;
use App\Services\Desktop\DesktopActions;
use App\Services\Imap\ImapAccountClient;
use App\Jobs\PollAccountsJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

class NonBlockingRequestsTest extends TestCase
{
    use RefreshDatabase;

    public function test_tray_check_now_is_queued_and_never_runs_imap_inline(): void
    {
        Queue::fake();
        $this->account('Work');

        app(DesktopActions::class)->checkMailNow();

        Queue::assertPushed(PollAccountsJob::class);
    }

    public function test_sender_icon_request_never_calls_imap_inline(): void
    {
        Queue::fake();
        $account = $this->account('Work');

        $tab = WindowTab::query()->create([
            'account_id' => $account->getKey(),
            'key' => 'message:' . $account->getKey() . ':INBOX:7',
            'title' => 'Hello',
            'subtitle' => null,
            'params' => ['uid' => 7, 'mailbox' => 'INBOX'],
            'sort_order' => 1,
        ]);

        // The icon request must not reach IMAP: any call here fails the test.
        $this->mock(ImapAccountClient::class, function ($mock) {
            $mock->shouldNotReceive('fetchMessage');
        });

        $this->get(route('desktop.tab.sender_icon', ['key' => $tab->key]))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');

        Queue::assertPushed(ResolveTabSenderJob::class, fn ($job) => $job->tabId === $tab->getKey() && $job->queue === 'ui');
    }

    public function test_repeated_sender_icon_requests_do_not_enqueue_duplicate_lookups(): void
    {
        Queue::fake();
        $account = $this->account('Work');

        $tab = WindowTab::query()->create([
            'account_id' => $account->getKey(),
            'key' => 'message:' . $account->getKey() . ':INBOX:8',
            'title' => 'Hello',
            'subtitle' => null,
            'params' => ['uid' => 8, 'mailbox' => 'INBOX'],
            'sort_order' => 1,
        ]);

        $this->get(route('desktop.tab.sender_icon', ['key' => $tab->key]))->assertOk();
        $this->get(route('desktop.tab.sender_icon', ['key' => $tab->key]))->assertOk();

        Queue::assertPushedTimes(ResolveTabSenderJob::class, 1);
    }

    public function test_sender_job_stores_the_resolved_email_on_the_tab(): void
    {
        $account = $this->account('Work');

        $tab = WindowTab::query()->create([
            'account_id' => $account->getKey(),
            'key' => 'message:' . $account->getKey() . ':INBOX:9',
            'title' => 'Hello',
            'subtitle' => null,
            'params' => ['uid' => 9, 'mailbox' => 'INBOX'],
            'sort_order' => 1,
        ]);

        $from = (object) ['mail' => 'Sender@Example.com', 'personal' => 'Sender Name'];
        $message = Mockery::mock(\Webklex\PHPIMAP\Message::class);
        $message->shouldReceive('getFrom')->andReturn([$from]);

        $imap = Mockery::mock(ImapAccountClient::class);
        $imap->shouldReceive('fetchMessage')->once()->andReturn($message);

        (new ResolveTabSenderJob($tab->getKey()))->handle($imap);

        $tab->refresh();
        $this->assertSame('sender@example.com', $tab->params['sender_email'] ?? null);
        $this->assertSame('Sender Name', $tab->subtitle);
    }

    protected function account(string $name): Account
    {
        return Account::create([
            'name' => $name, 'email' => strtolower($name) . '@example.com',
            'imap_host' => 'imap.example.com', 'imap_port' => 993, 'imap_encryption' => 'ssl',
            'imap_username' => 'user@example.com', 'imap_password' => 'secret', 'imap_verify_tls' => true,
            'smtp_host' => 'smtp.example.com', 'smtp_port' => 465, 'smtp_encryption' => 'ssl',
            'smtp_username' => 'user@example.com', 'smtp_password' => 'secret', 'smtp_verify_tls' => true,
        ]);
    }
}
