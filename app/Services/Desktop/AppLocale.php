<?php

namespace App\Services\Desktop;

use App\Models\Setting;
use Throwable;

class AppLocale
{
    public const SUPPORTED = [
        'en' => 'English',
        'ru' => 'Русский',
    ];

    public const SYSTEM = 'system';

    /**
     * Options for the language select, including automatic detection.
     *
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [self::SYSTEM => __('app.system_language')] + self::SUPPORTED;
    }

    public function current(): string
    {
        try {
            $locale = (string) Setting::get('app_locale', 'en');
        } catch (Throwable) {
            $locale = 'en';
        }

        if ($locale === self::SYSTEM) {
            $locale = $this->detect();
        }

        return array_key_exists($locale, self::SUPPORTED) ? $locale : 'en';
    }

    /**
     * Best guess of the operating system language.
     */
    public function detect(): string
    {
        $candidates = [];

        // Never call the Electron API while running an artisan command: startup
        // commands like `artisan optimize` are executed with spawnSync from the
        // Electron main thread, so an HTTP callback to the API would deadlock.
        if (!app()->runningInConsole()) {
            try {
                $candidates[] = \Native\Desktop\Facades\App::getLocale();
            } catch (Throwable) {
                // Not available outside the desktop runtime.
            }
        }

        foreach (['LC_ALL', 'LC_MESSAGES', 'LANG'] as $name) {
            $value = getenv($name);

            if (is_string($value) && $value !== '') {
                $candidates[] = $value;
            }
        }

        foreach ($candidates as $candidate) {
            $code = strtolower(substr((string) $candidate, 0, 2));

            if (array_key_exists($code, self::SUPPORTED)) {
                return $code;
            }
        }

        return 'en';
    }

    public function apply(): void
    {
        app()->setLocale($this->current());
    }

    public function roundcubeLocale(): string
    {
        return match ($this->current()) {
            'ru' => 'ru_RU',
            default => 'en_US',
        };
    }
}
