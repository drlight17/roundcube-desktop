<?php

namespace App\Services\Desktop;

use App\Events\Desktop\CheckAccount;
use App\Events\Desktop\OpenAbout;
use App\Events\Desktop\OpenSettings;
use App\Events\Desktop\ClearLatestNotifications;
use App\Events\Desktop\PollNow;
use App\Events\Desktop\ShowLatestNotification;
use App\Events\Desktop\SwitchAccount;
use App\Events\Desktop\ToggleWindow;
use App\Models\Account;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Native\Desktop\Facades\App;
use Native\Desktop\Facades\Menu;
use Native\Desktop\Facades\MenuBar;
use Throwable;

class TrayManager
{
    protected static bool $created = false;

    public function __construct(
        protected TrayIcon $icons,
        protected UnreadPreferences $preferences,
        protected ?WindowPreferences $windows = null,
    ) {}

    protected function closeToTrayEnabled(): bool
    {
        try {
            return ($this->windows ?? app(WindowPreferences::class))->closeToTray();
        } catch (Throwable) {
            return true;
        }
    }

    public function boot(int $unread): void
    {
        if (!$this->closeToTrayEnabled()) {
            $this->destroyMenuBar($unread);
            self::$created = false;

            return;
        }

        if (self::$created) {
            $this->refresh($unread);

            return;
        }

        $runKey = $this->runKey();

        // NativePHP may call the app boot endpoint more than once (for example
        // after a PHP server restart) and requests may be handled by different
        // PHP workers, so an in-memory flag is not enough to prevent duplicate
        // tray icons. Use a per-Electron-run cache marker instead.
        if (!Cache::add($runKey, true, now()->addDays(30))) {
            self::$created = true;
            $this->refresh($unread);

            return;
        }

        try {
            $showTray = $this->preferences->shows(UnreadPreferences::PLACE_TRAY);

            $this->createMenuBar($unread, $showTray);

            self::$created = true;
        } catch (Throwable $e) {
            Cache::forget($runKey);
            report($e);
        }
    }

    protected function createMenuBar(int $unread, bool $showTray = true): void
    {
        $menu = $this->menu();

        MenuBar::create()
            ->icon($this->icons->pathFor($showTray ? $unread : 0))
            ->label($showTray ? $this->label($unread) : '')
            ->tooltip($showTray ? $this->tooltip($unread) : __('app.tray.tooltip_empty'))
            ->showDockIcon()
            ->onlyShowContextMenu()
            ->withContextMenu($menu);

        $this->rememberTrayFingerprint($unread, $showTray, $menu);

        $this->applyBadge($showTray, $unread);
    }

    protected function destroyMenuBar(int $unread = 0, ?bool $showTray = null): void
    {
        $showTray ??= $this->preferences->shows(UnreadPreferences::PLACE_TRAY);

        try {
            $hadTray = self::$created || Cache::has($this->runKey());

            if ($hadTray) {
                MenuBar::hide();
                Cache::forget($this->runKey());
            }
        } catch (Throwable) {
            // Menu bar or cache may be unavailable.
        }

        $this->applyBadge($showTray, $unread);
    }

    protected function applyBadge(bool $showTray, int $unread): void
    {
        try {
            // Keep Linux taskbar (Unity LauncherEntry) / macOS dock / Windows
            // taskbar badge in sync with the tray icon counter.
            App::badgeCount($showTray ? max(0, $unread) : 0);
        } catch (Throwable) {
            // Badge counts are not available on every platform.
        }
    }

    public function refresh(int $unread): void
    {
        if (!$this->closeToTrayEnabled()) {
            $showTray = $this->preferences->shows(UnreadPreferences::PLACE_TRAY);
            $this->destroyMenuBar($unread, $showTray);
            self::$created = false;

            return;
        }

        if (!self::$created) {
            $this->boot($unread);

            return;
        }

        $showTray = $this->preferences->shows(UnreadPreferences::PLACE_TRAY);

        try {
            // Avoid touching the native tray (and its DBus menu on KDE) while
            // the user is interacting with it; repeated updates make Plasma
            // rebuild/hang the menu.
            $interacted = (int) Cache::get('tray.menu.interacted_at', 0);

            if ($interacted > 0 && time() - $interacted < 30) {
                $this->applyBadge($showTray, $unread);

                return;
            }

            $menu = $this->menu();
            $fingerprint = $this->trayFingerprint($unread, $showTray, $menu);
            $key = $this->trayFingerprintKey();

            if (Cache::get($key) === $fingerprint) {
                $this->applyBadge($showTray, $unread);

                return;
            }

            MenuBar::icon($this->icons->pathFor($showTray ? $unread : 0));
            MenuBar::label($showTray ? $this->label($unread) : '');
            MenuBar::tooltip($showTray ? $this->tooltip($unread) : __('app.tray.tooltip_empty'));
            MenuBar::contextMenu($menu);
            $this->rememberTrayFingerprint($unread, $showTray, $menu);
        } catch (Throwable $e) {
            report($e);
        }

        $this->applyBadge($showTray, $unread);
    }

