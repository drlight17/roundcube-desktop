<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Setting;
use App\Models\WindowTab;
use App\Services\Desktop\AppLocale;
use App\Services\Desktop\AppTheme;
use App\Services\Desktop\ProviderIcon;
use App\Services\Desktop\TabManager;
use App\Services\Desktop\UnreadPreferences;
use App\Services\Imap\ImapAccountClient;
use App\Services\Roundcube\RoundcubeManager;
use Illuminate\Http\Request;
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

        $account = $accounts->firstWhere('id', (int) session('current_account_id')) ?? $accounts->first();

        // Reopen the tab that was active when the app last closed.
        $lastKey = (string) Setting::get('last_tab_key', '');

        if ($lastKey !== '') {
            $tab = WindowTab::query()->where('key', $lastKey)->first();

            if ($tab && $tab->account) {
                return redirect()->route('desktop.tab', ['key' => $tab->key]);
            }

            Setting::set('last_tab_key', '');
        }

        return $this->render($this->roundcube, $account, $accounts);
    }

    /**
     * URL of an account's mailbox view, restored to the folder the user last
     * viewed in that account.
     */
    protected function mailboxUrl(Account $account): string
    {
        $params = ['_task' => 'mail'];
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
        ]);

        Setting::set('mailbox_state.' . $account->getKey(), json_encode([
            'mailbox' => $data['mailbox'],
            'action' => $data['action'] ?? '',
            'uid' => $data['uid'] ?? '',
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
        $this->warmSession($account);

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
        session(['current_account_id' => $account->getKey()]);

        if ($request->header('X-NativePHP-Partial')) {
            return response()->json([
                'iframe_url' => $this->mailboxUrl($account),
            ]);
        }

        return $this->render($this->roundcube, $account, $this->accounts());
    }

    /**
     * Activate a message tab (page load or deep link).
     */
    public function tab(string $key)
    {
        $tab = WindowTab::query()->where('key', $key)->first();

        if (!$tab || !$tab->account) {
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
        ]);

        if (WindowTab::query()->count() >= TabManager::MAX_TABS) {
            return response()->json(['error' => __('app.tabs.too_many')], 422);
        }

        $mailbox = (string) ($data['mailbox'] ?? 'INBOX');
        $subject = $data['subject'] ?? null;
        $sender = $data['sender'] ?? null;
        $senderEmail = $data['sender_email'] ?? null;

        if ($subject === null || $subject === '' || $senderEmail === null) {
            try {
                $message = $imap->fetchMessage($account, (int) $data['uid'], $mailbox);
                $subject = $subject ?: $message?->getSubject();
                $froms = $message?->getFrom();
                $from = $froms[0] ?? null;
                $sender = $sender ?: (string) ($from?->personal ?? '');
                $senderEmail = $senderEmail ?: (string) ($from?->mail ?? '');
            } catch (Throwable) {
                // A tab title is optional.
            }
        }

        $tab = $this->tabs->openMessage($account, (int) $data['uid'], $mailbox, $subject, $sender, $senderEmail);
        session(['current_account_id' => $account->getKey()]);
        Setting::set('last_tab_key', $tab->key);
        $this->warmSession($account);

        return response()->json([
            'tab' => $this->tabPayload($tab),
            'tabs' => $this->tabs->all()->map(fn ($item) => $this->tabPayload($item))->values(),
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
        ]);

        $remaining = max(0, TabManager::MAX_TABS - WindowTab::query()->count());

        $mailbox = (string) ($data['mailbox'] ?? 'INBOX');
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

            if ($subject === null || $subject === '' || $senderEmail === null) {
                try {
                    $fetched = $imap->fetchMessage($account, $uid, $mailbox);
                    $subject = $subject ?: $fetched?->getSubject();
                    $froms = $fetched?->getFrom();
                    $from = $froms[0] ?? null;
                    $sender = $sender ?: (string) ($from?->personal ?? '');
                    $senderEmail = $senderEmail ?: (string) ($from?->mail ?? '');
                } catch (Throwable) {
                    // A tab title is optional.
                }
            }

            $last = $this->tabs->openMessage($account, $uid, $mailbox, $subject, $sender, $senderEmail);

            if (!$exists) {
                $remaining--;
            }
        }

        if ($last === null) {
            return response()->json(['error' => __('app.tabs.too_many')], 422);
        }

        session(['current_account_id' => $account->getKey()]);
        Setting::set('last_tab_key', $last->key);
        $this->warmSession($account);

        return response()->json([
            'tab' => $this->tabPayload($last),
            'tabs' => $this->tabs->all()->map(fn ($item) => $this->tabPayload($item))->values(),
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

        $this->tabs->close($tab);

        if ((string) Setting::get('last_tab_key', '') === $key) {
            Setting::set('last_tab_key', '');
        }

        try {
            app(\App\Services\Desktop\DesktopActions::class)->pollNow();
        } catch (Throwable) {
            // Counts update on the next poll anyway.
        }

        return response()->json(['ok' => true]);
    }

    public function closeTab(string $key)
    {
        $tab = WindowTab::query()->where('key', $key)->first();
        $accountId = $tab?->account_id;

        if ($tab) {
            $this->tabs->close($tab);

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
        ]);

        $params = (array) $tab->params;
        $sameMessage = (int) ($params['uid'] ?? 0) === (int) $data['uid']
            && (string) ($params['mailbox'] ?? 'INBOX') === (string) ($data['mailbox'] ?? 'INBOX');

        if ($sameMessage) {
            $email = strtolower(trim((string) ($data['sender_email'] ?? '')));
            $current = strtolower(trim((string) ($params['sender_email'] ?? '')));

            if ($email !== '' && $email !== $current) {
                $params['sender_email'] = $email;
                unset($params['sender_checked_at']);
                $tab->forceFill(['params' => $params])->save();
            }

            return response()->json([
                'tab' => $this->tabPayload($tab),
                'tabs' => $this->tabs->all()->map(fn ($item) => $this->tabPayload($item))->values(),
            ]);
        }

        $params['uid'] = (int) $data['uid'];
        $params['mailbox'] = (string) ($data['mailbox'] ?? 'INBOX');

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

    public function restoreTab(string $key)
    {
        $tab = $this->tabs->restore($key);

        if (!$tab || !$tab->account) {
            return response()->json(['error' => 'not-found'], 404);
        }

        return response()->json([
            'tab' => $this->tabPayload($tab),
            'tabs' => $this->tabs->all()->map(fn ($item) => $this->tabPayload($item))->values(),
            'closed' => $this->closedPayload(),
            'iframe_url' => $this->withAppUrl($this->roundcube->messageUrl(
                $tab->account,
                (int) ($tab->params['uid'] ?? 0),
                (string) ($tab->params['mailbox'] ?? 'INBOX'),
            )),
        ]);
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
        $this->warmSession($tab->account);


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
        return route('desktop.tab.sender_icon', array_filter([
            'key' => $tab->key,
            'v' => 2,
            'e' => $email !== '' ? substr(md5($email), 0, 8) : null,
        ]));
    }

    /**
     * Sender photo for a tab. The account's Roundcube already resolves Gravatar,
     * custom photos and a letter fallback; the bytes are cached per sender.
     */
    public function senderIcon(string $key)
    {
        $tab = WindowTab::query()->where('key', $key)->first();

        if (!$tab || !$tab->account) {
            abort(404);
        }

        $email = strtolower(trim((string) ($tab->params['sender_email'] ?? '')));

        if ($email === '' && !$this->senderLookupTooRecent($tab)) {
            $email = $this->resolveSenderEmail($tab);

            if ($email === '') {
                $this->markSenderLookup($tab);
            }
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
        return $tab->account ? app(\App\Services\Desktop\AvatarCache::class)->forEmail($tab->account, $email) : null;
    }

    /**
     * Read the sender email from the message once, then store it on the tab so
     * later icon requests skip IMAP. Used for tabs created before the email was
     * captured at open time.
     */
    protected function resolveSenderEmail(WindowTab $tab): string
    {
        if (!$tab->account) {
            return '';
        }

        $mailbox = (string) ($tab->params['mailbox'] ?? 'INBOX');

        try {
            $message = app(ImapAccountClient::class)->fetchMessage($tab->account, (int) ($tab->params['uid'] ?? 0), $mailbox);
            $froms = $message?->getFrom();
            $from = $froms[0] ?? null;
            $email = strtolower(trim((string) ($from?->mail ?? '')));
            $name = trim((string) ($from?->personal ?? ''));

            if ($email !== '') {
                $params = (array) $tab->params;
                $params['sender_email'] = $email;
                $tab->forceFill([
                    'params' => $params,
                    'subtitle' => $tab->subtitle ?: $this->limitText($name),
                ])->save();
            }

            return $email;
        } catch (Throwable) {
            return '';
        }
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
        // Match the letter and colour the mailbox view renders for the same
        // sender, so a tab without a photo does not look like a different person.
        $name = trim((string) ($tab->subtitle ?? ''));
        $label = $name !== '' ? $name : ($email !== '' ? $email : (string) ($tab->account?->name ?? ''));
        $letter = mb_strtoupper(mb_substr($label !== '' ? $label : '?', 0, 1, 'UTF-8'), 'UTF-8');
        $letter = $letter !== '' ? $letter : '?';
        [$red, $green, $blue] = $this->avatarColor($email !== '' ? $email : $name);

        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="48" height="48" viewBox="0 0 48 48">'
            . '<circle cx="24" cy="24" r="24" fill="rgb(' . $red . ',' . $green . ',' . $blue . ')"/>'
            . '<text x="24" y="32" text-anchor="middle" font-family="Arial, sans-serif" font-size="22" font-weight="700" fill="#fff">'
            . htmlspecialchars($letter, ENT_QUOTES, 'UTF-8')
            . '</text></svg>';

        return ['data' => $svg, 'mime' => 'image/svg+xml'];
    }

    /**
     * Same stable colour derivation as the desktop_avatars plugin.
     *
     * @return array{0:int,1:int,2:int}
     */
    protected function avatarColor(string $seed): array
    {
        $hash = sha1(mb_strtolower(trim($seed), 'UTF-8'));
        $hue = hexdec(substr($hash, 0, 6)) / 0xFFFFFF;
        $saturation = 0.58;
        $value = 0.72;
        $h = $hue * 6;
        $i = (int) floor($h);
        $f = $h - $i;
        $p = $value * (1 - $saturation);
        $q = $value * (1 - $f * $saturation);
        $t = $value * (1 - (1 - $f) * $saturation);

        [$r, $g, $b] = match ($i % 6) {
            0 => [$value, $t, $p],
            1 => [$q, $value, $p],
            2 => [$p, $value, $t],
            3 => [$p, $q, $value],
            4 => [$t, $p, $value],
            default => [$value, $p, $q],
        };

        return [(int) round($r * 255), (int) round($g * 255), (int) round($b * 255)];
    }

    /**
     * Testing aid: show a notification for a message chosen in the mailbox.
     */
    public function testNotification(Request $request, \App\Services\Mail\MailNotifier $notifier)
    {
        $data = $request->validate([
            'uid' => ['required', 'integer'],
            'mailbox' => ['nullable', 'string', 'max:190'],
            'subject' => ['nullable', 'string', 'max:255'],
            'sender' => ['nullable', 'string', 'max:255'],
            'sender_email' => ['nullable', 'string', 'max:255'],
        ]);

        $account = Account::query()->find((int) session('current_account_id'));

        if (!$account) {
            return response()->noContent();
        }

        $data['sender_email'] = strtolower(trim((string) ($data['sender_email'] ?? '')));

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

    public function status(UnreadPreferences $preferences, ProviderIcon $icons)
    {
        $accounts = $this->accounts();

        return response()->json([
            'total' => (int) $accounts->where('exclude_from_unread', false)->sum('unread_count'),
            'scope' => $preferences->scope(),
            'locale' => app(AppLocale::class)->current(),
            'theme' => app(AppTheme::class)->preference(),
            'display' => [
                UnreadPreferences::PLACE_TRAY => $preferences->shows(UnreadPreferences::PLACE_TRAY),
                UnreadPreferences::PLACE_TOOLBAR => $preferences->shows(UnreadPreferences::PLACE_TOOLBAR),
                UnreadPreferences::PLACE_SETTINGS => $preferences->shows(UnreadPreferences::PLACE_SETTINGS),
                UnreadPreferences::PLACE_ACCOUNTS => $preferences->shows(UnreadPreferences::PLACE_ACCOUNTS),
            ],
            'accounts' => $accounts->map(fn (Account $account) => [
                'id' => $account->getKey(),
                'name' => $account->name,
                'unread' => (int) $account->unread_count,
                'icon_ready' => $icons->hasRemoteIcon($account),
            ])->values(),
        ]);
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
        try {
            $iframeUrl = $this->mailboxUrl($account);
        } catch (Throwable $e) {
            return $this->errorView($account, $e);
        }

        $this->warmSession($account);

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
            'unreadTotal' => (int) $accounts->where('exclude_from_unread', false)->sum('unread_count'),
            'showToolbarCounter' => $preferences->shows(UnreadPreferences::PLACE_TOOLBAR),
            'showAccountCounts' => $preferences->shows(UnreadPreferences::PLACE_ACCOUNTS),
            'tabs' => $this->tabs->all()->map(fn ($item) => $this->tabPayload($item))->values(),
            'activeTabKey' => $activeTab?->key,
            'closedTabs' => $this->closedPayload(),
        ]);
    }

    protected function tabView(WindowTab $tab)
    {
        $account = $tab->account;

        try {
            $iframeUrl = $this->withAppUrl($this->roundcube->messageUrl(
                $account,
                (int) ($tab->params['uid'] ?? 0),
                (string) ($tab->params['mailbox'] ?? 'INBOX'),
            ));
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
        return (int) Account::query()->countedUnread()->sum('unread_count');
    }
}
