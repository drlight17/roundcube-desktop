<?php

namespace App\Services\Roundcube;

use App\Models\Account;
use App\Models\Setting;
use Illuminate\Support\Facades\File;

class RoundcubeConfigWriter
{
    public function __construct(protected AppPaths $paths) {}

    public function write(Account $account): string
    {
        $configDir = $this->paths->accountConfigDir($account);
        $tempDir = $this->paths->accountTempDir($account);
        $logDir = $this->paths->accountLogDir($account);

        File::ensureDirectoryExists($configDir, 0700, true);
        File::ensureDirectoryExists($tempDir, 0700, true);
        File::ensureDirectoryExists($logDir, 0700, true);

        $this->copySharedConfigFiles($configDir);

        $database = $this->paths->accountDatabase($account);
        File::ensureDirectoryExists(dirname($database), 0700, true);

        $preferences = app(\App\Services\Desktop\PluginSettings::class);

        $ldapConfig = $this->ldapConfig();

        $config = [
            'db_dsnw' => $this->sqliteDsn($database),
            'db_persistent' => false,
            'db_max_retries' => 3,
            'des_key' => $this->desKey($account),
            // Cache mail lists and message bodies in the account database, so the
            // mailbox stays usable and fast when the mail server is slow or down.
            'imap_cache' => 'db',
            'messages_cache' => 'db',
            'imap_cache_ttl' => '10d',
            // Fail storage operations quickly so a dead server shows the error.
            'imap_timeout' => 5,
            // Let the plugin create the local user for an offline desktop session.
            'auto_create_user' => true,
            // Native PHP file sessions: with several iframes loading at once,
            // SQLite session writes lose to locks and the session never persists.
            'session_storage' => 'php',
            'session_lifetime' => 43200,
            // Every account runs on 127.0.0.1 with a different port, but cookies are
            // not port-scoped. Per-account cookie names stop one account's iframe
            // from overwriting another account's session cookie.
            'session_name' => 'roundcube_sessid_' . $account->getKey(),
            'session_auth_name' => 'roundcube_sessauth_' . $account->getKey(),
            'messages_cache_ttl' => '10d',
            'ldap_cache_ttl' => '30m',
            // Allow remote content (images) by default unless the user saved a preference.
            'show_images' => 2,
            'desktop_test_notification' => $this->testNotificationEnabled(),
            'product_name' => 'Roundcube Desktop',
            'language' => app(\App\Services\Desktop\AppLocale::class)->roundcubeLocale(),
            'date_format' => $this->dateFormat(),
            // The mailbox list uses date_long, not date_format.
            'date_long' => $this->dateFormat() . ' H:i',
            // Hide deleted messages by default unless the user saved a preference.
            'skip_deleted' => true,
            // Check all folders for new mail by default unless overridden by user.
            'check_all_folders' => true,
            // Reply on top (no indent) and HTML editor always except plain text replies.
            'reply_mode' => 1,
            'htmleditor' => 3,
            'desktop_theme' => app(\App\Services\Desktop\AppTheme::class)->roundcubeMode(),
            'dont_override' => ['language'],
            'skin' => 'elastic',
            'temp_dir' => $tempDir,
            'default_charset' => 'UTF-8',
            'log_dir' => $logDir,
            'log_driver' => 'file',
            'debug_level' => 1,
            'enable_installer' => false,
            'enable_spellcheck' => false,
            'x_frame_options' => false,
            'imap_host' => $account->imapHostUri(),
            'smtp_host' => $account->smtpHostUri(),
            'smtp_user' => $account->smtp_username,
            'username_domain' => '',
            'plugins' => $this->enabledPlugins($preferences),
            'refresh_interval' => 60,
            'min_refresh_interval' => 30,
            'compose_extwin' => true,
            'message_extwin' => true,
            'max_message_size' => $account->smtp_max_message_size ? (string) $account->smtp_max_message_size : '100M',
            'desktop_auth' => [
                'token' => $account->desktop_token,
                'user' => $account->imap_username,
                'host' => $account->imapHostUri(),
            ],
            // Account color tint for the Roundcube page; null when turned off.
            'desktop_account_color' => $this->accountColor($account),
            'ldap_public' => $ldapConfig,
            'desktop_ldap_sync_flag' => \App\Services\Desktop\LdapCacheSync::forceSyncPath(),
            'desktop_imap_sync_flag' => \App\Services\Desktop\ImapCacheSync::forceSyncPath(),
            'autocomplete_addressbooks' => array_merge(['sql'], array_keys($ldapConfig)),
        ];

        $config = array_merge($config, $this->pluginOptions($account, $preferences));

        if (!$account->imap_verify_tls) {
            $config['imap_conn_options'] = $this->insecureTlsOptions();
        }

        if (!$account->smtp_verify_tls) {
            $config['smtp_conn_options'] = $this->insecureTlsOptions();
        }

        $contents = "<?php\n\n// Generated by Roundcube Desktop. Do not edit manually.\n\n";

        foreach ($config as $key => $value) {
            $contents .= '$config[' . var_export($key, true) . '] = ' . var_export($value, true) . ";\n";
        }

        $path = $configDir . DIRECTORY_SEPARATOR . 'config.inc.php';

        if (file_put_contents($path, $contents) === false) {
            throw new \RuntimeException("Unable to write Roundcube config to [{$path}].");
        }

        @chmod($path, 0600);
        @chmod($configDir, 0700);

        return $path;
    }

