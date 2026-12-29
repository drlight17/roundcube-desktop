<?php

namespace App\Http\Controllers;

use App\Exceptions\MissingAccountPasswordException;
use App\Jobs\PollAccountsJob;
use App\Models\Account;
use App\Models\Setting;
use App\Models\WindowTab;
use App\Services\Desktop\AppLocale;
use App\Services\Desktop\AppNotifications;
use App\Services\Desktop\AppTheme;
use App\Services\Desktop\AvatarPriority;
use App\Services\Desktop\AvatarProgress;
use App\Services\Desktop\ImapCacheProgress;
use App\Services\Desktop\ImapCacheSync;
use App\Services\Desktop\LdapCacheProgress;
use App\Services\Desktop\ProviderIcon;
use App\Services\Desktop\TabManager;
use App\Services\Desktop\TrayManager;
use App\Services\Desktop\UnreadPreferences;
use App\Services\Imap\ImapAccountClient;
use App\Services\Roundcube\RoundcubeManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

class ShellController extends Controller
{
    public function __construct(
        protected RoundcubeManager $roundcube,
        protected TabManager $tabs,
    ) {}

    /**
     * Account mailbox view. There is no permanent mail tab: this is what the
     * account switcher button and the shell start page show.
     */
    public function index()
    {
        $accounts = $this->accounts();

        if ($accounts->isEmpty()) {
            return redirect()->route('desktop.setup');
        }

        $activeAccounts = $accounts->where('is_active', true)->values();
        $account = $activeAccounts->firstWhere('id', (int) session('current_account_id')) ?? $activeAccounts->first();

        if (!$account) {
            $preferred = $accounts->firstWhere('id', (int) session('current_account_id'));
            $failed = $preferred && $preferred->imapAuthFailed()
                ? $preferred
                : $accounts->first(fn (Account $candidate) => $candidate->imapAuthFailed());

            if ($failed) {
                return redirect($this->imapAuthEditUrl($failed, 'mail', true))
                    ->with('roundcube_warning', __('app.error.imap_auth_failed', ['account' => $failed->name]));
            }

            return redirect()->route('desktop.settings');
        }

        if ($account->imapAuthFailed()) {
            $healthy = $this->healthyAccountFor($account, $accounts);

            if ($healthy) {
                $account = $healthy;
            }
        }

        session(['current_account_id' => $account->getKey()]);

        // Reopen the tab that was active when the app last closed.
        $lastKey = (string) Setting::get('last_tab_key', '');

        if ($lastKey !== '') {
            $tab = WindowTab::query()->where('key', $lastKey)->first();

            if ($tab && $tab->account && $tab->account->is_active && ! $tab->account->imapAuthFailed()) {
                return redirect()->route('desktop.tab', ['key' => $tab->key]);
            }

            if (!$tab || !$tab->account || !$tab->account->is_active) {
                Setting::set('last_tab_key', '');
            }
        }

        return $this->render($this->roundcube, $account, $accounts);
    }

    /**
     * URL of an account's mailbox view, restored to the folder the user last
     * viewed in that account.
     */
    protected function mailboxUrl(Account $account, ?string $mailboxOverride = null, ?int $uidOverride = null): string
    {
        $params = ['_task' => 'mail'];

        if ($mailboxOverride !== null && $mailboxOverride !== '') {
            $params['_mbox'] = $mailboxOverride;
            $params['_page'] = 1;

            if ($uidOverride !== null && $uidOverride > 0) {
                $params['_uid'] = $uidOverride;
            }

            return $this->withAppUrl($this->roundcube->url($account, $params));
        }

        $state = Setting::get('mailbox_state.' . $account->getKey());
        $data = is_string($state) ? json_decode($state, true) : null;

        if (is_array($data) && !empty($data['mailbox'])) {
            $params['_mbox'] = (string) $data['mailbox'];

            // Keep the mailbox list and highlight the previously previewed message:
            // the list selects this uid, which opens its preview in the pane. A
            // full message page would replace the mailbox view.
            if (($data['action'] ?? '') === 'show' && !empty($data['uid']) && preg_match('/^\d+$/', (string) $data['uid'])) {
                $params['_uid'] = (int) $data['uid'];
            }
        }

        return $this->withAppUrl($this->roundcube->url($account, $params));
    }

    /**
     * Remember the view shown in an account's mailbox (folder and open message),
     * so switching away and back (or restarting) restores it.
     */
    public function rememberMailbox(Request $request, Account $account)
    {
        $data = $request->validate([
            'mailbox' => ['required', 'string', 'max:190'],
            'action' => ['nullable', 'string', 'max:40'],
            'uid' => ['nullable', 'string', 'max:20'],
            'emails' => ['nullable', 'array'],
            'emails.*' => ['string', 'max:320'],
        ]);

        $emails = array_values(array_unique(array_filter(array_map('strtolower', array_map('trim', (array) ($data['emails'] ?? []))))));
        $emails = array_slice($emails, 0, 150);

        Setting::set('mailbox_state.' . $account->getKey(), json_encode([
            'mailbox' => $data['mailbox'],
            'action' => $data['action'] ?? '',
            'uid' => $data['uid'] ?? '',
            'emails' => $emails,
        ]));

        return response()->noContent();
    }

    /**
     * URL for opening a message in a separate OS window without creating a tab.
     */
    public function messageWindow(Request $request, Account $account)
    {
        $data = $request->validate([
            'uid' => ['required', 'integer'],
            'mailbox' => ['nullable', 'string', 'max:190'],
        ]);

        session(['current_account_id' => $account->getKey()]);
        return response()->json([
            'url' => $this->withAppUrl($this->roundcube->messageUrl(
                $account,
                (int) $data['uid'],
                (string) ($data['mailbox'] ?? 'INBOX'),
            )),
        ]);
    }

    public function account(Request $request, Account $account)
    {
        if ($account->imapAuthFailed()) {
            return $this->imapAuthFailedResponse($request, $account);
        }

        if (!$account->is_active) {
            if ($request->header('X-NativePHP-Partial')) {
                return response()->json(['error' => __('app.flash.account_disabled')], 422);
            }

            return redirect()->route('desktop.home');
        }

        session(['current_account_id' => $account->getKey()]);

        if ($request->header('X-NativePHP-Partial')) {
            $mailbox = $request->query('mailbox');
            $uid = (int) $request->query('uid', 0);

            try {
                $url = is_string($mailbox) && $mailbox !== ''
                    ? $this->mailboxUrl($account, $mailbox, $uid > 0 ? $uid : null)
                    : $this->mailboxUrl($account);
            } catch (MissingAccountPasswordException $e) {
                return response()->json([
                    'error' => $e->getMessage(),
                    'redirect' => route('desktop.accounts.edit', ['account' => $account, 'return' => 'mail', 'reason' => 'password_missing']),
                ], 422);
            }

            return response()->json(['iframe_url' => $url]);
        }

        return $this->render($this->roundcube, $account, $this->accounts());
    }

