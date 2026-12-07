<?php

namespace App\Services\Desktop;

class TrayIcon
{
    public function pathFor(int $count): string
    {
        $name = match (true) {
            $count <= 0 => '0',
            $count >= 100 => '100',
            default => (string) $count,
        };

        return public_path('tray/tray-' . $name . '.png');
    }
}
