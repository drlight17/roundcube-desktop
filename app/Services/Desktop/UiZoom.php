<?php

namespace App\Services\Desktop;

use App\Models\Setting;
use Throwable;

class UiZoom
{
    public const MIN = 0.5;

    public const MAX = 2.0;

    public const STEP = 0.1;

    public function current(): float
    {
        try {
            $zoom = (float) Setting::get('ui_zoom', 1.0);
        } catch (Throwable) {
            $zoom = 1.0;
        }

        return round(max(self::MIN, min(self::MAX, $zoom)), 2);
    }

    public function change(string $direction): float
    {
        $zoom = match ($direction) {
            'in' => $this->current() + self::STEP,
            'out' => $this->current() - self::STEP,
            'reset' => 1.0,
            default => $this->current(),
        };

        $zoom = round(max(self::MIN, min(self::MAX, $zoom)), 2);

        try {
            Setting::set('ui_zoom', (string) $zoom);
        } catch (Throwable) {
            // Keep the in-memory value even if the database is unavailable.
        }

        return $zoom;
    }
}