    /**
     * Activate a message tab (page load or deep link).
     */
    public function tab(string $key)
    {
        $tab = WindowTab::query()->where('key', $key)->first();

        if (!$tab || !$tab->account || !$tab->account->is_active) {
            if ($tab) {
                $this->tabs->close($tab);
            }

            return redirect()->route('desktop.home');
        }

        session(['current_account_id' => $tab->account_id]);

        return $this->tabView($tab);
    }

    public function storeTab(Request $request, Account $account, ImapAccountClient $imap)
    {
        $data = $request->validate([
            'uid' => ['required', 'integer'],
            'mailbox' => ['nullable', 'string', 'max:190'],
            'subject' => ['nullable', 'string', 'max:255'],
            'sender' => ['nullable', 'string', 'max:255'],
            'sender_email' => ['nullable', 'string', 'max:255'],
            'role' => ['nullable', 'string', 'in:from,to'],
            'recipient' => ['nullable', 'string', 'max:255'],
            'recipient_email' => ['nullable', 'string', 'max:255'],
            'flagged' => ['nullable', 'boolean'],
            'spam' => ['nullable', 'boolean'],
        ]);

        $mailbox = (string) ($data['mailbox'] ?? 'INBOX');
        $key = $this->tabs->messageKey($account, (int) $data['uid'], $mailbox);
        $exists = WindowTab::query()->where('key', $key)->exists();
        $closedKeys = [];

        if (!$exists && WindowTab::query()->count() >= TabManager::MAX_TABS) {
            if (!$request->boolean('auto_close')) {
                return response()->json(['error' => __('app.tabs.too_many')], 422);
            }

            $closedKeys = $this->closeFirstUnpinnedTabs(1, [$key]);

            if (WindowTab::query()->count() >= TabManager::MAX_TABS) {
                return response()->json(['error' => __('app.tabs.all_pinned')], 422);
            }
        }

        $subject = $data['subject'] ?? null;
        $sender = $data['sender'] ?? null;
        $senderEmail = $data['sender_email'] ?? null;

        // Title/sender/email come from the list metadata; do not fetch from IMAP
        // here, so opening a tab never blocks on a slow mail server.

        $tab = $this->tabs->openMessage(
            $account,
            (int) $data['uid'],
            $mailbox,
            $subject,
            $sender,
            $senderEmail,
            $request->boolean('flagged'),
            $request->boolean('spam'),
        );
        session(['current_account_id' => $account->getKey()]);
        Setting::set('last_tab_key', $tab->key);
        return response()->json([
            'tab' => $this->tabPayload($tab),
            'tabs' => $this->tabs->all()->map(fn ($item) => $this->tabPayload($item))->values(),
            'closed_keys' => $closedKeys,
            'closed' => $this->closedPayload(),
            'iframe_url' => $this->withAppUrl($this->roundcube->messageUrl(
                $account,
                (int) $data['uid'],
                $mailbox,
            )),
        ], 201);
    }

    /**
     * Open a tab for every selected message, respecting the tab limit.
     */
    public function storeTabs(Request $request, Account $account, ImapAccountClient $imap)
    {
        $data = $request->validate([
            'mailbox' => ['nullable', 'string', 'max:190'],
            'messages' => ['required', 'array', 'min:1'],
            'messages.*.uid' => ['required', 'integer'],
            'messages.*.subject' => ['nullable', 'string', 'max:255'],
            'messages.*.sender' => ['nullable', 'string', 'max:255'],
            'messages.*.sender_email' => ['nullable', 'string', 'max:255'],
            'messages.*.flagged' => ['nullable', 'boolean'],
            'messages.*.spam' => ['nullable', 'boolean'],
        ]);

        $mailbox = (string) ($data['mailbox'] ?? 'INBOX');
        $allKeys = [];
        $newKeys = [];
        $seenKeys = [];

        foreach ($data['messages'] as $message) {
            $uid = (int) $message['uid'];
            $key = $this->tabs->messageKey($account, $uid, $mailbox);

            if (isset($seenKeys[$key])) {
                continue;
            }

            $seenKeys[$key] = true;
            $allKeys[] = $key;

            if (!WindowTab::query()->where('key', $key)->exists()) {
                $newKeys[] = $key;
            }
        }

        $closedKeys = $request->boolean('auto_close')
            ? $this->closeFirstUnpinnedTabs(count($newKeys), $allKeys)
            : [];

        $remaining = max(0, TabManager::MAX_TABS - WindowTab::query()->count());
        $last = null;
        $skipped = 0;

        foreach ($data['messages'] as $message) {
            $uid = (int) $message['uid'];
            $key = $this->tabs->messageKey($account, $uid, $mailbox);
            $exists = WindowTab::query()->where('key', $key)->exists();

            if (!$exists && $remaining <= 0) {
                $skipped++;

                continue;
            }

            $subject = $message['subject'] ?? null;
            $sender = $message['sender'] ?? null;
            $senderEmail = $message['sender_email'] ?? null;

            // Use the metadata sent by the list; no blocking IMAP lookup here.

            $last = $this->tabs->openMessage(
                $account,
                $uid,
                $mailbox,
                $subject,
                $sender,
                $senderEmail,
                !empty($message['flagged']),
                !empty($message['spam']),
            );

            if (!$exists) {
                $remaining--;
            }
        }

        if ($last === null) {
            return response()->json([
                'error' => $request->boolean('auto_close') ? __('app.tabs.all_pinned') : __('app.tabs.too_many'),
            ], 422);
        }

        session(['current_account_id' => $account->getKey()]);
        Setting::set('last_tab_key', $last->key);
        return response()->json([
            'tab' => $this->tabPayload($last),
            'tabs' => $this->tabs->all()->map(fn ($item) => $this->tabPayload($item))->values(),
            'closed_keys' => $closedKeys,
            'closed' => $this->closedPayload(),
            'skipped' => $skipped,
            'iframe_url' => $this->withAppUrl($this->roundcube->messageUrl(
                $account,
                (int) ($last->params['uid'] ?? 0),
                $mailbox,
            )),
        ], 201);
    }