    /**
     * @return array<int, string>
     */
    protected function dateFormat(): string
    {
        return match (app(\App\Services\Desktop\AppLocale::class)->current()) {
            'ru' => 'd.m.Y',
            default => 'm/d/Y',
        };
    }

    protected function enabledPlugins(\App\Services\Desktop\PluginSettings $preferences): array
    {
        $plugins = ['desktop_auth'];

        foreach (\App\Services\Desktop\PluginSettings::ORDER as $plugin) {
            if ($preferences->enabled($plugin)) {
                $plugins[] = $plugin;
            }
        }

        if ($preferences->get('avatars.enabled', true)) {
            if ($preferences->get('avatars.letters', true) || $preferences->get('avatars.domain_icons', false)) {
                $plugins[] = 'desktop_avatars';
            }

            if ($preferences->get('avatars.gravatar', true) || trim((string) $preferences->get('avatars.custom_source', '')) !== '') {
                // Gravatar must remain the last address-book plugin.
                $plugins[] = 'gravatar';
            }
        }

        return $plugins;
    }

    protected function pluginOptions(Account $account, \App\Services\Desktop\PluginSettings $preferences): array
    {
        $config = [];

        if ($preferences->enabled('managesieve')) {
            $config['managesieve_host'] = $this->managesieveHost($account, $preferences);

            if (!$preferences->get('managesieve.verify_tls', true)) {
                $config['managesieve_conn_options'] = $this->insecureTlsOptions();
            }
        }

        if ($preferences->enabled('contextmenu')) {
            $config['contextmenu_mouseover_timeout'] = (int) $preferences->get('contextmenu.mouseover_timeout', 400);
        }

        if ($preferences->enabled('infinitescroll')) {
            $config['use_infinite_scroll'] = (bool) $preferences->get('infinitescroll.default', true);
        }

        if ($preferences->enabled('attachment_reminder')) {
            $config['attachment_reminder'] = (bool) $preferences->get('attachment_reminder.default', true);
        }

        if ($preferences->enabled('acl')) {
            $config['acl_advanced_mode'] = (bool) $preferences->get('acl.advanced_mode', false);
        }

        if ($preferences->enabled('archive')) {
            $mailbox = trim((string) $preferences->get('archive.mailbox', ''));

            if ($mailbox !== '') {
                $config['archive_mbox'] = $mailbox;
            }
        }

        if ($preferences->enabled('markasjunk')) {
            $config['markasjunk_spam_mbox'] = $this->nullableString($preferences->get('markasjunk.spam_mailbox'));
            $config['markasjunk_ham_mbox'] = $this->nullableString($preferences->get('markasjunk.ham_mailbox'));
            $config['markasjunk_spam_flag'] = $this->flagValue($preferences->get('markasjunk.spam_flag'));
            $config['markasjunk_ham_flag'] = $this->flagValue($preferences->get('markasjunk.ham_flag'));
            $config['markasjunk_read_spam'] = (bool) $preferences->get('markasjunk.read_spam', false);
            $config['markasjunk_move_spam'] = (bool) $preferences->get('markasjunk.move_spam', false);
            $config['markasjunk_move_ham'] = (bool) $preferences->get('markasjunk.move_ham', false);
            $config['markasjunk_spam_only'] = (bool) $preferences->get('markasjunk.spam_only', false);
        }

        if ($preferences->enabled('swipe')) {
            $config['swipe_actions'] = [
                'messagelist' => [
                    'left' => (string) $preferences->get('swipe.left', 'delete'),
                    'right' => (string) $preferences->get('swipe.right', 'archive'),
                    'down' => (string) $preferences->get('swipe.down', 'none'),
                ],
            ];
        }

        if ($preferences->enabled('zipdownload')) {
            $config['zipdownload_attachments'] = (int) $preferences->get('zipdownload.attachments', 1);
            $config['zipdownload_selection'] = (string) $preferences->get('zipdownload.selection', '50MB');
            $config['zipdownload_charset'] = (string) $preferences->get('zipdownload.charset', 'ISO-8859-1');
        }

        if ($preferences->enabled('desktop_banner')) {
            $config['desktop_banner_org_regex'] = $this->orgEmailRegex($account);
            $config['desktop_banner_external'] = (bool) $preferences->get('banner.external', true);
            $config['desktop_banner_spam'] = (bool) $preferences->get('banner.spam', true);
            $config['desktop_banner_spf'] = (bool) $preferences->get('banner.spf', true);
            $config['desktop_banner_spam_status_header'] = 'x-spam-status';
            $config['desktop_banner_spam_level_header'] = 'x-spam-level';
            $config['desktop_banner_spam_threshold'] = 4;
            $config['desktop_banner_spf_header'] = 'received-spf';
        }

        if ($preferences->get('avatars.enabled', true)) {
            $size = max(32, min(512, (int) $preferences->get('avatars.size', 128)));
            $custom = trim((string) $preferences->get('avatars.custom_source', ''));
            $useGravatar = (bool) $preferences->get('avatars.gravatar', true);

            if ($useGravatar || $custom !== '') {
                $config['gravatar_enabled'] = $useGravatar;
                $config['gravatar_size'] = $size;
                $config['gravatar_rating'] = 'g';
                $config['gravatar_https'] = true;

                if ($custom !== '') {
                    $config['gravatar_custom'] = true;
                    $config['gravatar_custom_photo_api'] = $custom;
                }
            }

            if ($preferences->get('avatars.letters', true) || $preferences->get('avatars.domain_icons', false)) {
                $config['desktop_avatar_size'] = $size;
                $config['desktop_avatars_domain_icons'] = (bool) $preferences->get('avatars.domain_icons', false);
            }

            $config['desktop_avatars_sent_recipient'] = (bool) $preferences->get('avatars.sent_recipient', false);
        }

        return $config;
    }

