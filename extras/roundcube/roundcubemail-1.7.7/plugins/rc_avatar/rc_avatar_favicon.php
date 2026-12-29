<?php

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
class rc_avatar_favicon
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
    public function discover(array $domains, ?float $deadline = null, array $extraUrls = []): array
    {
        $deadline = $deadline ?? microtime(true) + self::DOMAIN_SECONDS;
        $candidates = [];
        $seen = [];

        foreach (array_merge($extraUrls, $this->candidateUrls($domains, $deadline)) as $url) {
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
     * Best icon for an email domain. Checks the domain and every upper level
     * (nvgaming.nvidia.com -> nvidia.com), then redirect/page discovery, then
     * public favicon services. Fast direct paths run first so common cases do
     * not spend the whole budget on slow subdomains.
     *
     * @return array{key: string, url: string, mime: string, data: string}|null
     */
    public function first(string $domain, ?float $deadline = null): ?array
    {
        $domain = strtolower(trim($domain));

        if (!$this->validDomain($domain)) {
            return null;
        }

        $overall = $deadline !== null ? min($deadline, microtime(true) + self::DOMAIN_SECONDS) : microtime(true) + self::DOMAIN_SECONDS;
        $domains = $this->domainsFor($domain);
        $seen = [];

        $tryUrls = function (array $urls, float $limit) use (&$seen): ?array {
            foreach (array_values(array_unique($urls)) as $url) {
                if (isset($seen[$url])) {
                    continue;
                }

                $seen[$url] = true;

                if (microtime(true) >= $limit) {
                    break;
                }

                $image = $this->fetchIcon($url, $limit);

                if ($image !== null) {
                    return ['key' => sha1($url), 'url' => $url, 'mime' => $image['mime'], 'data' => $image['data']];
                }
            }

            return null;
        };

        // Phase 1: quick standard icon paths on the domain and its upper levels.
        $direct = [];

        foreach ($domains as $candidate) {
            $direct[] = 'https://' . $candidate . '/favicon.ico';
            $direct[] = 'https://' . $candidate . '/apple-touch-icon.png';
        }

        if (($hit = $tryUrls($direct, min($overall, microtime(true) + 2.0))) !== null) {
            return $hit;
        }

        // Phase 2: page/redirect discovery (gmail.com -> mail.google.com).
        // Each explored domain tries its redirect hosts right away so a slow
        // network never wastes budget before a good icon is found.
        $redirectDeadline = min(max(microtime(true), $overall - 1.5), microtime(true) + 2.0);
        $exploredHosts = [];

        foreach ($domains as $candidate) {
            if (microtime(true) >= $redirectDeadline) {
                break;
            }

            if (isset($exploredHosts[$candidate]) || (strpos($candidate, 'www.') === 0 && isset($exploredHosts[substr($candidate, 4)]))) {
                continue;
            }

            $exploredHosts[$candidate] = true;
            $base = 'https://' . $candidate . '/';
            $response = $this->request($base, self::REQUEST_TIMEOUT, $redirectDeadline);
            $hosts = [];
            $localUrls = [];

            if ($response['reachable']) {
                $hosts[] = $candidate;

                foreach (array_merge($response['urls'], [$response['url']]) as $redirected) {
                    $host = strtolower((string) (parse_url($redirected, PHP_URL_HOST) ?? ''));

                    if ($host !== '') {
                        $hosts[] = $host;
                        $exploredHosts[$host] = true;
                    }
                }
            } else {
                $localUrls[] = 'http://' . $candidate . '/favicon.ico';
            }

            foreach (array_values(array_unique($hosts)) as $host) {
                if (!$this->validDomain($host)) {
                    continue;
                }

                $localUrls[] = 'https://' . $host . '/favicon.ico';
                $localUrls[] = 'https://' . $host . '/apple-touch-icon.png';
            }

            $html = $response['body'];

            if ($html !== null && stripos($html, '<link') !== false) {
                preg_match_all('/<link\b[^>]*>/i', $html, $tags);

                foreach ($tags[0] as $tag) {
                    if (!preg_match('/\brel\s*=\s*["\'][^"\']*icon[^"\']*["\']/i', $tag)) {
                        continue;
                    }

                    if (preg_match('/\bhref\s*=\s*["\']([^"\']+)["\']/i', $tag, $href) && strpos($href[1], 'data:') !== 0) {
                        $localUrls[] = $this->resolveUrl($response['url'] !== '' ? $response['url'] : $base, $href[1]);
                    }
                }
            }

            if (($hit = $tryUrls($localUrls, $redirectDeadline)) !== null) {
                return $hit;
            }
        }

        // Phase 3: public favicon services get the remaining budget. Try the
        // broader/base domains first and Google's service before DuckDuckGo.
        $fallbackDomains = array_values(array_filter($domains, fn ($candidate) => strpos($candidate, 'www.') !== 0));
        usort($fallbackDomains, fn ($a, $b) => substr_count($a, '.') <=> substr_count($b, '.'));
        $fallback = [];

        foreach ($fallbackDomains as $candidate) {
            $fallback[] = 'https://www.google.com/s2/favicons?sz=64&domain=' . rawurlencode($candidate);
        }

        foreach ($fallbackDomains as $candidate) {
            $fallback[] = 'https://icons.duckduckgo.com/ip3/' . rawurlencode($candidate) . '.ico';
        }

        return $tryUrls($fallback, $overall);
    }

    /**
     * Ordered candidate icon URLs: direct icon paths on the domain levels,
     * redirect-chain hosts and declared icons, then public favicon services.
     *
     * @param  array<int, string>  $domains
     * @return array<int, string>
     */
    protected function candidateUrls(array $domains, float $deadline): array
    {
        $normalized = [];

        foreach ($domains as $domain) {
            $domain = strtolower(trim((string) $domain));

            if ($this->validDomain($domain)) {
                $normalized[$domain] = true;
            }
        }

        $normalized = array_keys($normalized);
        $direct = [];

        // Phase 1: standard icon paths on every domain level / www variant.
        foreach ($normalized as $domain) {
            foreach (self::ICON_PATHS as $path) {
                $direct[] = 'https://' . $domain . '/' . $path;
            }
        }

        // Phase 2: page/redirect discovery to find icons declared in HTML or on a
        // redirect target host (gmail.com -> mail.google.com, nvidia.com -> www).
        $redirectUrls = [];
        $htmlUrls = [];
        $fallback = [];
        $fallbackDomains = [];
        $seenHosts = [];

        foreach ($normalized as $domain) {
            if (microtime(true) >= $deadline) {
                break;
            }

            if (isset($seenHosts[$domain])) {
                continue;
            }

            $seenHosts[$domain] = true;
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
                        $seenHosts[$host] = true;
                    }
                }
            } else {
                // HTTPS may be unavailable on old hosts; try plain HTTP favicon once.
                $redirectUrls[] = 'http://' . $domain . '/favicon.ico';
            }

            foreach (array_values(array_unique($hosts)) as $host) {
                if (!$this->validDomain($host)) {
                    continue;
                }

                foreach (self::ICON_PATHS as $path) {
                    $redirectUrls[] = 'https://' . $host . '/' . $path;
                }
            }

            if ($html !== null && stripos($html, '<link') !== false) {
                preg_match_all('/<link\b[^>]*>/i', $html, $tags);

                foreach ($tags[0] as $tag) {
                    if (!preg_match('/\brel\s*=\s*["\'][^"\']*icon[^"\']*["\']/i', $tag)) {
                        continue;
                    }

                    if (preg_match('/\bhref\s*=\s*["\']([^"\']+)["\']/i', $tag, $href) && strpos($href[1], 'data:') !== 0) {
                        $htmlUrls[] = $this->resolveUrl($finalUrl !== '' ? $finalUrl : $base, $href[1]);
                    }
                }
            }

            $fallbackDomains[] = $domain;
            $baseDomain = $this->baseDomain($domain);

            if ($baseDomain !== null) {
                $fallbackDomains[] = $baseDomain;
            }
        }

        foreach (array_values(array_unique(array_filter($fallbackDomains))) as $domain) {
            if (strpos($domain, 'www.') === 0) {
                continue;
            }

            $fallback[] = 'https://www.google.com/s2/favicons?sz=64&domain=' . rawurlencode($domain);
            $fallback[] = 'https://icons.duckduckgo.com/ip3/' . rawurlencode($domain) . '.ico';
        }

        return array_values(array_unique(array_merge($direct, $redirectUrls, $htmlUrls, $fallback)));
    }

    /**
     * Domains to probe for an email address: the host itself, every upper level
     * down to the registered base (mail.sub.example.co.uk -> sub.example.co.uk ->
     * example.co.uk), plus www variants.
     *
     * @return array<int, string>
     */
    public function domainsFor(string $domain): array
    {
        $domain = strtolower(trim($domain));

        if (!$this->validDomain($domain)) {
            return [];
        }

        $base = $this->baseDomain($domain) ?? $domain;
        $parts = explode('.', $domain);
        $baseParts = explode('.', $base);
        $levels = [];

        while (count($parts) >= count($baseParts) && count($parts) >= 2) {
            $levels[] = implode('.', $parts);

            if (count($parts) === count($baseParts)) {
                break;
            }

            array_shift($parts);
        }

        if ($levels === []) {
            $levels = [$domain];
        }

        $out = [];

        foreach ($levels as $level) {
            $out[] = $level;
        }

        foreach ($levels as $level) {
            if (strpos($level, 'www.') !== 0) {
                $out[] = 'www.' . $level;
            }
        }

        return array_values(array_unique($out));
    }

    protected function baseDomain(string $host): ?string
    {
        $host = trim(strtolower($host), '.');

        if (strpos($host, '.') === false || !$this->validDomain($host)) {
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

        $response = $this->request($url, min(self::REQUEST_TIMEOUT, max(1, (int) ceil($deadline - microtime(true)))), $deadline, true);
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
    protected function request(string $url, int $timeout, float $deadline, bool $expectImage = false): array
    {
        $remaining = max(1, (int) ceil($deadline - microtime(true)));
        $timeout = max(1, min($timeout, $remaining));

        // Follow redirects manually instead of using CURLOPT_FOLLOWLOCATION:
        // PHP disables that option when open_basedir is active (common on shared
        // hosting), which silently breaks cURL fetching there.
        if (function_exists('curl_init')) {
            $currentUrl = $url;
            $lastUrl = $url;
            $redirects = [];
            $limit = $expectImage ? 4 * 1024 * 1024 : 2 * 1024 * 1024;

            for ($hop = 0; $hop <= 5; $hop++) {
                $remaining = max(1, (int) ceil($deadline - microtime(true)));
                $hopTimeout = max(1, min($timeout, $remaining));
                $handle = curl_init($currentUrl);
                $body = '';
                $location = '';
                $contentType = '';
                $tooLarge = false;
                $status = 0;

                curl_setopt_array($handle, [
                    CURLOPT_FOLLOWLOCATION => false,
                    CURLOPT_CONNECTTIMEOUT => min(2, $hopTimeout),
                    CURLOPT_TIMEOUT => $hopTimeout,
                    CURLOPT_USERAGENT => 'rc_avatar/1.0',
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_SSL_VERIFYHOST => 2,
                    CURLOPT_WRITEFUNCTION => function ($handle, $chunk) use (&$body, &$tooLarge, $limit) {
                        $body .= $chunk;

                        if (strlen($body) > $limit) {
                            $tooLarge = true;

                            return 0;
                        }

                        return strlen($chunk);
                    },
                    CURLOPT_HEADERFUNCTION => function ($handle, $header) use (&$location, &$contentType, &$status) {
                        $trimmed = trim($header);

                        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $trimmed, $statusMatch)) {
                            $status = (int) $statusMatch[1];
                            $location = '';
                            $contentType = '';
                        }

                        if (preg_match('/^location:\s*(.+)$/i', $trimmed, $matches)) {
                            $location = trim($matches[1]);
                        }

                        if (stripos($trimmed, 'content-type:') === 0) {
                            $contentType = strtolower(trim(substr($trimmed, 13)));
                        }

                        return strlen($header);
                    },
                ]);

                $ok = curl_exec($handle);
                $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
                curl_close($handle);
                $lastUrl = $currentUrl;

                if ($tooLarge) {
                    return [
                        'body' => null,
                        'url' => $currentUrl,
                        'urls' => array_merge([$url], $redirects),
                        'reachable' => true,
                    ];
                }

                // Transport failures fall through to the stream wrapper below.
                if ($ok === false || $status === 0) {
                    break;
                }

                if ($status >= 300 && $status < 400 && $location !== '') {
                    $next = $this->resolveUrl($currentUrl, $location);
                    $redirects[] = $next;
                    $currentUrl = $next;

                    if ($hop === 5) {
                        return [
                            'body' => null,
                            'url' => $next,
                            'urls' => array_merge([$url], $redirects),
                            'reachable' => true,
                        ];
                    }

                    continue;
                }

                $isImage = $contentType === ''
                    || (bool) preg_match('#^(image/|application/(x-icon|octet-stream)|binary/octet-stream)#i', $contentType);
                $bodyAllowed = $status >= 200 && $status < 300 && (!$expectImage || $isImage);

                return [
                    'body' => $bodyAllowed ? $body : null,
                    'url' => $currentUrl,
                    'urls' => array_merge([$url], $redirects),
                    'reachable' => true,
                ];
            }

            if ($status > 0) {
                return [
                    'body' => null,
                    'url' => $lastUrl,
                    'urls' => array_merge([$url], $redirects),
                    'reachable' => true,
                ];
            }
        }

        $context = stream_context_create([
            'http' => ['timeout' => $timeout, 'follow_location' => 1, 'max_redirects' => 5, 'user_agent' => 'rc_avatar/1.0'],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);

        $data = @file_get_contents($url, false, $context);
        $headers = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?: []) : ($http_response_header ?? []);
        $redirects = [];

        foreach ((array) $headers as $header) {
            if (preg_match('/^location:\s*(.+)$/i', trim((string) $header), $matches)) {
                $redirects[] = trim($matches[1]);
            }
        }

        return [
            'body' => is_string($data) ? $data : null,
            'url' => $url,
            'urls' => array_merge([$url], $redirects),
            'reachable' => is_string($data) || $headers !== [],
        ];
    }

    protected function resolveUrl(string $base, string $href): string
    {
        if (preg_match('#^https?://#i', $href)) {
            return $href;
        }

        if (strpos($href, '//') === 0) {
            return 'https:' . $href;
        }

        $parts = parse_url($base);
        $scheme = $parts['scheme'] ?? 'https';
        $host = $parts['host'] ?? '';
        $path = $parts['path'] ?? '/';

        if (strpos($href, '/') === 0) {
            return $scheme . '://' . $host . $href;
        }

        // The base is a page URL, so resolve relative to its directory.
        $dir = rtrim(str_replace('\\', '/', dirname($path)), '/');

        return $scheme . '://' . $host . $dir . '/' . $href;
    }

    protected function imageMime(string $data): ?string
    {
        $trimmed = ltrim($data);

        if (strpos($trimmed, '<svg') === 0 || (strpos($trimmed, '<?xml') === 0 && stripos($data, '<svg') !== false)) {
            return 'image/svg+xml';
        }

        $info = @getimagesizefromstring($data);

        if ($info === false) {
            return null;
        }

        switch ($info[2]) {
            case IMAGETYPE_PNG:
                return 'image/png';
            case IMAGETYPE_GIF:
                return 'image/gif';
            case IMAGETYPE_JPEG:
                return 'image/jpeg';
            case IMAGETYPE_ICO:
                return 'image/x-icon';
            case IMAGETYPE_WEBP:
                return 'image/webp';
            default:
                return null;
        }
    }
}
