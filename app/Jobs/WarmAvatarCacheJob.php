<?php

namespace App\Jobs;

use App\Models\Account;
use App\Services\Desktop\AvatarPriority;
use App\Services\Desktop\AvatarProgress;
use Illuminate\Support\Facades\Cache;
use App\Services\Roundcube\AppPaths;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Fetches the sender photos and domain icons that the Roundcube plugins asked
 * for while rendering a list. Those plugins only read the shared cache during a
 * request; this job does the slow remote downloads out of band and writes the
 * same cache files, so the next render shows the real image.
 */
class WarmAvatarCacheJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    // The queue worker enforces 60s; leave plenty of headroom. Items left over
    // stay queued as markers and are picked up by the next watcher cycle.
    public int $timeout = 45;

    public int $tries = 1;

    public function __construct()
    {
        $this->onQueue('avatars');
    }

    private const MAX_PER_RUN = 40;

    private const MAX_SECONDS = 20;

    private const DOWNLOAD_TIMEOUT = 3;

    public function handle(AppPaths $paths): void
    {
        $budget = self::MAX_PER_RUN;
        $deadline = microtime(true) + self::MAX_SECONDS;
        $previousSocketTimeout = ini_set('default_socket_timeout', (string) self::DOWNLOAD_TIMEOUT);

        try {
            $context = app(AvatarPriority::class)->context();
            $activeAccountId = (int) ($context['account_id'] ?? 0);
            $accounts = Account::query()->active()->orderBy('sort_order')->orderBy('id')->get()->all();

            if ($activeAccountId > 0) {
                usort($accounts, function ($a, $b) use ($activeAccountId) {
                    $ra = (int) $a->getKey() === $activeAccountId ? 0 : 1;
                    $rb = (int) $b->getKey() === $activeAccountId ? 0 : 1;

                    return $ra <=> $rb;
                });
            }

            // Round-robin across accounts; the account the user is looking at gets
            // a bigger share, and its visible senders go first inside drainAccount.
            while ($accounts !== [] && $budget > 0 && microtime(true) < $deadline) {
                $progressed = false;

                foreach ($accounts as $account) {
                    if ($budget <= 0 || microtime(true) >= $deadline) {
                        break;
                    }

                    $isActive = $activeAccountId > 0 && (int) $account->getKey() === $activeAccountId;
                    $limit = min($budget, $isActive ? 3 : 1);
                    $tempDir = $paths->accountTempDir($account);
                    $used = $this->drainAccount($account, $tempDir, $limit, $deadline, $context, $activeAccountId);

                    if ($used > 0) {
                        $budget -= $used;
                        $progressed = true;
                    }
                }

                if (!$progressed) {
                    break;
                }
            }
        } finally {
            if ($previousSocketTimeout !== false) {
                ini_set('default_socket_timeout', (string) $previousSocketTimeout);
            }

            Cache::forget('avatar-warm-dispatch');
        }

        // More markers may remain after the batch/time budget: queue another run
        // so rebuilds complete even when the watcher is busy or not running.
        if ($budget < self::MAX_PER_RUN) {
            try {
                self::dispatch();
            } catch (Throwable) {
                // The watcher will dispatch it on its next cycle.
            }
        }
    }

    /**
     * Process the highest-priority pending markers for one account: markers for
     * senders visible in the active mailbox/tab first, then newest markers.
     */
    protected function drainAccount(Account $account, string $tempDir, int $limit, float $deadline, array $context, int $activeAccountId): int
    {
        if ($limit <= 0 || microtime(true) >= $deadline) {
            return 0;
        }

        $sources = [
            'ldap' => $tempDir . '/ldap-photos',
            'avatar' => $tempDir . '/desktop-avatars',
            'domain' => $tempDir . '/desktop-avatar-domains',
        ];
        $items = [];

        foreach ($sources as $type => $base) {
            $wanted = $base . '/wanted';

            if (!is_dir($wanted)) {
                continue;
            }

            foreach (glob($wanted . '/*') ?: [] as $marker) {
                if (!is_file($marker)) {
                    continue;
                }

                $items[] = [
                    'type' => $type,
                    'marker' => $marker,
                    'base' => $base,
                    'value' => trim((string) @file_get_contents($marker)),
                    'mtime' => (int) @filemtime($marker),
                ];
            }
        }

        if ($items === []) {
            return 0;
        }

        $isActive = $activeAccountId > 0 && (int) $account->getKey() === $activeAccountId;

        foreach ($items as &$item) {
            $matched = $this->matchesContext($item, $context);
            // active + visible sender = 0, active other = 1, other account + visible = 2, other = 3
            $item['score'] = ($isActive ? 0 : 2) + ($matched ? 0 : 1);
        }
        unset($item);

        usort($items, function ($a, $b) {
            if ($a['score'] !== $b['score']) {
                return $a['score'] <=> $b['score'];
            }

            if ($a['mtime'] !== $b['mtime']) {
                return $b['mtime'] <=> $a['mtime'];
            }

            return strcmp($a['type'], $b['type']);
        });

        $done = 0;

        foreach ($items as $item) {
            if ($done >= $limit || microtime(true) >= $deadline) {
                break;
            }

            if (!is_file($item['marker'])) {
                continue;
            }

            if ($item['type'] === 'ldap') {
                $this->processLdapMarker($item['marker'], $item['base'], $item['value']);
            } elseif ($item['type'] === 'avatar') {
                $this->processUrlMarker($item['marker'], $item['base'], $item['value']);
            } else {
                $this->processDomainMarker($item['marker'], $item['base'], $item['value'], $deadline);
            }

            $done++;
        }

        return $done;
    }

    protected function matchesContext(array $item, array $context): bool
    {
        $value = strtolower(trim((string) ($item['value'] ?? '')));

        if ($value === '') {
            return false;
        }

        if ($item['type'] === 'ldap') {
            return in_array($value, (array) ($context['emails'] ?? []), true);
        }

        if ($item['type'] === 'domain') {
            foreach ((array) ($context['domains'] ?? []) as $domain) {
                if ($domain !== '' && ($value === $domain || str_ends_with($value, '.' . $domain))) {
                    return true;
                }
            }

            return false;
        }

        foreach ((array) ($context['md5s'] ?? []) as $md5) {
            if ($md5 !== '' && str_contains($value, strtolower($md5))) {
                return true;
            }
        }

        foreach ((array) ($context['emails'] ?? []) as $email) {
            if ($email !== '' && (str_contains($value, $email) || str_contains($value, strtolower(rawurlencode($email))))) {
                return true;
            }
        }

        return false;
    }

    protected function processLdapMarker(string $marker, string $cacheDir, string $email): void
    {
        $email = strtolower(trim($email));
        $photo = null;

        if ($email !== '') {
            try {
                $photo = app(\App\Services\Desktop\LdapDirectory::class)->avatarForEmail($email);
            } catch (Throwable) {
                $photo = null;
            }
        }

        $cache = $cacheDir . '/' . sha1($email);

        if ($photo !== null) {
            $this->store($cache, $photo['data']);
        } else {
            @touch($cache . '.miss');
        }

        @unlink($marker);
        app(AvatarProgress::class)->record('ldap', $email);
    }

    protected function processUrlMarker(string $marker, string $cacheDir, string $url): void
    {
        $url = trim($url);
        $data = $url !== '' && preg_match('#^https?://#i', $url) ? $this->download($url) : null;

        if ($data !== null) {
            $this->store($cacheDir . '/' . sha1($url), $data);
        } else {
            @touch($cacheDir . '/' . sha1($url) . '.miss');
        }

        @unlink($marker);
        app(AvatarProgress::class)->record('avatar', (string) (parse_url($url, PHP_URL_HOST) ?: $url));
    }

    protected function processDomainMarker(string $marker, string $cacheDir, string $domain, float $deadline): void
    {
        $domain = strtolower(trim($domain));
        $cache = $cacheDir . '/' . sha1('domain-v2|' . $domain);

        // The icon is already cached (a stale marker from an earlier cache
        // version): just drop the marker.
        if (is_file($cache) && filemtime($cache) > time() - 86400) {
            @unlink($cache . '.miss5');
            @unlink($marker);
            app(AvatarProgress::class)->record('domain', $domain);

            return;
        }

        $icon = null;

        if (preg_match('/^(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/i', $domain) && microtime(true) < $deadline) {
            $icon = app(\App\Services\Desktop\FaviconFinder::class)->first($domain, $deadline);
        }

        if ($icon !== null) {
            $this->store($cache, $icon['data']);
            @unlink($cache . '.miss5');
        } else {
            @touch($cache . '.miss5');
        }

        @unlink($marker);
        app(AvatarProgress::class)->record('domain', $domain);
    }

    /**
     * Download an image, or null when the host is unreachable or not an image.
     */
    protected function download(string $url): ?string
    {
        try {
            $context = stream_context_create([
                'http' => ['timeout' => self::DOWNLOAD_TIMEOUT, 'follow_location' => 1, 'max_redirects' => 3, 'ignore_errors' => true, 'user_agent' => 'Roundcube Desktop/0.1'],
                'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
            ]);

            $data = @file_get_contents($url, false, $context);

            if (!is_string($data) || $data === '' || @getimagesizefromstring($data) === false) {
                return null;
            }

            return $data;
        } catch (Throwable) {
            return null;
        }
    }

    protected function store(string $file, string $data): void
    {
        $dir = dirname($file);

        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return;
        }

        $tmp = $file . '.' . bin2hex(random_bytes(4));
        @file_put_contents($tmp, $data, LOCK_EX);
        @rename($tmp, $file);
    }
}
