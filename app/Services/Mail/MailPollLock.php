<?php

namespace App\Services\Mail;

/**
 * Serializes mail polls across the app, watcher and queue workers.
 *
 * Uses an exclusive OS file lock and records the owning PID so a stale lock
 * left by a hung/killed poller (e.g. a stuck IMAP socket) can be broken by
 * terminating the orphaned process instead of blocking all polls forever.
 */
class MailPollLock
{
    /** @var resource|null */
    protected $handle = null;

    protected string $path = '';

    protected int $staleAfterSeconds = 90;

    protected string $key;

    public function __construct(string $key = 'global')
    {
        $this->key = preg_replace('/[^A-Za-z0-9_-]/', '_', $key) ?: 'global';
    }

    public function acquire(int $waitSeconds = 0): bool
    {
        $dir = storage_path('framework');

        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $this->path = $dir . DIRECTORY_SEPARATOR . 'mail-poll-' . $this->key . '.lock';
        $deadline = microtime(true) + max(0, $waitSeconds);

        while (true) {
            $handle = @fopen($this->path, 'c+');

            if ($handle === false) {
                // Do not block polling if the lock file cannot be opened.
                return true;
            }

            if (@flock($handle, LOCK_EX | LOCK_NB)) {
                $this->handle = $handle;
                $this->writeOwner($handle);

                return true;
            }

            @fclose($handle);

            $owner = $this->readOwner();

            if ($this->isStaleOwner($owner)) {
                $this->breakStaleLock($owner);
                continue;
            }

            if ($waitSeconds <= 0 || microtime(true) >= $deadline) {
                break;
            }

            usleep(200000);
        }

        return false;
    }

    public function release(): void
    {
        if (is_resource($this->handle)) {
            if ($this->path !== '') {
                @ftruncate($this->handle, 0);
            }

            @flock($this->handle, LOCK_UN);
            @fclose($this->handle);
        }

        $this->handle = null;
    }

    /**
     * @param  resource  $handle
     */
    protected function writeOwner($handle): void
    {
        $payload = json_encode([
            'pid' => getmypid(),
            'started_at' => time(),
        ]);

        @ftruncate($handle, 0);
        @rewind($handle);
        @fwrite($handle, (string) $payload);
        @fflush($handle);
    }

    /**
     * @return array{pid?: int, started_at?: int}|null
     */
    protected function readOwner(): ?array
    {
        $raw = @file_get_contents($this->path);
        $data = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($data) ? $data : null;
    }

    /**
     * @param  array{pid?: int, started_at?: int}|null  $owner
     */
    protected function isStaleOwner(?array $owner): bool
    {
        if ($owner === null) {
            $mtime = @filemtime($this->path);

            return is_int($mtime) && time() - $mtime > $this->staleAfterSeconds;
        }

        $pid = (int) ($owner['pid'] ?? 0);
        $started = (int) ($owner['started_at'] ?? 0);

        if ($pid <= 0) {
            return true;
        }

        if ($started > 0 && time() - $started > $this->staleAfterSeconds) {
            return true;
        }

        return !$this->processAlive($pid);
    }

    /**
     * @param  array{pid?: int, started_at?: int}|null  $owner
     */
    protected function breakStaleLock(?array $owner): void
    {
        $pid = (int) ($owner['pid'] ?? 0);

        if ($pid > 0) {
            $this->killProcess($pid);
            usleep(100000);
        } else {
            @unlink($this->path);
            usleep(50000);
        }
    }

    protected function processAlive(int $pid): bool
    {
        if ($pid <= 0) {
            return false;
        }

        if (PHP_OS_FAMILY === 'Windows') {
            $output = @shell_exec('tasklist /FI "PID eq ' . $pid . '" /NH 2>NUL');

            return is_string($output) && str_contains($output, (string) $pid);
        }

        $status = 1;
        @exec('kill -0 ' . $pid . ' 2>/dev/null', $output, $status);

        return $status === 0;
    }

    protected function killProcess(int $pid): void
    {
        if ($pid <= 0) {
            return;
        }

        if (PHP_OS_FAMILY === 'Windows') {
            @exec('taskkill /F /T /PID ' . $pid . ' 2>NUL');

            return;
        }

        @exec('kill -9 ' . $pid . ' 2>/dev/null');
    }
}
