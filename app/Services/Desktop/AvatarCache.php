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
     * @return array{data: string, mime: string}|null
     */
    public function forEmail(Account $account, string $email): ?array
    {
        $email = strtolower(trim($email));

        if ($email === '') {
            return null;
        }

        // LDAP address book photos have priority over every other source.
        try {
            $ldap = app(LdapDirectory::class)->avatarForEmail($email);

            if ($ldap !== null) {
                return $ldap;
            }
        } catch (\Throwable) {
            // Fall through to the other avatar sources.
        }

        if (!$this->preferences->get('avatars.enabled', true)) {
            return null;
        }

        $tempDir = $this->paths->accountTempDir($account);
        $photo = $this->gravatarPhoto($tempDir, $email);

        if ($photo !== null) {
            return $photo;
        }

        return $this->domainIcon($tempDir, $email);
    }

    protected function gravatarPhoto(string $tempDir, string $email): ?array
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

            // Not viewed yet: fetch it now and cache it where the plugins look,
            // so a notification can show the avatar without a prior message view.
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
    protected function domainIcon(string $tempDir, string $email): ?array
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
        $miss = $cache . '.miss';

        $icon = $this->readImage($cache);

        if ($icon !== null) {
            return $icon;
        }

        if (is_file($miss) && filemtime($miss) > time() - 3600) {
            return null;
        }

        foreach ([
            'https://' . $domain . '/apple-touch-icon.png',
            'https://' . $domain . '/apple-touch-icon-precomposed.png',
            'https://' . $domain . '/favicon.ico',
        ] as $url) {
            $fetched = $this->fetchImage($url);

            if ($fetched === null) {
                continue;
            }

            @mkdir($dir, 0700, true);
            $tmp = $cache . '.' . bin2hex(random_bytes(4));
            @file_put_contents($tmp, $fetched['data'], LOCK_EX);
            @rename($tmp, $cache);
            @unlink($miss);

            return $fetched;
        }

        @mkdir($dir, 0700, true);
        @touch($miss);

        return null;
    }

    protected function readImage(string $file): ?array
    {
        if (!is_file($file) || filemtime($file) <= time() - 86400) {
            return null;
        }

        $data = @file_get_contents($file);
        $info = $data !== false ? @getimagesizefromstring($data) : false;

        return $info !== false ? ['data' => $data, 'mime' => image_type_to_mime_type($info[2])] : null;
    }
}