    /**
     * Delete the message of a tab: move it to Trash or remove permanently, then
     * close the tab.
     */
    public function deleteTabMessage(Request $request, string $key, ImapAccountClient $imap)
    {
        $tab = WindowTab::query()->where('key', $key)->first();

        if (!$tab || !$tab->account) {
            return response()->json(['ok' => false], 404);
        }

        $permanent = $request->boolean('permanent');
        $uid = (int) ($tab->params['uid'] ?? 0);
        $folder = (string) ($tab->params['mailbox'] ?? 'INBOX');

        try {
            $ok = $permanent
                ? $imap->deletePermanently($tab->account, $folder, $uid)
                : $imap->delete($tab->account, $folder, $uid);
        } catch (Throwable $e) {
            report($e);
            $ok = false;
        }

        if (!$ok) {
            return response()->json(['ok' => false], 422);
        }

        $this->tabs->close($tab, false);
        $this->tabs->forgetClosedMessage((int) $tab->account_id, $folder, $uid);

        if ((string) Setting::get('last_tab_key', '') === $key) {
            Setting::set('last_tab_key', '');
        }

        try {
            app(\App\Services\Desktop\DesktopActions::class)->pollNow();
        } catch (Throwable) {
            // Counts update on the next poll anyway.
        }

        return response()->json([
            'ok' => true,
            'account_id' => (int) $tab->account_id,
            'tabs' => $this->tabs->all()->map(fn ($item) => $this->tabPayload($item))->values(),
        ]);
    }

    public function closeTab(Request $request, string $key)
    {
        $tab = WindowTab::query()->where('key', $key)->first();
        $accountId = $tab?->account_id;
        $deleted = $request->boolean('deleted');

        if ($tab) {
            $this->tabs->close($tab, !$deleted);

            if ($deleted) {
                $params = (array) $tab->params;
                $this->tabs->forgetClosedMessage(
                    (int) $tab->account_id,
                    (string) ($params['mailbox'] ?? 'INBOX'),
                    (int) ($params['uid'] ?? 0),
                );
            }

            if ((string) Setting::get('last_tab_key', '') === $key) {
                Setting::set('last_tab_key', '');
            }
        }

        return response()->json([
            'tabs' => $this->tabs->all()->map(fn ($item) => $this->tabPayload($item))->values(),
            'closed' => $this->closedPayload(),
            // The mailbox to show when the closed tab was the active one.
            'account_id' => $accountId,
        ]);
    }

    /**
     * Refresh a tab to the message currently shown in it, for prev/next
     * navigation inside the message view. The tab key stays, so the iframe
     * route keeps working; its params follow the new message.
     */
    public function updateTab(Request $request, string $key)
    {
        $tab = WindowTab::query()->where('key', $key)->first();

        if (!$tab) {
            return response()->json(['error' => 'Not found'], 404);
        }

        $data = $request->validate([
            'uid' => ['required', 'integer'],
            'mailbox' => ['nullable', 'string', 'max:190'],
            'subject' => ['nullable', 'string', 'max:255'],
            'sender' => ['nullable', 'string', 'max:255'],
            'sender_email' => ['nullable', 'string', 'max:255'],
            'flagged' => ['nullable', 'boolean'],
            'spam' => ['nullable', 'boolean'],
        ]);

        $params = (array) $tab->params;
        $sameMessage = (int) ($params['uid'] ?? 0) === (int) $data['uid']
            && (string) ($params['mailbox'] ?? 'INBOX') === (string) ($data['mailbox'] ?? 'INBOX');

        if ($sameMessage) {
            $email = strtolower(trim((string) ($data['sender_email'] ?? '')));
            $current = strtolower(trim((string) ($params['sender_email'] ?? '')));
            $changed = false;

            if ($email !== '' && $email !== $current) {
                $params['sender_email'] = $email;
                unset($params['sender_checked_at']);
                $changed = true;
            }

            if ($request->has('flagged')) {
                $flagged = $request->boolean('flagged');
                if ((bool) ($params['flagged'] ?? false) !== $flagged) {
                    $params['flagged'] = $flagged;
                    $changed = true;
                }
            }

            if ($request->has('spam')) {
                $spam = $request->boolean('spam');
                if ((bool) ($params['spam'] ?? false) !== $spam) {
                    $params['spam'] = $spam;
                    $changed = true;
                }
            }

            $subject = \App\Support\MimeText::decode($data['subject'] ?? '');

            if (str_starts_with($subject, 'Roundcube Desktop :: ')) {
                $subject = trim(substr($subject, strlen('Roundcube Desktop :: ')));
            }

            $sender = \App\Support\MimeText::decode($data['sender'] ?? '');
            $title = $subject !== '' ? mb_substr($subject, 0, 80) : null;
            $subtitle = $sender !== '' ? mb_substr($sender, 0, 80) : null;

            // The frame has the real subject/sender even when the list metadata
            // was missing when the tab was first created (fresh installs).
            if ($title !== null && $title !== $tab->title) {
                $tab->title = $title;
                $changed = true;
            }

            if ($subtitle !== null && $subtitle !== $tab->subtitle) {
                $tab->subtitle = $subtitle;
                $changed = true;
            }

            if ($changed) {
                $tab->params = $params;
                $tab->save();
            }

            return response()->json([
                'tab' => $this->tabPayload($tab),
                'tabs' => $this->tabs->all()->map(fn ($item) => $this->tabPayload($item))->values(),
            ]);
        }

        $params['uid'] = (int) $data['uid'];
        $params['mailbox'] = (string) ($data['mailbox'] ?? 'INBOX');

        if ($request->has('flagged')) {
            $params['flagged'] = $request->boolean('flagged');
        }

        if ($request->has('spam')) {
            $params['spam'] = $request->boolean('spam');
        }

        if (!empty($data['sender_email'])) {
            $params['sender_email'] = strtolower($data['sender_email']);
        } else {
            unset($params['sender_email'], $params['sender_checked_at']);
        }

        $subject = \App\Support\MimeText::decode($data['subject'] ?? '');

        // Drop Roundcube's "Roundcube Desktop :: " page-title prefix if present.
        if (str_starts_with($subject, 'Roundcube Desktop :: ')) {
            $subject = trim(substr($subject, strlen('Roundcube Desktop :: ')));
        }

        $sender = \App\Support\MimeText::decode($data['sender'] ?? '');

        // Never replace a real title with the placeholder when the client sends
        // no subject (for example when the page title could not be read).
        $title = $subject !== '' ? mb_substr($subject, 0, 80) : ($tab->title ?: __('app.tabs.no_subject'));

        $tab->forceFill([
            'title' => $title,
            'subtitle' => $sender !== '' ? mb_substr($sender, 0, 80) : $tab->subtitle,
            'params' => $params,
        ])->save();

        return response()->json([
            'tab' => $this->tabPayload($tab),
            'tabs' => $this->tabs->all()->map(fn ($item) => $this->tabPayload($item))->values(),
        ]);
    }

