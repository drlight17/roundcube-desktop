<?php

/**
 * Desktop auto-login plugin for Roundcube Desktop.
 *
 * This plugin is an application extension and does not modify Roundcube core.
 * It performs an automatic login when the request comes from the local desktop
 * shell and carries the per-account desktop token. The credentials are read
 * from the generated per-account config (see `desktop_auth`).
 */
class desktop_auth extends rcube_plugin
{
    /**
     * Load for every task so auto-login also works for deep links when the
     * Roundcube session has expired.
     */
    public $task = '';

    private array $auth = [];

    private string $theme = 'system';

    private bool $providerIcon = false;

    private string $providerDomain = '';

    private string $providerLabel = '';

    private int $currentAccountId = 0;

    private array $accounts = [];

    private string $appUrl = '';

    public function init(): void
    {
        $config = rcmail::get_instance()->config;
        $this->auth = (array) $config->get('desktop_auth', []);
        $this->theme = (string) $config->get('desktop_theme', 'system');
        $this->providerIcon = (bool) $config->get('desktop_provider_icon', false);

        $smtpPassword = getenv('DESKTOP_SMTP_PASSWORD');

        if (is_string($smtpPassword) && $smtpPassword !== '') {
            $config->set('smtp_pass', $smtpPassword);
        }
        $this->providerDomain = strtolower(trim((string) $config->get('desktop_provider_domain', '')));
        $this->providerLabel = strtolower(trim((string) $config->get('desktop_provider_label', '')));
        $this->currentAccountId = (int) $config->get('desktop_account_id', 0);
        $this->accounts = (array) $config->get('desktop_accounts', []);

        $appUrl = $_GET['_desktop_app_url'] ?? null;

        if (is_string($appUrl) && $this->validAppUrl($appUrl)) {
            $this->appUrl = rtrim($appUrl, '/');

            if (!headers_sent()) {
                setcookie('desktop_app_url', rawurlencode($this->appUrl), [
                    'expires' => time() + 60 * 60 * 24 * 30,
                    'path' => '/',
                    'samesite' => 'Lax',
                ]);
            }
        } elseif (!empty($_COOKIE['desktop_app_url']) && is_string($_COOKIE['desktop_app_url'])) {
            $stored = rawurldecode($_COOKIE['desktop_app_url']);

            if ($this->validAppUrl($stored)) {
                $this->appUrl = rtrim($stored, '/');
            }
        }

        $this->add_texts('localization/');
        $this->add_hook('startup', [$this, 'on_startup']);
        $this->add_hook('authenticate', [$this, 'on_authenticate']);
        $this->add_hook('login_after', [$this, 'on_login_after']);
        $this->add_hook('common_headers', [$this, 'on_common_headers']);

        // Hide the in-iframe logo; the desktop shell owns the branding.
        $this->include_stylesheet('desktop.css');
        $this->include_script('desktop.js');

        $this->add_hook('template_object_logo', [$this, 'on_logo']);
    }

