<?php

namespace App\Providers;

use App\Models\Account;
use App\Services\Desktop\TrayManager;
use Native\Desktop\Contracts\ProvidesPhpIni;
use Native\Desktop\Facades\Menu;
use Native\Desktop\Facades\Window;
use Throwable;

class NativeAppServiceProvider implements ProvidesPhpIni
{
    public function boot(): void
    {
        Menu::default();

        try {
            Window::get('main');
            Window::show('main');
        } catch (Throwable) {
            Window::open('main')
                ->title('Roundcube Desktop')
                ->width(1280)
                ->height(860)
                ->minWidth(860)
                ->minHeight(560)
                ->rememberState();
        }

        try {
            $unread = (int) Account::query()->sum('unread_count');
        } catch (Throwable) {
            $unread = 0;
        }

        app(TrayManager::class)->boot($unread);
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
