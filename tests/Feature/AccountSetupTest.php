<?php

namespace Tests\Feature;

use App\Jobs\PollAccountsJob;
use App\Models\Account;
use App\Services\Mail\SmtpConnectionTester;
use App\Services\Roundcube\RoundcubeServer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AccountSetupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mock(SmtpConnectionTester::class, function ($mock) {
            $mock->shouldReceive('detectMaxMessageSize')->andReturn(35882577);
        });
    }

    public function test_account_can_be_added_with_encrypted_credentials(): void
    {
        Queue::fake();

        $this->mock(RoundcubeServer::class, function ($mock) {
            $mock->shouldReceive('ensureRunning')->once()->andReturn(12345);
        });

        $response = $this->post(route('desktop.setup.store'), [
            'name' => 'Work',
            'email' => 'work@example.com',
            'imap_host' => 'imap.example.com',
            'imap_port' => 993,
            'imap_encryption' => 'ssl',
            'imap_username' => 'work@example.com',
            'imap_password' => 'imap-secret',
            'imap_verify_tls' => '1',
            'smtp_host' => 'smtp.example.com',
            'smtp_port' => 465,
            'smtp_encryption' => 'ssl',
            'smtp_username' => 'work@example.com',
            'smtp_password' => 'smtp-secret',
            'smtp_verify_tls' => '1',
        ]);

        $account = Account::query()->firstOrFail();

        $response->assertRedirect(route('desktop.account', ['account' => $account]));

        $this->assertSame('imap-secret', $account->imap_password);
        $this->assertSame('smtp-secret', $account->smtp_password);
        $this->assertNotEmpty($account->desktop_token);
        $this->assertSame(35882577, $account->smtp_max_message_size);

        $raw = DB::table('accounts')->where('id', $account->getKey())->first();
        $this->assertNotSame('imap-secret', $raw->imap_password);
        $this->assertNotSame('smtp-secret', $raw->smtp_password);

        Queue::assertPushed(PollAccountsJob::class, fn (PollAccountsJob $job) => $job->accountId === $account->getKey() && $job->silent === true);
    }

    public function test_smtp_password_can_reuse_the_imap_password(): void
    {
        Queue::fake();

        $this->mock(RoundcubeServer::class, function ($mock) {
            $mock->shouldReceive('ensureRunning')->once()->andReturn(12345);
        });

        $this->post(route('desktop.setup.store'), [
            'name' => 'Work',
            'email' => 'work@example.com',
            'imap_host' => 'imap.example.com',
            'imap_port' => 993,
            'imap_encryption' => 'ssl',
            'imap_username' => 'work@example.com',
            'imap_password' => 'same-secret',
            'imap_verify_tls' => '1',
            'smtp_host' => 'smtp.example.com',
            'smtp_port' => 465,
            'smtp_encryption' => 'ssl',
            'smtp_username' => 'ignored@example.com',
            'smtp_verify_tls' => '1',
            'use_imap_credentials' => '1',
        ])->assertRedirect();

        $account = Account::query()->firstOrFail();

        $this->assertSame('work@example.com', $account->smtp_username);
        $this->assertSame('same-secret', $account->smtp_password);
    }

    public function test_hosts_are_normalized_before_saving(): void
    {
        Queue::fake();

        $this->mock(RoundcubeServer::class, function ($mock) {
            $mock->shouldReceive('ensureRunning')->once()->andReturn(12345);
        });

        $this->post(route('desktop.setup.store'), [
            'name' => 'Work',
            'email' => 'work@example.com',
            'imap_host' => 'ssl://imap.example.com:993/',
            'imap_port' => 993,
            'imap_encryption' => 'ssl',
            'imap_username' => 'work@example.com',
            'imap_password' => 'secret',
            'imap_verify_tls' => '1',
            'smtp_host' => 'smtp.example.com',
            'smtp_port' => 465,
            'smtp_encryption' => 'ssl',
            'smtp_username' => 'work@example.com',
            'smtp_password' => 'secret',
            'smtp_verify_tls' => '1',
        ]);

        $this->assertSame('imap.example.com', Account::query()->firstOrFail()->imap_host);
    }

    public function test_account_requires_an_smtp_password_unless_imap_credentials_are_reused(): void
    {
        $this->post(route('desktop.setup.store'), [
            'name' => 'Work',
            'imap_host' => 'imap.example.com',
            'imap_port' => 993,
            'imap_encryption' => 'ssl',
            'imap_username' => 'work@example.com',
            'imap_password' => 'secret',
            'smtp_host' => 'smtp.example.com',
            'smtp_port' => 465,
            'smtp_encryption' => 'ssl',
            'smtp_username' => 'work@example.com',
        ])->assertSessionHasErrors('smtp_password');
    }
}
