<?php

namespace Tests\Feature;

use App\Exceptions\MissingAccountPasswordException;
use App\Jobs\PollAccountsJob;
use App\Models\Account;
use App\Services\Desktop\TrayManager;
use App\Services\Imap\ImapAccountClient;
use App\Services\Mail\SmtpConnectionTester;
use App\Services\Roundcube\RoundcubeManager;
use App\Services\Roundcube\RoundcubeServer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

class DesktopShellTest extends TestCase
{
    use RefreshDatabase;

    public function test_setup_is_shown_when_no_accounts_exist(): void
    {
        $this->get('/')->assertRedirect(route('desktop.setup'));
        $this->get('/setup')->assertOk()->assertSee('Add your account');
    }

    public function test_shell_embeds_the_roundcube_url_for_the_selected_account(): void
    {
        $account = $this->account('Work');

        $this->mock(RoundcubeManager::class, function ($mock) {
            // Once for the iframe URL, once for the session warm-up request.
            $mock->shouldReceive('url')->once()->andReturn('http://127.0.0.1:1234/?_desktop_token=abc');
        });

        $this->get(route('desktop.account', ['account' => $account]))
            ->assertOk()
            ->assertSee('http://127.0.0.1:1234/?_desktop_token=abc', false)
            ->assertSee('images/app-icon.png', false)
            ->assertSee('☰')
            ->assertSee(route('desktop.settings'))
            ->assertSee(__('app.menu.quit'))
            ->assertSee('Work');
    }

    public function test_missing_account_password_redirects_to_account_edit(): void
    {
        $account = $this->account('Work');

        $this->mock(RoundcubeManager::class, function ($mock) use ($account) {
            $mock->shouldReceive('url')->andThrow(new MissingAccountPasswordException($account));
        });

        $this->get(route('desktop.account', ['account' => $account]))
            ->assertRedirect(route('desktop.accounts.edit', ['account' => $account, 'return' => 'mail', 'reason' => 'password_missing']))
            ->assertSessionHas('roundcube_warning');
    }

    public function test_imap_auth_failure_redirects_to_account_edit(): void
    {
        $account = $this->account('Work');
        $account->forceFill(['last_poll_error' => 'NO [AUTHENTICATIONFAILED] Authentication failed.'])->save();

        $this->get(route('desktop.account', ['account' => $account]))
            ->assertRedirect(route('desktop.accounts.edit', ['account' => $account, 'return' => 'mail', 'reason' => 'imap_auth']))
            ->assertSessionHas('roundcube_warning', __('app.error.imap_auth_failed', ['account' => 'Work']));

        $this->get(route('desktop.accounts.edit', ['account' => $account, 'reason' => 'imap_auth']))
            ->assertOk()
            ->assertSessionHas('roundcube_warning', __('app.error.imap_auth_failed', ['account' => 'Work']));
    }

    public function test_status_reports_imap_auth_failure(): void
    {
        $account = $this->account('Work');
        $account->forceFill(['last_poll_error' => 'LOGIN failed: Invalid credentials'])->save();

        $editUrl = route('desktop.accounts.edit', ['account' => $account, 'return' => 'mail', 'reason' => 'imap_auth']);

        $this->getJson(route('desktop.status'))
            ->assertOk()
            ->assertJsonPath('accounts.0.imap_auth_failed', true)
            ->assertJsonPath('accounts.0.edit_url', $editUrl)
            ->assertJsonPath('accounts.0.auth_redirect_url', $editUrl);
    }

    public function test_back_to_mail_opens_a_healthy_account_when_the_last_account_has_auth_error(): void
    {
        $broken = $this->account('Broken');
        $broken->forceFill(['last_poll_error' => 'NO [AUTHENTICATIONFAILED] Authentication failed.'])->save();
        $healthy = $this->account('Healthy');
        session(['current_account_id' => $broken->getKey()]);

        $this->mock(RoundcubeManager::class, function ($mock) {
            $mock->shouldReceive('url')->once()->andReturnUsing(
                fn ($account) => 'http://127.0.0.1:1234/?account=' . $account->email
            );
        });

        $this->get(route('desktop.home'))
            ->assertOk()
            ->assertSee('http://127.0.0.1:1234/?account=healthy@example.com', false)
            ->assertSessionHas('current_account_id', $healthy->getKey());
    }