    protected function trayFingerprint(int $unread, bool $showTray, \Native\Desktop\Menu\Menu $menu): string
    {
        return sha1((string) json_encode([
            'unread' => $unread,
            'showTray' => $showTray,
            'icon' => $this->icons->pathFor($showTray ? $unread : 0),
            'label' => $showTray ? $this->label($unread) : '',
            'tooltip' => $showTray ? $this->tooltip($unread) : __('app.tray.tooltip_empty'),
            'menu' => $menu->toArray(),
        ]));
    }

    protected function rememberTrayFingerprint(int $unread, bool $showTray, \Native\Desktop\Menu\Menu $menu): void
    {
        try {
            Cache::forever($this->trayFingerprintKey(), $this->trayFingerprint($unread, $showTray, $menu));
        } catch (Throwable) {
            // Tray still works without the fingerprint cache.
        }
    }

    protected function trayFingerprintKey(): string
    {
        return $this->runKey() . '.tray.fingerprint';
    }

    public function refreshFromAccounts(): void
    {
        try {
            $unread = (int) Account::query()->active()->countedUnread()->sum('unread_count');
            app(\App\Services\Mail\MailActivityLog::class)->log('tray.refresh', ['unread_total' => $unread]);
            $this->refresh($unread);
        } catch (Throwable $e) {
            report($e);
        }
    }

    protected function menu(): \Native\Desktop\Menu\Menu
    {
        $items = [
            Menu::label(__('app.tray.show_hide'))->event(ToggleWindow::class),
            Menu::separator(),
        ];

        $accounts = [];

        try {
            $showAccountCounts = $this->preferences->shows(UnreadPreferences::PLACE_ACCOUNTS);

            foreach (Account::query()->active()->orderBy('sort_order')->orderBy('id')->get() as $account) {
                $suffix = $showAccountCounts && $account->unread_count > 0 ? ' (' . $account->unread_count . ')' : '';
                $accounts[] = Menu::make(
                    Menu::label(__('app.tray.open_account'))
                        ->id('account:' . $account->getKey())
                        ->event(SwitchAccount::class),
                    Menu::label(__('app.tray.check_account'))
                        ->id('check-account:' . $account->getKey())
                        ->event(CheckAccount::class),
                )->label($account->name . $suffix);
            }
        } catch (Throwable) {
            // The database may not be ready during the very first boot.
        }

        if ($accounts === []) {
            $accounts[] = Menu::label(__('app.tray.no_accounts'))->disabled();
        }

        $items[] = Menu::make(...$accounts)->label(__('app.tray.accounts'));
        $items[] = Menu::label(__('app.tray.check_now'))->event(PollNow::class);

        // Latest stored notification per account, shown again on click.
        $latest = [];

        try {
            $notifier = app(\App\Services\Mail\MailNotifier::class);

            foreach (Account::query()->active()->orderBy('sort_order')->orderBy('id')->get() as $account) {
                $stored = $notifier->latest($account);

                if (!$stored) {
                    continue;
                }

                $latest[] = Menu::label($this->latestNotificationLabel($account, $stored))
                    ->id('notification:' . $account->getKey())
                    ->event(ShowLatestNotification::class);
            }
        } catch (Throwable) {
            // The database may not be ready during the very first boot.
        }

        if ($latest === []) {
            $latest[] = Menu::label(__('app.tray.latest_empty'))->disabled();
        } else {
            $latest[] = Menu::separator();
            $latest[] = Menu::label(__('app.tray.latest_clear'))->event(ClearLatestNotifications::class);
        }

        $items[] = Menu::make(...$latest)->label(__('app.tray.latest'));
        $items[] = Menu::separator();
        $items[] = Menu::label(__('app.tray.settings'))->event(OpenSettings::class);
        $items[] = Menu::label(__('app.tray.about'))->event(OpenAbout::class);
        $items[] = Menu::separator();
        $items[] = Menu::quit(__('app.tray.quit'));

        return Menu::make(...$items);
    }

    /**
     * Tray label for the last notification: the account's email and the
     * cropped message subject.
     *
     * @param  array{title?: string, body?: string}  $stored
     */
    protected function latestNotificationLabel(Account $account, array $stored): string
    {
        $email = trim((string) $account->email) ?: (string) $account->name;

        // The stored body starts with the subject, followed by a preview line.
        $subject = trim((string) strtok((string) ($stored['body'] ?? ''), "\n"));

        if ($subject === '') {
            $subject = (string) ($stored['title'] ?? '');
        }

        $subject = $subject !== '' ? (string) Str::limit($subject, 42, '...') : __('app.tray.latest_empty');

        return $email . ' — ' . $subject;
    }

    protected function runKey(): string
    {
        $secret = (string) env('NATIVEPHP_SECRET', '');

        if ($secret === '') {
            $secret = (string) env('NATIVEPHP_API_URL', '');
        }

        return 'tray.created.' . ($secret !== '' ? hash('sha256', $secret) : 'web');
    }

    protected function label(int $unread): string
    {
        return $unread > 0 ? (string) $unread : '';
    }

    protected function tooltip(int $unread): string
    {
        return $unread > 0
            ? __('app.tray.tooltip', ['count' => $unread])
            : __('app.tray.tooltip_empty');
    }
}