    public function closeOtherTabs(string $key)
    {
        $tab = WindowTab::query()->where('key', $key)->firstOrFail();
        $this->tabs->closeOthers($tab);

        return response()->json([
            'tabs' => $this->tabs->all()->map(fn ($item) => $this->tabPayload($item))->values(),
            'closed' => $this->closedPayload(),
        ]);
    }

    public function togglePin(Request $request, string $key)
    {
        $tab = WindowTab::query()->where('key', $key)->firstOrFail();
        $data = $request->validate([
            'pinned' => ['required', 'boolean'],
        ]);

        $this->tabs->setPinned($tab, (bool) $data['pinned']);

        return response()->json([
            'tab' => $this->tabPayload($tab->fresh()),
            'tabs' => $this->tabs->all()->map(fn ($item) => $this->tabPayload($item))->values(),
        ]);
    }

    public function pinTabs(Request $request)
    {
        $data = $request->validate([
            'keys' => ['required', 'array', 'min:1'],
            'keys.*' => ['string', 'max:190'],
            'pinned' => ['required', 'boolean'],
        ]);

        $pinned = (bool) $data['pinned'];
        $keys = array_values(array_unique(array_map('strval', $data['keys'])));

        WindowTab::query()->whereIn('key', $keys)->get()
            ->each(fn (WindowTab $tab) => $this->tabs->setPinned($tab, $pinned));

        return response()->json([
            'tabs' => $this->tabs->all()->map(fn ($item) => $this->tabPayload($item))->values(),
        ]);
    }

    public function reorderTabs(Request $request)
    {
        $data = $request->validate([
            'keys' => ['required', 'array'],
            'keys.*' => ['string', 'max:190'],
        ]);

        $this->tabs->reorder($data['keys']);

        return response()->json([
            'tabs' => $this->tabs->all()->map(fn ($item) => $this->tabPayload($item))->values(),
        ]);
    }

    /**
     * Forget recently-closed entries for messages deleted in the mailbox view.
     */
    public function forgetClosedMessages(Request $request)
    {
        $data = $request->validate([
            'account_id' => ['required', 'integer'],
            'mailbox' => ['nullable', 'string', 'max:190'],
            'uids' => ['required', 'array', 'min:1'],
            'uids.*' => ['integer'],
        ]);

        $mailbox = (string) ($data['mailbox'] ?? 'INBOX');
        $accountId = (int) $data['account_id'];
        $uids = array_map('intval', $data['uids']);
        $removed = [];

        foreach ($uids as $uid) {
            $this->tabs->forgetClosedMessage($accountId, $mailbox, $uid);
        }

        // A deleted message must not stay open as a tab either.
        WindowTab::query()->where('account_id', $accountId)->get()
            ->each(function ($tab) use ($mailbox, $uids, &$removed) {
                $params = (array) $tab->params;

                if ((string) ($params['mailbox'] ?? 'INBOX') === $mailbox
                    && in_array((int) ($params['uid'] ?? 0), $uids, true)) {
                    $removed[] = $tab->key;
                    $this->tabs->close($tab, false);

                    if ((string) Setting::get('last_tab_key', '') === $tab->key) {
                        Setting::set('last_tab_key', '');
                    }
                }
            });

        return response()->json([
            'closed' => $this->closedPayload(),
            'removed' => $removed,
            'tabs' => $this->tabs->all()->map(fn ($item) => $this->tabPayload($item))->values(),
            'account_id' => $accountId,
        ]);
    }

    /**
     * Clipboard bridge for the webmail iframes (their browser clipboard access
     * is restricted): read and write the system clipboard through Electron.
     */
    public function clipboardRead()
    {
        try {
            return response()->json(['text' => (string) \Native\Desktop\Facades\Clipboard::text()]);
        } catch (Throwable) {
            return response()->json(['text' => '']);
        }
    }

    public function clipboardWrite(Request $request)
    {
        $data = $request->validate(['text' => ['nullable', 'string']]);

        try {
            \Native\Desktop\Facades\Clipboard::text((string) ($data['text'] ?? ''));
        } catch (Throwable) {
            // Clipboard is best effort.
        }

        return response()->noContent();
    }

    public function clipboardImage(Request $request)
    {
        $data = $request->validate(['image' => ['required', 'string']]);

        try {
            if (str_starts_with($data['image'], 'data:image/')) {
                \Native\Desktop\Facades\Clipboard::image($data['image']);
            }
        } catch (Throwable) {
            // Clipboard is best effort.
        }

        return response()->noContent();
    }

    public function restoreTab(Request $request, string $key)
    {
        $closedKeys = [];

        if (!WindowTab::query()->where('key', $key)->exists() && WindowTab::query()->count() >= TabManager::MAX_TABS) {
            if (!$request->boolean('auto_close')) {
                return response()->json(['error' => __('app.tabs.too_many')], 422);
            }

            $closedKeys = $this->closeFirstUnpinnedTabs(1, [$key]);

            if (WindowTab::query()->count() >= TabManager::MAX_TABS) {
                return response()->json(['error' => __('app.tabs.all_pinned')], 422);
            }
        }

        $tab = $this->tabs->restore($key);

        if (!$tab || !$tab->account) {
            return response()->json(['error' => 'not-found'], 404);
        }

        return response()->json([
            'tab' => $this->tabPayload($tab),
            'tabs' => $this->tabs->all()->map(fn ($item) => $this->tabPayload($item))->values(),
            'closed_keys' => $closedKeys,
            'closed' => $this->closedPayload(),
            'iframe_url' => $this->withAppUrl($this->roundcube->messageUrl(
                $tab->account,
                (int) ($tab->params['uid'] ?? 0),
                (string) ($tab->params['mailbox'] ?? 'INBOX'),
            )),
        ]);
    }

    /**
     * Close the oldest unpinned tabs until there is room for the requested new
     * tabs. Returns the keys that were closed.
     *
     * @param  array<int, string>  $excludeKeys
     * @return array<int, string>
     */
    protected function closeFirstUnpinnedTabs(int $neededNew, array $excludeKeys = []): array
    {
        if ($neededNew <= 0) {
            return [];
        }

        $overflow = max(0, WindowTab::query()->count() + $neededNew - TabManager::MAX_TABS);

        if ($overflow <= 0) {
            return [];
        }

        $closed = [];

        foreach ($this->tabs->all() as $tab) {
            if (count($closed) >= $overflow) {
                break;
            }

            if (!empty($tab->params['pinned']) || in_array($tab->key, $excludeKeys, true)) {
                continue;
            }

            $closed[] = $tab->key;
            $this->tabs->close($tab, true);
        }

        return $closed;
    }