    public function test_back_to_mail_shows_the_wizard_only_when_no_healthy_accounts_remain(): void
    {
        $first = $this->account('Broken One');
        $first->forceFill(['last_poll_error' => 'NO [AUTHENTICATIONFAILED] Authentication failed.'])->save();
        $second = $this->account('Broken Two');
        $second->forceFill(['last_poll_error' => 'LOGIN failed: Invalid credentials'])->save();
        session(['current_account_id' => $first->getKey()]);

        $this->mock(RoundcubeManager::class, function ($mock) {
            $mock->shouldNotReceive('url');
        });

        $this->get(route('desktop.home'))
            ->assertRedirect(route('desktop.accounts.edit', ['account' => $first, 'return' => 'mail', 'reason' => 'imap_auth']))
            ->assertSessionHas('roundcube_warning', __('app.error.imap_auth_failed', ['account' => 'Broken One']));
    }

    public function test_clicking_an_unauthenticated_account_opens_the_wizard_even_if_a_healthy_account_exists(): void
    {
        $healthy = $this->account('Healthy');
        $failed = $this->account('Failed');
        $failed->forceFill([
            'is_active' => false,
            'last_poll_error' => 'NO [AUTHENTICATIONFAILED] Authentication failed.',
        ])->save();

        $this->get(route('desktop.account', ['account' => $failed]))
            ->assertRedirect(route('desktop.accounts.edit', ['account' => $failed, 'return' => 'mail', 'reason' => 'imap_auth', 'enable' => 1]))
            ->assertSessionHas('roundcube_warning', __('app.error.imap_auth_failed', ['account' => 'Failed']));

        $this->assertTrue((bool) $healthy->fresh()->is_active);
    }

    public function test_back_to_mail_shows_the_wizard_when_all_accounts_were_auto_disabled(): void
    {
        $failed = $this->account('Failed');
        $failed->forceFill([
            'is_active' => false,
            'last_poll_error' => 'NO [AUTHENTICATIONFAILED] Authentication failed.',
        ])->save();
        session(['current_account_id' => $failed->getKey()]);

        $this->get(route('desktop.home'))
            ->assertRedirect(route('desktop.accounts.edit', ['account' => $failed, 'return' => 'mail', 'reason' => 'imap_auth', 'enable' => 1]))
            ->assertSessionHas('roundcube_warning', __('app.error.imap_auth_failed', ['account' => 'Failed']));
    }

    public function test_enabling_an_unauthenticated_account_opens_the_wizard_and_keeps_it_disabled(): void
    {
        $failed = $this->account('Failed');
        $failed->forceFill([
            'is_active' => false,
            'last_poll_error' => 'NO [AUTHENTICATIONFAILED] Authentication failed.',
        ])->save();

        $this->mock(ImapAccountClient::class, function ($mock) {
            $mock->shouldReceive('test')->once()->andThrow(new \RuntimeException('NO [AUTHENTICATIONFAILED] Authentication failed.'));
        });

        $this->postJson(route('desktop.accounts.toggle_active', ['account' => $failed]), ['is_active' => 1])
            ->assertStatus(422)
            ->assertJsonPath('ok', false)
            ->assertJsonPath('active', false)
            ->assertJsonPath('redirect', route('desktop.accounts.edit', ['account' => $failed, 'return' => 'settings', 'reason' => 'imap_auth', 'enable' => 1]));

        $this->assertFalse((bool) $failed->fresh()->is_active);
    }

    public function test_saving_the_wizard_from_the_enable_flow_reenables_the_account(): void
    {
        Queue::fake();

        $account = $this->account('Failed');
        $account->forceFill([
            'is_active' => false,
            'last_poll_error' => 'NO [AUTHENTICATIONFAILED] Authentication failed.',
        ])->save();

        $this->mock(RoundcubeServer::class, function ($mock) {
            $mock->shouldReceive('stop')->once();
            $mock->shouldReceive('ensureRunning')->once();
        });
        $this->mock(SmtpConnectionTester::class, fn ($mock) => $mock->shouldReceive('detectMaxMessageSize')->once()->andReturn(0));

        $this->put(route('desktop.accounts.update', ['account' => $account]), [
            'name' => 'Failed',
            'email' => 'failed@example.com',
            'imap_host' => 'imap.example.com',
            'imap_port' => 993,
            'imap_encryption' => 'ssl',
            'imap_username' => 'failed@example.com',
            'imap_password' => 'new-secret',
            'imap_verify_tls' => 1,
            'smtp_host' => 'smtp.example.com',
            'smtp_port' => 465,
            'smtp_encryption' => 'ssl',
            'smtp_username' => 'failed@example.com',
            'smtp_verify_tls' => 1,
            'return' => 'settings',
            'enable_after_save' => 1,
        ])->assertRedirect(route('desktop.settings'));

        $fresh = $account->fresh();
        $this->assertTrue((bool) $fresh->is_active);
        $this->assertNull($fresh->last_poll_error);
        Queue::assertPushed(PollAccountsJob::class);
    }