    public function on_logo(array $args): array
    {
        if (empty($_SESSION['user_id']) || $this->accounts === []) {
            return $args;
        }

        $current = null;

        foreach ($this->accounts as $account) {
            if ((int) ($account['id'] ?? 0) === $this->currentAccountId) {
                $current = $account;
                break;
            }
        }

        $current ??= reset($this->accounts);
        $currentId = (int) ($current['id'] ?? 0);
        $currentIcon = $this->accountIconUrl($currentId);
        $currentUnread = (int) ($current['unread'] ?? 0);

        $html = '<div class="desktop-accounts" id="desktop-accounts" data-current-account="' . $currentId . '">';
        $html .= '<button type="button" class="desktop-accounts-toggle" aria-label="' . rcube::Q($this->gettext('desktop_accounts')) . '" aria-expanded="false">';
        if ($currentIcon !== '') {
            $html .= '<img class="desktop-accounts-icon" data-desktop-account-icon="' . $currentId . '" src="' . rcube::Q($currentIcon) . '" alt="">';
        }

        $html .= '<span class="desktop-accounts-chevron" aria-hidden="true">▾</span>';
        $html .= '<span class="desktop-accounts-badge" data-account-badge' . ($currentUnread > 0 ? '' : ' hidden') . '>' . $currentUnread . '</span>';
        $html .= '</button>';
        $html .= '<div class="desktop-accounts-menu" hidden>';

        foreach ($this->accounts as $account) {
            $id = (int) ($account['id'] ?? 0);
            $unread = (int) ($account['unread'] ?? 0);
            $icon = $this->accountIconUrl($id);

            $html .= '<button type="button" class="desktop-account-item' . ($id === $currentId ? ' selected' : '') . '" data-account-id="' . $id . '" data-account-unread="' . $unread . '">';

            if ($icon !== '') {
                $html .= '<img class="desktop-account-icon" data-desktop-account-icon="' . $id . '" src="' . rcube::Q($icon) . '" alt="">';
            } else {
                $html .= '<span class="desktop-account-icon desktop-account-icon-empty" aria-hidden="true"></span>';
            }

            $html .= '<span class="desktop-account-name">' . rcube::Q((string) ($account['name'] ?? '')) . '</span>';
            $html .= '<span class="desktop-account-count" data-account-count="' . $id . '"' . ($unread > 0 ? '' : ' hidden') . '>' . $unread . '</span>';
            $html .= '</button>';
        }

        $html .= '<div class="desktop-accounts-separator"></div>';
        $html .= '<button type="button" class="desktop-account-item desktop-account-add" data-add-account>+ ' . rcube::Q($this->gettext('desktop_add_account')) . '</button>';
        $html .= '</div></div>';

        $args['content'] = $html;
        $args['src'] = '';
        $args['alt'] = '';

        return $args;
    }

    private function accountIcon(array $account): ?array
    {
        return $this->providerIconFor(
            (string) ($account['domain'] ?? ''),
            (string) ($account['label'] ?? '')
        );
    }

    private function dataUri(array $icon): string
    {
        return 'data:' . $icon['mime'] . ';base64,' . base64_encode($icon['data']);
    }

    /**
     * @return array{data: string, mime: string}|null
     */
    private function providerIconFor(string $domain, string $label): ?array
    {
        if (!$this->providerIcon) {
            return null;
        }

        $domainBases = array_values(array_unique(array_filter([
            strtolower(trim($domain)),
            strtolower(trim($label)),
        ])));

        $domains = [];

        foreach ($domainBases as $domain) {
            $domains[] = $domain;

            if (!str_starts_with($domain, 'www.')) {
                $domains[] = 'www.' . $domain;
            }
        }

        $domains = array_values(array_unique($domains));

        $cacheDir = rtrim((string) rcmail::get_instance()->config->get('temp_dir', sys_get_temp_dir()), '/\\')
            . '/desktop-provider-icons';

        if (!is_dir($cacheDir)) {
            @mkdir($cacheDir, 0700, true);
        }

        $cache = $cacheDir . '/' . sha1('provider-v3|' . implode('|', $domains));
        $miss = $cache . '.miss';

        if (is_file($cache) && filemtime($cache) > time() - 86400) {
            $data = @file_get_contents($cache);

            if ($data !== false) {
                $mime = $this->imageMime($data);

                if ($mime !== null) {
                    return ['data' => $data, 'mime' => $mime];
                }
            }
        }

        if (is_file($miss) && filemtime($miss) > time() - 3600) {
            return null;
        }

        $context = stream_context_create([
            'http' => [
                'timeout' => 4,
                'follow_location' => 1,
                'max_redirects' => 3,
                'user_agent' => 'Roundcube Desktop/0.1',
            ],
            'https' => [
                'timeout' => 4,
                'user_agent' => 'Roundcube Desktop/0.1',
            ],
        ]);

        foreach ($domains as $domain) {
            if (!preg_match('/^(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\\.)+[a-z]{2,}$/i', $domain)) {
                continue;
            }

            $icon = $this->discoverProviderIcon($domain, $context);

            if ($icon === null) {
                continue;
            }

            if (is_dir($cacheDir)) {
                $tmp = $cache . '.' . bin2hex(random_bytes(4));
                @file_put_contents($tmp, $icon['data'], LOCK_EX);
                @rename($tmp, $cache);
                @unlink($miss);
            }

            return $icon;
        }

        if (is_dir($cacheDir)) {
            @touch($miss);
        }

        return null;
    }

