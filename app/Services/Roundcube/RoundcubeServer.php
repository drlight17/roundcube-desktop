<?php

namespace App\Services\Roundcube;

use App\Exceptions\MissingAccountPasswordException;
use App\Models\Account;
use App\Services\Desktop\CredentialStore;
use App\Services\Roundcube\RoundcubeAccountData;
use Illuminate\Support\Facades\Cache;
use Native\Desktop\Facades\ChildProcess;
use RuntimeException;

class RoundcubeServer
{
    /**
     * @var array<int, int>
     */
    protected array $cachePorts = [];

    public function __construct(
        protected AppPaths $paths,
        protected RoundcubeInstaller $installer,
        protected RoundcubeConfigWriter $config,
        protected RoundcubeDatabase $database,
    ) {}

    public function ensureRunning(Account $account): int
    {
        $this->assertCredentials($account);

        $cached = Cache::get($this->cacheKey($account));

        if (is_numeric($cached) && $this->isPortOpen((int) $cached)) {
            return (int) $cached;
        }

        $lock = Cache::lock('roundcube.start.' . $account->getKey(), 180);

        return $lock->block(120, function () use ($account) {
            $this->assertCredentials($account);

            $cached = Cache::get($this->cacheKey($account));

            if (is_numeric($cached) && $this->isPortOpen((int) $cached)) {
                return (int) $cached;
            }

            $core = $this->installer->ensureInstalled();
            $this->config->write($account);
            $this->database->ensure($account);
            app(RoundcubeAccountData::class)->applyDefaultPreferences($account);

            $port = 0;

            for ($attempt = 1; $attempt <= 2; $attempt++) {
                $port = $this->freePort();
                $this->start($account, $core, $this->paths->accountConfigDir($account), $port);

                if ($this->waitUntilReady($port, $attempt === 1 ? 30 : 45)) {
                    Cache::forever($this->cacheKey($account), $port);

                    return $port;
                }

                $this->stop($account);
            }

            throw new RuntimeException("Roundcube did not start on port {$port} for account [{$account->name}].");
        });
    }

    public function ensureCacheRunning(Account $account): int
    {
        $id = (int) $account->getKey();

        if (isset($this->cachePorts[$id]) && $this->isPortOpen($this->cachePorts[$id])) {
            return $this->cachePorts[$id];
        }

        $key = 'roundcube.cache.' . $account->getKey();
        $cached = Cache::get($key);

        if (is_numeric($cached) && $this->isPortOpen((int) $cached)) {
            $this->cachePorts[$id] = (int) $cached;

            return (int) $cached;
        }

        $lock = Cache::lock('roundcube.start.' . $account->getKey(), 180);

        return $lock->block(120, function () use ($account, $id) {
            $key = 'roundcube.cache.' . $account->getKey();
            $cached = Cache::get($key);

            if (is_numeric($cached) && $this->isPortOpen((int) $cached)) {
                $this->cachePorts[$id] = (int) $cached;

                return (int) $cached;
            }

            $this->assertCredentials($account);
            $core = $this->installer->ensureInstalled();
            $this->config->write($account);
            $this->database->ensure($account);
            app(RoundcubeAccountData::class)->applyDefaultPreferences($account);

            $port = 0;
            $alias = 'roundcube-cache-' . $account->getKey();

            for ($attempt = 1; $attempt <= 2; $attempt++) {
                $port = $this->freePort();
                $this->start($account, $core, $this->paths->accountConfigDir($account), $port, $alias);

                if ($this->waitUntilReady($port, $attempt === 1 ? 30 : 45)) {
                    Cache::forever($key, $port);
                    $this->cachePorts[$id] = $port;

                    return $port;
                }

                $this->stopCache($account);
            }

            throw new RuntimeException("Roundcube cache worker did not start on port {$port} for account [{$account->name}].");
        });
    }

    public function stopCache(Account $account): void
    {
        unset($this->cachePorts[(int) $account->getKey()]);

        Cache::forget('roundcube.cache.' . $account->getKey());

        if ($this->isNative()) {
            try {
                ChildProcess::stop('roundcube-cache-' . $account->getKey());
            } catch (\Throwable) {
                // Nothing to stop.
            }
        } else {
            $pid = Cache::get('roundcube.cache.pid.' . $account->getKey());

            if (is_numeric($pid)) {
                exec('kill ' . escapeshellarg((string) $pid) . ' 2>/dev/null');
            }
        }
    }

