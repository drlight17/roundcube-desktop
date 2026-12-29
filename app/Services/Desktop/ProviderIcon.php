<?php

namespace App\Services\Desktop;

use App\Models\Account;
use App\Jobs\FetchProviderIconsJob;
use App\Models\Setting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Throwable;

class ProviderIcon
{
    private const CACHE_TTL = 86400;

    private const DISCOVER_SECONDS = 25;

    /**
     * @return array{data: string, mime: string}
     */
    /**
     * @return array<string, mixed>
     */
    public function exportAccountIcon(Account $account): array
    {
        $result = [];

        if (!empty($account->uploaded_icon)) {
            $file = $this->uploadedIconPath($account);

            if (is_file($file)) {
                $data = @file_get_contents($file);

                if ($data !== false) {
                    $result['uploaded'] = [
                        'extension' => preg_replace('/[^a-z0-9]/', '', strtolower((string) $account->uploaded_icon)),
                        'data' => base64_encode($data),
                    ];
                }
            }
        }

        $cacheFile = $this->cacheFile($account);

        if (is_file($cacheFile)) {
            $decoded = json_decode((string) @file_get_contents($cacheFile), true);

            if (is_array($decoded) && $decoded !== []) {
                $result['provider_cache'] = $decoded;
            }
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $icon
     */
    public function importAccountIcon(Account $account, array $icon): void
    {
        $uploaded = $icon['uploaded'] ?? null;

        if (is_array($uploaded)) {
            $ext = preg_replace('/[^a-z0-9]/', '', strtolower((string) ($uploaded['extension'] ?? '')));
            $data = base64_decode((string) ($uploaded['data'] ?? ''), true);

            if ($ext !== '' && $data !== false && $data !== '') {
                $dir = storage_path('app/account-icons');
                @mkdir($dir, 0700, true);
                $file = $dir . DIRECTORY_SEPARATOR . $account->getKey() . '.' . $ext;
                $tmp = $file . '.' . bin2hex(random_bytes(4));
                @file_put_contents($tmp, $data, LOCK_EX);
                @rename($tmp, $file);
                @chmod($file, 0600);

                $account->forceFill(['uploaded_icon' => $ext])->save();
            }
        }

        $cache = $icon['provider_cache'] ?? null;

        if (is_array($cache) && $cache !== []) {
            $clean = [];

            foreach ($cache as $item) {
                if (is_array($item) && isset($item['data'])) {
                    $clean[] = [
                        'key' => (string) ($item['key'] ?? ''),
                        'url' => (string) ($item['url'] ?? ''),
                        'mime' => (string) ($item['mime'] ?? ''),
                        'data' => (string) $item['data'],
                    ];
                }
            }

            if ($clean !== []) {
                $file = $this->cacheFile($account);
                @mkdir(dirname($file), 0700, true);
                $tmp = $file . '.' . bin2hex(random_bytes(4));
                @file_put_contents($tmp, json_encode($clean), LOCK_EX);
                @rename($tmp, $file);
                @chmod($file, 0600);
            }
        }
    }

    /**
     * Absolute path of an account's uploaded icon file.
     */
    public function uploadedIconPath(Account $account): string
    {
        $ext = preg_replace('/[^a-z0-9]/', '', strtolower((string) ($account->uploaded_icon ?? '')));

        return storage_path('app/account-icons/' . $account->getKey() . '.' . ($ext !== '' ? $ext : 'png'));
    }

    /**
     * @return array{data: string, mime: string}|null
     */
    protected function uploadedIcon(Account $account): ?array
    {
        if (empty($account->uploaded_icon)) {
            return null;
        }

        $file = $this->uploadedIconPath($account);

        if (!is_file($file)) {
            return null;
        }

        $data = @file_get_contents($file);
        $mime = @mime_content_type($file) ?: 'image/png';

        return $data !== false ? ['data' => $data, 'mime' => $mime] : null;
    }

    public function forAccount(Account $account): array
    {
        // An explicitly uploaded icon always wins.
        $uploaded = $this->uploadedIcon($account);

        if ($uploaded !== null) {
            return $uploaded;
        }

        try {
            $useFavicon = Setting::bool('provider_icon', true);
        } catch (Throwable) {
            $useFavicon = true;
        }

        if (!$useFavicon) {
            return $this->fallback($account);
        }

        $candidates = $this->cachedCandidates($account);

        if ($candidates === null) {
            $this->scheduleFetch($account);

            return $this->fallback($account);
        }

        $selected = (string) ($account->provider_icon ?? '');

        foreach ($candidates as $candidate) {
            if ($selected !== '' && $candidate['key'] === $selected) {
                return ['data' => $candidate['data'], 'mime' => $candidate['mime']];
            }
        }

        if ($candidates !== []) {
            return ['data' => $candidates[0]['data'], 'mime' => $candidates[0]['mime']];
        }

        return $this->fallback($account);
    }

    /**
     * @return array<int, array{key: string, url: string, mime: string, data: string}>
     */
    /**
     * Candidates from cache only. When none are cached, a background fetch is
     * scheduled and an empty list returned, so pages open fast.
     */
    public function cached(Account $account): array
    {
        $cached = $this->cachedCandidates($account);

        if ($cached === null) {
            $this->scheduleFetch($account);

            return [];
        }

        return $cached;
    }

    /**
     * The icon the account currently uses, resolving candidates synchronously
     * (fetching when the cache is missing) so a derived color matches the icon.
     */
    public function current(Account $account): array
    {
        $uploaded = $this->uploadedIcon($account);

        if ($uploaded !== null) {
            return $uploaded;
        }

        try {
            $useFavicon = Setting::bool('provider_icon', true);
        } catch (Throwable) {
            $useFavicon = true;
        }

        if (!$useFavicon) {
            return $this->fallback($account);
        }

        $candidates = $this->candidates($account);
        $selected = (string) ($account->provider_icon ?? '');

        foreach ($candidates as $candidate) {
            if ($selected !== '' && $candidate['key'] === $selected) {
                return ['data' => $candidate['data'], 'mime' => $candidate['mime']];
            }
        }

        if ($candidates !== []) {
            return ['data' => $candidates[0]['data'], 'mime' => $candidates[0]['mime']];
        }

        return $this->fallback($account);
    }

    public function candidates(Account $account, bool $force = false): array
    {
        $cached = $this->cachedCandidates($account);

        if ($cached !== null && !$force) {
            return $cached;
        }

        $domains = $this->domains($account);
        $cacheDir = $this->cacheDir();
        $file = $this->cacheFile($account);
        $candidates = $this->discover($domains, $this->customUrls($account));
        $payload = array_map(fn ($item) => [
            'key' => $item['key'],
            'url' => $item['url'],
            'mime' => $item['mime'],
            'data' => base64_encode($item['data']),
        ], $candidates);

        $tmp = $file . '.' . bin2hex(random_bytes(4));
        @file_put_contents($tmp, json_encode($payload), LOCK_EX);
        @rename($tmp, $file);
        @chmod($file, 0600);

        return $candidates;
    }

    /**
     * @return array{data: string, mime: string}|null
     */
    public function hasRemoteIcon(Account $account): bool
    {
        try {
            if (!Setting::bool('provider_icon', true)) {
                return false;
            }
        } catch (Throwable) {
            // Use the fetched cache if settings are unavailable.
        }

        $file = $this->cacheFile($account);

        return is_file($file) && filesize($file) > 20 && filemtime($file) > time() - self::CACHE_TTL;
    }

    /**
     * @return array<int, array{key: string, url: string, mime: string, data: string}>|null
     */
    protected function cachedCandidates(Account $account): ?array
    {
        $file = $this->cacheFile($account);

        if (!is_file($file) || filemtime($file) <= time() - self::CACHE_TTL) {
            return null;
        }

        $decoded = json_decode((string) @file_get_contents($file), true);

        // A cached empty result (from an older or failed fetch) is not trusted;
        // refetching can now find icons via redirects and fallbacks.
        if (!is_array($decoded) || $decoded === []) {
            return null;
        }

        return array_map(fn ($item) => [
            'key' => (string) ($item['key'] ?? ''),
            'url' => (string) ($item['url'] ?? ''),
            'mime' => (string) ($item['mime'] ?? ''),
            'data' => base64_decode((string) ($item['data'] ?? ''), true) ?: '',
        ], $decoded);
    }

    protected function cacheFile(Account $account): string
    {
        $domains = $this->domains($account);
        $custom = trim((string) ($account->provider_icon_address ?? ''));

        return $this->cacheDir() . '/provider-v3-account-' . $account->getKey() . '-' . sha1(implode('|', $domains) . '|' . $custom) . '.json';
    }

    protected function scheduleFetch(Account $account): void
    {
        try {
            if (Cache::add('provider-icon-fetch.' . $account->getKey(), true, 60)) {
                FetchProviderIconsJob::dispatch((int) $account->getKey());
            }
        } catch (Throwable) {
            // The icon stays generated until a later request can schedule it.
        }
    }

    public function candidate(Account $account, string $key): ?array
    {
        foreach ($this->candidates($account) as $candidate) {
            if ($candidate['key'] === $key) {
                return ['data' => $candidate['data'], 'mime' => $candidate['mime']];
            }
        }

        return null;
    }

    /**
     * @return array<int, string>
     */
    protected function domains(Account $account): array
    {
        $host = preg_replace('#^[a-z][a-z0-9+.-]*://#i', '', $account->imap_host) ?? $account->imap_host;
        $host = strtolower((string) (preg_replace('#[:/].*$#', '', $host) ?? $host));
        $email = null;

        if (is_string($account->email) && str_contains($account->email, '@')) {
            $email = strtolower(trim(substr(strrchr($account->email, '@'), 1)));
        }

        $bases = [];
        $customHost = $this->customHost($account);

        if ($customHost !== null) {
            $bases[] = $customHost;
            $bases[] = $this->baseDomain($customHost);
        }

        $bases = array_merge($bases, [$host, $this->baseDomain($host), $email, $this->baseDomain((string) $email)]);
        $bases = array_filter($bases);
        $domains = [];

        foreach ($bases as $domain) {
            $domains[] = $domain;

            if (!str_starts_with($domain, 'www.')) {
                $domains[] = 'www.' . $domain;
            }
        }

        return array_values(array_unique(array_filter($domains)));
    }

    protected function customHost(Account $account): ?string
    {
        $address = trim((string) ($account->provider_icon_address ?? ''));

        if ($address === '') {
            return null;
        }

        $candidate = preg_match('#^[a-z][a-z0-9+.-]*://#i', $address) ? $address : 'https://' . $address;
        $host = strtolower((string) (parse_url($candidate, PHP_URL_HOST) ?? ''));

        return $this->validDomain($host) ? $host : null;
    }

    /**
     * @return array<int, string>
     */
    protected function customUrls(Account $account): array
    {
        $address = trim((string) ($account->provider_icon_address ?? ''));

        if ($address === '') {
            return [];
        }

        $candidate = preg_match('#^https?://#i', $address) ? $address : 'https://' . $address;
        $path = (string) (parse_url($candidate, PHP_URL_PATH) ?? '');

        return $path !== '' && $path !== '/' ? [$candidate] : [];
    }

    protected function baseDomain(string $host): ?string
    {
        $host = trim(strtolower($host), '.');

        if (!str_contains($host, '.') || !$this->validDomain($host)) {
            return null;
        }

        $parts = explode('.', $host);

        if (count($parts) < 3) {
            return $host;
        }

        $secondLevel = $parts[count($parts) - 2];
        $take = in_array($secondLevel, ['co', 'com', 'net', 'org', 'gov', 'edu', 'ac'], true) ? 3 : 2;

        return implode('.', array_slice($parts, -$take));
    }

    protected function validDomain(string $domain): bool
    {
        return (bool) preg_match('/^(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/i', $domain);
    }

    /**
     * @param  array<int, string>  $domains
     * @return array<int, array{key: string, url: string, mime: string, data: string}>
     */
    protected function discover(array $domains, array $extraUrls = []): array
    {
        return app(\App\Services\Desktop\FaviconFinder::class)->discover($domains, microtime(true) + self::DISCOVER_SECONDS, $extraUrls);
    }

    protected function cacheDir(): string
    {
        $dir = storage_path('roundcube-desktop/provider-icons');
        File::ensureDirectoryExists($dir, 0700, true);

        return $dir;
    }

    /**
     * @return array{data: string, mime: string}
     */
    protected function fallback(Account $account): array
    {
        $domains = $this->domains($account);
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
