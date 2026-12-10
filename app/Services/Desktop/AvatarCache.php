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

        if ($email === '' || !$this->preferences->get('avatars.enabled', true)) {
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
            $icon = $this->readImage($tempDir . '/desktop-avatars/' . sha1($url));

            if ($icon !== null) {
                return $icon;
            }
        }

        return null;
    }

    protected function domainIcon(string $tempDir, string $email): ?array
    {
        $domain = (string) (explode('@', $email, 2)[1] ?? '');

        if ($domain === '' || !$this->preferences->get('avatars.domain_icons', false)) {
            return null;
        }

        return $this->readImage($tempDir . '/desktop-avatar-domains/' . sha1('domain-v2|' . strtolower($domain)));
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