    /**
     * The tint color for the page, or null when account colors are off or the
     * color cannot be read (for example before the database exists).
     */
    protected function testNotificationEnabled(): bool
    {
        try {
            return \App\Models\Setting::bool('test_notification_button', false);
        } catch (\Throwable) {
            return false;
        }
    }

    protected function ldapConfig(): array
    {
        try {
            return app(\App\Services\Desktop\LdapSettings::class)->roundcubeConfig();
        } catch (\Throwable) {
            return [];
        }
    }

    protected function accountColor(Account $account): ?string
    {
        try {
            return app(\App\Services\Desktop\AccountColor::class)->mailbox($account);
        } catch (\Throwable) {
            return null;
        }
    }

    protected function providerIconEnabled(): bool
    {
        try {
            return Setting::bool('provider_icon', true);
        } catch (\Throwable) {
            return true;
        }
    }

    protected function providerDomain(Account $account): string
    {
        $host = preg_replace('#^[a-z][a-z0-9+.-]*://#i', '', $account->imap_host) ?? $account->imap_host;
        $host = preg_replace('#[:/].*$#', '', $host) ?? $host;

        return strtolower((string) $host);
    }

    protected function providerLabel(Account $account): string
    {
        return $this->domainFromEmail($account->email) ?? $this->providerDomain($account);
    }

