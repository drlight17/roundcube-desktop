<?php

namespace App\Services\Desktop;

use App\Models\Account;
use App\Services\Roundcube\AppPaths;

/**
 * Reads the avatars the Roundcube Gravatar/desktop_avatars plugins already
 * fetched and cached, so the shell and notifications show the same image.
 */
class AvatarCache
{
    public function __construct(
        protected PluginSettings $preferences,
        protected AppPaths $paths,
    ) {}

    /**
     * Photo version for an email: the newest mtime among the caches that can hold
     * its photo (LDAP, Gravatar/custom, domain icon). 0 while none is cached. Must
     * match desktop_avatars::photoVersion(), so a URL token from either side
     * changes at the same time.
     */
    public function version(Account $account, string $email): int
    {
        $email = strtolower(trim($email));

        if ($email === '') {
            return 0;
        }

        $temp = $this->paths->accountTempDir($account);
        $domain = strtolower((string) (explode('@', $email, 2)[1] ?? ''));

        $candidates = [
            $temp . '/ldap-photos/' . sha1($email),
            $temp . '/desktop-avatars/' . sha1($email),
            $temp . '/desktop-avatar-domains/' . sha1('domain-v2|' . $domain),
        ];

        $version = 0;

        foreach ($candidates as $file) {
            if (is_file($file)) {
                $version = max($version, (int) @filemtime($file));
            }
        }

        return $version;
    }

    /**
     * Queue every avatar source for an address for the background worker: LDAP
     * photo, configured Gravatar/custom photo and the domain icon. Used after
     * clearing caches so known tabs rebuild immediately.
     */
    public function queueRefresh(Account $account, string $email): void
    {
        $email = strtolower(trim($email));

        if ($email === '') {
            return;
        }

        $tempDir = $this->paths->accountTempDir($account);
        $ldapDir = $tempDir . '/ldap-photos';

        @mkdir($ldapDir . '/wanted', 0700, true);
        @file_put_contents($ldapDir . '/wanted/' . sha1($email), $email . "\n", LOCK_EX);

        if (!$this->preferences->get('avatars.enabled', true)) {
            return;
        }

        $this->gravatarPhoto($tempDir, $email, false);
        $this->domainIcon($tempDir, $email, false);
    }

    /**
     * Avatar for an email from the caches only. Never touches the network, so it
     * is safe on a request path: a miss returns null (the caller shows the letter
     * avatar) and the remote photo is queued for the background worker.
     *
     * @return array{data: string, mime: string}|null
     */
    public function cachedForEmail(Account $account, string $email): ?array
    {
        return $this->forEmail($account, $email, false);
    }

    /**
     * @return array{data: string, mime: string}|null
     */
    public function forEmail(Account $account, string $email, bool $fetch = true): ?array
    {
        $email = strtolower(trim($email));

        if ($email === '') {
            return null;
        }

        // LDAP address book photos have priority over every other source. Always
        // prefer the photo the background worker stored for this account.
        $ldapDir = $this->paths->accountTempDir($account) . '/ldap-photos';
        $ldapFile = $ldapDir . '/' . sha1($email);
        $ldapCached = $this->readImage($ldapFile, null);

        if ($ldapCached !== null) {
            return $ldapCached;
        }

        if ($fetch) {
            try {
                $ldap = app(LdapDirectory::class)->avatarForEmail($email);

                if ($ldap !== null) {
                    @mkdir($ldapDir, 0700, true);
                    @file_put_contents($ldapFile, $ldap['data'], LOCK_EX);
                    @unlink($ldapFile . '.miss');

                    return $ldap;
                }
            } catch (\Throwable) {
                // Fall through to the other avatar sources.
            }
        } else {
            // Ask the background worker to look this address up in LDAP, unless a
            // recent lookup already found nothing (a miss is kept for an hour).
            $ldapMiss = $ldapFile . '.miss';

            if (!(is_file($ldapMiss) && filemtime($ldapMiss) > time() - 3600)) {
                @mkdir($ldapDir . '/wanted', 0700, true);
                @file_put_contents($ldapDir . '/wanted/' . sha1($email), $email . "\n", LOCK_EX);
            }
        }

        if (!$this->preferences->get('avatars.enabled', true)) {
            return null;
        }

        $tempDir = $this->paths->accountTempDir($account);
        $photo = $this->gravatarPhoto($tempDir, $email, $fetch);

        if ($photo !== null) {
            return $photo;
        }

        return $this->domainIcon($tempDir, $email, $fetch);
    }