    /**
     * URL for opening the tab in a real separate OS window.
     */
    public function openTabWindow(string $key)
    {
        $tab = WindowTab::query()->where('key', $key)->firstOrFail();

        if (!$tab->account) {
            return response()->json(['error' => 'not-found'], 404);
        }

        session(['current_account_id' => $tab->account_id]);
        Setting::set('last_tab_key', $tab->key);

        return response()->json([
            'account_id' => (int) $tab->account_id,
            'url' => $this->withAppUrl($this->roundcube->messageUrl(
                $tab->account,
                (int) ($tab->params['uid'] ?? 0),
                (string) ($tab->params['mailbox'] ?? 'INBOX'),
            )),
        ]);
    }

    /**
     * URL of the sender icon for a tab, or null when the feature is off or the
     * sender is unknown.
     */
    protected function senderIconUrl(WindowTab $tab): ?string
    {
        if (!\App\Models\Setting::bool('tab_sender_icons', true)) {
            return null;
        }

        $email = strtolower(trim((string) ($tab->params['sender_email'] ?? '')));

        // Version marker refetches icons cached by an older build; the email hash
        // makes the URL change when prev/next switches the tab's message.
        // The photo version changes when a cached photo arrives, so the tab
        // refetches its icon instead of keeping the letter avatar it cached.
        $version = $tab->account && $email !== ''
            ? app(\App\Services\Desktop\AvatarCache::class)->version($tab->account, $email)
            : 0;

        return route('desktop.tab.sender_icon', array_filter([
            'key' => $tab->key,
            'v' => 2,
            'e' => $email !== '' ? substr(md5($email), 0, 8) : null,
            'pv' => $version,
        ]));
    }

    /**
     * Sender photo for a tab. The account's Roundcube already resolves Gravatar,
     * custom photos and a letter fallback; the bytes are cached per sender.
     */
    public function previewTab(Request $request, string $key)
    {
        $tab = WindowTab::query()->where('key', $key)->first();

        if (!$tab || !$tab->account || !$tab->account->is_active) {
            abort(404);
        }

        $uid = (int) ($tab->params['uid'] ?? 0);

        if ($uid <= 0) {
            abort(404);
        }

        $url = $this->roundcube->messageUrl(
            $tab->account,
            $uid,
            (string) ($tab->params['mailbox'] ?? 'INBOX'),
        );
        $theme = strtolower((string) $request->query('theme', ''));

        if (in_array($theme, ['dark', 'light'], true)) {
            $url .= '&_desktop_preview_theme=' . $theme;
        }

        $url .= '&_desktop_tab_preview=1';

        return response()->json([
            'url' => $this->withAppUrl($url),
        ]);
    }

    public function senderIcon(string $key)
    {
        $tab = WindowTab::query()->where('key', $key)->first();

        if (!$tab || !$tab->account) {
            abort(404);
        }

        $email = strtolower(trim((string) ($tab->params['sender_email'] ?? '')));

        // A missing sender email is resolved over IMAP. Never block the icon
        // request on that lookup: answer at once with the letter avatar and let
        // the next tab refresh (which reads the stored email) pick up the photo.
        if ($email === '' && !$this->senderLookupTooRecent($tab)) {
            $this->resolveSenderEmailLater($tab);
        }

        // The email view shows the avatar the Gravatar plugin fetched. Read the
        // same cache so the tab shows identical bytes instead of a generated one.
        $photo = $email !== '' ? $this->cachedSenderPhoto($tab, $email) : null;

        if ($photo !== null) {
            return response($photo['data'], 200, [
                'Cache-Control' => 'public, max-age=604800',
                'Content-Type' => $photo['mime'],
            ]);
        }

        $letter = $this->letterAvatarData($tab, $email);

        return response($letter['data'], 200, [
            // Never cache a letter: a Gravatar photo fetched later must take over.
            'Cache-Control' => 'no-store',
            'Content-Type' => $letter['mime'],
        ]);
    }

    protected function cachedSenderPhoto(WindowTab $tab, string $email): ?array
    {
        // Cache only: a missing remote photo is fetched in the background, never here.
        return $tab->account ? app(\App\Services\Desktop\AvatarCache::class)->cachedForEmail($tab->account, $email) : null;
    }

    /**
     * Queue the sender lookup for a tab and back off until it finishes (or
     * fails): the marker doubles as the in-flight guard, so repeated icon
     * requests do not enqueue duplicate IMAP jobs.
     */
    protected function resolveSenderEmailLater(WindowTab $tab): void
    {
        if (!$tab->account) {
            return;
        }

        $this->markSenderLookup($tab);
        \App\Jobs\ResolveTabSenderJob::dispatch((int) $tab->getKey());
    }

    protected function limitText(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : Str::limit(\App\Support\MimeText::decode($value), 80, '…');
    }

    /**
     * @return array{data: string, mime: string}
     */
    /**
     * True when the sender lookup failed recently, so IMAP is not retried on
     * every icon request. Retried after an hour.
     */
    protected function senderLookupTooRecent(WindowTab $tab): bool
    {
        $at = (int) ($tab->params['sender_checked_at'] ?? 0);

        return $at > 0 && (time() - $at) < 3600;
    }

    protected function markSenderLookup(WindowTab $tab): void
    {
        $params = (array) $tab->params;
        $params['sender_checked_at'] = time();
        $tab->forceFill(['params' => $params])->save();
    }

    protected function letterAvatarData(WindowTab $tab, string $email): array
    {
        // Same generated avatar as the mailbox/email view (rc_avatar):
        // same seed colour and initial derived from the email address.
        try {
            $size = (int) app(\App\Services\Desktop\PluginSettings::class)->get('avatars.size', 128);
        } catch (Throwable) {
            $size = 128;
        }

        $name = $email === '' ? trim((string) ($tab->subtitle ?? $tab->account?->name ?? '')) : '';

        return \App\Support\LetterAvatar::make($email, $name, $size);
    }

