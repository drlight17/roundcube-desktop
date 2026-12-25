<?php

namespace App\Services\Desktop;

use App\Jobs\PollAccountsJob;
use App\Models\Account;
use App\Models\Setting;
use App\Services\Desktop\UiZoom;
use Native\Desktop\Client\Client;
use Native\Desktop\Facades\Window;
use Throwable;

class DesktopActions
{
    public function toggleMainWindow(): void
    {
        if (! $this->mainWindowExists()) {
            $this->openMainWindow();

            return;
        }

        if (Setting::bool('window.hidden')) {
            $this->allowWindowShow();
            Window::show('main');
            Setting::set('window.hidden', '0');
        } else {
            Window::hide('main');
            Setting::set('window.hidden', '1');
        }
    }

    public function openMainWindow(?string $url = null): void
    {
        $this->allowWindowShow();

        if ($this->mainWindowExists()) {
            $window = Window::get('main');

            if ($url !== null) {
                $window->url($url);
            }

            Window::show('main');
            Setting::set('window.hidden', '0');

            return;
        }

        $window = Window::open('main')
            ->showDevTools(false)
            ->title('Roundcube Desktop')
            ->width(1280)
            ->height(860)
            ->minWidth(860)
            ->minHeight(560)
            ->zoomFactor(app(UiZoom::class)->current())
            ->hideMenu()
            ->rememberState();

        if ($url !== null) {
            $window->url($url);
        }

        Setting::set('window.hidden', '0');
    }

    protected function allowWindowShow(): void
    {
        try {
            app(Client::class)->post('window/start-hidden', ['hidden' => false]);
        } catch (Throwable) {
            // Web preview has no Electron window API.
        }
    }

    public function mainWindowExists(): bool
    {
        try {
            // Window::get() does not throw for a missing runtime window; it
            // returns a fresh Window object populated with defaults. Listing
            // all runtime windows is the reliable existence check.
            foreach (Window::all() as $window) {
                if ($window->getId() === 'main') {
                    return true;
                }
            }
        } catch (Throwable) {
            // NativePHP is not running (for example in a web preview).
        }

        return false;
    }

    public function openAccount(Account $account): void
    {
        if (!$account->is_active) {
            return;
        }

        $this->openMainWindow(route('desktop.account', ['account' => $account->getKey()]));
    }

    public function openSettings(): void
    {
        // Settings is a page in the main window, never a second window.
        $this->openMainWindow(route('desktop.settings'));
    }

    public function openAbout(): void
    {
        $this->openMainWindow(route('desktop.about'));
    }

    public function openSetup(): void
    {
        $this->openMainWindow(route('desktop.setup'));
    }

    /**
     * Run a notification button: index 0 marks the message read, index 1 moves
     * it to Trash. Both refresh unread counts so the tray and toolbar follow.
     */
    public function runMailNotificationAction(string $reference, int $index): void
    {
        $payload = json_decode($reference, true);

        if (!is_array($payload) || empty($payload['account_id']) || empty($payload['uid'])) {
            return;
        }

        $account = Account::query()->active()->find($payload['account_id']);

        if (!$account) {
            return;
        }

        $imap = app(\App\Services\Imap\ImapAccountClient::class);
        $uid = (int) $payload['uid'];
        $folder = (string) ($payload['mailbox'] ?? 'INBOX');

        try {
            match ($index) {
                \App\Services\Mail\MailNotifier::ACTION_MARK_READ => $imap->markRead($account, $folder, $uid),
                \App\Services\Mail\MailNotifier::ACTION_DELETE => $imap->delete($account, $folder, $uid),
                default => null,
            };
        } catch (\Throwable $e) {
            report($e);

            return;
        }

        $this->pollNow();
    }

