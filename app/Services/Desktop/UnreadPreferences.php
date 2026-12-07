<?php

namespace App\Services\Desktop;

use App\Models\Setting;
use Throwable;

class UnreadPreferences
{
    public const PLACE_TRAY = 'tray';

    public const PLACE_TOOLBAR = 'toolbar';

    public const PLACE_SETTINGS = 'settings';

    public const PLACE_ACCOUNTS = 'accounts';

    public const PLACES = [
        self::PLACE_TRAY => 'Tray icon',
        self::PLACE_TOOLBAR => 'Toolbar',
        self::PLACE_SETTINGS => 'Settings account menu',
        self::PLACE_ACCOUNTS => 'Accounts (in brackets)',
    ];

    public function scope(): string
    {
        try {
            return Setting::get('unread_scope', 'all') === 'inbox' ? 'inbox' : 'all';
        } catch (Throwable) {
            return 'all';
        }
    }

    public function countsAllFolders(): bool
    {
        return $this->scope() === 'all';
    }

    /**
     * @return array<int, string>
     */
    public function displays(): array
    {
        try {
            $raw = Setting::get('unread_display');

            if ($raw === null) {
                return array_keys(self::PLACES);
            }

            $decoded = json_decode((string) $raw, true);

            if (!is_array($decoded)) {
                return array_keys(self::PLACES);
            }

            return array_values(array_intersect(array_keys(self::PLACES), $decoded));
        } catch (Throwable) {
            return array_keys(self::PLACES);
        }
    }

    public function shows(string $place): bool
    {
        return in_array($place, $this->displays(), true);
    }
}
