<?php

namespace App\Services\Desktop;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

class AppNotifications
{
    protected const KEY = 'app.notifications.pending';

    /**
     * Queue an internal toast notification for the shell/status poller.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function push(string $message, string $type = 'warning', array $payload = []): void
    {
        try {
            $lock = Cache::lock('app.notifications.lock', 3);

            $lock->block(2, function () use ($message, $type, $payload) {
                $items = Cache::get(self::KEY, []);

                if (!is_array($items)) {
                    $items = [];
                }

                $items[] = array_merge([
                    'id' => (string) Str::uuid(),
                    'message' => $message,
                    'type' => $type,
                    'created_at' => now()->toIso8601String(),
                ], $payload);

                Cache::put(self::KEY, array_slice($items, -10), now()->addDay());
            });
        } catch (Throwable) {
            // Notifications are best effort.
        }
    }

    /**
     * Pull and clear pending internal notifications for the active UI.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function pull(): array
    {
        try {
            $items = Cache::get(self::KEY, []);

            if (!is_array($items) || $items === []) {
                return [];
            }

            $lock = Cache::lock('app.notifications.lock', 3);

            $lock->block(2, function () use (&$items) {
                $items = Cache::get(self::KEY, []);

                if (!is_array($items)) {
                    $items = [];
                }

                Cache::forget(self::KEY);
            });

            return array_values(array_filter($items, fn ($item) => is_array($item) && isset($item['message'])));
        } catch (Throwable) {
            return [];
        }
    }
}
