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
    public const PROGRESS_SETTING = 'show_imap_cache_progress';

    public function __construct(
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
    /**
     * Queue an immediate sync (optionally for one account/folder).
     */
    public function requestSync(?int $accountId = null, ?string $folder = null, bool $restart = false): void
    {
        $file = self::forceSyncPath();

        try {
            File::ensureDirectoryExists(dirname($file), 0700, true);
            @file_put_contents($file, json_encode([
                'account_id' => $accountId !== null && $accountId > 0 ? $accountId : null,
                'folder' => $folder !== null && $folder !== '' ? $folder : null,
                'restart' => $restart,
                'requested_at' => time(),
            ]), LOCK_EX);
        } catch (Throwable) {
            // Force sync is best effort.
        }
    }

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

    public function messageLimit(Account $account): int
    {
        return max(1, min(100, (int) ($account->imap_cache_message_limit ?: 15)));
    }

    public function fullCache(Account $account): bool
    {
        return (bool) $account->imap_cache_full;
    }

    public function isFullCacheAccount(int $accountId): bool
    {
        $account = Account::query()->find($accountId);

        return $account !== null && $this->fullCache($account);
    }

    public function intervalMinutes(Account $account): int
    {
        return max(1, min(1440, (int) ($account->imap_cache_sync_interval ?: 15)));
    }

    /**
     * @return array<int, int> Account id => sync interval in minutes
     */
    public function activeAccountSchedules(): array
    {
        return Account::query()->active()->orderBy('sort_order')->orderBy('id')
            ->get(['id', 'imap_cache_sync_interval'])
            ->mapWithKeys(fn (Account $account) => [(int) $account->getKey() => $this->intervalMinutes($account)])
            ->all();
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
        $accounts = Account::query()->active()->orderBy('id')->get(['id', 'imap_host', 'imap_username', 'desktop_token', 'imap_cache_message_limit', 'imap_cache_full', 'imap_cache_sync_interval']);

        return hash('sha256', json_encode($accounts->map(fn ($a) => [
            'id' => $a->getKey(),
            'host' => $a->imap_host,
            'user' => $a->imap_username,
            'token' => $a->desktop_token,
            'limit' => $this->fullCache($a) ? 'full' : $this->messageLimit($a),
            'interval' => $this->intervalMinutes($a),
        ])->all()));
    }

    /**
     * Quick TLS/TCP reachability probe so the worker never asks the Roundcube
     * GUI server to wait on an unreachable IMAP host.
     */
    protected function isReachable(Account $account, bool $writeStatus = true): bool
    {
        $host = trim((string) $account->imap_host);
        $host = preg_replace('#^[a-z][a-z0-9+.-]*://#i', '', $host) ?? $host;
        $host = preg_replace('#:\d+$#', '', $host) ?? $host;

        if ($host === '') {
            if ($writeStatus) {
                $this->writeOfflineStatus($account, true);
            }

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
            $socket = @stream_socket_client($uri, $errno, $errstr, 0.8, STREAM_CLIENT_CONNECT, $context);

            if (!$socket) {
                if ($writeStatus) {
                    $this->writeOfflineStatus($account, true);
                }

                return false;
            }

            fclose($socket);

            if ($writeStatus) {
                $this->writeOfflineStatus($account, false);
            }

            return true;
        } catch (Throwable) {
            if ($writeStatus) {
                $this->writeOfflineStatus($account, true);
            }

            return false;
        }
    }

    public function isOffline(Account $account): bool
    {
        try {
            $file = $this->paths->accountTempDir($account) . DIRECTORY_SEPARATOR . 'offline-status.json';

            if (!is_file($file)) {
                return false;
            }

            $data = json_decode((string) @file_get_contents($file), true);

            return !empty($data['offline']);
        } catch (Throwable) {
            return false;
        }
    }

    protected function writeOfflineStatus(Account $account, bool $offline): void
    {
        try {
            $temp = $this->paths->accountTempDir($account);
            \Illuminate\Support\Facades\File::ensureDirectoryExists($temp, 0700, true);
            @file_put_contents($temp . DIRECTORY_SEPARATOR . 'offline-status.json', json_encode([
                'offline' => $offline,
                'updated_at' => time(),
            ]), LOCK_EX);
        } catch (Throwable) {
            // Status is best effort.
        }
    }

    /**
     * Probe all active accounts and return the ids that just came back online.
     *
     * @return array<int, int>
     */
    public function probeAll(): array
    {
        $online = [];

        foreach (Account::query()->active()->get() as $account) {
            $wasOffline = $this->isOffline($account);

            if (!$this->isReachable($account, false)) {
                $this->writeOfflineStatus($account, true);

                continue;
            }

            if ($wasOffline) {
                $online[] = (int) $account->getKey();
            } else {
                $this->writeOfflineStatus($account, false);
            }
        }

        return $online;
    }

    public function markOnline(int $accountId): void
    {
        $account = Account::query()->find($accountId);

        if ($account) {
            $this->writeOfflineStatus($account, false);
        }
    }

    /**
     * Refresh folders and quota for one account without caching message bodies,
     * so the quota widget updates as soon as the server becomes reachable.
     */
    public function refreshFolders(int $accountId): void
    {
        $account = Account::query()->active()->find($accountId);

        if (!$account) {
            return;
        }

        if (!$this->isReachable($account, false)) {
            return;
        }

        try {
            $this->fetchFolders($account);
        } finally {
            try {
                app(\App\Services\Roundcube\RoundcubeServer::class)->stopCache($account);
            } catch (Throwable) {
                // Best effort cleanup.
            }
        }
    }

    /**
     * @return array<int, string>|null
     */
    protected function fetchFolders(Account $account): ?array
    {
        try {
            $url = $this->roundcube->cacheUrl($account, [
                '_task' => 'mail',
                '_action' => 'plugin.desktop_auth.cache_sync',
                '_mode' => 'folders',
            ]);
            $response = Http::timeout(45)->get($url);

            if (!$response->successful()) {
                return null;
            }

            $data = $response->json();

            if (empty($data['ok']) || !is_array($data['folders'] ?? null)) {
                return null;
            }

            return $data['folders'];
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Clear only the live progress state (used when an account is disabled);
     * the resumable checkpoint is kept.
     */
    public function clearProgress(Account $account): void
    {
        @unlink($this->progressPath($account));
    }

    public function clearProgressById(int $accountId): void
    {
        $account = Account::query()->find($accountId);

        if ($account) {
            $this->clearProgress($account);
        }
    }

    public function cacheSize(Account $account, int $ttl = 10): int
    {
        $temp = $this->paths->accountTempDir($account);
        $cacheFile = $temp . DIRECTORY_SEPARATOR . 'cache-size.json';

        try {
            if (is_file($cacheFile) && time() - (int) filemtime($cacheFile) < $ttl) {
                $data = json_decode((string) @file_get_contents($cacheFile), true);

                if (is_array($data) && isset($data['size']) && is_numeric($data['size'])) {
                    return max(0, (int) $data['size']);
                }
            }
        } catch (Throwable) {
            // Recalculate below.
        }

        $size = $this->directorySize($this->paths->accountRoot($account));

        try {
            File::ensureDirectoryExists($temp, 0700, true);
            @file_put_contents($cacheFile, json_encode(['size' => $size, 'calculated_at' => time()]), LOCK_EX);
        } catch (Throwable) {
            // Size cache is best effort.
        }

        return $size;
    }

    protected function directorySize(string $dir): int
    {
        if (!is_dir($dir)) {
            return 0;
        }

        $size = 0;

        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
            );

            foreach ($iterator as $file) {
                if ($file->isFile()) {
                    $size += $file->getSize();
                }
            }
        } catch (Throwable) {
            // Ignore unreadable entries.
        }

        return $size;
    }

    public static function formatBytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $value = max(0, $bytes);
        $i = 0;

        while ($value >= 1024 && $i < count($units) - 1) {
            $value /= 1024;
            $i++;
        }

        return ($i === 0 ? (string) (int) $value : number_format($value, $value >= 100 ? 0 : 1)) . ' ' . $units[$i];
    }

    public function clearAccount(Account $account): void
    {
        $temp = $this->paths->accountTempDir($account);

        if (is_dir($temp . DIRECTORY_SEPARATOR . 'offline-messages')) {
            File::deleteDirectory($temp . DIRECTORY_SEPARATOR . 'offline-messages');
        }

        @unlink($temp . DIRECTORY_SEPARATOR . 'offline-cached.json');
        @unlink($temp . DIRECTORY_SEPARATOR . 'offline-cache-checkpoint.json');
        @unlink($temp . DIRECTORY_SEPARATOR . 'offline-cache-progress.json');
        @unlink($temp . DIRECTORY_SEPARATOR . 'cache-size.json');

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

    /**
     * The cache sync is background work: back off briefly between chunks and
     * more when the background avatar worker has pending markers, so avatar
     * refresh and UI requests are not starved by IMAP downloads.
     */
    protected function yieldForAvatars(): void
    {
        $delay = 40_000;

        try {
            if (app(AvatarProgress::class)->pendingCount() > 0) {
                $delay = 350_000;
            }
        } catch (Throwable) {
            // Fall back to the small base delay.
        }

        usleep($delay);
    }

    protected function checkpointPath(Account $account): string
    {
        return $this->paths->accountTempDir($account) . DIRECTORY_SEPARATOR . 'offline-cache-checkpoint.json';
    }

    protected function progressPath(Account $account): string
    {
        return $this->paths->accountTempDir($account) . DIRECTORY_SEPARATOR . 'offline-cache-progress.json';
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function readJsonFile(string $file): ?array
    {
        try {
            if (!is_file($file)) {
                return null;
            }

            $data = json_decode((string) @file_get_contents($file), true);

            return is_array($data) ? $data : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $state
     */
    protected function writeJsonFile(string $file, array $state): void
    {
        try {
            $dir = dirname($file);
            File::ensureDirectoryExists($dir, 0700, true);
            $state['updated_at'] = time();
            $tmp = $file . '.' . bin2hex(random_bytes(4));
            @file_put_contents($tmp, json_encode($state), LOCK_EX);
            @rename($tmp, $file);
        } catch (Throwable) {
            // State files are best effort.
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function readCheckpoint(Account $account): ?array
    {
        return $this->readJsonFile($this->checkpointPath($account));
    }

    /**
     * @param  array<string, mixed>  $state
     */
    protected function writeAccountProgress(Account $account, array $state): void
    {
        $this->writeJsonFile($this->progressPath($account), $state);
    }

    /**
     * @param  array<string, mixed>  $state
     */
    protected function writeCheckpoint(Account $account, array $state): void
    {
        $this->writeJsonFile($this->checkpointPath($account), $state);
        $this->writeAccountProgress($account, $state);
    }

    /**
     * @param  array<string, mixed>  $state
     */
    protected function persistState(Account $account, array $state, bool $writeCheckpoint = true): void
    {
        if ($writeCheckpoint) {
            $this->writeCheckpoint($account, $state);

            return;
        }

        $this->writeAccountProgress($account, $state);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function accountProgress(Account $account): ?array
    {
        $state = $this->readJsonFile($this->progressPath($account));

        if (!$state) {
            return null;
        }

        $folders = is_array($state['folders'] ?? null) ? $state['folders'] : [];
        $done = (int) ($state['offset'] ?? 0);
        $total = (int) ($state['folder_count'] ?? 0);

        if ($total > 0) {
            $done = min($done, $total);
        }

        return [
            'active' => true,
            'percent' => round(max(0, min(100, (float) ($state['percent'] ?? 0))), 2),
            'label' => (string) ($state['label'] ?? ''),
            'done' => $done,
            'total' => $total,
            'folders_done' => (int) ($state['folder_index'] ?? 0),
            'folders_total' => max(1, count($folders)),
            'in_progress' => !empty($state['in_progress']),
        ];
    }

    public function clearAll(): void
    {
        foreach (Account::query()->get() as $account) {
            $this->clearAccount($account);
        }
    }

    public function syncAll(?int $onlyAccountId = null, ?string $onlyFolder = null): bool
    {
        $success = true;
        $accounts = Account::query()->active()->orderBy('sort_order')->orderBy('id')->get()
            ->filter(fn (Account $a) => $onlyAccountId === null || (int) $a->getKey() === $onlyAccountId)
            ->values();

        $forcedFolder = $onlyFolder !== null && $onlyFolder !== '';
        $plans = [];

        foreach ($accounts as $account) {
            if (!$this->isReachable($account, false)) {
                continue;
            }

            $full = $this->fullCache($account);
            $mode = $full ? 'full' : 'limit:' . $this->messageLimit($account);
            $folderIndex = 0;
            $offset = 0;
            $folderCount = null;
            $folders = null;

            if ($forcedFolder) {
                $folders = [$onlyFolder];
            } else {
                $checkpoint = $this->readCheckpoint($account);

                if ($checkpoint && !empty($checkpoint['in_progress'])
                    && ($checkpoint['mode'] ?? null) === $mode
                    && is_array($checkpoint['folders'] ?? null)) {
                    $candidate = array_values(array_filter($checkpoint['folders'], fn ($f) => is_string($f) && $f !== ''));

                    if ($candidate !== []) {
                        $storedIndex = max(0, (int) ($checkpoint['folder_index'] ?? 0));

                        if ($storedIndex >= count($candidate)) {
                            $this->writeCheckpoint($account, [
                                'in_progress' => false,
                                'mode' => $mode,
                                'folders' => $candidate,
                                'folder_index' => count($candidate),
                                'offset' => 0,
                                'folder_count' => null,
                                'percent' => 100,
                                'label' => '',
                            ]);

                            continue;
                        }

                        $folders = $candidate;
                        $folderIndex = $storedIndex;
                        $offset = max(0, (int) ($checkpoint['offset'] ?? 0));
                        $folderCount = isset($checkpoint['folder_count']) ? (int) $checkpoint['folder_count'] : null;
                    }
                }

                if ($folders === null) {
                    $fetched = $this->fetchFolders($account);

                    if ($fetched === null) {
                        $success = false;

                        continue;
                    }

                    $folders = array_values(array_filter($fetched, fn ($f) => is_string($f) && $f !== ''));

                    if ($folders === []) {
                        continue;
                    }

                    $this->writeCheckpoint($account, [
                        'in_progress' => true,
                        'mode' => $mode,
                        'folders' => $folders,
                        'folder_index' => 0,
                        'offset' => 0,
                        'folder_count' => null,
                        'percent' => 0,
                        'label' => $folders[0],
                    ]);
                }
            }

            if ($folders === []) {
                continue;
            }

            $plans[] = [
                'account' => $account,
                'folders' => $folders,
                'folder_index' => $folderIndex,
                'offset' => $offset,
                'folder_count' => $folderCount,
                'full' => $full,
                'mode' => $mode,
                'forced_folder' => $forcedFolder,
            ];
        }

        if ($plans === []) {
            return $success;
        }

        foreach ($plans as $plan) {
            $account = $plan['account'];
            $folders = $plan['folders'];
            $totalForAccount = count($folders);
            $index = $plan['folder_index'];
            $currentOffset = $plan['offset'];
            $folderCount = $plan['folder_count'];
            $full = $plan['full'];
            $mode = $plan['mode'];
            $forced = $plan['forced_folder'];
            $limit = $full ? null : $this->messageLimit($account);
            $chunk = 5;
            $aborted = false;
            $cacheBaseUrl = null;

            try {
                $cacheBaseUrl = $this->roundcube->cacheUrl($account);
            } catch (Throwable) {
                $cacheBaseUrl = null;
                $success = false;
            }

            for (; $index < $totalForAccount; $index++) {
                $folder = $folders[$index];

                $this->persistState($account, [
                    'in_progress' => true,
                    'mode' => $mode,
                    'folders' => $folders,
                    'folder_index' => $index,
                    'offset' => $currentOffset,
                    'folder_count' => $folderCount,
                    'percent' => round($index / max(1, $totalForAccount) * 100, 2),
                    'label' => $folder,
                ], !$forced);

                while ($full || $currentOffset < $limit) {
                    if ($folderCount !== null && $currentOffset >= $folderCount) {
                        break;
                    }

                    if (!$this->isReachable($account, false)) {
                        $aborted = true;
                        break;
                    }

                    if ($cacheBaseUrl === null) {
                        $aborted = true;
                        break;
                    }

                    $this->yieldForAvatars();

                    try {
                        $url = $cacheBaseUrl . '&' . http_build_query([
                            '_task' => 'mail',
                            '_action' => 'plugin.desktop_auth.cache_sync',
                            '_mode' => 'folder',
                            '_folder' => $folder,
                            '_limit' => $full ? $chunk : min($chunk, $limit - $currentOffset),
                            '_offset' => $currentOffset,
                        ], '', '&', PHP_QUERY_RFC3986);
                        $response = Http::timeout(45)->get($url);
                        $data = $response->json();

                        if (!is_array($data) || empty($data['ok'])) {
                            $aborted = true;
                            break;
                        }

                        if (isset($data['count'])) {
                            $folderCount = (int) $data['count'];
                        }
                    } catch (Throwable) {
                        $aborted = true;
                        break;
                    }

                    $currentOffset += $chunk;

                    if ($folderCount === null) {
                        $folderCount = $currentOffset;
                    }

                    $folderDone = $full ? min($currentOffset, max(0, $folderCount)) : min($currentOffset, max(1, $limit));
                    $folderTotal = $full ? max(1, $folderCount) : max(1, min($folderCount > 0 ? $folderCount : $limit, $limit));
                    $fraction = min(1, $folderDone / max(1, $folderTotal));

                    $this->persistState($account, [
                        'in_progress' => true,
                        'mode' => $mode,
                        'folders' => $folders,
                        'folder_index' => $index,
                        'offset' => $currentOffset,
                        'folder_count' => $folderCount,
                        'percent' => round(($index + $fraction) / max(1, $totalForAccount) * 100, 2),
                        'label' => $folder,
                    ], !$forced);

                }

                if ($aborted) {
                    $success = false;
                    break;
                }

                $currentOffset = 0;
                $folderCount = null;

                $nextIndex = $index + 1;
                $this->persistState($account, [
                    'in_progress' => true,
                    'mode' => $mode,
                    'folders' => $folders,
                    'folder_index' => $nextIndex,
                    'offset' => 0,
                    'folder_count' => null,
                    'percent' => round($nextIndex / max(1, $totalForAccount) * 100, 2),
                    'label' => $nextIndex < $totalForAccount ? $folders[$nextIndex] : '',
                ], !$forced);
            }

            if (!$aborted) {
                $this->persistState($account, [
                    'in_progress' => false,
                    'mode' => $mode,
                    'folders' => $folders,
                    'folder_index' => $totalForAccount,
                    'offset' => 0,
                    'folder_count' => null,
                    'percent' => 100,
                    'label' => '',
                ], !$forced);
            }

        }

        foreach ($accounts as $account) {
            try {
                app(\App\Services\Roundcube\RoundcubeServer::class)->stopCache($account);
            } catch (Throwable) {
                // Best effort cleanup.
            }
        }

        return $success;
    }
}