    public function test_enabling_succeeds_when_the_saved_password_works_again(): void
    {
        Queue::fake();

        $failed = $this->account('Failed');
        $failed->forceFill([
            'is_active' => false,
            'last_poll_error' => 'NO [AUTHENTICATIONFAILED] Authentication failed.',
        ])->save();

        $this->mock(ImapAccountClient::class, function ($mock) {
            $mock->shouldReceive('test')->once()->with(Mockery::on(
                fn ($settings) => $settings['password'] === 'secret'
                    && $settings['username'] === 'failed@example.com'
            ))->andReturnNull();
        });
        $this->mock(RoundcubeServer::class, function ($mock) {
            $mock->shouldReceive('ensureRunning')->once();
        });
        $this->mock(TrayManager::class, function ($mock) {
            $mock->shouldReceive('refreshFromAccounts')->once();
        });

        $this->postJson(route('desktop.accounts.toggle_active', ['account' => $failed]), ['is_active' => 1])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('active', true);

        $fresh = $failed->fresh();
        $this->assertTrue((bool) $fresh->is_active);
        $this->assertNull($fresh->last_poll_error);
        Queue::assertPushed(PollAccountsJob::class);
    }

    public function test_status_prefers_a_healthy_account_redirect_when_available(): void
    {
        $broken = $this->account('Broken');
        $broken->forceFill(['last_poll_error' => 'NO [AUTHENTICATIONFAILED] Authentication failed.'])->save();
        $healthy = $this->account('Healthy');

        $this->getJson(route('desktop.status'))
            ->assertOk()
            ->assertJsonPath('accounts.0.imap_auth_failed', true)
            ->assertJsonPath('accounts.0.auth_redirect_url', route('desktop.account', ['account' => $healthy]));
    }

    public function test_non_auth_poll_errors_do_not_trigger_the_password_workflow(): void
    {
        $account = $this->account('Work');
        $account->forceFill(['last_poll_error' => 'Connection refused'])->save();

        $this->assertFalse($account->imapAuthFailed());
        $this->getJson(route('desktop.status'))
            ->assertOk()
            ->assertJsonPath('accounts.0.imap_auth_failed', false);
    }

    public function test_mailbox_state_restores_the_open_message_and_folder(): void
    {
        $account = $this->account('Work');

        $this->mock(RoundcubeManager::class, function ($mock) {
            $mock->shouldReceive('url')->andReturnUsing(
                fn ($account, array $params = []) => 'http://127.0.0.1:1234/?' . http_build_query($params)
            );
        });

        $this->postJson(route('desktop.account.mailbox_state', ['account' => $account]), [
            'mailbox' => 'Sent',
            'action' => 'show',
            'uid' => '42',
        ])->assertNoContent();

        $this->get(route('desktop.account', ['account' => $account]))
            ->assertOk()
            ->assertSee('_mbox=Sent', false)
            ->assertDontSee('_action=show', false)
            ->assertSee('_uid=42', false);
    }

    public function test_mailbox_state_restores_only_the_folder_when_no_message_is_open(): void
    {
        $account = $this->account('Work');

        $this->mock(RoundcubeManager::class, function ($mock) {
            $mock->shouldReceive('url')->andReturnUsing(
                fn ($account, array $params = []) => 'http://127.0.0.1:1234/?' . http_build_query($params)
            );
        });

        $this->postJson(route('desktop.account.mailbox_state', ['account' => $account]), [
            'mailbox' => 'Drafts',
            'action' => 'list',
            'uid' => '',
        ])->assertNoContent();

        $this->get(route('desktop.account', ['account' => $account]))
            ->assertOk()
            ->assertSee('_mbox=Drafts', false)
            ->assertDontSee('_uid=', false);
    }

    public function test_status_endpoint_returns_unread_totals(): void
    {
        $this->account('Work', 3);
        $this->account('Personal', 2);

        $this->getJson(route('desktop.status'))
            ->assertOk()
            ->assertJsonPath('total', 5)
            ->assertJsonCount(2, 'accounts');
    }

    protected function account(string $name, int $unread = 0): Account
    {
        return Account::create([
            'name' => $name,
            'email' => strtolower($name) . '@example.com',
            'imap_host' => 'imap.example.com',
            'imap_port' => 993,
            'imap_encryption' => 'ssl',
            'imap_username' => strtolower($name) . '@example.com',
            'imap_password' => 'secret',
            'imap_verify_tls' => true,
            'smtp_host' => 'smtp.example.com',
            'smtp_port' => 465,
            'smtp_encryption' => 'ssl',
            'smtp_username' => strtolower($name) . '@example.com',
            'smtp_password' => 'secret',
            'smtp_verify_tls' => true,
            'unread_count' => $unread,
        ]);
    }
}