    /**
     * Testing aid: show a notification for a message chosen in the mailbox.
     */
    public function testNotification(Request $request, \App\Services\Mail\MailNotifier $notifier)
    {
        $data = $request->validate([
            'uid' => ['required', 'integer'],
            'account_id' => ['nullable', 'integer'],
            'mailbox' => ['nullable', 'string', 'max:190'],
            'subject' => ['nullable', 'string', 'max:255'],
            'sender' => ['nullable', 'string', 'max:255'],
            'sender_email' => ['nullable', 'string', 'max:255'],
            'role' => ['nullable', 'string', 'in:from,to'],
            'recipient' => ['nullable', 'string', 'max:255'],
            'recipient_email' => ['nullable', 'string', 'max:255'],
        ]);

        $account = !empty($data['account_id'])
            ? Account::query()->find((int) $data['account_id'])
            : null;
        $account ??= Account::query()->find((int) session('current_account_id'));
        $account ??= Account::query()->active()->orderBy('sort_order')->orderBy('id')->first();

        if (!$account) {
            return response()->noContent();
        }

        $data['sender_email'] = strtolower(trim((string) ($data['sender_email'] ?? '')));
        $data['sender'] = \App\Support\MimeText::decode((string) ($data['sender'] ?? ''));
        $data['subject'] = \App\Support\MimeText::decode((string) ($data['subject'] ?? ''));
        $recipient = \App\Support\MimeText::decode((string) ($data['recipient'] ?? ''));
        $recipientEmail = strtolower(trim((string) ($data['recipient_email'] ?? '')));

        // A Sent message is labelled and illustrated by its recipient.
        if (($data['role'] ?? 'from') === 'to' && ($recipient !== '' || $recipientEmail !== '')) {
            $data['sender'] = $recipient !== '' ? $recipient : $recipientEmail;
            $data['sender_email'] = $recipientEmail !== '' ? $recipientEmail : $data['sender_email'];
        } else {
            $data['role'] = 'from';
        }

        // The context menu does not always know the sender; read the message so
        // the notification uses the same avatar as the list.
        if ($data['sender_email'] === '' || empty($data['sender'])) {
            try {
                $message = app(ImapAccountClient::class)->fetchMessage($account, (int) $data['uid'], (string) ($data['mailbox'] ?? 'INBOX'));
                $froms = $message?->getFrom();
                $from = $froms[0] ?? null;
                $email = strtolower(trim((string) ($from?->mail ?? '')));

                if ($email === '') {
                    $raw = (string) ($message?->getHeaderInfo()->from ?? '');

                    if (preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $raw, $match)) {
                        $email = strtolower($match[0]);
                    }
                }

                $data['sender_email'] = $data['sender_email'] ?: $email;
                $data['sender'] = $data['sender'] ?: \App\Support\MimeText::decode((string) ($from?->personal ?? ''));
                $data['subject'] = $data['subject'] ?: \App\Support\MimeText::decode((string) $message?->getSubject());
            } catch (Throwable) {
                // Keep the provided data.
            }
        }

        $notifier->test($account, $data);

