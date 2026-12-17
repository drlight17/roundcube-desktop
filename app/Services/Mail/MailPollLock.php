<?php

namespace App\Services\Mail;

/**
 * Serializes mail polls across the app, watcher and queue workers.
 *
 * Uses an exclusive OS file lock instead of a cache lock: when a process is
 * killed mid-poll (for example during an app restart or server stop), the OS
 * releases the lock immediately, so a "check now" never waits for a stale
 * cache lock TTL.
 */
class MailPollLock
{
    /** @var resource|null */
    protected $handle = null;

    public function acquire(int $waitSeconds = 0): bool
    {
        $dir = storage_path('framework');

        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $handle = @fopen($dir . DIRECTORY_SEPARATOR . 'mail-poll.lock', 'c');

        if ($handle === false) {
            // Do not block polling if the lock file cannot be opened.
            return true;
        }

        $deadline = microtime(true) + max(0, $waitSeconds);

        do {
            if (@flock($handle, LOCK_EX | LOCK_NB)) {
                $this->handle = $handle;

                return true;
            }

            if ($waitSeconds <= 0 || microtime(true) >= $deadline) {
                break;
            }

            usleep(200000);
        } while (true);

        @fclose($handle);

        return false;
    }

    public function release(): void
    {
        if (is_resource($this->handle)) {
            @flock($this->handle, LOCK_UN);
            @fclose($this->handle);
        }

        $this->handle = null;
    }
}
