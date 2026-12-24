<?php

namespace App\Services\Desktop;

use App\Models\Account;
use App\Models\Setting;
use App\Services\Roundcube\RoundcubeManager;
use App\Services\Roundcube\AppPaths;
use Illuminate\Support\Facades\Http;
use Throwable;
use Illuminate\Support\Facades\File;

/**
 * Foreground worker service that populates Roundcube's message list/index
 * caches and the offline message body cache for all active accounts.
 */
class ImapCacheSync
{
    public const INTERVAL_SETTING = 'imap_cache_sync_interval';

    public const PROGRESS_SETTING = 'show_imap_cache_progress';

    public const LIMIT_SETTING = 'imap_cache_message_limit';

    public function __construct(
        protected ImapCacheProgress $progress,
        protected RoundcubeManager $roundcube,
        protected AppPaths $paths,
    ) {}

    public static function forceSyncPath(): string
    {
        return storage_path('app/imap-cache/force-sync.json');
    }

    /**
     * @return array<string, mixed>|null
     */
    public function consumeForceRequest(): ?array
    {
        $file = self::forceSyncPath();

        if (!is_file($file)) {
            return null;
        }

        $raw = @file_get_contents($file);
        @unlink($file);
        $data = json_decode((string) $raw, true);

        return is_array($data) ? $data : [];
    }

    public function messageLimit(): int
    {
        try {
            $value = (int) Setting::get(self::LIMIT_SETTING, 15);
        } catch (\Throwable) {
            $value = 15;
        }

        return max(1, min(100, $value ?: 15));
    }

    public function intervalMinutes(): int
    {
        try {
            $value = (int) Setting::get(self::INTERVAL_SETTING, 15);
        } catch (\Throwable) {
            $value = 15;
        }

        return max(1, min(1440, $value ?: 15));
    }

    public function showProgress(): bool
    {
        try {
            return Setting::bool(self::PROGRESS_SETTING, false);
        } catch (\Throwable) {
            return false;
        }
    }

    public function signature(): string
    {
        $accounts = Account::query()->active()->orderBy('id')->get(['id', 'imap_host', 'imap_username', 'desktop_token']);

        return hash('sha256', json_encode($accounts->map(fn ($a) => [
            'id' => $a->getKey(),
            'host' => $a->imap_host,
            'user' => $a->imap_username,
            'token' => $a->desktop_token,
        ])->all()));
    }

    /**
     * Quick TLS/TCP reachability probe so the worker never asks the Roundcube
     * GUI server to wait on an unreachable IMAP host.
     */
    protected function isReachable(Account $account): bool
    {
        $host = trim((string) $account->imap_host);
        $host = preg_replace('#^[a-z][a-z0-9+.-]*://#i', '', $host) ?? $host;
        $host = preg_replace('#:\d+$#', '', $host) ?? $host;

        if ($host === '') {
            return false;
        }

        $port = (int) ($account->imap_port ?: 993);
        $encryption = (string) ($account->imap_encryption ?: 'ssl');
        $scheme = $encryption === 'none' ? 'tcp' : 'ssl';
        $uri = $scheme . '://' . $host . ':' . $port;
        $context = stream_context_create([
            'ssl' => ['verify_peer' => false, 'verify_peer_name' => false],
        ]);

        try {
            $socket = @stream_socket_client($uri, $errno, $errstr, 1.0, STREAM_CLIENT_CONNECT, $context);

            if (!$socket) {
                return false;
            }

            fclose($socket);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    public function clearAll(): void
    {
        foreach (Account::query()->get() as $account) {
            $temp = $this->paths->accountTempDir($account);

            if (is_dir($temp . DIRECTORY_SEPARATOR . 'offline-messages')) {
                File::deleteDirectory($temp . DIRECTORY_SEPARATOR . 'offline-messages');
            }

            @unlink($temp . DIRECTORY_SEPARATOR . 'offline-cached.json');

            $db = $this->paths->accountDatabase($account);

            if (is_file($db)) {
                try {
                    $pdo = new \PDO('sqlite:' . $db);
                    $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
                    $pdo->exec('PRAGMA busy_timeout = 5000');
                    foreach (['cache_index', 'cache_thread', 'cache_messages', 'cache'] as $table) {
                        try {
                            $pdo->exec('DELETE FROM ' . $table);
                        } catch (\Throwable) {
                            // Table may not exist yet.
                        }
                    }
                } catch (\Throwable) {
                    // Skip unavailable database.
                }
            }
        }

        $this->progress->clear();
    }

    public function syncAll(?int $onlyAccountId = null, ?string $onlyFolder = null): void
    {
        $accounts = Account::query()->active()->orderBy('sort_order')->orderBy('id')->get()
            ->filter(fn (Account $a) => $onlyAccountId === null || (int) $a->getKey() === $onlyAccountId)
            ->values();

        $tasks = [];

        foreach ($accounts as $account) {
            if (!$this->isReachable($account)) {
                continue;
            }

            try {
                $url = $this->roundcube->cacheUrl($account, [
                    '_task' => 'mail',
                    '_action' => 'plugin.desktop_auth.cache_sync',
                    '_mode' => 'folders',
                ]);
                $response = Http::timeout(45)->get($url);

                if (!$response->successful()) {
                    continue;
                }

                $data = $response->json();

                if (empty($data['ok']) || !is_array($data['folders'] ?? null)) {
                    continue;
                }

                foreach ($data['folders'] as $folder) {
                    if (!is_string($folder) || $folder === '') {
                        continue;
                    }

                    if ($onlyFolder !== null && $onlyFolder !== '' && $folder !== $onlyFolder) {
                        continue;
                    }

                    $tasks[] = ['account' => $account, 'folder' => $folder];
                }
            } catch (\Throwable) {
                // Skip unavailable account.
            }
        }

        if ($tasks === []) {
            $this->progress->clear();

            return;
        }

        $total = count($tasks);
        $this->progress->start($total);

        foreach ($tasks as $index => $task) {
            $account = $task['account'];
            $folder = $task['folder'];
            $label = $account->name . ' — ' . $folder;
            $this->progress->update($index, $total, $label, (int) floor($index / $total * 100));

            $limit = $this->messageLimit();
            $chunk = 5;
            $folderCount = null;

            for ($offset = 0; $offset < $limit; $offset += $chunk) {
                if ($folderCount !== null && $offset >= $folderCount) {
                    break;
                }

                if (!$this->isReachable($account)) {
                    break;
                }

                try {
                    $url = $this->roundcube->cacheUrl($account, [
                        '_task' => 'mail',
                        '_action' => 'plugin.desktop_auth.cache_sync',
                        '_mode' => 'folder',
                        '_folder' => $folder,
                        '_limit' => min($chunk, $limit - $offset),
                        '_offset' => $offset,
                    ]);
                    $response = Http::timeout(45)->get($url);
                    $data = $response->json();

                    if (!is_array($data) || empty($data['ok'])) {
                        break;
                    }

                    if ($folderCount === null && isset($data['count'])) {
                        $folderCount = (int) $data['count'];
                    }
                } catch (\Throwable) {
                    break;
                }
            }

            $this->progress->update($index + 1, $total, $label, (int) floor(($index + 1) / $total * 100));
        }

        $this->progress->finish();

        foreach ($accounts as $account) {
            try {
                app(\App\Services\Roundcube\RoundcubeServer::class)->stopCache($account);
            } catch (Throwable) {
                // Best effort cleanup.
            }
        }
    }
}