    protected function orgEmailRegex(Account $account): string
    {
        $domains = [];

        $current = $this->domainFromEmail($account->email);

        if ($current === null) {
            $current = preg_replace('#^[a-z][a-z0-9+.-]*://#i', '', $account->imap_host) ?? $account->imap_host;
            $current = preg_replace('#[:/].*$#', '', $current) ?? $current;
        }

        if ($current !== '') {
            $domains[] = strtolower($current);
        }

        try {
            foreach (Account::query()->pluck('email') as $email) {
                $domain = $this->domainFromEmail($email);

                if ($domain !== null) {
                    $domains[] = $domain;
                }
            }
        } catch (\Throwable) {
            // No database (unit tests) — use the current account only.
        }

        $domains = array_values(array_unique(array_filter($domains)));

        if ($domains === []) {
            return '/@(?:[^@]*\.)?$/i';
        }

        $pattern = implode('|', array_map(fn ($domain) => preg_quote($domain, '/'), $domains));

        return '/@(?:[^@]*\.)?(?:' . $pattern . ')$/i';
    }

    protected function domainFromEmail(?string $email): ?string
    {
        if (!is_string($email) || !str_contains($email, '@')) {
            return null;
        }

        $domain = strtolower(trim(substr(strrchr($email, '@'), 1)));

        return $domain !== '' ? $domain : null;
    }

    protected function managesieveHost(Account $account, \App\Services\Desktop\PluginSettings $preferences): string
    {
        $host = trim((string) $preferences->get('managesieve.host', ''));

        if ($host === '') {
            $host = $account->imap_host;
        }

        $port = (int) $preferences->get('managesieve.port', 4190);
        $scheme = match ($preferences->get('managesieve.encryption', 'starttls')) {
            'ssl' => 'ssl://',
            'none' => '',
            default => 'tls://',
        };

        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $host)) {
            return $host;
        }

        return $scheme . $host . (preg_match('/:\d+$/', $host) ? '' : ':' . $port);
    }

    protected function nullableString(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    protected function flagValue(mixed $value): string|false
    {
        $value = trim((string) $value);

        return $value === '' ? false : $value;
    }

    protected function insecureTlsOptions(): array
    {
        return [
            'ssl' => [
                'verify_peer' => false,
                'verify_peer_name' => false,
                'allow_self_signed' => true,
            ],
        ];
    }

    protected function copySharedConfigFiles(string $configDir): void
    {
        $coreConfig = $this->paths->roundcubeCore() . DIRECTORY_SEPARATOR . 'config';

        foreach (['defaults.inc.php', 'mimetypes.php'] as $file) {
            $source = $coreConfig . DIRECTORY_SEPARATOR . $file;
            $target = $configDir . DIRECTORY_SEPARATOR . $file;

            if (!is_file($source)) {
                throw new \RuntimeException("Roundcube configuration file [{$source}] was not found.");
            }

            if (!is_file($target) || filemtime($source) > filemtime($target)) {
                if (!copy($source, $target)) {
                    throw new \RuntimeException("Unable to copy Roundcube configuration file [{$file}].");
                }

                @chmod($target, 0644);
            }
        }
    }

    protected function sqliteDsn(string $path): string
    {
        $path = str_replace('\\', '/', $path);

        return 'sqlite:///' . $path . '?mode=0600';
    }

    protected function desKey(Account $account): string
    {
        $seed = (string) config('app.key');

        return substr(hash_hmac('sha256', 'roundcube-desktop-des-key:' . $account->getKey(), $seed), 0, 24);
    }
}
