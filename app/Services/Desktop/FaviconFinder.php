<?php

namespace App\Services\Desktop;

/**
 * Discovers site icons for a domain as reliably as possible:
 *  - follows redirects and probes icon paths on every host in the chain
 *    (gmail.com -> mail.google.com -> accounts.google.com)
 *  - parses <link rel="...icon..."> tags from the page
 *  - tries apple-touch-icon / favicon variants on the domain, www and base domain
 *  - falls back to public favicon services (Google S2, DuckDuckGo)
 *
 * Every network call is bounded by a connect/read timeout and a deadline.
 */
class FaviconFinder
{
    private const REQUEST_TIMEOUT = 3;

    private const DOMAIN_SECONDS = 8;

    private const ICON_PATHS = [
        'apple-touch-icon.png',
        'apple-touch-icon-precomposed.png',
        'favicon.svg',
        'favicon.png',
        'favicon.ico',
    ];

    /**
     * @param  array<int, string>  $domains
     * @return array<int, array{key: string, url: string, mime: string, data: string}>
     */
    public function discover(array $domains, ?float $deadline = null): array
    {
        $deadline = $deadline ?? microtime(true) + self::DOMAIN_SECONDS;
        $urls = [];
        $fallback = [];

        foreach ($domains as $domain) {
            $domain = strtolower(trim($domain));

            if (!$this->validDomain($domain) || microtime(true) >= $deadline) {
                continue;
            }

            $base = 'https://' . $domain . '/';
            $response = $this->request($base, self::REQUEST_TIMEOUT, $deadline);
            $html = $response['body'];
            $finalUrl = $response['url'];
            $hosts = [];

            if ($response['reachable']) {
                $hosts[] = $domain;

                foreach (array_merge($response['urls'], [$finalUrl]) as $redirected) {
                    $host = strtolower((string) (parse_url($redirected, PHP_URL_HOST) ?? ''));

                    if ($host !== '') {
                        $hosts[] = $host;
                    }
                }
            } else {
                // HTTPS may be unavailable on old hosts; try plain HTTP favicon once.
                $urls[] = 'http://' . $domain . '/favicon.ico';
            }

            foreach (array_values(array_unique($hosts)) as $host) {
                if (!$this->validDomain($host)) {
                    continue;
                }

                foreach (self::ICON_PATHS as $path) {
                    $urls[] = 'https://' . $host . '/' . $path;
                }
            }

            if ($html !== null && stripos($html, '<link') !== false) {
                preg_match_all('/<link\b[^>]*>/i', $html, $tags);

                foreach ($tags[0] as $tag) {
                    if (!preg_match('/\brel\s*=\s*["\'][^"\']*icon[^"\']*["\']/i', $tag)) {
                        continue;
                    }

                    if (preg_match('/\bhref\s*=\s*["\']([^"\']+)["\']/i', $tag, $href) && !str_starts_with($href[1], 'data:')) {
                        $urls[] = $this->resolveUrl($finalUrl !== '' ? $finalUrl : $base, $href[1]);
                    }
                }
            }

            // Public services understand redirects and provider-specific icon
            // locations; use them only after direct discovery failed.
            $fallback[] = 'https://www.google.com/s2/favicons?sz=64&domain=' . rawurlencode($domain);
            $fallback[] = 'https://icons.duckduckgo.com/ip3/' . rawurlencode($domain) . '.ico';
        }

        $candidates = [];
        $seen = [];

        foreach (array_merge(array_values(array_unique($urls)), array_values(array_unique($fallback))) as $url) {
            if (isset($seen[$url])) {
                continue;
            }

            $seen[$url] = true;

            if (microtime(true) >= $deadline) {
                break;
            }

            $image = $this->fetchIcon($url, $deadline);

            if ($image !== null) {
                $candidates[] = [
                    'key' => sha1($url),
                    'url' => $url,
                    'mime' => $image['mime'],
                    'data' => $image['data'],
                ];
            }
        }

        return $candidates;
    }

