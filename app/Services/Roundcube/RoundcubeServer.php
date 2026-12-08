<?php

namespace App\Services\Roundcube;

use App\Models\Account;
use App\Services\Desktop\CredentialStore;
use Illuminate\Support\Facades\Cache;
use Native\Desktop\Facades\ChildProcess;
use RuntimeException;

class RoundcubeServer
{
    public function __construct(
        protected AppPaths $paths,
        protected RoundcubeInstaller $installer,
        protected RoundcubeConfigWriter $config,
        protected RoundcubeDatabase $database,
    ) {}

    public function ensureRunning(Account $account): int
    {
        $lock = Cache::lock('roundcube.start.' . $account->getKey(), 30);

        return $lock->block(20, function () use ($account) {
            $core = $this->installer->ensureInstalled();
            $this->config->write($account);
            $this->database->ensure($account);

            $cached = Cache::get($this->cacheKey($account));

            if (is_numeric($cached) && $this->isPortOpen((int) $cached)) {
                return (int) $cached;
            }

            $port = $this->freePort();
            $this->start($account, $core, $this->paths->accountConfigDir($account), $port);

            if (!$this->waitUntilReady($port)) {
                throw new RuntimeException("Roundcube did not start on port {$port} for account [{$account->name}].");
            }

            Cache::forever($this->cacheKey($account), $port);

            return $port;
        });
    }

    public function stop(Account $account): void
    {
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

    protected function start(Account $account, string $core, string $configDir, int $port): void
    {
        // Roundcube runs in a separate PHP process, so it needs its own upload
        // limits. Keep them above the detected SMTP message size.
        $uploadLimit = max(256 * 1024 * 1024, (int) $account->smtp_max_message_size);
        $uploadLimit = min($uploadLimit, 1024 * 1024 * 1024);

        $command = [
            PHP_BINARY,
            '-d', 'variables_order=EGPCS',
            '-d', 'upload_max_filesize=' . $uploadLimit,
            '-d', 'post_max_size=' . $uploadLimit,
            '-d', 'opcache.validate_timestamps=1',
            '-d', 'opcache.revalidate_freq=0',
            '-d', 'session.save_path=' . $this->paths->accountTempDir($account),
            '-S', '127.0.0.1:' . $port,
            '-t', $core . DIRECTORY_SEPARATOR . 'public_html',
        ];

        $credentials = app(CredentialStore::class);

        $environment = [
            'ROUNDCUBE_CONFIG_DIR' => $configDir,
            'DESKTOP_IMAP_PASSWORD' => (string) ($credentials->get($account, 'imap') ?? ''),
            'DESKTOP_SMTP_PASSWORD' => (string) ($credentials->get($account, 'smtp') ?? ''),
        ];

        if (PHP_OS_FAMILY !== 'Windows') {
            $environment['PHP_CLI_SERVER_WORKERS'] = '4';
        }

        if ($this->isNative()) {
            try {
                ChildProcess::stop($this->alias($account));
            } catch (\Throwable) {
                // Ignore a missing process.
            }

            ChildProcess::start(
                cmd: $command,
                alias: $this->alias($account),
                cwd: $core,
                env: $environment,
                persistent: true,
            );

            return;
        }

        $this->startDetached($account, $command, $core, $environment);
    }

    protected function startDetached(Account $account, array $command, string $cwd, array $environment): void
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

    protected function waitUntilReady(int $port): bool
    {
        for ($attempt = 0; $attempt < 100; $attempt++) {
            if ($this->isPortOpen($port)) {
                return true;
            }

            usleep(100_000);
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

    protected function isNative(): bool
    {
        return (bool) env('NATIVEPHP_RUNNING', false);
    }
}
