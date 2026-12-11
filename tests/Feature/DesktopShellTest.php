<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Services\Roundcube\RoundcubeManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
