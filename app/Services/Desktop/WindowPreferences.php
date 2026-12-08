<?php

namespace App\Services\Desktop;

use App\Models\Setting;
use Native\Desktop\Client\Client;
use Throwable;

class WindowPreferences
{
    public function closeToTray(): bool
    {
        try {
            return Setting::bool('close_to_tray', true);
        } catch (Throwable) {
            return true;
        }
    }

    public function apply(): void
    {
        try {
            app(Client::class)->post('window/close-to-tray', [
                'enabled' => $this->closeToTray(),
            ]);
        } catch (Throwable) {
            // Web preview has no Electron window API.
        }
    }
}
