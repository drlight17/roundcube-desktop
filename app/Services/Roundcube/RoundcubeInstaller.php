<?php

namespace App\Services\Roundcube;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class RoundcubeInstaller
{
    public const VERSION = '1.7.7';

    public function __construct(protected AppPaths $paths) {}

    public function ensureInstalled(): string
    {
        $core = $this->paths->roundcubeCore();
        $marker = $core . DIRECTORY_SEPARATOR . '.desktop-installed';
        $extras = $this->extrasRoot();

        if (is_file($marker) && trim((string) file_get_contents($marker)) === self::VERSION) {
            // Refresh the desktop plugin on every launch so plugin fixes reach
            // existing installations without re-extracting the whole release.
            $this->installPlugin($extras, $core);

            return $core;
        }
        $tarball = $extras . DIRECTORY_SEPARATOR . 'roundcube' . DIRECTORY_SEPARATOR . $this->paths->roundcubeTarball();

        if (!is_file($tarball)) {
            throw new RuntimeException("Roundcube archive not found at [{$tarball}].");
        }

        $root = $this->paths->roundcubeRoot();
        File::ensureDirectoryExists($root, 0755, true);

        if (is_dir($core)) {
            File::deleteDirectory($core);
        }

        $temp = $root . DIRECTORY_SEPARATOR . 'extract-' . bin2hex(random_bytes(6));
        File::ensureDirectoryExists($temp, 0755, true);

        try {
            $archive = new \PharData($tarball);
            $archive->extractTo($temp);

            $extracted = $temp . DIRECTORY_SEPARATOR . 'roundcubemail-' . self::VERSION;

            if (!is_dir($extracted)) {
                throw new RuntimeException('The Roundcube archive did not contain the expected directory.');
            }

            if (!rename($extracted, $core)) {
                throw new RuntimeException('Unable to move the extracted Roundcube files into place.');
            }
        } finally {
            File::deleteDirectory($temp);
        }

        $this->installPlugin($extras, $core);

        file_put_contents($marker, self::VERSION);
        @chmod($marker, 0644);

        return $core;
    }

    protected function installPlugin(string $extras, string $core): void
    {
        $source = $extras . DIRECTORY_SEPARATOR . 'roundcube' . DIRECTORY_SEPARATOR . 'plugins' . DIRECTORY_SEPARATOR . 'desktop_auth';
        $target = $core . DIRECTORY_SEPARATOR . 'plugins' . DIRECTORY_SEPARATOR . 'desktop_auth';

        if (!is_dir($source)) {
            throw new RuntimeException("Desktop auth plugin not found at [{$source}].");
        }

        File::ensureDirectoryExists($target, 0755, true);
        File::copyDirectory($source, $target);
    }

    protected function extrasRoot(): string
    {
        $configured = env('NATIVEPHP_EXTRAS_PATH');

        if (is_string($configured) && $configured !== '') {
            return rtrim($configured, DIRECTORY_SEPARATOR);
        }

        return rtrim(Storage::disk('extras')->path(''), DIRECTORY_SEPARATOR);
    }
}
