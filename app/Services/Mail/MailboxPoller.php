<?php

namespace App\Services\Mail;

use App\Models\Account;
use App\Models\SeenMessage;
use App\Services\Desktop\TrayManager;
use App\Services\Desktop\UnreadPreferences;
use App\Services\Imap\ImapAccountClient;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class MailboxPoller
{
    public function __construct(
        protected ImapAccountClient $imap,
        protected MailNotifier $notifier,
        protected TrayManager $tray,
        protected ?UnreadPreferences $preferences = null,
    ) {}

    /**
     * @return array{account: int, unread: int, new: int, notified: int, error: ?string}
     */
    public function poll(Account $account, bool $notify = true, int $notifyLimit = 5): array
    {
        try {
            $allFolders = ($this->preferences ?? app(UnreadPreferences::class))->countsAllFolders();
            $data = $this->imap->fetch($account, 100, $allFolders);
        } catch (Throwable $e) {
            $account->forceFill([
                'last_polled_at' => now(),
                'last_poll_error' => Str::limit($e->getMessage(), 500),
            ])->save();

            Log::warning('IMAP poll failed', [
                'account' => $account->getKey(),
                'error' => $e->getMessage(),
            ]);

            $this->tray->refreshFromAccounts();

            return [
                'account' => (int) $account->getKey(),
                'unread' => (int) $account->unread_count,
                'new' => 0,
                'notified' => 0,
                'error' => $e->getMessage(),
            ];
        }

        $newUids = [];
        $notified = 0;

        foreach ($data['messages'] as $message) {
            $uid = (int) $message->getUid();

            $seen = SeenMessage::query()->firstOrCreate(
                [
                    'account_id' => $account->getKey(),
                    'mailbox' => 'INBOX',
                    'uid' => $uid,
                ],
                ['notified_at' => now()],
            );

            if ($seen->wasRecentlyCreated) {
                $newUids[] = $uid;
            }
        }

        if ($notify && $newUids !== []) {
            $messages = $this->imap->fetchMessages($account, array_slice($newUids, 0, $notifyLimit));

            foreach ($messages as $message) {
                $this->notifier->notify($account, $message);
                $notified++;
            }
        }

        $account->forceFill([
            'unread_count' => (int) $data['unread'],
            'last_polled_at' => now(),
            'last_poll_error' => null,
        ])->save();

        $this->tray->refreshFromAccounts();

        return [
            'account' => (int) $account->getKey(),
            'unread' => (int) $data['unread'],
            'new' => count($newUids),
            'notified' => $notified,
            'error' => null,
        ];
    }
}