    /**
     * Best icon for an email domain, including www/base-domain variants.
     * Tries the most common direct paths and fast public services first, then
     * falls back to full page/redirect discovery.
     *
     * @return array{key: string, url: string, mime: string, data: string}|null
     */
    public function first(string $domain, ?float $deadline = null): ?array
    {
        $domain = strtolower(trim($domain));

        if (!$this->validDomain($domain)) {
            return null;
        }

        $limit = $deadline !== null ? min($deadline, microtime(true) + self::DOMAIN_SECONDS) : microtime(true) + self::DOMAIN_SECONDS;
        $domains = $this->domainsFor($domain);
        $fastUrls = [
            'https://' . $domain . '/apple-touch-icon.png',
            'https://' . $domain . '/favicon.ico',
            'https://www.google.com/s2/favicons?sz=64&domain=' . rawurlencode($domain),
            'https://icons.duckduckgo.com/ip3/' . rawurlencode($domain) . '.ico',
        ];

        foreach (array_values(array_unique($fastUrls)) as $url) {
            if (microtime(true) >= $limit) {
                break;
            }

            $image = $this->fetchIcon($url, $limit);

            if ($image !== null) {
                return ['key' => sha1($url), 'url' => $url, 'mime' => $image['mime'], 'data' => $image['data']];
            }
        }

        if (microtime(true) < $limit) {
            $candidates = $this->discover($domains, $limit);

            if ($candidates !== []) {
                return $candidates[0];
            }
        }

        return null;
    }

    /**
     * @return array<int, string>
     */
    public function domainsFor(string $domain): array
    {
        $domain = strtolower(trim($domain));

        if (!$this->validDomain($domain)) {
            return [];
        }

        $bases = array_filter([$domain, $this->baseDomain($domain)]);
        $out = [];

        foreach ($bases as $base) {
            $out[] = $base;

            if (!str_starts_with($base, 'www.')) {
                $out[] = 'www.' . $base;
            }
        }

        return array_values(array_unique($out));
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
     * @return array{data: string, mime: string}|null
     */
    protected function fetchIcon(string $url, float $deadline): ?array
    {
        if (!preg_match('#^https?://#i', $url)) {
            return null;
        }

        $response = $this->request($url, min(self::REQUEST_TIMEOUT, max(1, (int) ceil($deadline - microtime(true)))), $deadline);
        $data = $response['body'];

        if (!is_string($data) || $data === '') {
            return null;
        }

        $mime = $this->imageMime($data);

        return $mime !== null ? ['data' => $data, 'mime' => $mime] : null;
    }

    /**
     * @return array{body: string|null, url: string, urls: array<int, string>, reachable: bool}
     */
    protected function request(string $url, int $timeout, float $deadline): array
    {
        $remaining = max(1, (int) ceil($deadline - microtime(true)));
        $timeout = max(1, min($timeout, $remaining));

        if (function_exists('curl_init')) {
            $handle = curl_init($url);
            $redirects = [];

            curl_setopt_array($handle, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 5,
                CURLOPT_CONNECTTIMEOUT => min(2, $timeout),
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_USERAGENT => 'Roundcube Desktop/0.1',
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_HEADERFUNCTION => function ($handle, $header) use (&$redirects) {
                    if (preg_match('/^location:\s*(.+)$/i', trim($header), $matches)) {
                        $redirects[] = trim($matches[1]);
                    }

                    return strlen($header);
                },
            ]);

            $data = curl_exec($handle);
            $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            $effective = (string) curl_getinfo($handle, CURLINFO_EFFECTIVE_URL);
            curl_close($handle);

            return [
                'body' => is_string($data) && $status >= 200 && $status < 300 ? $data : null,
                'url' => $effective !== '' ? $effective : $url,
                'urls' => array_merge([$url], $redirects),
                'reachable' => $status > 0,
            ];
        }

        $context = stream_context_create([
            'http' => ['timeout' => $timeout, 'follow_location' => 1, 'max_redirects' => 5, 'user_agent' => 'Roundcube Desktop/0.1'],
            'https' => ['timeout' => $timeout, 'user_agent' => 'Roundcube Desktop/0.1'],
        ]);

        $data = @file_get_contents($url, false, $context);
        $headers = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?: []) : ($http_response_header ?? []);

        return [
            'body' => is_string($data) ? $data : null,
            'url' => $url,
            'urls' => [$url],
            'reachable' => is_string($data) || $headers !== [],
        ];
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

        // The base is a page URL, so resolve relative to its directory.
        $dir = rtrim(str_replace('\\', '/', dirname($path)), '/');

        return $scheme . '://' . $host . $dir . '/' . $href;
    }

    protected function imageMime(string $data): ?string
    {
        $trimmed = ltrim($data);

        if (str_starts_with($trimmed, '<svg') || (str_starts_with($trimmed, '<?xml') && stripos($data, '<svg') !== false)) {
            return 'image/svg+xml';
        }

        $info = @getimagesizefromstring($data);

        if ($info === false) {
            return null;
        }

        return match ($info[2]) {
            IMAGETYPE_PNG => 'image/png',
            IMAGETYPE_GIF => 'image/gif',
            IMAGETYPE_JPEG => 'image/jpeg',
            IMAGETYPE_ICO => 'image/x-icon',
            IMAGETYPE_WEBP => 'image/webp',
            default => null,
        };
    }
}
