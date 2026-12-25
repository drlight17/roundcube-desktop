<?php

namespace App\Providers;

use App\Events\Desktop\OpenAbout;
use App\Events\Desktop\OpenSettings;
use App\Events\Desktop\OpenSetup;
use App\Events\Desktop\ClearLatestNotifications;
use App\Events\Desktop\CheckAccount;
use App\Events\Desktop\PollNow;
use App\Events\Desktop\ShowLatestNotification;
use App\Events\Desktop\SwitchAccount;
use App\Events\Desktop\ToggleWindow;
use App\Events\Notifications\MailNotificationClicked;
use Native\Desktop\Events\Notifications\NotificationActionClicked;
use App\Models\Account;
use App\Models\Setting;
use App\Services\Desktop\AppLocale;
use App\Services\Desktop\DesktopActions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Native\Desktop\Events\MenuBar\MenuBarClicked;
use Native\Desktop\Events\MenuBar\MenuBarRightClicked;
use Native\Desktop\Events\Windows\WindowHidden;
use Native\Desktop\Events\Windows\WindowShown;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(
            \Native\Desktop\Contracts\QueueWorker::class,
            \App\Services\Desktop\QueueWorker::class,
        );
    }

    public function boot(): void
    {
        app(AppLocale::class)->apply();

        Event::listen(MenuBarClicked::class, function (MenuBarClicked $event) {
            try {
                Cache::put('tray.menu.interacted_at', time(), now()->addMinutes(5));
            } catch (Throwable) {
            }

            // The patched Electron tray sets this flag on Linux/Windows.
            if (($event->position['desktopToggle'] ?? false) !== true) {
                return;
            }

            app(DesktopActions::class)->toggleMainWindow();
        });

        Event::listen(MenuBarRightClicked::class, function () {
            try {
                Cache::put('tray.menu.interacted_at', time(), now()->addMinutes(5));
            } catch (Throwable) {
            }
        });

        Event::listen(ToggleWindow::class, fn () => app(DesktopActions::class)->toggleMainWindow());

        Event::listen(SwitchAccount::class, function (SwitchAccount $event) {
            $id = $event->item['id'] ?? null;

            if (!is_string($id) || !str_starts_with($id, 'account:')) {
                return;
            }

            $account = Account::query()->find((int) substr($id, 8));

            if ($account) {
                app(DesktopActions::class)->openAccount($account);
            }
        });

        Event::listen(OpenSettings::class, fn () => app(DesktopActions::class)->openSettings());
        Event::listen(OpenAbout::class, fn () => app(DesktopActions::class)->openAbout());
        Event::listen(OpenSetup::class, fn () => app(DesktopActions::class)->openSetup());
        Event::listen(PollNow::class, fn () => app(DesktopActions::class)->checkMailNow());
        Event::listen(CheckAccount::class, function (CheckAccount $event) {
            $id = $event->item['id'] ?? null;

            if (!is_string($id) || !str_starts_with($id, 'check-account:')) {
                return;
            }

            app(DesktopActions::class)->checkAccountMailNow((int) substr($id, 14));
        });
        Event::listen(ClearLatestNotifications::class, fn () => app(DesktopActions::class)->clearLatestNotifications());
        Event::listen(ShowLatestNotification::class, function (ShowLatestNotification $event) {
            $id = $event->item['id'] ?? null;

            if (!is_string($id) || !str_starts_with($id, 'notification:')) {
                return;
            }

            $account = Account::query()->find((int) substr($id, 13));

            if (!$account) {
                return;
            }

            $notifier = app(\App\Services\Mail\MailNotifier::class);
            $latest = $notifier->latest($account);

            if ($latest) {
                $notifier->showStored($latest);
            }
        });

        Event::listen(MailNotificationClicked::class, function (MailNotificationClicked $event) {
            app(DesktopActions::class)->openMessageReference($event->reference);
        });

        // Notification buttons arrive as the base NotificationActionClicked event
        // (Electron names it, not the app), so listen on that and ignore others.
        Event::listen(NotificationActionClicked::class, function (NotificationActionClicked $event) {
            app(DesktopActions::class)->runMailNotificationAction($event->reference, $event->index);
        });

        Event::listen(WindowHidden::class, function (WindowHidden $event) {
            if ($event->id === 'main') {
                $this->rememberWindowVisibility(true);
            }
        });

        Event::listen(WindowShown::class, function (WindowShown $event) {
            if ($event->id === 'main') {
                $this->rememberWindowVisibility(false);
            }
        });
    }

    protected function rememberWindowVisibility(bool $hidden): void
    {
        try {
            Setting::set('window.hidden', $hidden ? '1' : '0');
        } catch (\Throwable) {
            // The database may not be available during the first native boot.
        }
    }
}
