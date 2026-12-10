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

        $notified = 0;

        // Each entry is [folder, uid]. A message is new when this folder/uid
        // pair has no seen record yet, whichever folder it was filed into.
        $new = [];

        foreach ($data['messages'] as $entry) {
            $folder = (string) $entry['folder'];
            $uid = (int) $entry['message']->getUid();

            $exists = SeenMessage::query()
                ->where('account_id', $account->getKey())
                ->where('mailbox', $folder)
                ->where('uid', $uid)
                ->exists();

            if (!$exists) {
                $new[] = [$folder, $uid];
            }
        }

        // Record a message as seen only after its notification was delivered.
        // Recording first lost the notification for good when the IMAP fetch
        // failed: the UID was marked seen and never retried.
        if ($new !== []) {
            $toNotify = array_slice($new, 0, $notifyLimit);
            $messages = [];

            if ($notify) {
                try {
                    $messages = $this->imap->fetchMessages($account, $toNotify);
                } catch (Throwable $e) {
                    Log::warning('Fetching new messages for notification failed', [
                        'account' => $account->getKey(),
                        'error' => $e->getMessage(),
                    ]);
                }

                foreach ($messages as $entry) {
                    try {
                        $this->notifier->notify($account, $entry['message'], $entry['folder']);
                        $notified++;
                    } catch (Throwable $e) {
                        Log::warning('Notification failed', [
                            'account' => $account->getKey(),
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            }

            // Mark every new message seen, except when its fetch failed, so the
            // next poll retries it. Silent polls record everything.
            $retry = $notify && $messages === [] ? $toNotify : [];

            foreach (array_udiff($new, $retry, fn ($a, $b) => strcmp(json_encode($a), json_encode($b))) as [$folder, $uid]) {
                SeenMessage::query()->firstOrCreate(
                    [
                        'account_id' => $account->getKey(),
                        'mailbox' => $folder,
                        'uid' => $uid,
                    ],
                    ['notified_at' => now()],
                );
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
            'new' => count($new),
            'notified' => $notified,
            'error' => null,
        ];
    }
}