    /**
     * @return array{data: string, mime: string}|null
     */
    private function discoverProviderIcon(string $domain, mixed $context): ?array
    {
        $base = 'https://' . $domain . '/';
        $html = $this->download($base, $context);

        if ($html !== null && stripos($html, '<html') !== false) {
            preg_match_all('/<link\b[^>]*>/i', $html, $tags);

            foreach ($tags[0] as $tag) {
                if (!preg_match('/\brel\s*=\s*["\'][^"\']*icon[^"\']*["\']/i', $tag)) {
                    continue;
                }

                if (!preg_match('/\bhref\s*=\s*["\']([^"\']+)["\']/i', $tag, $href) || str_starts_with($href[1], 'data:')) {
                    continue;
                }

                $icon = $this->fetchProviderIcon($this->resolveProviderUrl($base, $href[1]), $context);

                if ($icon !== null) {
                    return $icon;
                }
            }
        }

        foreach (['/apple-touch-icon.png', '/apple-touch-icon-precomposed.png', '/favicon.png', '/favicon.ico'] as $path) {
            $icon = $this->fetchProviderIcon($base . ltrim($path, '/'), $context);

            if ($icon !== null) {
                return $icon;
            }
        }

        return null;
    }



    private function download(string $url, mixed $context): ?string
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

        $data = @file_get_contents($url, false, $context);

