<?php

namespace App\Providers;

use App\Models\Account;
use App\Services\Desktop\AppTheme;
use App\Services\Desktop\UiZoom;
use App\Services\Desktop\WindowPreferences;
use App\Services\Desktop\TrayManager;
use Native\Desktop\Contracts\ProvidesPhpIni;
use Native\Desktop\Enums\SystemThemesEnum;
use Native\Desktop\Facades\System;
use Native\Desktop\Facades\ChildProcess;
use Native\Desktop\Facades\Menu;
use Native\Desktop\Facades\Window;
use Throwable;

class NativeAppServiceProvider implements ProvidesPhpIni
{
    public function boot(): void
    {
        // Remove the standard Electron application menu; navigation lives in
        // the in-window toolbar and the tray menu.
        Menu::create();

        try {
            System::theme(SystemThemesEnum::from(app(AppTheme::class)->preference()));
        } catch (Throwable) {
            // Theme API is unavailable outside Electron.
        }

        Window::open('main')
            ->title('Roundcube Desktop')
            ->width(1280)
            ->height(860)
            ->minWidth(860)
            ->minHeight(560)
            ->zoomFactor(app(UiZoom::class)->current())
            ->hideMenu()
            ->rememberState();

        try {
            $unread = (int) Account::query()->sum('unread_count');
        } catch (Throwable) {
            $unread = 0;
        }

        app(TrayManager::class)->boot($unread);
        app(WindowPreferences::class)->apply();

        try {
            // Keep unread counts and tray badges current between UI refreshes.
            ChildProcess::artisan(['mail:watch', '--interval=15'], 'mail-watch', persistent: true);
        } catch (Throwable $e) {
            report($e);
        }
    }

    public function phpIni(): array
    {
        return [
            'memory_limit' => '512M',
            'max_execution_time' => '120',
            'variables_order' => 'EGPCS',
        ];
    }
}
