<?php

namespace App\Services\Desktop;

use App\Models\Setting;
use Native\Desktop\Client\Client;
use Native\Desktop\Facades\App;
use Throwable;

class StartupPreferences
{
    public function runAtStartup(): bool
    {
        try {
            return Setting::bool('run_at_startup', false);
        } catch (Throwable) {
            return false;
        }
    }

    public function startHidden(): bool
    {
        try {
            return Setting::bool('start_hidden', false);
        } catch (Throwable) {
            return false;
        }
    }

    public function applyStartHiddenState(): void
    {
        try {
            app(Client::class)->post('window/start-hidden', [
                'hidden' => $this->startHidden(),
            ]);
        } catch (Throwable) {
            // Web preview has no Electron window API.
        }
    }

    public function applyRunAtStartup(): void
    {
        try {
            App::openAtLogin($this->runAtStartup());
        } catch (Throwable) {
            // OS login-item API is unavailable in the web preview.
        }
    }

    public function applyAll(): void
    {
        $this->applyStartHiddenState();
        $this->applyRunAtStartup();
    }
}
