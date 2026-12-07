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

    public function init(): void
    {
        $config = rcmail::get_instance()->config;
        $this->auth = (array) $config->get('desktop_auth', []);
        $this->theme = (string) $config->get('desktop_theme', 'system');

        $this->add_hook('startup', [$this, 'on_startup']);
        $this->add_hook('authenticate', [$this, 'on_authenticate']);
        $this->add_hook('login_after', [$this, 'on_login_after']);
        $this->add_hook('common_headers', [$this, 'on_common_headers']);

        // Hide the in-iframe logo; the desktop shell owns the branding.
        $this->include_stylesheet('desktop.css');
        $this->include_script('desktop.js');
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
        $args['pass'] = (string) ($this->auth['pass'] ?? '');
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
