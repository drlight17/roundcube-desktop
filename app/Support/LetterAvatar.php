<?php

namespace App\Support;

/**
 * Mirrors the Roundcube desktop_avatars plugin's generated letter avatar
 * (same seed colour, initial, font and layout) so tabs, notifications and the
 * mailbox/email view show the same image.
 */
class LetterAvatar
{
    /**
     * @return array{data: string, mime: string}
     */
    public static function make(string $email, string $name, int $size = 128): array
    {
        $size = max(32, min(512, $size));
        $email = trim($email);
        $name = trim($name);

        $seed = $email !== '' ? $email : $name;
        $label = $name !== '' ? $name : $email;
        $letter = self::initial($label);
        [$r, $g, $b] = self::color($seed);

        $png = self::renderPng($size, $r, $g, $b, $letter);

        if ($png !== null) {
            return ['data' => $png, 'mime' => 'image/png'];
        }

        return ['data' => self::renderSvg($size, $r, $g, $b, $letter), 'mime' => 'image/svg+xml'];
    }

    protected static function initial(string $value): string
    {
        $value = trim($value);

        if ($value === '') {
            return '';
        }

        return mb_strtoupper(mb_substr($value, 0, 1, 'UTF-8'), 'UTF-8');
    }

    /**
     * @return array{0:int,1:int,2:int}
     */
    protected static function color(string $seed): array
    {
        $hash = sha1(mb_strtolower(trim($seed), 'UTF-8'));
        $hue = hexdec(substr($hash, 0, 6)) / 0xFFFFFF;
        $saturation = 0.58;
        $value = 0.72;

        $h = $hue * 6;
        $i = (int) floor($h);
        $f = $h - $i;
        $p = $value * (1 - $saturation);
        $q = $value * (1 - $f * $saturation);
        $t = $value * (1 - (1 - $f) * $saturation);

        [$r, $g, $b] = match ($i % 6) {
            0 => [$value, $t, $p],
            1 => [$q, $value, $p],
            2 => [$p, $value, $t],
            3 => [$p, $q, $value],
            4 => [$t, $p, $value],
            default => [$value, $p, $q],
        };

        return [(int) round($r * 255), (int) round($g * 255), (int) round($b * 255)];
    }

    protected static function fontPath(): string
    {
        $relative = 'roundcube/roundcubemail-' . \App\Services\Roundcube\RoundcubeInstaller::VERSION . '/plugins/desktop_avatars/fonts/DejaVuSans-Bold.ttf';

        try {
            $extras = app(\App\Services\Roundcube\AppPaths::class)->extrasRoot();
            $packaged = $extras . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);

            if (is_file($packaged)) {
                return $packaged;
            }
        } catch (\Throwable) {
            // Fall through to the project-tree path used in development.
        }

        return base_path('extras/' . $relative);
    }

    protected static function renderPng(int $size, int $r, int $g, int $b, string $letter): ?string
    {
        if (function_exists('imagecreatetruecolor')) {
            $image = imagecreatetruecolor($size, $size);

            if ($image === false) {
                return null;
            }

            imagealphablending($image, false);
            imagesavealpha($image, true);
            $transparent = imagecolorallocatealpha($image, 0, 0, 0, 127);
            imagefill($image, 0, 0, $transparent);
            imagealphablending($image, true);

            $background = imagecolorallocate($image, $r, $g, $b);
            imagefilledellipse($image, (int) ($size / 2), (int) ($size / 2), $size, $size, $background);

            $white = imagecolorallocate($image, 255, 255, 255);
            $font = self::fontPath();
            $fontSize = (int) round($size * 0.46);

            if (is_file($font) && function_exists('imagettftext')) {
                $box = imagettfbbox($fontSize, 0, $font, $letter);
                $width = abs($box[2] - $box[0]);
                $height = abs($box[7] - $box[1]);
                $x = (int) (($size - $width) / 2);
                $y = (int) (($size - $height) / 2 + $height);
                imagettftext($image, $fontSize, 0, $x, $y, $white, $font, $letter);
            } else {
                $fontHeight = 5;
                $fontWidth = imagefontwidth($fontHeight);
                $x = (int) (($size - $fontWidth * strlen($letter)) / 2);
                $y = (int) (($size - imagefontheight($fontHeight)) / 2);
                imagestring($image, $fontHeight, $x, $y, $letter, $white);
            }

            ob_start();
            imagepng($image);
            $data = ob_get_clean();
            imagedestroy($image);

            return is_string($data) ? $data : null;
        }

        // No GD: render the same image with ImageMagick.
        if (!function_exists('exec')) {
            return null;
        }

        $dir = storage_path('app/letter-avatars');

        try {
            \Illuminate\Support\Facades\File::ensureDirectoryExists($dir, 0700, true);
        } catch (\Throwable) {
            return null;
        }

        $file = $dir . '/' . sha1($size . '|' . $r . ',' . $g . ',' . $b . '|' . $letter) . '.png';

        if (is_file($file)) {
            $data = @file_get_contents($file);

            return $data !== false ? $data : null;
        }

        $font = self::fontPath();
        $point = (int) round($size * 0.46);

        foreach (['magick', 'convert'] as $binary) {
            $command = $binary
                . ' -size ' . $size . 'x' . $size . ' xc:none'
                . ' -fill ' . escapeshellarg('rgb(' . $r . ',' . $g . ',' . $b . ')')
                . ' -draw ' . escapeshellarg('circle ' . ($size / 2) . ',' . ($size / 2) . ' ' . ($size / 2) . ',' . $size)
                . (is_file($font) ? ' -font ' . escapeshellarg($font) : '')
                . ' -fill white -gravity center'
                . ' -pointsize ' . $point
                . ' -annotate +0+0 ' . escapeshellarg($letter)
                . ' ' . escapeshellarg($file) . ' 2>/dev/null';

            @exec($command, $output, $code);

            if ($code === 0 && is_file($file)) {
                $data = @file_get_contents($file);

                return $data !== false ? $data : null;
            }
        }

        return null;
    }

    protected static function renderSvg(int $size, int $r, int $g, int $b, string $letter): string
    {
        $color = sprintf('#%02x%02x%02x', $r, $g, $b);
        $fontSize = (int) round($size * 0.46);

        return '<svg xmlns="http://www.w3.org/2000/svg" width="' . $size . '" height="' . $size . '" viewBox="0 0 ' . $size . ' ' . $size . '">'
            . '<circle cx="' . ($size / 2) . '" cy="' . ($size / 2) . '" r="' . ($size / 2) . '" fill="' . $color . '"/>'
            . '<text x="' . ($size / 2) . '" y="' . ($size / 2 + $fontSize * 0.36) . '" text-anchor="middle" font-family="DejaVu Sans, Arial, sans-serif" font-size="' . $fontSize . '" font-weight="700" fill="#ffffff">'
            . htmlspecialchars($letter, ENT_QUOTES, 'UTF-8')
            . '</text></svg>';
    }
}
