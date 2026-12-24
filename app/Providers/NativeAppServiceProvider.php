<?php

namespace App\Providers;

use App\Jobs\DetectSmtpSizesJob;
use App\Jobs\MigrateCredentialsToKeytarJob;
use App\Models\Account;
use App\Services\Desktop\AppTheme;
use App\Services\Desktop\DesktopActions;
use App\Services\Desktop\StartupPreferences;
use App\Services\Desktop\UiZoom;
use App\Services\Desktop\WindowPreferences;
use App\Services\Desktop\TrayManager;
use Native\Desktop\Contracts\ProvidesPhpIni;
use Native\Desktop\Enums\SystemThemesEnum;
use Native\Desktop\Facades\System;
use Native\Desktop\Facades\ChildProcess;
use Native\Desktop\Facades\Menu;
use Native\Desktop\Facades\Window;
use Illuminate\Support\Facades\Artisan;
use Throwable;

class NativeAppServiceProvider implements ProvidesPhpIni
{
    public function boot(): void
    {
        $this->ensureDatabaseMigrated();

        try {
            // Blade caches compiled templates by source mtime; files replaced
            // from archives can carry older mtimes, so refresh them on startup.
            Artisan::call('view:clear');
        } catch (Throwable) {
            // View clearing is best effort.
        }

        // Remove the standard Electron application menu; navigation lives in
        // the in-window toolbar and the tray menu.
        Menu::create();

        // Apply close-to-tray first: the window needs to know whether startup
        // hidden should hide to tray or just minimize.
        app(\App\Services\Desktop\WindowPreferences::class)->apply();

        $startup = app(StartupPreferences::class);
        $startup->applyStartHiddenState();
        $startup->applyRunAtStartup();

        try {
            System::theme(SystemThemesEnum::from(app(AppTheme::class)->preference()));
        } catch (Throwable) {
            // Theme API is unavailable outside Electron.
        }

        // NativePHP can boot the app more than once (macOS emits `activate`
        // on launch and on dock clicks). Re-opening an existing hidden window
        // would show it, so only create the main window when it is missing.
        if (! app(DesktopActions::class)->mainWindowExists()) {
            Window::open('main')
                ->showDevTools(false)
                ->title('Roundcube Desktop')
                ->width(1280)
                ->height(860)
                ->minWidth(860)
                ->minHeight(560)
                ->zoomFactor(app(UiZoom::class)->current())
                ->hideMenu()
                ->rememberState();
        }

        try {
            $unread = (int) Account::query()->countedUnread()->sum('unread_count');
        } catch (Throwable) {
            $unread = 0;
        }

        app(TrayManager::class)->boot($unread);
        app(WindowPreferences::class)->apply();

        try {
            $startsInTray = $startup->startHidden() && app(\App\Services\Desktop\WindowPreferences::class)->closeToTray();
            \App\Models\Setting::set('window.hidden', $startsInTray ? '1' : '0');
        } catch (Throwable) {
            // Database may not be ready during first boot.
        }

        try {
            // Keep unread counts and tray badges current between UI refreshes.
            ChildProcess::artisan(['mail:watch', '--interval=5'], 'mail-watch', persistent: true, iniSettings: ['max_execution_time' => '0']);
            // Drain avatar cache markers independently of slow IMAP polls.
            ChildProcess::artisan(['avatars:watch', '--interval=2'], 'avatars-watch', persistent: true, iniSettings: ['max_execution_time' => '0']);
            // Keep LDAP address book snapshots fresh without blocking Roundcube.
            ChildProcess::artisan(['ldap:watch'], 'ldap-watch', persistent: true, iniSettings: ['max_execution_time' => '0']);
            // Check GitHub releases after startup and once an hour afterwards.
            ChildProcess::artisan(['updates:watch'], 'updates-watch', persistent: true, iniSettings: ['max_execution_time' => '0']);
            // Keep IMAP mailbox list/message caches warm for offline access.
            ChildProcess::artisan(['imap:watch'], 'imap-watch', persistent: true, iniSettings: ['max_execution_time' => '0']);
        } catch (Throwable $e) {
            report($e);
        }

        try {
            // Detect SMTP SIZE limits for accounts created before this feature.
            DetectSmtpSizesJob::dispatch();
        } catch (Throwable $e) {
            report($e);
        }

        try {
            // Move legacy encrypted database passwords into the OS keychain.
            MigrateCredentialsToKeytarJob::dispatch();
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Upgrade old config directories even when the application version did not
     * change (NativePHP only migrates when the version changes).
     */
    protected function ensureDatabaseMigrated(): void
    {
        try {
            Artisan::call('migrate', ['--force' => true]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    public function phpIni(): array
    {
        return [
            'memory_limit' => '512M',
            'max_execution_time' => '120',
            'upload_max_filesize' => '256M',
            'post_max_size' => '256M',
            'variables_order' => 'EGPCS',
        ];
    }
}