    public function stop(Account $account): void
    {
        $this->killOrphans($account);

        if ($this->isNative()) {
            try {
                ChildProcess::stop($this->alias($account));
            } catch (\Throwable) {
                // Nothing to stop.
            }
        } else {
            $pid = Cache::get($this->pidCacheKey($account));

            if (is_numeric($pid)) {
                exec('kill ' . escapeshellarg((string) $pid) . ' 2>/dev/null');
            }
        }

        Cache::forget($this->cacheKey($account));
        Cache::forget($this->pidCacheKey($account));
    }

    /**
     * Kill PHP built-in servers left behind for this account by earlier runs so
     * they cannot keep serving with a stale config or a dead port.
     */
    protected function killOrphans(Account $account): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return;
        }

        $marker = $this->paths->accountTempDir($account) . ' ';
        $pattern = '127.0.0.1:[0-9]+ -t ' . $this->installer->ensureInstalled() . '/public_html';
        $command = 'pgrep -f ' . escapeshellarg($pattern) . ' | while read pid; do '
            . 'if tr \'\\0\' \' \' < /proc/$pid/cmdline 2>/dev/null | grep -qF ' . escapeshellarg($marker) . '; then kill $pid; fi; done';

        exec($command . ' 2>/dev/null');
    }

    protected function start(Account $account, string $core, string $configDir, int $port, ?string $alias = null): void
    {
        $processAlias = $alias ?? $this->alias($account);
        // Roundcube runs in a separate PHP process, so it needs its own upload
        // limits. Keep them above the detected SMTP message size.
        $uploadLimit = max(256 * 1024 * 1024, (int) $account->smtp_max_message_size);
        $uploadLimit = min($uploadLimit, 1024 * 1024 * 1024);

        $php = \App\Services\Desktop\PhpRuntime::forRoundcube();

        $command = [
            $php,
            ...\App\Services\Desktop\PhpRuntime::iniArgs($php),
            '-d', 'variables_order=EGPCS',
            '-d', 'upload_max_filesize=' . $uploadLimit,
            '-d', 'post_max_size=' . $uploadLimit,
            '-d', 'opcache.validate_timestamps=1',
            '-d', 'opcache.revalidate_freq=0',
            '-d', 'log_errors=1',
            '-d', 'error_log=' . $this->paths->accountLogDir($account) . DIRECTORY_SEPARATOR . 'php-errors.log',
            '-d', 'session.save_path=' . $this->paths->accountTempDir($account),
            '-S', '127.0.0.1:' . $port,
            '-t', $core . DIRECTORY_SEPARATOR . 'public_html',
        ];

        $credentials = app(CredentialStore::class);
        $imapPassword = $credentials->get($account, 'imap');

        if (!is_string($imapPassword) || $imapPassword === '') {
            throw new MissingAccountPasswordException($account);
        }

        $smtpPassword = $credentials->get($account, 'smtp');

        $environment = [
            'ROUNDCUBE_CONFIG_DIR' => $configDir,
            'DESKTOP_IMAP_PASSWORD' => $imapPassword,
            'DESKTOP_SMTP_PASSWORD' => is_string($smtpPassword) ? $smtpPassword : '',
        ];

        if (PHP_OS_FAMILY !== 'Windows') {
            // Multiple workers keep the GUI responsive while the foreground
            // cache worker performs an IMAP request on the same server.
            $environment['PHP_CLI_SERVER_WORKERS'] = $alias === null ? '8' : '2';
        }

        if ($this->isNative()) {
            // php -S writes access logs to stderr, which NativePHP surfaces as
            // ERROR lines. Send stderr to a log file instead.
            $command = $this->quietCommand($command, $this->paths->accountLogDir($account) . DIRECTORY_SEPARATOR . 'php-server.log');

            try {
                ChildProcess::stop($processAlias);
            } catch (\Throwable) {
                // Ignore a missing process.
            }

            ChildProcess::start(
                cmd: $command,
                alias: $processAlias,
                cwd: $core,
                env: $environment,
            );

            try {
                // Keep the persistent watchers running; never stop them here
                // (stopping and immediately restarting the same alias leaves it dead).
                if (ChildProcess::get('mail-watch') === null) {
                    ChildProcess::artisan(['mail:watch', '--interval=5'], 'mail-watch', persistent: true);
                }

                if (ChildProcess::get('avatars-watch') === null) {
                    ChildProcess::artisan(['avatars:watch', '--interval=2'], 'avatars-watch', persistent: true);
                }
            } catch (\Throwable $e) {
                report($e);
            }

            return;
        }

        $this->startDetached($account, $command, $core, $environment, $processAlias);
    }

    /**
     * Wrap the server command so its stderr goes to a log file rather than being
     * reported as application errors.
     *
     * @param  array<int, string>  $command
     * @return array<int, string>
     */
    protected function quietCommand(array $command, string $logFile): array
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return $this->windowsQuietCommand($command, $logFile);
        }

        $line = implode(' ', array_map('escapeshellarg', $command));

        return ['/bin/sh', '-c', 'exec ' . $line . ' 2>>' . escapeshellarg($logFile)];
    }

    /**
     * Windows cannot pass a quoted command line through `cmd /c` as a spawn
     * argument (Node escapes the quotes for the C runtime, not for cmd), so the
     * server runs from a small batch file in the account log directory instead.
     *
     * @param  array<int, string>  $command
     * @return array<int, string>
     */
    protected function windowsQuietCommand(array $command, string $logFile): array
    {
        $batch = dirname($logFile) . DIRECTORY_SEPARATOR . 'roundcube-server.cmd';
        $quote = fn (string $part): string => '"' . str_replace(['%', '"'], ['%%', '""'], $part) . '"';
        $line = implode(' ', array_map($quote, $command));

        $contents = "@echo off\r\n" . $line . ' 2>>' . $quote($logFile) . "\r\n";

        if (file_put_contents($batch, $contents) === false) {
            throw new RuntimeException("Unable to write the Roundcube launcher to [{$batch}].");
        }

        return ['cmd.exe', '/d', '/c', $batch];
    }

    protected function startDetached(Account $account, array $command, string $cwd, array $environment, ?string $alias = null): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            throw new RuntimeException('The web development fallback server is only supported on macOS and Linux. Use `php artisan native:run`.');
        }

        $prefix = '';

        foreach ($environment as $key => $value) {
            $prefix .= $key . '=' . escapeshellarg((string) $value) . ' ';
        }

        $line = $prefix . 'nohup ' . implode(' ', array_map('escapeshellarg', $command)) . ' > /dev/null 2>&1 & echo $!';

        exec($line, $output);

        $pid = (int) ($output[0] ?? 0);

        if ($pid > 0) {
            Cache::forever($this->pidCacheKey($account), $pid);
        }
    }

    protected function waitUntilReady(int $port, int $seconds = 30): bool
    {
        // Full application startup and first-run extraction on Windows can take
        // longer than a quick health check; retry once on a fresh port as well.
        $deadline = microtime(true) + $seconds;

        while (microtime(true) < $deadline) {
            // Do not consider the server ready until it answers an HTTP request;
            // a bare TCP connect can succeed while the first request hangs.
            $context = stream_context_create([
                'http' => ['timeout' => 1.5, 'ignore_errors' => true, 'follow_location' => 0],
            ]);

            $response = @file_get_contents('http://127.0.0.1:' . $port . '/?_task=login', false, $context);

            if ($response !== false) {
                return true;
            }

            usleep(200_000);
        }

        return false;
    }

    protected function isPortOpen(int $port): bool
    {
        $socket = @fsockopen('127.0.0.1', $port, $errorCode, $errorMessage, 0.25);

        if (!is_resource($socket)) {
            return false;
        }

        fclose($socket);

        return true;
    }

    protected function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);

        if (!is_resource($socket)) {
            throw new RuntimeException("Unable to allocate a local port: {$errorMessage}");
        }

        $name = stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr((string) $name, strrpos((string) $name, ':') + 1);
    }

    protected function alias(Account $account): string
    {
        return 'roundcube-' . $account->getKey();
    }

    protected function cacheKey(Account $account): string
    {
        return 'roundcube.port.' . $account->getKey();
    }

    protected function pidCacheKey(Account $account): string
    {
        return 'roundcube.pid.' . $account->getKey();
    }

    protected function assertCredentials(Account $account): void
    {
        $password = app(CredentialStore::class)->get($account, 'imap');

        if (!is_string($password) || $password === '') {
            throw new MissingAccountPasswordException($account);
        }
    }

    protected function isNative(): bool
    {
        return (bool) env('NATIVEPHP_RUNNING', false);
    }
}
