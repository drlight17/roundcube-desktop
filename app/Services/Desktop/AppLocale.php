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

    public function current(): string
    {
        try {
            $locale = (string) Setting::get('app_locale', 'en');
        } catch (Throwable) {
            $locale = 'en';
        }

        return array_key_exists($locale, self::SUPPORTED) ? $locale : 'en';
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
