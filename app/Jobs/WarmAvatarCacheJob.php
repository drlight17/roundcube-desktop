<?php

namespace App\Jobs;

use App\Models\Account;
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

    private const MAX_PER_RUN = 20;

    private const MAX_SECONDS = 15;

    private const DOWNLOAD_TIMEOUT = 3;

    public function handle(AppPaths $paths): void
    {
        $budget = self::MAX_PER_RUN;
        $deadline = microtime(true) + self::MAX_SECONDS;
        $previousSocketTimeout = ini_set('default_socket_timeout', (string) self::DOWNLOAD_TIMEOUT);

        try {
            $accounts = Account::query()->get()->all();

            // Round-robin across accounts: one marker per account per round, so a
            // busy account cannot starve the others while the budget lasts.
            while ($accounts !== [] && $budget > 0 && microtime(true) < $deadline) {
                $progressed = false;

                foreach ($accounts as $account) {
                    if ($budget <= 0 || microtime(true) >= $deadline) {
                        break;
                    }

                    $tempDir = $paths->accountTempDir($account);
                    $used = $this->drainLdap($tempDir . '/ldap-photos', 1, $deadline);

                    if ($used === 0) {
                        $used = $this->drainUrls($tempDir . '/desktop-avatars/wanted', $tempDir . '/desktop-avatars', 1, $deadline);
                    }

                    if ($used === 0) {
                        $used = $this->drainDomains($tempDir . '/desktop-avatar-domains/wanted', $tempDir . '/desktop-avatar-domains', 1, $deadline);
                    }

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
        }
    }

    /**
     * Look up each queued address in the LDAP address books. The result (photo
     * or a miss) is stored where the request path reads it.
     */
    protected function drainLdap(string $dir, int $budget, float $deadline): int
    {
        $done = 0;

        foreach ($this->markers($dir . '/wanted', $budget) as $marker) {
            if (microtime(true) >= $deadline) {
                break;
            }

            $email = strtolower(trim((string) @file_get_contents($marker)));
            $photo = null;

            if ($email !== '') {
                try {
                    $photo = app(\App\Services\Desktop\LdapDirectory::class)->avatarForEmail($email);
                } catch (Throwable) {
                    $photo = null;
                }
            }

            $cache = $dir . '/' . sha1($email);

            if ($photo !== null) {
                $this->store($cache, $photo['data']);
            } else {
                @touch($cache . '.miss');
            }

            @unlink($marker);
            $done++;
        }

        return $done;
    }

    /**
     * Fetch each queued photo URL and cache it under sha1(url), like the plugins.
     */
    protected function drainUrls(string $wanted, string $cacheDir, int $budget, float $deadline): int
    {
        $done = 0;

        foreach ($this->markers($wanted, $budget) as $marker) {
            if (microtime(true) >= $deadline) {
                break;
            }

            $url = trim((string) @file_get_contents($marker));
            $data = $url !== '' && preg_match('#^https?://#i', $url) ? $this->download($url) : null;

            if ($data !== null) {
                $this->store($cacheDir . '/' . sha1($url), $data);
            } else {
                @touch($cacheDir . '/' . sha1($url) . '.miss');
            }

            @unlink($marker);
            $done++;
        }

        return $done;
    }

    /**
     * Fetch the site icon of each queued domain, in the same order the plugins use.
     */
    protected function drainDomains(string $wanted, string $cacheDir, int $budget, float $deadline): int
    {
        $done = 0;

        foreach ($this->markers($wanted, $budget) as $marker) {
            if (microtime(true) >= $deadline) {
                break;
            }

            $domain = strtolower(trim((string) @file_get_contents($marker)));
            $cache = $cacheDir . '/' . sha1('domain-v2|' . $domain);

            // The icon is already cached (a stale marker from an earlier cache
            // version): just drop the marker.
            if (is_file($cache) && filemtime($cache) > time() - 86400) {
                @unlink($cache . '.miss3');
                @unlink($marker);
                $done++;

                continue;
            }

            $icon = null;

            if (preg_match('/^(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/i', $domain) && microtime(true) < $deadline) {
                $icon = app(\App\Services\Desktop\FaviconFinder::class)->first($domain, $deadline);
            }

            if ($icon !== null) {
                $this->store($cache, $icon['data']);
                @unlink($cache . '.miss3');
            } else {
                @touch($cache . '.miss3');
            }

            @unlink($marker);
            $done++;
        }

        return $done;
    }

    /**
     * @return \Generator<string>
     */
    protected function markers(string $dir, int $limit): \Generator
    {
        if (!is_dir($dir) || $limit <= 0) {
            return;
        }

        $files = glob($dir . '/*') ?: [];

        foreach (array_slice($files, 0, $limit) as $file) {
            if (is_file($file)) {
                yield $file;
            }
        }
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