    public function openMessageReference(string $reference): void
    {
        $payload = json_decode($reference, true);

        if (!is_array($payload) || empty($payload['account_id']) || empty($payload['uid'])) {
            return;
        }

        $account = Account::query()->active()->find($payload['account_id']);

        if (!$account) {
            return;
        }

        $uid = (int) $payload['uid'];
        $mailbox = (string) ($payload['mailbox'] ?? 'INBOX');

        // Do not open a tab for a message that has been deleted meanwhile.
        $exists = true;

        try {
            $exists = app(\App\Services\Imap\ImapAccountClient::class)->messageExists($account, $mailbox, $uid);
        } catch (\Throwable) {
            // Server unreachable: cannot prove deletion, open the tab as usual.
            $exists = true;
        }

        if (!$exists) {
            $this->forgetLatestNotification($account, $reference, $uid);

            try {
                \Native\Desktop\Facades\Alert::new()
                    ->type('warning')
                    ->title(__('app.notification.missing_title'))
                    ->show(__('app.notification.missing_body'));
            } catch (\Throwable $e) {
                report($e);
            }

            return;
        }

        // Opening the message from a notification marks it read, so the mailbox
        // view and unread counters update everywhere.
        try {
            $changed = app(\App\Services\Imap\ImapAccountClient::class)->markReadIfUnread($account, $mailbox, $uid);
        } catch (\Throwable $e) {
            $changed = false;
        }

        if ($changed) {
            try {
                $preferences = app(UnreadPreferences::class);
                $counted = $preferences->countsAllFolders()
                    ? !app(\App\Services\Imap\ImapAccountClient::class)->isExcludedFolderName($mailbox)
                    : strcasecmp($mailbox, 'INBOX') === 0;

                if ($counted) {
                    $account->forceFill([
                        'unread_count' => max(0, (int) $account->unread_count - 1),
                        'last_polled_at' => now(),
                    ])->save();

                    try {
                        \Illuminate\Support\Facades\Cache::forever('unread_updated_at:' . $account->getKey(), (string) microtime(true));
                    } catch (\Throwable) {
                        // Cache unavailable.
                    }

                    app(TrayManager::class)->refreshFromAccounts();
                }
            } catch (\Throwable $e) {
                report($e);
            }
        }

        // Notifications open the message as a shell tab, labelled from the
        // stored reference so it is not briefly "(no subject)".
        $tab = app(\App\Services\Desktop\TabManager::class)->openMessage(
            $account,
            $uid,
            $mailbox,
            isset($payload['subject']) ? (string) $payload['subject'] : null,
            isset($payload['sender']) ? (string) $payload['sender'] : null,
            isset($payload['sender_email']) ? (string) $payload['sender_email'] : null,
        );

        // Mark the tab as freshly created so the shell plays its enter animation.
        $this->openMainWindow(route('desktop.tab', ['key' => $tab->key, 'new' => 1]));
    }

    /**
     * Drop the stored latest notification for this account when it refers to
     * the deleted message, then rebuild the tray menu.
     */
    protected function forgetLatestNotification(Account $account, string $reference, int $uid): void
    {
        try {
            $key = 'notification.latest.' . $account->getKey();
            $raw = \App\Models\Setting::get($key);
            $data = is_string($raw) ? json_decode($raw, true) : null;
            $ref = is_array($data) && !empty($data['reference']) ? json_decode((string) $data['reference'], true) : null;

            $matches = is_array($ref)
                && (int) ($ref['uid'] ?? 0) === $uid
                && (int) ($ref['account_id'] ?? 0) === (int) $account->getKey();

            if ($matches || $data === null) {
                \App\Models\Setting::query()->where('key', $key)->delete();
                app(TrayManager::class)->refreshFromAccounts();
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Forget all stored latest notifications and rebuild the tray menu.
     */
    public function clearLatestNotifications(): void
    {
        try {
            \App\Models\Setting::query()->where('key', 'like', 'notification.latest.%')->delete();
            app(TrayManager::class)->refreshFromAccounts();
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public function pollNow(): void
    {
        app(\App\Services\Mail\MailActivityLog::class)->log('check.queued');
        PollAccountsJob::dispatch();
    }

    /**
     * Check all accounts right now: poll IMAP, update unread counters, refresh
     * the tray and notify about new unread mail. Used by the tray and settings
     * "check now" actions. The poll is queued so IMAP round-trips never run on
     * the tray/menu event path, which must stay responsive.
     */
    public function checkAccountMailNow(int $accountId): void
    {
        if (!Account::query()->active()->whereKey($accountId)->exists()) {
            return;
        }

        app(\App\Services\Mail\MailActivityLog::class)->log('check.now', [
            'source' => 'tray-account',
            'account_id' => $accountId,
        ]);

        try {
            PollAccountsJob::dispatch($accountId);
        } catch (Throwable $e) {
            app(\App\Services\Mail\MailActivityLog::class)->log('check.failed', [
                'account_id' => $accountId,
                'error' => $e->getMessage(),
            ]);
            report($e);
        }
    }

    public function checkMailNow(): void
    {
        app(\App\Services\Mail\MailActivityLog::class)->log('check.now', ['source' => 'tray']);

        try {
            PollAccountsJob::dispatch();
        } catch (Throwable $e) {
            app(\App\Services\Mail\MailActivityLog::class)->log('check.failed', ['error' => $e->getMessage()]);
            report($e);
        }
    }
}
