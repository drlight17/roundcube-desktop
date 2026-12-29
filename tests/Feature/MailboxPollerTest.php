<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\SeenMessage;
use App\Services\Desktop\AppNotifications;
use App\Services\Desktop\TrayManager;
use App\Services\Imap\ImapAccountClient;
use App\Services\Mail\MailboxPoller;
use App\Services\Mail\MailNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;
use Webklex\PHPIMAP\Message;

class MailboxPollerTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_unseen_messages_are_recorded_and_notified_once(): void
    {
        $account = $this->account();

        $message = Mockery::mock(Message::class);
        $message->shouldReceive('getUid')->andReturn(42);

        $imap = Mockery::mock(ImapAccountClient::class);
        $imap->shouldReceive('fetch')->twice()->andReturn(['unread' => 1, 'messages' => [['folder' => 'INBOX', 'message' => $message]]]);
        $imap->shouldReceive('fetchMessages')->once()->with($account, [['INBOX', 42]])->andReturn([['folder' => 'INBOX', 'message' => $message]]);

        $notifier = Mockery::mock(MailNotifier::class);
        $notifier->shouldReceive('notify')->once()->with(Mockery::on(fn ($a) => $a->getKey() === $account->getKey()), $message, 'INBOX');

        $tray = Mockery::mock(TrayManager::class);
        $tray->shouldReceive('refreshFromAccounts')->twice();

        $poller = new MailboxPoller($imap, $notifier, $tray);

        $result = $poller->poll($account, true);

        $this->assertSame(1, $result['new']);
        $this->assertSame(1, $result['notified']);
        $this->assertSame(1, $account->fresh()->unread_count);
        $this->assertDatabaseHas('seen_messages', [
            'account_id' => $account->getKey(),
            'uid' => 42,
        ]);

        $second = $poller->poll($account->fresh(), true);

        $this->assertSame(0, $second['new']);
        $this->assertSame(0, $second['notified']);
        $this->assertSame(1, SeenMessage::query()->count());
    }

    public function test_silent_poll_records_messages_without_notifying(): void
    {
        $account = $this->account();

        $message = Mockery::mock(Message::class);
        $message->shouldReceive('getUid')->andReturn(7);

        $imap = Mockery::mock(ImapAccountClient::class);
        $imap->shouldReceive('fetch')->once()->andReturn(['unread' => 1, 'messages' => [['folder' => 'INBOX', 'message' => $message]]]);

        $notifier = Mockery::mock(MailNotifier::class);
        $notifier->shouldNotReceive('notify');

        $tray = Mockery::mock(TrayManager::class);
        $tray->shouldReceive('refreshFromAccounts')->once();

        $poller = new MailboxPoller($imap, $notifier, $tray);
        $poller->poll($account, false);

        $this->assertDatabaseHas('seen_messages', ['account_id' => $account->getKey(), 'uid' => 7]);
    }

    public function test_poll_errors_are_stored_on_the_account(): void
    {
        $account = $this->account();

        $imap = Mockery::mock(ImapAccountClient::class);
        $imap->shouldReceive('fetch')->once()->andThrow(new \RuntimeException('Connection refused'));

        $notifier = Mockery::mock(MailNotifier::class);
        $notifier->shouldNotReceive('notify');

        $tray = Mockery::mock(TrayManager::class);
        $tray->shouldReceive('refreshFromAccounts')->once();

        $poller = new MailboxPoller($imap, $notifier, $tray);
        $result = $poller->poll($account, true);

        $this->assertSame('Connection refused', $result['error']);
        $this->assertSame('Connection refused', $account->fresh()->last_poll_error);
    }

    public function test_imap_auth_failure_disables_the_account_and_notifies(): void
    {
        $account = $this->account();

        $imap = Mockery::mock(ImapAccountClient::class);
        $imap->shouldReceive('fetch')->once()->andThrow(new \RuntimeException('NO [AUTHENTICATIONFAILED] Authentication failed.'));

        $notifier = Mockery::mock(MailNotifier::class);
        $notifier->shouldNotReceive('notify');

        $tray = Mockery::mock(TrayManager::class);
        $tray->shouldReceive('refreshFromAccounts')->once();

        $poller = new MailboxPoller($imap, $notifier, $tray);
        $poller->poll($account, true);

        $fresh = $account->fresh();
        $this->assertFalse((bool) $fresh->is_active);
        $this->assertTrue($fresh->imapAuthFailed());

        $pending = AppNotifications::pull();
        $this->assertCount(1, $pending);
        $this->assertStringContainsString($account->name, $pending[0]['message']);
    }

    public function test_a_failed_fetch_keeps_new_messages_unseen_so_they_retry(): void
    {
        $account = $this->account();

        $message = Mockery::mock(Message::class);
        $message->shouldReceive('getUid')->andReturn(55);

        $imap = Mockery::mock(ImapAccountClient::class);
        $imap->shouldReceive('fetch')->twice()->andReturn(['unread' => 1, 'messages' => [['folder' => 'INBOX', 'message' => $message]]]);
        $calls = 0;
        $imap->shouldReceive('fetchMessages')->twice()->andReturnUsing(function () use (&$calls, $message) {
            $calls++;

            if ($calls === 1) {
                throw new \RuntimeException('IMAP hiccup');
            }

            return [['folder' => 'INBOX', 'message' => $message]];
        });

        $notifier = Mockery::mock(MailNotifier::class);
        $notifier->shouldReceive('notify')->once()->with(Mockery::on(fn ($a) => $a->getKey() === $account->getKey()), $message, 'INBOX');

        $tray = Mockery::mock(TrayManager::class);
        $tray->shouldReceive('refreshFromAccounts')->twice();

        $poller = new MailboxPoller($imap, $notifier, $tray);

        $first = $poller->poll($account, true);
        $this->assertSame(0, $first['notified']);
        $this->assertDatabaseMissing('seen_messages', ['account_id' => $account->getKey(), 'uid' => 55]);

        $second = $poller->poll($account->fresh(), true);
        $this->assertSame(1, $second['notified']);
        $this->assertDatabaseHas('seen_messages', ['account_id' => $account->getKey(), 'uid' => 55]);
    }

    public function test_a_message_filed_in_a_custom_folder_is_notified_from_that_folder(): void
    {
        $account = $this->account();

        $message = Mockery::mock(Message::class);
        $message->shouldReceive('getUid')->andReturn(900);

        $imap = Mockery::mock(ImapAccountClient::class);
        $imap->shouldReceive('fetch')->twice()->andReturn([
            'unread' => 1,
            'messages' => [['folder' => 'От меня же', 'message' => $message]],
        ]);
        $imap->shouldReceive('fetchMessages')->once()
            ->with($account, [['От меня же', 900]])
            ->andReturn([['folder' => 'От меня же', 'message' => $message]]);

        $notifier = Mockery::mock(MailNotifier::class);
        $notifier->shouldReceive('notify')->once()->with($account, $message, 'От меня же');

        $tray = Mockery::mock(TrayManager::class);
        $tray->shouldReceive('refreshFromAccounts')->twice();

        $poller = new MailboxPoller($imap, $notifier, $tray);

        $result = $poller->poll($account, true);
        $this->assertSame(1, $result['notified']);
        $this->assertDatabaseHas('seen_messages', [
            'account_id' => $account->getKey(),
            'mailbox' => 'От меня же',
            'uid' => 900,
        ]);

        // The same UID in INBOX is a different message and is not suppressed.
        $this->assertSame(0, $poller->poll($account->fresh(), true)['new']);
    }

    public function test_streamed_folder_result_is_notified_and_not_processed_twice(): void
    {
        $account = $this->account();

        $message = Mockery::mock(Message::class);
        $message->shouldReceive('getUid')->andReturn(77);

        $imap = Mockery::mock(ImapAccountClient::class);
        $imap->shouldReceive('fetch')->once()->andReturnUsing(function ($acc, $limit, $allFolders, $onFolder) use ($message) {
            $onFolder('INBOX', [$message], null);

            return ['unread' => 1, 'messages' => [['folder' => 'INBOX', 'message' => $message]]];
        });
        $imap->shouldReceive('fetchMessages')->once()->with(Mockery::on(fn ($a) => $a->getKey() === $account->getKey()), [['INBOX', 77]])
            ->andReturn([['folder' => 'INBOX', 'message' => $message]]);

        $notifier = Mockery::mock(MailNotifier::class);
        $notifier->shouldReceive('notify')->once()->with(Mockery::on(fn ($a) => $a->getKey() === $account->getKey()), $message, 'INBOX');

        $tray = Mockery::mock(TrayManager::class);
        $tray->shouldReceive('refreshFromAccounts')->once();

        $poller = new MailboxPoller($imap, $notifier, $tray);
        $result = $poller->poll($account, true);

        $this->assertSame(1, $result['new']);
        $this->assertSame(1, $result['notified']);
    }

    protected function account(): Account
    {
        return Account::create([
            'name' => 'Work',
            'email' => 'work@example.com',
            'imap_host' => 'imap.example.com',
            'imap_port' => 993,
            'imap_encryption' => 'ssl',
            'imap_username' => 'work@example.com',
            'imap_password' => 'secret',
            'imap_verify_tls' => true,
            'smtp_host' => 'smtp.example.com',
            'smtp_port' => 465,
            'smtp_encryption' => 'ssl',
            'smtp_username' => 'work@example.com',
            'smtp_password' => 'secret',
            'smtp_verify_tls' => true,
        ]);
    }
}
