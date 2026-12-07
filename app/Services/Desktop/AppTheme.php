<?php

namespace App\Services\Desktop;

use App\Models\Setting;
use Throwable;

class AppTheme
{
    public const SYSTEM = 'system';

    public const LIGHT = 'light';

    public const DARK = 'dark';

    public const SUPPORTED = [
        self::SYSTEM => 'System',
        self::LIGHT => 'Light',
        self::DARK => 'Dark',
    ];

    public function preference(): string
    {
        try {
            $theme = (string) Setting::get('app_theme', self::SYSTEM);
        } catch (Throwable) {
            $theme = self::SYSTEM;
        }

        return array_key_exists($theme, self::SUPPORTED) ? $theme : self::SYSTEM;
    }

    public function roundcubeMode(): string
    {
        return in_array($this->preference(), [self::LIGHT, self::DARK], true)
            ? $this->preference()
            : self::SYSTEM;
    }
}
