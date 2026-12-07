<?php

namespace App\Services\Roundcube;

use RuntimeException;

class RoundcubeInstaller
{
    public const VERSION = '1.7.7';

    public function __construct(protected AppPaths $paths) {}

    /**
     * Return the bundled, read-only Roundcube core.
     *
     * The official release ships inside the application resources. Only
     * per-account configuration, databases, temp files, and logs are written
     * to the user's application-data directory.
     */
    public function ensureInstalled(): string
    {
        $core = $this->paths->roundcubeCore();

        if (!is_file($core . DIRECTORY_SEPARATOR . 'public_html' . DIRECTORY_SEPARATOR . 'index.php')) {
            throw new RuntimeException("The bundled Roundcube " . self::VERSION . " release was not found at [{$core}].");
        }

        if (!is_file($core . DIRECTORY_SEPARATOR . 'plugins' . DIRECTORY_SEPARATOR . 'desktop_auth' . DIRECTORY_SEPARATOR . 'desktop_auth.php')) {
            throw new RuntimeException('The desktop_auth Roundcube plugin is missing from the bundled release.');
        }

        return $core;
    }
}
