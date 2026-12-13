<?php

namespace App\Services\Desktop;

class TrayIcon
{
    public function pathFor(int $count, ?string $osFamily = null): string
    {
        // macOS menu bar icons must be template images. A coloured icon
        // disappears against the light menu bar, and the count is shown next
        // to the icon as a title instead of inside the image.
        if (($osFamily ?? PHP_OS_FAMILY) === 'Darwin') {
            return public_path('tray/trayTemplate.png');
        }

        $name = match (true) {
            $count <= 0 => '0',
            $count >= 100 => '100',
            default => (string) $count,
        };

        return public_path('tray/tray-' . $name . '.png');
    }
}
