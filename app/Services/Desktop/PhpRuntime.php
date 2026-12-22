<?php

namespace App\Services\Desktop;

/**
 * Chooses the PHP CLI binary used for the per-account Roundcube servers.
 *
 * NativePHP's bundled runtime is a static build without the ldap extension and
 * cannot load shared modules. When a system PHP with the needed extensions
 * (including ldap and gd) is available, Roundcube runs on it instead.
 */
class PhpRuntime
{
    public const REQUIRED = [
        'ldap', 'gd', 'zip', 'mbstring', 'openssl', 'pdo_sqlite',
        'fileinfo', 'intl', 'xml', 'dom', 'json', 'iconv', 'ctype', 'session',
    ];

    protected static ?string $resolved = null;

    /**
     * Extra CLI args needed to load a bundled runtime's php.ini (Windows PHP).
     *
     * @return array<int, string>
     */
    public static function iniArgs(string $binary): array
    {
        $ini = dirname($binary) . DIRECTORY_SEPARATOR . 'php.ini';
        $args = is_file($ini) ? ['-c', $ini] : [];
        $extensionDir = dirname($binary) . DIRECTORY_SEPARATOR . 'ext';

        if (is_dir($extensionDir)) {
            $args[] = '-d';
            $args[] = 'extension_dir=' . $extensionDir;
        }

        return $args;
    }

    protected static function supports(string $binary, array $extensions): bool
    {
        if ($binary === '') {
            return false;
        }

        $code = 'foreach (' . var_export($extensions, true) . ' as $e) { if (!extension_loaded($e)) { exit(1); } } exit(0);';

        try {
            $process = @proc_open(array_merge([$binary], self::iniArgs($binary), ['-r', $code]), [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ], $pipes);

            if (!is_resource($process)) {
                return false;
            }

            fclose($pipes[0]);
            stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);

            return proc_close($process) === 0;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @return array<int, string>
     */
    protected static function candidates(): array
    {
        $candidates = [];
        $env = getenv('DESKTOP_ROUNDCUBE_PHP');

        if (is_string($env) && $env !== '') {
            $candidates[] = $env;
        }

        $candidates[] = PHP_BINARY;

        if (PHP_OS_FAMILY === 'Windows') {
            foreach (['where.exe', 'where'] as $where) {
                $found = @shell_exec($where . ' php 2>NUL');

                if (is_string($found)) {
                    foreach (preg_split('/\r?\n/', trim($found)) as $line) {
                        if ($line !== '' && stripos($line, 'WindowsApps') === false) {
                            $candidates[] = trim($line);
                        }
                    }
                }
            }

            foreach (['C:\\ProgramData\\chocolatey\\bin\\php.exe', 'C:\\tools\\php\\php.exe'] as $path) {
                $candidates[] = $path;
            }
        } else {
            $found = @shell_exec('command -v php 2>/dev/null');

            if (is_string($found) && trim($found) !== '') {
                $candidates[] = trim($found);
            }

            foreach (['/usr/bin/php', '/usr/local/bin/php', '/opt/homebrew/bin/php', '/opt/local/bin/php'] as $path) {
                $candidates[] = $path;
            }

            foreach (glob('/usr/bin/php[0-9]*') ?: [] as $path) {
                $candidates[] = $path;
            }
        }

        return array_values(array_unique(array_filter($candidates, fn ($item) => is_string($item) && $item !== '')));
    }

    /**
     * PHP binary to run Roundcube with: prefers a system PHP that has the
     * needed extensions (ldap, gd, ...), else NativePHP's bundled binary.
     */
    public static function forRoundcube(): string
    {
        if (self::$resolved !== null) {
            return self::$resolved;
        }

        foreach (self::candidates() as $candidate) {
            if (self::supports($candidate, self::REQUIRED)) {
                self::$resolved = $candidate;

                return $candidate;
            }
        }

        self::$resolved = PHP_BINARY;

        return self::$resolved;
    }

    public static function ldapAvailable(): bool
    {
        return self::supports(self::forRoundcube(), ['ldap']);
    }
}
