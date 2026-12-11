<?php

namespace App\Support;

/**
 * Derives a representative hex color from an account icon without GD.
 *
 * SVG icons use the first fill color. 8-bit, non-interlaced PNG icons are
 * decoded and averaged over opaque, saturated pixels. Anything else falls back
 * to a stable hue derived from the icon bytes.
 */
class IconColor
{
    /**
     * Average color of an image file using ImageMagick when available. Handles
     * formats the pure-PHP decoder does not (palette PNG, JPEG, interlace, ...).
     */
    public static function fromImageFile(string $path): ?string
    {
        if (!is_file($path) || !function_exists('exec')) {
            return null;
        }

        foreach (['magick', 'convert'] as $binary) {
            $command = $binary . ' ' . escapeshellarg($path)
                . ' -alpha remove -alpha off -resize 1x1! -format "%[pixel:p{0,0}]" info: 2>/dev/null';

            $output = [];
            $code = 0;
            @exec($command, $output, $code);

            if ($code === 0 && !empty($output)) {
                $pixel = implode('', $output);

                if (preg_match('/\((\d+)[,.]\s*(\d+)[,.]\s*(\d+)/', $pixel, $m)) {
                    return sprintf('#%02x%02x%02x', min(255, (int) $m[1]), min(255, (int) $m[2]), min(255, (int) $m[3]));
                }

                if (preg_match('/^#([0-9a-f]{6})/i', trim($pixel), $m)) {
                    return '#' . strtolower($m[1]);
                }
            }
        }

        return null;
    }

    public static function fromIcon(string $data, string $mime): string
    {
        $color = match ($mime) {
            'image/svg+xml' => self::fromSvg($data),
            'image/png' => self::fromPng($data),
            default => null,
        };

        return $color ?? self::fromHash($data);
    }

    public static function fromHash(string $seed): string
    {
        $hue = hexdec(substr(sha1($seed), 0, 4)) % 360;

        return self::hslToHex($hue, 0.6, 0.5);
    }

    protected static function fromSvg(string $data): ?string
    {
        if (preg_match('/fill="(#[0-9a-fA-F]{6})"/', $data, $match)) {
            return strtolower($match[1]);
        }

        if (preg_match('/fill="hsl\((\d+(?:\.\d+)?),\s*(\d+)%,\s*(\d+)%\)"/', $data, $match)) {
            return self::hslToHex((float) $match[1], (int) $match[2] / 100, (int) $match[3] / 100);
        }

        return null;
    }

    protected static function fromPng(string $data): ?string
    {
        if (!str_starts_with($data, "\x89PNG\r\n\x1a\n")) {
            return null;
        }

        $offset = 8;
        $width = $height = $bitDepth = $colorType = $interlace = 0;
        $idat = '';

        while ($offset + 8 <= strlen($data)) {
            $length = unpack('N', substr($data, $offset, 4))[1];
            $type = substr($data, $offset + 4, 4);
            $chunk = substr($data, $offset + 8, $length);
            $offset += 12 + $length;

            if ($type === 'IHDR') {
                [$width, $height] = array_values(unpack('N2', substr($chunk, 0, 8)));
                [$bitDepth, $colorType, , , $interlace] = array_values(unpack('C5', substr($chunk, 8, 5)));
            } elseif ($type === 'IDAT') {
                $idat .= $chunk;
            } elseif ($type === 'IEND') {
                break;
            }
        }

        // Only 8-bit RGB and RGBA without interlacing are decoded.
        if ($bitDepth !== 8 || !in_array($colorType, [2, 6], true) || $interlace !== 0 || $width === 0) {
            return null;
        }

        $raw = @gzuncompress($idat);

        if ($raw === false) {
            return null;
        }

        $bpp = $colorType === 6 ? 4 : 3;
        $stride = $width * $bpp;
        $pixels = self::unfilter($raw, $height, $stride, $bpp);

        if ($pixels === null) {
            return null;
        }

        $r = $g = $b = $count = 0;

        for ($y = 0; $y < $height; $y++) {
            $row = $y * $stride;

            for ($x = 0; $x < $width; $x++) {
                $i = $row + $x * $bpp;
                $alpha = $bpp === 4 ? ord($pixels[$i + 3]) : 255;

                if ($alpha < 128) {
                    continue;
                }

                $pr = ord($pixels[$i]);
                $pg = ord($pixels[$i + 1]);
                $pb = ord($pixels[$i + 2]);
                $max = max($pr, $pg, $pb);
                $min = min($pr, $pg, $pb);

                // Skip near-white and near-black pixels, which describe the background.
                if ($max - $min < 40) {
                    continue;
                }

                $r += $pr;
                $g += $pg;
                $b += $pb;
                $count++;
            }
        }

        if ($count === 0) {
            return null;
        }

        return sprintf('#%02x%02x%02x', intdiv($r, $count), intdiv($g, $count), intdiv($b, $count));
    }

    protected static function unfilter(string $raw, int $height, int $stride, int $bpp): ?string
    {
        if (strlen($raw) < $height * ($stride + 1)) {
            return null;
        }

        $out = '';
        $prev = str_repeat("\0", $stride);

        for ($y = 0; $y < $height; $y++) {
            $start = $y * ($stride + 1);
            $filter = ord($raw[$start]);
            $line = substr($raw, $start + 1, $stride);
            $cur = [];

            for ($i = 0; $i < $stride; $i++) {
                $x = ord($line[$i]);
                $a = $i >= $bpp ? $cur[$i - $bpp] : 0;
                $b = ord($prev[$i]);
                $c = $i >= $bpp ? ord($prev[$i - $bpp]) : 0;

                $cur[$i] = match ($filter) {
                    0 => $x,
                    1 => ($x + $a) & 255,
                    2 => ($x + $b) & 255,
                    3 => ($x + intdiv($a + $b, 2)) & 255,
                    4 => ($x + self::paeth($a, $b, $c)) & 255,
                    default => null,
                };

                if ($cur[$i] === null) {
                    return null;
                }
            }

            $bytes = '';

            foreach ($cur as $value) {
                $bytes .= chr($value);
            }

            $out .= $bytes;
            $prev = $bytes;
        }

        return $out;
    }

    protected static function paeth(int $a, int $b, int $c): int
    {
        $p = $a + $b - $c;
        $pa = abs($p - $a);
        $pb = abs($p - $b);
        $pc = abs($p - $c);

        return $pa <= $pb && $pa <= $pc ? $a : ($pb <= $pc ? $b : $c);
    }

    protected static function hslToHex(float $hue, float $saturation, float $lightness): string
    {
        $c = (1 - abs(2 * $lightness - 1)) * $saturation;
        $h = fmod($hue, 360) / 60;
        $x = $c * (1 - abs(fmod($h, 2) - 1));
        $m = $lightness - $c / 2;

        [$r, $g, $b] = match (true) {
            $h < 1 => [$c, $x, 0],
            $h < 2 => [$x, $c, 0],
            $h < 3 => [0, $c, $x],
            $h < 4 => [0, $x, $c],
            $h < 5 => [$x, 0, $c],
            default => [$c, 0, $x],
        };

        return sprintf('#%02x%02x%02x', (int) round(($r + $m) * 255), (int) round(($g + $m) * 255), (int) round(($b + $m) * 255));
    }
}
