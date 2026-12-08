<?php

namespace App\Services\Desktop;

use App\Models\Account;
use App\Models\Setting;
use Illuminate\Support\Facades\File;
use Throwable;

class ProviderIcon
{
    /**
     * @return array{data: string, mime: string}
     */
    public function forAccount(Account $account): array
    {
        $domains = $this->domains($account);

        try {
            $useFavicon = Setting::bool('provider_icon', true);
        } catch (Throwable) {
            $useFavicon = true;
        }

        if (!$useFavicon) {
            return $this->fallback($account, $domains);
        }

        $cacheDir = storage_path('roundcube-desktop/provider-icons');
        File::ensureDirectoryExists($cacheDir, 0700, true);

        $cache = $cacheDir . '/' . sha1('provider-v3|' . implode('|', $domains));
        $miss = $cache . '.miss';

        if (is_file($cache) && filemtime($cache) > time() - 86400) {
            $data = @file_get_contents($cache);
            $mime = is_string($data) ? $this->imageMime($data) : null;

            if ($mime !== null) {
                return ['data' => $data, 'mime' => $mime];
            }
        }

        if (!is_file($miss) || filemtime($miss) <= time() - 3600) {
            foreach ($domains as $domain) {
                if (!$this->validDomain($domain)) {
                    continue;
                }

                $icon = $this->discover($domain);

                if ($icon === null) {
                    continue;
                }

                $tmp = $cache . '.' . bin2hex(random_bytes(4));
                @file_put_contents($tmp, $icon['data'], LOCK_EX);
                @rename($tmp, $cache);
                @unlink($miss);

                return $icon;
            }

            @touch($miss);
        }

        return $this->fallback($account, $domains);
    }

    /**
     * @return array<int, string>
     */
    protected function domains(Account $account): array
    {
        $host = preg_replace('#^[a-z][a-z0-9+.-]*://#i', '', $account->imap_host) ?? $account->imap_host;
        $host = preg_replace('#[:/].*$#', '', $host) ?? $host;
        $email = null;

        if (is_string($account->email) && str_contains($account->email, '@')) {
            $email = strtolower(trim(substr(strrchr($account->email, '@'), 1)));
        }

        $domains = [];

        foreach (array_filter([strtolower(trim((string) $host)), $email]) as $domain) {
            $domains[] = $domain;

            if (!str_starts_with($domain, 'www.')) {
                $domains[] = 'www.' . $domain;
            }
        }

        return array_values(array_unique($domains));
    }

    /**
     * @return array{data: string, mime: string}|null
     */
    protected function discover(string $domain): ?array
    {
        $base = 'https://' . $domain . '/';
        $html = $this->download($base);

        if ($html !== null && stripos($html, '<html') !== false) {
            preg_match_all('/<link\b[^>]*>/i', $html, $tags);

            foreach ($tags[0] as $tag) {
                if (!preg_match('/\brel\s*=\s*["\'][^"\']*icon[^"\']*["\']/i', $tag)) {
                    continue;
                }

                if (!preg_match('/\bhref\s*=\s*["\']([^"\']+)["\']/i', $tag, $href) || str_starts_with($href[1], 'data:')) {
                    continue;
                }

                $icon = $this->fetchIcon($this->resolveUrl($base, $href[1]));

                if ($icon !== null) {
                    return $icon;
                }
            }
        }

        foreach (['/apple-touch-icon.png', '/apple-touch-icon-precomposed.png', '/favicon.png', '/favicon.ico'] as $path) {
            $icon = $this->fetchIcon($base . ltrim($path, '/'));

            if ($icon !== null) {
                return $icon;
            }
        }

        return null;
    }

    /**
     * @return array{data: string, mime: string}|null
     */
    protected function fetchIcon(string $url): ?array
    {
        $data = $this->download($url);
        $mime = is_string($data) ? $this->imageMime($data) : null;

        return $data !== null && $mime !== null ? ['data' => $data, 'mime' => $mime] : null;
    }

    protected function resolveUrl(string $base, string $href): string
    {
        if (preg_match('#^https?://#i', $href)) {
            return $href;
        }

        if (str_starts_with($href, '//')) {
            return 'https:' . $href;
        }

        $parts = parse_url($base);
        $scheme = $parts['scheme'] ?? 'https';
        $host = $parts['host'] ?? '';
        $path = $parts['path'] ?? '/';

        if (str_starts_with($href, '/')) {
            return $scheme . '://' . $host . $href;
        }

        return $scheme . '://' . $host . rtrim(dirname($path), '/') . '/' . $href;
    }

    protected function validDomain(string $domain): bool
    {
        return (bool) preg_match('/^(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/i', $domain);
    }

    protected function download(string $url): ?string
    {
        if (function_exists('curl_init')) {
            $handle = curl_init($url);

            curl_setopt_array($handle, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 3,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_TIMEOUT => 5,
                CURLOPT_USERAGENT => 'Roundcube Desktop/0.1',
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
            ]);

            $data = curl_exec($handle);
            $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            curl_close($handle);

            return is_string($data) && $status >= 200 && $status < 300 ? $data : null;
        }

        $context = stream_context_create([
            'http' => ['timeout' => 4, 'follow_location' => 1, 'max_redirects' => 3, 'user_agent' => 'Roundcube Desktop/0.1'],
            'https' => ['timeout' => 4, 'user_agent' => 'Roundcube Desktop/0.1'],
        ]);

        $data = @file_get_contents($url, false, $context);

        return is_string($data) ? $data : null;
    }

    protected function imageMime(string $data): ?string
    {
        $info = @getimagesizefromstring($data);

        if ($info === false) {
            return null;
        }

        return match ($info[2]) {
            IMAGETYPE_PNG => 'image/png',
            IMAGETYPE_GIF => 'image/gif',
            IMAGETYPE_JPEG => 'image/jpeg',
            IMAGETYPE_ICO => 'image/x-icon',
            default => null,
        };
    }

    /**
     * @param  array<int, string>  $domains
     * @return array{data: string, mime: string}
     */
    protected function fallback(Account $account, array $domains): array
    {
        $label = $domains[1] ?? $domains[0] ?? (string) $account->name;
        $letter = mb_strtoupper(mb_substr($label !== '' ? $label : (string) $account->name, 0, 1, 'UTF-8'), 'UTF-8');
        $letter = $letter !== '' ? $letter : '?';
        $hue = hexdec(substr(sha1('provider|' . $label), 0, 4)) % 360;

        return [
            'data' => '<svg xmlns="http://www.w3.org/2000/svg" width="64" height="64" viewBox="0 0 64 64">'
                . '<circle cx="32" cy="32" r="32" fill="hsl(' . $hue . ',58%,55%)"/>'
                . '<text x="32" y="43" text-anchor="middle" font-family="Arial, sans-serif" font-size="32" font-weight="700" fill="#fff">'
                . htmlspecialchars($letter, ENT_QUOTES, 'UTF-8')
                . '</text></svg>',
            'mime' => 'image/svg+xml',
        ];
    }
}
