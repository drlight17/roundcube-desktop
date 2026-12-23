<?php

namespace Tests\Feature;

use App\Events\Desktop\PollNow;
use App\Jobs\PollAccountsJob;
use App\Models\Account;
use App\Services\Mail\MailPollRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

class ManualMailCheckTest extends TestCase
{
    use RefreshDatabase;

    public function test_settings_poll_returns_immediately_and_queues_check(): void
    {
        Queue::fake();
        $this->account();

        $this->post(route('desktop.settings.poll'))->assertRedirect();
        Queue::assertPushed(PollAccountsJob::class);
    }

    public function test_tray_event_polls_now(): void
    {
        $account = $this->account();

        $runner = Mockery::mock(MailPollRunner::class);
        $runner->shouldReceive('pollAccount')->once()->with(Mockery::on(fn ($a) => $a->getKey() === $account->getKey()), false, 75)
            ->andReturn(['account' => $account->getKey(), 'exit' => 0, 'timeout' => false, 'output' => '', 'error' => null]);
        $this->app->instance(MailPollRunner::class, $runner);

        Event::dispatch(new PollNow(['id' => 'poll-now']));
    }

    protected function account(): Account
    {
        return Account::create([
            'name' => 'Work', 'email' => 'work@example.com',
            'imap_host' => 'imap.example.com', 'imap_port' => 993, 'imap_encryption' => 'ssl',
            'imap_username' => 'work@example.com', 'imap_password' => 'secret', 'imap_verify_tls' => true,
            'smtp_host' => 'smtp.example.com', 'smtp_port' => 465, 'smtp_encryption' => 'ssl',
            'smtp_username' => 'work@example.com', 'smtp_password' => 'secret', 'smtp_verify_tls' => true,
        ]);
    }
}
