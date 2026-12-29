<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\WindowTab;
use App\Services\Desktop\TabManager;
use App\Services\Roundcube\RoundcubeManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WindowTabsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_shell_opens_the_mailbox_without_a_tab(): void
    {
        $this->account('Work');

        $this->mock(RoundcubeManager::class, function ($mock) {
            // Once for the iframe URL, once for the session warm-up request.
            $mock->shouldReceive('url')->once()->andReturn('http://127.0.0.1:1234/?_mail=1');
        });

        $this->get(route('desktop.home'))
            ->assertOk()
            ->assertSee('id="tabbar"', false)
            ->assertSee('data-active=""', false);

        $this->assertSame(0, WindowTab::query()->count());
    }

    public function test_opening_a_message_returns_the_standalone_message_view(): void
    {
        $account = $this->account('Work');

        $this->mock(RoundcubeManager::class, function ($mock) {
            $mock->shouldReceive('messageUrl')
                ->withArgs(fn ($account, $uid, $mailbox) => $uid === 42 && $mailbox === 'INBOX')
                ->once()
                ->andReturn('http://127.0.0.1:1234/?_action=show&_uid=42&_extwin=1');
        });

        $response = $this->postJson(route('desktop.tabs.store', ['account' => $account]), [
            'uid' => 42,
            'mailbox' => 'INBOX',
            'subject' => 'Hello',
        ])->assertCreated();

        $this->assertSame('message:1:INBOX:42', $response->json('tab.key'));
        $this->assertStringContainsString('_extwin=1', $response->json('iframe_url'));
        $this->assertDatabaseHas('window_tabs', ['key' => 'message:1:INBOX:42', 'account_id' => $account->getKey()]);
    }

    public function test_a_message_can_be_opened_in_a_window_without_a_tab(): void
    {
        $account = $this->account('Work');

        $this->mock(RoundcubeManager::class, function ($mock) {
            $mock->shouldReceive('messageUrl')
                ->withArgs(fn ($account, $uid, $mailbox) => $uid === 42 && $mailbox === 'Sent')
                ->once()
                ->andReturn('http://127.0.0.1:1234/?_action=show&_uid=42&_extwin=1');
        });

        $response = $this->postJson(route('desktop.account.message_window', ['account' => $account]), [
            'uid' => 42,
            'mailbox' => 'Sent',
        ])->assertOk();

        $this->assertStringContainsString('_extwin=1', $response->json('url'));
        $this->assertStringContainsString('_uid=42', $response->json('url'));
        $this->assertSame(0, WindowTab::query()->count());
    }

    public function test_dragging_several_messages_opens_a_tab_for_each_of_them(): void
    {
        $account = $this->account('Work');

        $this->mock(RoundcubeManager::class, function ($mock) {
            $mock->shouldReceive('messageUrl')->andReturn('http://127.0.0.1:1234/?_action=show&_extwin=1');
        });

        $response = $this->postJson(route('desktop.tabs.store-batch', ['account' => $account]), [
            'mailbox' => 'INBOX',
            'messages' => [
                ['uid' => 1, 'subject' => 'One', 'sender' => 'A', 'sender_email' => 'a@example.com'],
                ['uid' => 2, 'subject' => 'Two', 'sender' => 'B', 'sender_email' => 'b@example.com'],
            ],
        ])->assertCreated();

        $this->assertSame(2, WindowTab::query()->count());
        $this->assertSame(0, $response->json('skipped'));
        $this->assertCount(2, $response->json('tabs'));
        $this->assertSame('message:' . $account->getKey() . ':INBOX:2', $response->json('tab.key'));
        $this->assertDatabaseHas('window_tabs', ['key' => 'message:' . $account->getKey() . ':INBOX:1']);
        $this->assertDatabaseHas('window_tabs', ['key' => 'message:' . $account->getKey() . ':INBOX:2']);
    }

    public function test_opening_a_tab_at_the_limit_requires_confirmation_and_closes_the_first_unpinned_tab(): void
    {
        $account = $this->account('Work');
        $tabs = app(TabManager::class);
        $pinned = $tabs->openMessage($account, 1000, 'INBOX', 'Pinned');
        $tabs->setPinned($pinned, true);
        $firstUnpinned = null;

        for ($uid = 1; $uid <= 19; $uid++) {
            $tab = $tabs->openMessage($account, $uid, 'INBOX', 'Message ' . $uid);

            if ($firstUnpinned === null) {
                $firstUnpinned = $tab;
            }
        }

        $this->assertSame(TabManager::MAX_TABS, WindowTab::query()->count());

        $this->mock(RoundcubeManager::class, function ($mock) {
            $mock->shouldReceive('messageUrl')->once()->andReturn('http://127.0.0.1:1234/?_action=show&_extwin=1');
        });

        $this->postJson(route('desktop.tabs.store', ['account' => $account]), [
            'uid' => 99,
            'mailbox' => 'INBOX',
            'subject' => 'New',
        ])->assertStatus(422);

        $response = $this->postJson(route('desktop.tabs.store', ['account' => $account]), [
            'uid' => 99,
            'mailbox' => 'INBOX',
            'subject' => 'New',
            'auto_close' => 1,
        ])->assertCreated();

        $this->assertSame([$firstUnpinned->key], $response->json('closed_keys'));
        $this->assertDatabaseMissing('window_tabs', ['key' => $firstUnpinned->key]);
        $this->assertDatabaseHas('window_tabs', ['key' => $pinned->key]);
        $this->assertDatabaseHas('window_tabs', ['key' => 'message:' . $account->getKey() . ':INBOX:99']);
        $this->assertSame(TabManager::MAX_TABS, WindowTab::query()->count());
    }

    public function test_batch_open_closes_enough_first_unpinned_tabs_and_keeps_pinned(): void
    {
        $account = $this->account('Work');
        $tabs = app(TabManager::class);
        $pinned = $tabs->openMessage($account, 1000, 'INBOX', 'Pinned');
        $tabs->setPinned($pinned, true);

        for ($uid = 1; $uid <= 19; $uid++) {
            $tabs->openMessage($account, $uid, 'INBOX', 'Message ' . $uid);
        }

        $this->mock(RoundcubeManager::class, function ($mock) {
            $mock->shouldReceive('messageUrl')->andReturn('http://127.0.0.1:1234/?_action=show&_extwin=1');
        });

        $response = $this->postJson(route('desktop.tabs.store-batch', ['account' => $account]), [
            'mailbox' => 'INBOX',
            'auto_close' => 1,
            'messages' => [
                ['uid' => 90, 'subject' => 'Ninety'],
                ['uid' => 91, 'subject' => 'Ninety One'],
            ],
        ])->assertCreated();

        $this->assertSame([
            'message:' . $account->getKey() . ':INBOX:1',
            'message:' . $account->getKey() . ':INBOX:2',
        ], $response->json('closed_keys'));
        $this->assertSame(0, $response->json('skipped'));
        $this->assertDatabaseHas('window_tabs', ['key' => $pinned->key]);
        $this->assertDatabaseMissing('window_tabs', ['key' => 'message:' . $account->getKey() . ':INBOX:1']);
        $this->assertDatabaseMissing('window_tabs', ['key' => 'message:' . $account->getKey() . ':INBOX:2']);
        $this->assertDatabaseHas('window_tabs', ['key' => 'message:' . $account->getKey() . ':INBOX:90']);
        $this->assertDatabaseHas('window_tabs', ['key' => 'message:' . $account->getKey() . ':INBOX:91']);
        $this->assertSame(TabManager::MAX_TABS, WindowTab::query()->count());
    }

    public function test_all_pinned_tabs_refuse_auto_close(): void
    {
        $account = $this->account('Work');
        $tabs = app(TabManager::class);

        for ($uid = 1; $uid <= TabManager::MAX_TABS; $uid++) {
            $tab = $tabs->openMessage($account, $uid, 'INBOX', 'Message ' . $uid);
            $tabs->setPinned($tab, true);
        }

        $this->postJson(route('desktop.tabs.store', ['account' => $account]), [
            'uid' => 99,
            'mailbox' => 'INBOX',
            'subject' => 'New',
            'auto_close' => 1,
        ])->assertStatus(422)->assertJsonPath('error', __('app.tabs.all_pinned'));

        $this->assertSame(TabManager::MAX_TABS, WindowTab::query()->count());
    }

    public function test_updating_the_same_message_records_a_late_sender_email(): void
    {
        $account = $this->account('Work');
        $tab = app(TabManager::class)->openMessage($account, 5, 'INBOX', 'Hello');

        $this->postJson(route('desktop.tabs.update', ['key' => $tab->key]), [
            'uid' => 5,
            'mailbox' => 'INBOX',
            'sender' => 'Sender',
            'sender_email' => 'Sender@Example.com',
            'subject' => 'Hello',
        ])->assertOk();

        $tab->refresh();

        $this->assertSame('sender@example.com', $tab->params['sender_email'] ?? null);
    }

    public function test_tabs_are_per_account_and_can_be_closed_reordered_and_restored(): void
    {
        $work = $this->account('Work');
        $home = $this->account('Home');
        $tabs = app(TabManager::class);

        $first = $tabs->openMessage($work, 7, 'INBOX', 'Work message');
        $second = $tabs->openMessage($home, 8, 'INBOX', 'Home message');

        $this->assertSame($work->getKey(), $first->account_id);
        $this->assertSame($home->getKey(), $second->account_id);

        $this->postJson(route('desktop.tabs.reorder'), ['keys' => [$second->key, $first->key]])->assertOk();
        $this->assertSame([$second->key, $first->key], WindowTab::query()->orderBy('sort_order')->pluck('key')->all());

        $this->mock(RoundcubeManager::class, function ($mock) {
            $mock->shouldReceive('messageUrl')->andReturn('http://127.0.0.1:1234/?_extwin=1');
        });

        $this->postJson(route('desktop.tabs.window', ['key' => $first->key]))->assertOk()->assertJsonStructure(['url']);

        $this->deleteJson(route('desktop.tabs.close', ['key' => $first->key]))
            ->assertOk()
            ->assertJsonCount(1, 'tabs')
            ->assertJsonPath('closed.0.key', $first->key)
            ->assertJsonPath('account_id', $work->getKey());

        $this->postJson(route('desktop.tabs.restore', ['key' => $first->key]))
            ->assertOk()
            ->assertJsonPath('tab.key', $first->key)
            ->assertJsonPath('tab.account_id', $work->getKey());
    }

    public function test_closing_other_tabs_keeps_only_the_selected_tab(): void
    {
        $account = $this->account('Work');
        $tabs = app(TabManager::class);

        $tabs->openMessage($account, 1, 'INBOX', 'One');
        $keep = $tabs->openMessage($account, 2, 'INBOX', 'Two');
        $tabs->openMessage($account, 3, 'INBOX', 'Three');

        $this->postJson(route('desktop.tabs.close-others', ['key' => $keep->key]))
            ->assertOk()
            ->assertJsonCount(1, 'tabs')
            ->assertJsonCount(2, 'closed');

        $this->assertSame([$keep->key], WindowTab::query()->pluck('key')->all());
    }

    public function test_opening_a_tab_for_another_account_loads_that_accounts_message(): void
    {
        $work = $this->account('Work');
        $home = $this->account('Home');
        session(['current_account_id' => $work->getKey()]);

        $tab = app(TabManager::class)->openMessage($home, 9, 'INBOX', 'Other account');

        $this->mock(RoundcubeManager::class, function ($mock) use ($home) {
            $mock->shouldReceive('messageUrl')
                ->withArgs(fn ($account, $uid) => $account->is($home) && $uid === 9)
                ->andReturn('http://127.0.0.1:1234/?_action=show&_uid=9&_extwin=1');
        });

        $this->get(route('desktop.tab', ['key' => $tab->key]))
            ->assertOk()
            ->assertSee('_uid=9', false)
            ->assertSee('data-active="' . $tab->key . '"', false);

        $this->assertSame($home->getKey(), (int) session('current_account_id'));
    }

    public function test_encoded_subject_titles_are_decoded(): void
    {
        $account = $this->account('Work');

        $tab = app(TabManager::class)->openMessage($account, 12, 'INBOX', '=?UTF-8?B?0J/RgNC40LLQtdGCINC80LjRgA==?=');

        $this->assertSame('Привет мир', $tab->title);
    }

    protected function account(string $name): Account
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
        ]);
    }
}