        return response()->noContent();
    }

    public function checkAccount(Account $account)
    {
        try {
            app(\App\Services\Mail\MailActivityLog::class)->log('check.now', [
                'source' => 'ui-account',
                'account_id' => (int) $account->getKey(),
            ]);
        } catch (Throwable) {
            // Logging is best effort.
        }

        PollAccountsJob::dispatch($account->getKey());

        return response()->json([
            'ok' => true,
            'message' => __('app.flash.mail_check_queued_account', ['account' => $account->name]),
        ]);
    }

    public function checkAllMail()
    {
        try {
            app(\App\Services\Mail\MailActivityLog::class)->log('check.now', ['source' => 'ui']);
        } catch (Throwable) {
            // Logging is best effort.
        }

        PollAccountsJob::dispatch();

        return response()->json([
            'ok' => true,
            'message' => __('app.flash.mail_check_queued'),
        ]);
    }

    /**
     * Instantly adjust or recount an account's unread counter after an action
     * in Roundcube (mark read/unread, delete, move), without waiting for the
     * background mail watcher cycle.
     */
    public function adjustUnread(
        Request $request,
        Account $account,
        UnreadPreferences $preferences,
        TrayManager $tray,
        ImapAccountClient $imap,
    ) {
        // Always recount from IMAP instead of trusting client-side deltas:
        // deltas can be based on a stale Roundcube folder count and double
        // count messages already picked up by the background watcher.
        try {
            $unread = $imap->countUnreadNow($account, $preferences->countsAllFolders());
            $account->forceFill([
                'unread_count' => max(0, $unread),
                'last_polled_at' => now(),
                'last_poll_error' => null,
            ])->save();
            Cache::forever('unread_updated_at:' . $account->getKey(), (string) microtime(true));
            $tray->refreshFromAccounts();
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'ok' => false,
                'unread' => (int) $account->unread_count,
                'total' => $this->unreadTotal(),
            ]);
        }

        return response()->json([
            'ok' => true,
            'unread' => (int) $account->fresh()->unread_count,
            'total' => $this->unreadTotal(),
        ]);
    }

    public function status(Request $request, UnreadPreferences $preferences, ProviderIcon $icons, ImapCacheSync $imapCache)
    {
        $accounts = $this->accounts();
        $this->rememberAvatarPriority($request);

        return response()->json([
            'total' => (int) $accounts->where('is_active', true)->where('exclude_from_unread', false)->sum('unread_count'),
            'notifications' => AppNotifications::pull(),
            'scope' => $preferences->scope(),
            'locale' => app(AppLocale::class)->current(),
            'theme' => app(AppTheme::class)->preference(),
            'display' => [
                UnreadPreferences::PLACE_TRAY => $preferences->shows(UnreadPreferences::PLACE_TRAY),
                UnreadPreferences::PLACE_TOOLBAR => $preferences->shows(UnreadPreferences::PLACE_TOOLBAR),
                UnreadPreferences::PLACE_SETTINGS => $preferences->shows(UnreadPreferences::PLACE_SETTINGS),
                UnreadPreferences::PLACE_ACCOUNTS => $preferences->shows(UnreadPreferences::PLACE_ACCOUNTS),
            ],
            // Photo version per open message tab: the shell reloads a tab icon only
            // when its sender's photo arrived since the icon was loaded.
            'tab_icons' => $this->tabIconVersions(),
            'tab_icon_urls' => $this->tabIconUrls(),
            'avatar_progress_enabled' => $showAvatarProgress = Setting::bool('show_avatar_progress', false),
            'avatar_progress' => $showAvatarProgress ? app(AvatarProgress::class)->snapshot() : null,
            'ldap_progress_enabled' => $showLdapProgress = Setting::bool('show_ldap_cache_progress', false),
            'ldap_progress' => $showLdapProgress ? app(LdapCacheProgress::class)->snapshot() : null,
            'imap_progress_enabled' => $showImapProgress = Setting::bool('show_imap_cache_progress', false),
            'imap_progress' => $showImapProgress ? app(ImapCacheProgress::class)->snapshot() : null,
            'accounts' => $accounts->map(function (Account $account) use ($accounts, $icons, $imapCache) {
                $healthy = $account->imapAuthFailed() ? $this->healthyAccountFor($account, $accounts) : null;

                return [
                'id' => $account->getKey(),
                'name' => $account->name,
                'active' => (bool) $account->is_active,
                'unread' => (int) $account->unread_count,
                'icon_ready' => $icons->hasRemoteIcon($account),
                'offline' => $imapCache->isOffline($account),
                'cache_full' => (bool) $account->imap_cache_full,
                'cache_progress' => $account->imap_cache_full && $account->is_active ? $imapCache->accountProgress($account) : null,
                'cache_size' => ($cacheSize = $imapCache->cacheSize($account)),
                'cache_size_formatted' => \App\Services\Desktop\ImapCacheSync::formatBytes($cacheSize),
                'last_poll_error' => $account->last_poll_error,
                'imap_auth_failed' => $account->imapAuthFailed(),
                'edit_url' => $this->imapAuthEditUrl($account, 'mail', ! $account->is_active),
                'auth_redirect_url' => $account->imapAuthFailed()
                    ? ($healthy
                        ? route('desktop.account', ['account' => $healthy])
                        : $this->imapAuthEditUrl($account, 'mail', ! $account->is_active))
                    : null,
                ];
            })->values(),
        ]);
    }

    /**
     * Store the active mailbox/tab context for the avatar worker: the active
     * account, the sender of the active message tab, and the sender emails
     * visible in the account's current mailbox list.
     */
    protected function rememberAvatarPriority(Request $request): void
    {
        $panelKey = (string) $request->query('panel', '');
        $accountId = (int) $request->query('account', 0);
        $tabEmail = '';

        if (str_starts_with($panelKey, 'message:')) {
            $tab = WindowTab::query()->where('key', $panelKey)->first();

            if ($tab) {
                $accountId = (int) $tab->account_id;
                $tabEmail = (string) ($tab->params['sender_email'] ?? '');
            }
        }

        if ($accountId <= 0) {
            $accountId = (int) session('current_account_id', 0);
        }

        $emails = [];

        if ($accountId > 0) {
            $raw = Setting::get('mailbox_state.' . $accountId, '');
            $state = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;

            if (is_array($state) && is_array($state['emails'] ?? null)) {
                $emails = $state['emails'];
            }
        }

        try {
            app(AvatarPriority::class)->setContext($accountId, $emails, $tabEmail);
        } catch (Throwable) {
            // Best effort.
        }
    }

    /**
     * Saved shell position of the avatar progress bar, if any.
     *
     * @return array{left: float, top: float}|null
     */
    protected function avatarProgressPosition(): ?array
    {
        $raw = Setting::get('avatar_progress_position', '');
        $data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;

        if (!is_array($data) || !isset($data['left'], $data['top']) || !is_numeric($data['left']) || !is_numeric($data['top'])) {
            return null;
        }

        $result = ['left' => (float) $data['left'], 'top' => (float) $data['top']];

        if (isset($data['width']) && is_numeric($data['width'])) {
            $result['width'] = (float) $data['width'];
        }

        if (isset($data['height']) && is_numeric($data['height'])) {
            $result['height'] = (float) $data['height'];
        }

        return $result;
    }

    public function saveAvatarProgressPosition(Request $request)
    {
        $data = $request->validate([
            'left' => ['required', 'numeric'],
            'top' => ['required', 'numeric'],
            'width' => ['nullable', 'numeric'],
            'height' => ['nullable', 'numeric'],
        ]);

        $current = $this->avatarProgressPosition() ?? [];
        $payload = [
            'left' => round((float) $data['left'], 1),
            'top' => round((float) $data['top'], 1),
        ];

        if (isset($data['width']) && is_numeric($data['width'])) {
            $payload['width'] = round((float) $data['width'], 1);
        } elseif (isset($current['width'])) {
            $payload['width'] = $current['width'];
        }

        if (isset($data['height']) && is_numeric($data['height'])) {
            $payload['height'] = round((float) $data['height'], 1);
        } elseif (isset($current['height'])) {
            $payload['height'] = $current['height'];
        }

        Setting::set('avatar_progress_position', json_encode($payload));

        return response()->noContent();
    }

    /**
     * Photo version of each open message tab's sender, keyed by tab key. Reads
     * file stats only.
     *
     * @return array<string, int>
     */
    protected function tabIconVersions(): array
    {
        $avatars = app(\App\Services\Desktop\AvatarCache::class);
        $versions = [];

        WindowTab::query()->with('account')->limit(TabManager::MAX_TABS)->get()->each(function (WindowTab $tab) use ($avatars, &$versions) {
            $email = strtolower(trim((string) ($tab->params['sender_email'] ?? '')));

            if ($tab->account && $email !== '') {
                $versions[$tab->key] = $avatars->version($tab->account, $email);
            }
        });

        return $versions;
    }

    /**
     * Sender icon URL for each open message tab (so the shell can restore a
     * missing icon without a tab refresh).
     *
     * @return array<string, string|null>
     */
    protected function tabIconUrls(): array
    {
        $urls = [];

        WindowTab::query()->with('account')->limit(TabManager::MAX_TABS)->get()->each(function (WindowTab $tab) use (&$urls) {
            $icon = $this->senderIconUrl($tab);

            if ($icon !== null) {
                $urls[$tab->key] = $icon;
            }
        });

        return $urls;
    }

    /**
     * Load the account's mailbox in the local Roundcube once so the iframe
     * session is authenticated before a message tab is opened. Message tabs do
     * not pass the desktop token, so they rely on that cookie session.
     */
    protected function warmSession(Account $account): void
    {
        // Warming logs in over IMAP; with a dead server that means several long
        // timeouts. Skip it so the shell and the offline page load immediately.
        if (!$this->imapReachable($account)) {
            return;
        }

        try {
            $base = null;
            $path = '/';

            for ($hop = 0; $hop < 6; $hop++) {
                $url = $base === null ? $this->roundcube->url($account) : $base . $path;
                $response = $this->fetchUrl($url);

                if ($response === null) {
                    return;
                }

                $base ??= (string) preg_replace('#^(https?://[^/]+).*$#', '$1', $url);
                $path = $response['location'] ?? null;

                if ($path === null) {
                    return;
                }
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Fast TCP probe of the account's IMAP server, with a short timeout.
     */
    protected function imapReachable(Account $account): bool
    {
        $host = trim((string) $account->imap_host);

        if ($host === '') {
            return false;
        }

        $remote = ($account->imapScheme() === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . (int) $account->imap_port;
        $context = stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]]);
        $socket = @stream_socket_client($remote, $errno, $errstr, 2, STREAM_CLIENT_CONNECT, $context);

        if ($socket === false) {
            return false;
        }

        @fclose($socket);

        return true;
    }

    /**
     * @return array{location: ?string}|null
     */
    protected function fetchUrl(string $url): ?array
    {
        $context = stream_context_create([
            'http' => ['timeout' => 15, 'ignore_errors' => true, 'follow_location' => 0],
        ]);

        $body = @file_get_contents($url, false, $context);

        if ($body === false || empty($http_response_header)) {
            return null;
        }

        foreach ($http_response_header as $header) {
            if (preg_match('#^Location:\s*(.+)$#i', $header, $match)) {
                return ['location' => trim($match[1])];
            }
        }

        return ['location' => null];
    }

    protected function render(RoundcubeManager $roundcube, Account $account, $accounts)
    {
        if ($account->imapAuthFailed()) {
            $healthy = $this->healthyAccountFor($account, $accounts);

            if ($healthy) {
                return redirect()->route('desktop.account', ['account' => $healthy]);
            }

            return $this->imapAuthFailedRedirect($account);
        }

        try {
            $iframeUrl = $this->mailboxUrl($account);
        } catch (MissingAccountPasswordException $e) {
            return redirect()
                ->route('desktop.accounts.edit', ['account' => $account, 'return' => 'mail', 'reason' => 'password_missing'])
                ->with('roundcube_warning', $e->getMessage());
        } catch (Throwable $e) {
            return $this->errorView($account, $e);
        }

        return $this->shellView($account, $iframeUrl, $accounts);
    }

    protected function shellView(Account $account, string $iframeUrl, $accounts = null, ?WindowTab $activeTab = null)
    {
        $preferences = app(UnreadPreferences::class);
        $accounts ??= $this->accounts();

        return view('desktop.shell', [
            'accounts' => $accounts,
            'currentAccount' => $account,
            'iframeUrl' => $iframeUrl,
            'unreadTotal' => (int) $accounts->where('is_active', true)->where('exclude_from_unread', false)->sum('unread_count'),
            'showToolbarCounter' => $preferences->shows(UnreadPreferences::PLACE_TOOLBAR),
            'showAccountCounts' => $preferences->shows(UnreadPreferences::PLACE_ACCOUNTS),
            'tabs' => $this->tabs->all()->map(fn ($item) => $this->tabPayload($item))->values(),
            'activeTabKey' => $activeTab?->key,
            'closedTabs' => $this->closedPayload(),
            'showAvatarProgress' => Setting::bool('show_avatar_progress', false),
            'avatarProgressPosition' => $this->avatarProgressPosition(),
            'tabPreviewsEnabled' => Setting::bool('tab_previews', true),
            'accountInitialStates' => $accounts->mapWithKeys(function (Account $account) {
                $params = ['account' => $account, 'return' => 'mail', 'reason' => 'imap_auth'];

                if (! $account->is_active) {
                    $params['enable'] = 1;
                }

                return [(string) $account->getKey() => [
                    'unread' => (int) $account->unread_count,
                    'authFailed' => $account->imapAuthFailed(),
                    'editUrl' => route('desktop.accounts.edit', $params),
                ]];
            })->all(),
        ]);
    }

    protected function tabView(WindowTab $tab)
    {
        $account = $tab->account;

        if ($account->imapAuthFailed()) {
            $healthy = $this->healthyAccountFor($account);

            if ($healthy) {
                return redirect()->route('desktop.account', ['account' => $healthy]);
            }

            return $this->imapAuthFailedRedirect($account);
        }

        try {
            $iframeUrl = $this->withAppUrl($this->roundcube->messageUrl(
                $account,
                (int) ($tab->params['uid'] ?? 0),
                (string) ($tab->params['mailbox'] ?? 'INBOX'),
            ));
        } catch (MissingAccountPasswordException $e) {
            return redirect()
                ->route('desktop.accounts.edit', ['account' => $account, 'return' => 'mail', 'reason' => 'password_missing'])
                ->with('roundcube_warning', $e->getMessage());
        } catch (Throwable $e) {
            return $this->errorView($account, $e);
        }

        return $this->shellView($account, $iframeUrl, $this->accounts(), $tab);
    }

    protected function tabPayload(WindowTab $tab): array
    {
        $account = $tab->account;

        return [
            'key' => $tab->key,
            'title' => $tab->title ?: __('app.tabs.no_subject'),
            'subtitle' => $tab->subtitle,
            'folder' => (string) ($tab->params['mailbox'] ?? ''),
            'flagged' => !empty($tab->params['flagged']),
            'spam' => !empty($tab->params['spam']),
            'pinned' => !empty($tab->params['pinned']),
            'account_id' => (int) $tab->account_id,
            'url' => route('desktop.tab', ['key' => $tab->key]),
            'color' => $account ? app(\App\Services\Desktop\AccountColor::class)->display($account) : null,
            'sender_icon' => $this->senderIconUrl($tab),
        ];
    }

    protected function closedPayload(): array
    {
        return collect($this->tabs->closedTabs())
            ->map(fn ($item) => [
                'key' => $item['key'] ?? '',
                'title' => ($item['title'] ?? null) ?: __('app.tabs.no_subject'),
            ])
            ->values()
            ->all();
    }

    protected function withAppUrl(string $url): string
    {
        $origin = 'http://127.0.0.1:' . request()->getPort();

        return $url . (str_contains($url, '?') ? '&' : '?')
            . '_desktop_app_url=' . rawurlencode($origin);
    }

    protected function healthyAccountFor(Account $failed, $accounts = null): ?Account
    {
        $accounts ??= $this->accounts();

        return $accounts
            ->where('is_active', true)
            ->first(fn (Account $candidate) => (int) $candidate->getKey() !== (int) $failed->getKey() && ! $candidate->imapAuthFailed());
    }

    protected function imapAuthEditUrl(Account $account, string $return = 'mail', bool $enable = false): string
    {
        $params = [
            'account' => $account,
            'return' => $return,
            'reason' => 'imap_auth',
        ];

        if ($enable) {
            $params['enable'] = 1;
        }

        return route('desktop.accounts.edit', $params);
    }

    protected function imapAuthFailedResponse(Request $request, Account $account)
    {
        $url = $this->imapAuthEditUrl($account, 'mail', ! $account->is_active);
        $message = __('app.error.imap_auth_failed', ['account' => $account->name]);

        if ($request->header('X-NativePHP-Partial')) {
            return response()->json(['error' => $message, 'redirect' => $url], 422);
        }

        return redirect($url)->with('roundcube_warning', $message);
    }

    protected function imapAuthFailedRedirect(Account $account)
    {
        return redirect($this->imapAuthEditUrl($account, 'mail', ! $account->is_active))
            ->with('roundcube_warning', __('app.error.imap_auth_failed', ['account' => $account->name]));
    }

    protected function errorView(Account $account, Throwable $e)
    {
        report($e);

        return response()->view('desktop.shell-error', [
            'account' => $account,
            'message' => $e->getMessage(),
        ], 500);
    }

    protected function accounts()
    {
        return Account::query()->orderBy('sort_order')->orderBy('id')->get();
    }

    protected function unreadTotal(): int
    {
        return (int) Account::query()->active()->countedUnread()->sum('unread_count');
    }
}