        return is_string($data) ? $data : null;
    }

    private function imageMime(string $data): ?string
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

    public function on_common_headers(array $args): array
    {
        // The desktop shell embeds Roundcube in an iframe on another loopback
        // port. Keep clickjacking protection while allowing local origins.
        $args['headers']['Content-Security-Policy'] = 'frame-ancestors http://127.0.0.1:* http://localhost:*';

        return $args;
    }

    public function on_startup(array $args): array
    {
        $this->applyAppUrl();
        $this->applyTimezone();
        $this->applyThemeCookie();

        if (!$this->isAuthorizedRequest() || !empty($_SESSION['user_id'])) {
            return $args;
        }

        $this->rememberToken();

        if (!empty($_GET['_desktop_target']) && is_string($_GET['_desktop_target'])) {
            $_SESSION['desktop_target'] = $_GET['_desktop_target'];
        }

        $args['task'] = 'login';
        $args['action'] = 'login';

        return $args;
    }

    public function on_authenticate(array $args): array
    {
        if (!$this->isAuthorizedRequest()) {
            return $args;
        }

        $args['user'] = (string) ($this->auth['user'] ?? '');
        $password = getenv('DESKTOP_IMAP_PASSWORD');
        $args['pass'] = is_string($password) && $password !== ''
            ? $password
            : (string) ($this->auth['pass'] ?? '');
        $args['host'] = (string) ($this->auth['host'] ?? '');
        $args['cookiecheck'] = false;
        $args['error'] = null;
        $args['valid'] = true;

        return $args;
    }

    public function on_login_after(array $args): array
    {
        $target = $_SESSION['desktop_target'] ?? null;
        unset($_SESSION['desktop_target']);

        if (!is_string($target) || $target === '') {
            return $args;
        }

        parse_str($target, $query);

        if (!is_array($query)) {
            return $args;
        }

        unset($query['_desktop_token'], $query['_desktop_target']);

        if (($query['_task'] ?? null) !== 'mail') {
            return $args;
        }

        return array_merge($args, $query);
    }

    private function applyAppUrl(): void
    {
        $url = $_GET['_desktop_app_url'] ?? null;

        if (is_string($url) && $this->validAppUrl($url)) {
            $_SESSION['desktop_app_url'] = rtrim($url, '/');
        }

        $stored = $_SESSION['desktop_app_url'] ?? null;

        if (is_string($stored) && $this->validAppUrl($stored)) {
            $this->appUrl = rtrim($stored, '/');
        }
    }

    private function validAppUrl(string $url): bool
    {
        $parts = parse_url($url);

        if (!is_array($parts) || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)) {
            return false;
        }

        $host = strtolower((string) ($parts['host'] ?? ''));

        return in_array($host, ['127.0.0.1', 'localhost', '::1', '[::1]'], true)
            && empty($parts['user'])
            && empty($parts['pass']);
    }

    private function accountIconUrl(int $id): string
    {
        return $this->appUrl !== ''
            ? $this->appUrl . '/desktop/accounts/' . $id . '/icon'
            : '';
    }

    /**
     * Use the operating system timezone reported by the desktop shell.
     */
    private function applyTimezone(): void
    {
        $candidates = [];

        if (!empty($_GET['_timezone']) && is_string($_GET['_timezone'])) {
            $candidates[] = $_GET['_timezone'];
        }

        if (!empty($_COOKIE['desktop_timezone']) && is_string($_COOKIE['desktop_timezone'])) {
            $candidates[] = rawurldecode($_COOKIE['desktop_timezone']);
        }

        foreach ($candidates as $timezone) {
            if (!preg_match('#^[A-Za-z0-9_+./-]+$#', $timezone)) {
                continue;
            }

            try {
                new \DateTimeZone($timezone);
                $_SESSION['timezone'] = $timezone;

                break;
            } catch (\Exception) {
                // Ignore invalid timezone identifiers.
            }
        }

        $timezone = $_SESSION['timezone'] ?? null;

        if (!is_string($timezone) || $timezone === '') {
            return;
        }

        try {
            new \DateTimeZone($timezone);
            $rcmail = rcmail::get_instance();

            if ($rcmail->output) {
                $rcmail->output->set_env('desktop_timezone', $timezone);
            }
        } catch (\Throwable) {
            // Ignore invalid stored timezone values.
        }
    }

    /**
     * Keep the Roundcube colour mode in sync with the desktop app theme.
     * `system` only cleans up a previously forced cookie once so Roundcube can
     * keep following the OS (or the user's own choice) afterwards.
     */
    private function applyThemeCookie(): void
    {
        if (headers_sent()) {
            return;
        }

        if (in_array($this->theme, ['light', 'dark'], true)) {
            unset($_SESSION['desktop_theme_system']);

            setcookie('colorMode', $this->theme, [
                'expires' => time() + 60 * 60 * 24 * 365,
                'path' => '/',
                'samesite' => 'Lax',
            ]);

            return;
        }

        if (empty($_SESSION['desktop_theme_system'])) {
            setcookie('colorMode', '', [
                'expires' => time() - 3600,
                'path' => '/',
                'samesite' => 'Lax',
            ]);
            $_SESSION['desktop_theme_system'] = true;
        }
    }

    private function isAuthorizedRequest(): bool
    {
        $expected = (string) ($this->auth['token'] ?? '');

        if ($expected === '') {
            return false;
        }

        $provided = $_GET['_desktop_token'] ?? $_COOKIE['rc_desktop_token'] ?? null;

        if (!is_string($provided) || !hash_equals($expected, $provided)) {
            return false;
        }

        $remote = $_SERVER['REMOTE_ADDR'] ?? '';

        return in_array($remote, ['127.0.0.1', '::1'], true);
    }

    /**
     * Keep the desktop token on the local origin so AJAX requests continue to
     * work after the Roundcube session expires.
     */
    private function rememberToken(): void
    {
        if (!empty($_COOKIE['rc_desktop_token']) || headers_sent()) {
            return;
        }

        setcookie('rc_desktop_token', (string) ($this->auth['token'] ?? ''), [
            'expires' => time() + 60 * 60 * 24 * 30,
            'path' => '/',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
}