    protected function gravatarPhoto(string $tempDir, string $email, bool $fetch = true): ?array
    {
        $size = max(32, min(512, (int) $this->preferences->get('avatars.size', 128)));
        $vars = [
            '%%' => '%',
            '%z' => (string) $size,
            '%r' => 'g',
            '%s' => 'https',
            '%e' => rawurlencode($email),
            '%m' => md5($email),
            '%a' => sha1($email),
            '%d' => rawurlencode((string) (explode('@', $email, 2)[1] ?? '')),
        ];

        $urls = [];
        $custom = trim((string) $this->preferences->get('avatars.custom_source', ''));

        if ($custom !== '') {
            $urls[] = strtr($custom, $vars);
        }

        if ($this->preferences->get('avatars.gravatar', true)) {
            $urls[] = strtr('%s://www.gravatar.com/avatar/%m?s=%z&r=%r&d=404', $vars);
        }

        foreach ($urls as $url) {
            $file = $tempDir . '/desktop-avatars/' . sha1($url);
            $icon = $this->readImage($file);

            if ($icon !== null) {
                return $icon;
            }

            if (!$fetch) {
                $this->queueFetch($url, $tempDir . '/desktop-avatars');

                continue;
            }

            // Background caller: fetch now and cache it where the plugins look.
            $fetched = $this->fetchImage($url);

            if ($fetched !== null) {
                @mkdir($tempDir . '/desktop-avatars', 0700, true);
                @file_put_contents($file, $fetched['data'], LOCK_EX);

                return $fetched;
            }
        }

        return null;
    }

    /**
     * Record a photo URL for the background worker (WarmAvatarCacheJob), the
     * same marker the Roundcube plugins write.
     */
    protected function queueFetch(string $url, string $cacheDir): void
    {
        $wanted = $cacheDir . '/wanted';

        if (!is_dir($wanted) && !@mkdir($wanted, 0700, true) && !is_dir($wanted)) {
            return;
        }

        @file_put_contents($wanted . '/' . sha1($url), $url . "\n", LOCK_EX);
    }

    /**
     * @return array{data: string, mime: string}|null
     */
    protected function fetchImage(string $url): ?array
    {
        $context = stream_context_create([
            'http' => ['timeout' => 4, 'follow_location' => 1, 'max_redirects' => 3, 'ignore_errors' => true],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);

        $data = @file_get_contents($url, false, $context);

        if ($data === false) {
            return null;
        }

        $info = @getimagesizefromstring($data);

        if ($info === false) {
            return null;
        }

        return ['data' => $data, 'mime' => image_type_to_mime_type($info[2])];
    }

    /**
     * Domain site icon, using the same cache file and fetch order as the
     * desktop_avatars plugin, so notifications show what the mailbox shows.
     * A missing icon is fetched here, so a notification does not need a prior
     * message view to show the sender's icon.
     */
    protected function domainIcon(string $tempDir, string $email, bool $fetch = true): ?array
    {
        $domain = strtolower((string) (explode('@', $email, 2)[1] ?? ''));

        if ($domain === '' || !$this->preferences->get('avatars.domain_icons', false)) {
            return null;
        }

        if (!preg_match('/^(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/i', $domain)) {
            return null;
        }

        $dir = $tempDir . '/desktop-avatar-domains';
        $cache = $dir . '/' . sha1('domain-v2|' . $domain);
        $miss = $cache . '.miss4';

        $icon = $this->readImage($cache);

        if ($icon !== null) {
            return $icon;
        }

        if (is_file($miss) && filemtime($miss) > time() - 3600) {
            return null;
        }

        if (!$fetch) {
            // Domain icons are wanted by domain; the worker tries the same URLs.
            @mkdir($dir . '/wanted', 0700, true);
            @file_put_contents($dir . '/wanted/' . sha1('domain|' . $domain), $domain . "\n", LOCK_EX);

            return null;
        }

        $icon = app(\App\Services\Desktop\FaviconFinder::class)->first($domain);

        if ($icon !== null) {
            @mkdir($dir, 0700, true);
            $tmp = $cache . '.' . bin2hex(random_bytes(4));
            @file_put_contents($tmp, $icon['data'], LOCK_EX);
            @rename($tmp, $cache);
            @unlink($miss);

            return ['data' => $icon['data'], 'mime' => $icon['mime']];
        }

        @mkdir($dir, 0700, true);
        @touch($miss);

        return null;
    }

    protected function readImage(string $file, ?int $maxAge = 86400): ?array
    {
        if (!is_file($file) || ($maxAge !== null && filemtime($file) <= time() - $maxAge)) {
            return null;
        }

        $data = @file_get_contents($file);
        $info = $data !== false ? @getimagesizefromstring($data) : false;

        return $info !== false ? ['data' => $data, 'mime' => image_type_to_mime_type($info[2])] : null;
    }
}
