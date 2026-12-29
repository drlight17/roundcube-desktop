<?php

namespace App\Services\Mail;

use App\Models\Account;
use App\Models\SeenMessage;
use App\Services\Desktop\AppNotifications;
use App\Services\Desktop\TrayManager;
use App\Services\Desktop\UnreadPreferences;
use App\Services\Imap\ImapAccountClient;
use Illuminate\Support\Facades\Cache;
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
        protected ?MailActivityLog $activity = null,
    ) {}

    /**
     * @param  array<string, mixed>  $context
     */
    protected function log(string $event, array $context = []): void
    {
        ($this->activity ??= app(MailActivityLog::class))->log($event, $context);
    }

    /**
     * @return array{account: int, unread: int, new: int, notified: int, error: ?string}
     */
    public function poll(Account $account, bool $notify = true, int $notifyLimit = 5): array
    {
        $previousUnread = (int) $account->unread_count;
        $unreadMarkerKey = 'unread_updated_at:' . $account->getKey();
        $unreadMarkerAtStart = null;

        try {
            $unreadMarkerAtStart = Cache::get($unreadMarkerKey);
        } catch (Throwable) {
            // Cache unavailable.
        }

        $notified = 0;
        $notifySlots = $notify ? max(0, $notifyLimit) : 0;

        // Each entry is [folder, uid]. A message is new when this folder/uid
        // pair has no seen record yet, whichever folder it was filed into.
        $new = [];
        $streamedFolders = [];
        $pendingStreamed = [];

        $processFolder = function (string $folderPath, iterable $messages, ?\Webklex\PHPIMAP\Client $client = null) use (&$new, &$notified, &$notifySlots, $account, $notify, $notifyLimit): void {
            $folderNew = [];

            foreach ($messages as $message) {
                $uid = (int) $message->getUid();

                $exists = SeenMessage::query()
                    ->where('account_id', $account->getKey())
                    ->where('mailbox', $folderPath)
                    ->where('uid', $uid)
                    ->exists();

                if (!$exists) {
                    $folderNew[] = [$folderPath, $uid];
                }
            }

            if ($folderNew === []) {
                return;
            }

            $new = array_merge($new, $folderNew);

            $this->log('poll.folder_new', [
                'account_id' => (int) $account->getKey(),
                'folder' => $folderPath,
                'new' => count($folderNew),
                'messages' => array_map(fn ($item) => ['folder' => $item[0], 'uid' => $item[1]], $folderNew),
            ]);

            $retry = [];

            if ($notify) {
                $toNotify = $notifySlots > 0 ? array_slice($folderNew, 0, $notifySlots) : [];
                $fetchedMessages = [];

                if ($toNotify !== []) {
                    $notifySlots -= count($toNotify);

                    $this->log('notification.batch', [
                        'account_id' => (int) $account->getKey(),
                        'count' => count($toNotify),
                        'limit' => $notifyLimit,
                        'messages' => array_map(fn ($item) => ['folder' => $item[0], 'uid' => $item[1]], $toNotify),
                    ]);

                    try {
                        $fetchedMessages = $client !== null
                            ? $this->imap->fetchMessagesOn($client, $toNotify)
                            : $this->imap->fetchMessages($account, $toNotify);
                    } catch (Throwable $e) {
                        $this->log('notification.batch_fetch_failed', [
                            'account_id' => (int) $account->getKey(),
                            'error' => $e->getMessage(),
                        ]);

                        Log::warning('Fetching new messages for notification failed', [
                            'account' => $account->getKey(),
                            'error' => $e->getMessage(),
                        ]);
                    }

                    foreach ($fetchedMessages as $entry) {
                        try {
                            $this->notifier->notify($account, $entry['message'], $entry['folder']);
                            $notified++;
                            $this->log('notification.delivered', [
                                'account_id' => (int) $account->getKey(),
                                'folder' => $entry['folder'],
                                'uid' => (int) $entry['message']->getUid(),
                            ]);
                        } catch (Throwable $e) {
                            $this->log('notification.failed', [
                                'account_id' => (int) $account->getKey(),
                                'folder' => $entry['folder'] ?? null,
                                'error' => $e->getMessage(),
                            ]);

                            Log::warning('Notification failed', [
                                'account' => $account->getKey(),
                                'error' => $e->getMessage(),
                            ]);
                        }
                    }

                    $retry = $fetchedMessages === [] ? $toNotify : [];
                }
            } else {
                $this->log('notification.skipped_silent', [
                    'account_id' => (int) $account->getKey(),
                    'folder' => $folderPath,
                    'new' => count($folderNew),
                ]);
            }

            // Record a message as seen only after its notification was delivered.
            // Recording first lost the notification for good when the IMAP fetch
            // failed: the UID was marked seen and never retried.
            $marked = array_udiff($folderNew, $retry, fn ($a, $b) => strcmp(json_encode($a), json_encode($b)));

            foreach ($marked as [$folder, $uid]) {
                SeenMessage::query()->firstOrCreate(
                    [
                        'account_id' => $account->getKey(),
                        'mailbox' => $folder,
                        'uid' => $uid,
                    ],
                    ['notified_at' => now()],
                );
            }

            $this->log('poll.seen_marked', [
                'account_id' => (int) $account->getKey(),
                'folder' => $folderPath,
                'marked' => count($marked),
                'retry' => count($retry),
            ]);
        };

        $onFolder = function (string $folderPath, $found, $client) use (&$streamedFolders, &$pendingStreamed): void {
            $streamedFolders[$folderPath] = true;
            $pendingStreamed[] = [$folderPath, $found];
        };

        try {
            $allFolders = ($this->preferences ?? app(UnreadPreferences::class))->countsAllFolders();
            $this->log('poll.start', [
                'account_id' => (int) $account->getKey(),
                'account' => $account->name,
                'notify' => $notify,
                'all_folders' => $allFolders,
                'previous_unread' => $previousUnread,
            ]);
            $data = $this->imap->fetch($account, 100, $allFolders, $onFolder);
        } catch (Throwable $e) {
            $authFailed = Account::isImapAuthError($e->getMessage());

            $account->forceFill(array_filter([
                'is_active' => $authFailed ? false : null,
                'last_polled_at' => now(),
                'last_poll_error' => Str::limit($e->getMessage(), 500),
            ], fn ($value) => $value !== null))->save();

            $this->log('poll.imap_failed', [
                'account_id' => (int) $account->getKey(),
                'error' => $e->getMessage(),
                'auto_disabled' => $authFailed,
            ]);

            Log::warning('IMAP poll failed', [
                'account' => $account->getKey(),
                'error' => $e->getMessage(),
                'auto_disabled' => $authFailed,
            ]);

            if ($authFailed) {
                if ((bool) config('nativephp-internal.running', false)) {
                    try {
                        app(\App\Services\Roundcube\RoundcubeServer::class)->stop($account);
                    } catch (Throwable) {
                        // Best effort stop.
                    }

                    try {
                        app(\App\Services\Roundcube\RoundcubeServer::class)->stopCache($account);
                    } catch (Throwable) {
                        // Best effort stop.
                    }
                }

                AppNotifications::push(__('app.notification.account_auth_failed_body', ['account' => $account->name]), 'warning');
            }

            $this->tray->refreshFromAccounts();

            return [
                'account' => (int) $account->getKey(),
                'unread' => (int) $account->unread_count,
                'new' => 0,
                'notified' => 0,
                'error' => $e->getMessage(),
            ];
        }

        $unread = (int) $data['unread'];
        $unreadMarkerNow = null;

        try {
            $unreadMarkerNow = Cache::get($unreadMarkerKey);
        } catch (Throwable) {
            // Cache unavailable.
        }

        // A foreground action (mark read/delete/notification click) recounted
        // unread while this IMAP fetch was in flight. Keep the newer count
        // instead of overwriting it with the stale fetch result.
        if ($unreadMarkerNow === $unreadMarkerAtStart) {
            // Persist the unread count and refresh the tray/counter before any
            // notification work. Notification delivery/icon generation can be
            // slow or fail, and must never delay the unread counter or the next
            // account.
            $account->forceFill([
                'unread_count' => $unread,
                'last_polled_at' => now(),
                'last_poll_error' => null,
            ])->save();

            $this->log('poll.unread_updated', [
                'account_id' => (int) $account->getKey(),
                'previous' => $previousUnread,
                'unread' => $unread,
                'changed' => $previousUnread !== $unread,
            ]);

            $this->tray->refreshFromAccounts();
        } else {
            $unread = (int) $account->fresh()->unread_count;

            $this->log('poll.unread_skipped_newer', [
                'account_id' => (int) $account->getKey(),
                'stale' => (int) $data['unread'],
                'current' => $unread,
            ]);
        }

        foreach ($pendingStreamed as [$folderPath, $found]) {
            $processFolder($folderPath, $found);
        }

        // Clients that do not stream folders (or a mocked fetch) return all
        // messages here; process any folder the callback did not deliver.
        $remainingByFolder = [];

        foreach ($data['messages'] as $entry) {
            $folder = (string) $entry['folder'];

            if (isset($streamedFolders[$folder])) {
                continue;
            }

            $remainingByFolder[$folder][] = $entry['message'];
        }

        foreach ($remainingByFolder as $folder => $folderMessages) {
            $processFolder($folder, $folderMessages);
        }

        $this->log('poll.fetched', [
            'account_id' => (int) $account->getKey(),
            'unread' => $unread,
            'messages_found' => count($data['messages']),
            'new' => count($new),
            'new_messages' => array_map(fn ($item) => ['folder' => $item[0], 'uid' => $item[1]], $new),
        ]);

        $result = [
            'account' => (int) $account->getKey(),
            'unread' => $unread,
            'new' => count($new),
            'notified' => $notified,
            'error' => null,
        ];

        $this->log('poll.finished', $result);

        return $result;
    }
}
