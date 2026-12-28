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

    private bool $sentRecipient = false;

    private string $providerDomain = '';

    private string $providerLabel = '';

    private string $appUrl = '';

    private \rcmail $rc;

    public function init(): void
    {
        $this->rc = rcmail::get_instance();
        $config = $this->rc->config;
        $this->auth = (array) $config->get('desktop_auth', []);
        $this->theme = (string) $config->get('desktop_theme', 'system');
        $this->providerIcon = (bool) $config->get('desktop_provider_icon', false);
        $this->sentRecipient = (bool) $config->get('desktop_avatars_sent_recipient', false);

        $smtpPassword = getenv('DESKTOP_SMTP_PASSWORD');

        if (is_string($smtpPassword) && $smtpPassword !== '') {
            $config->set('smtp_pass', $smtpPassword);
        }
        $this->providerDomain = strtolower(trim((string) $config->get('desktop_provider_domain', '')));
        $this->providerLabel = strtolower(trim((string) $config->get('desktop_provider_label', '')));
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

        $this->add_texts('localization/', true);

        $this->add_hook('startup', [$this, 'on_startup']);
        $this->add_hook('authenticate', [$this, 'on_authenticate']);
        $this->add_hook('login_after', [$this, 'on_login_after']);
        $this->add_hook('loginform_content', [$this, 'on_login_form']);
        $this->add_hook('common_headers', [$this, 'on_common_headers']);

        // Hide the in-iframe logo; the desktop shell owns the branding.
        $this->include_stylesheet('desktop.css');
        $this->include_stylesheet('desktop_mail.css');
        $this->include_script('desktop.js');

        $this->add_hook('messages_list', [$this, 'on_messages_list']);
        $this->add_hook('render_page', [$this, 'on_render_page']);
        $this->add_hook('addressbooks_list', [$this, 'on_addressbooks_list']);
        $this->add_hook('preferences_list', [$this, 'on_preferences_list']);
        $this->add_hook('settings_actions', [$this, 'on_settings_actions']);
        $this->add_hook('desktop_imap_folder_selected', [$this, 'on_imap_folder_selected']);
        $this->register_action('plugin.desktop_keepalive', [$this, 'keepalive_action']);
        $this->register_action('plugin.desktop_auth.ldap_sync', [$this, 'ldap_sync_action']);
        $this->register_action('plugin.desktop_auth.cache_sync', [$this, 'cache_sync_action']);
    }

    /**
     * Touch the Roundcube session so it stays alive while the desktop app is
     * open (foreground, hidden tabs, or after system sleep). Reopens it from the
     * desktop token when it was already lost.
     */
    public function keepalive_action(): void
    {
        $rcmail = rcmail::get_instance();

        if (empty($_SESSION['user_id']) && $this->isAuthorizedRequest()) {
            $this->openDesktopSession();
        }

        $_SESSION['desktop_keepalive'] = time();
        $ok = !empty($_SESSION['user_id']);

        $rcmail->output->sendExit(json_encode(['ok' => $ok, 'time' => time()]), [
            'Content-Type: application/json; charset=UTF-8',
            'Cache-Control: no-store',
        ]);
    }

    /**
     * Populate Roundcube's IMAP index/message caches and offline body cache so
     * the mailbox list and visible messages remain usable without IMAP.
     */
    public function cache_sync_action(): void
    {
        $rcmail = rcmail::get_instance();

        if (empty($_SESSION['user_id']) && $this->isAuthorizedRequest()) {
            $this->openDesktopSession();
        }

        if (empty($_SESSION['user_id'])) {
            $rcmail->output->sendExit(json_encode(['ok' => false, 'message' => 'Unauthorized']), [
                'Content-Type: application/json; charset=UTF-8',
                'Cache-Control: no-store',
            ]);

            return;
        }

        $mode = (string) rcube_utils::get_input_string('_mode', rcube_utils::INPUT_GET);
        $folder = (string) rcube_utils::get_input_string('_folder', rcube_utils::INPUT_GET);

        try {
            // Fail fast when the IMAP server is unreachable so the cache worker
            // does not hold a Roundcube worker (or block the GUI on Windows).
            [$imapHost, $imapPort] = $this->imapEndpoint();
            $probe = @fsockopen($imapHost, (int) $imapPort, $errno, $errstr, 1.0);

            if (!$probe) {
                throw new \RuntimeException('IMAP server is unreachable');
            }

            fclose($probe);

            $rcmail->storage_connect();
            $storage = $rcmail->storage;

            if (!method_exists($storage, 'is_connected') || !$storage->is_connected()) {
                throw new \RuntimeException('IMAP connection failed');
            }

            if ($mode === 'folders') {
                $this->replayOfflineOperations($storage);
                $storage->get_quota();
                $folders = (array) $storage->list_folders_subscribed('', '*', 'mail');
                $allFolders = (array) $storage->list_folders('', '*', 'mail');
                $folders = array_values(array_unique(array_merge($folders, $allFolders)));
                $result = ['ok' => true, 'folders' => $folders];
            } else {
                if ($folder === '') {
                    throw new \RuntimeException('Folder is required');
                }

                $limit = max(1, min(100, (int) (rcube_utils::get_input_string('_limit', rcube_utils::INPUT_GET) ?: 15)));
                $offset = max(0, (int) rcube_utils::get_input_string('_offset', rcube_utils::INPUT_GET));

                $storage->set_folder($folder);
                $storage->set_page(1);
                $storage->folder_sync($folder);

                $manifest = $this->offlineCachedManifest();
                $folderCached = is_array($manifest[$folder] ?? null) ? $manifest[$folder] : [];
                $index = $storage->index($folder);
                $uids = $index->get();
                $count = count($uids);
                $sliceUids = array_slice($uids, $offset, $limit);
                $headers = $sliceUids !== [] ? $storage->fetch_headers($folder, $sliceUids, false) : [];
                $cached = 0;

                foreach ($headers as $header) {
                    if (empty($header->uid)) {
                        continue;
                    }

                    $uid = (int) $header->uid;

                    if (isset($folderCached[$uid])) {
                        continue;
                    }

                    try {
                        $message = new \rcube_message($uid, $folder);

                        foreach ((array) $message->mime_parts as $part) {
                            if (!empty($part->mime_id) && $part->ctype_primary !== 'multipart') {
                                $message->get_part_body($part->mime_id, true);
                            }
                        }

                        // Cache the complete raw message as well (tabs/attachments/offline preview).
                        $storage->get_raw_body($uid);

                        $folderCached[$uid] = time();
                        $cached++;
                    } catch (\Throwable $e) {
                        // Skip a single unreadable message.
                    }
                }

                if ($cached > 0) {
                    $manifest[$folder] = $folderCached;
                    $this->saveOfflineCachedManifest($manifest);
                }

                $storage->close();

                $result = [
                    'ok' => true,
                    'folder' => $folder,
                    'count' => $count,
                    'cached' => $cached,
                ];
            }
        } catch (\Throwable $e) {
            $result = ['ok' => false, 'message' => $e->getMessage()];
        }

        $rcmail->output->sendExit(json_encode($result), [
            'Content-Type: application/json; charset=UTF-8',
            'Cache-Control: no-store',
        ]);
    }

    /**
     * Request an immediate background sync for one LDAP address book.
     */
    public function ldap_sync_action(): void
    {
        $rcmail = rcmail::get_instance();

        if (empty($_SESSION['user_id']) && $this->isAuthorizedRequest()) {
            $this->openDesktopSession();
        }

        $source = (string) rcube_utils::get_input_string('_source', rcube_utils::INPUT_GET);
        $flag = (string) $rcmail->config->get('desktop_ldap_sync_flag');
        $ok = false;

        if (!empty($_SESSION['user_id']) && str_starts_with($source, 'desktop_ldap_') && $flag !== '') {
            $dir = dirname($flag);

            if (!is_dir($dir)) {
                @mkdir($dir, 0700, true);
            }

            $tmp = $flag . '.' . bin2hex(random_bytes(4));
            $payload = json_encode(['book' => $source, 'requested_at' => time()]);

            if (@file_put_contents($tmp, $payload, LOCK_EX) !== false && @rename($tmp, $flag)) {
                @chmod($flag, 0600);
                $ok = true;
            } else {
                @unlink($tmp);
            }
        }

        $rcmail->output->sendExit(json_encode(['ok' => $ok]), [
            'Content-Type: application/json; charset=UTF-8',
            'Cache-Control: no-store',
        ]);
    }

    /**
     * Put the LDAP address book first so its contact photos win over the SQL
     * address book, Gravatar and generated avatars.
     */
    /**
     * Ask the foreground IMAP cache worker to refresh this account/folder soon.
     */
    public function on_imap_folder_selected(array $args): array
    {
        $flag = (string) $this->rc->config->get('desktop_imap_sync_flag');
        $accountId = (int) ($_SESSION['desktop_account_id'] ?? 0);

        if ($flag === '' || $accountId <= 0) {
            return $args;
        }

        $dir = dirname($flag);

        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }

        $tmp = $flag . '.' . bin2hex(random_bytes(4));

        if (@file_put_contents($tmp, json_encode([
            'account_id' => $accountId,
            'folder' => (string) ($args['folder'] ?? ''),
            'requested_at' => time(),
        ]), LOCK_EX) !== false) {
            @rename($tmp, $flag);
        } else {
            @unlink($tmp);
        }

        return $args;
    }

    /**
     * Hide the Browser options fieldset on the General preferences page.
     */
    public function on_preferences_list(array $args): array
    {
        if (($args['section'] ?? '') === 'general' && isset($args['blocks']) && is_array($args['blocks'])) {
            unset($args['blocks']['browser']);
        }

        return $args;
    }

    /**
     * Folder management talks to IMAP directly and clears the cached folder
     * list, so it must not be reachable while the account is offline.
     */
    public function on_settings_actions(array $args): array
    {
        if (!$this->isOfflineCached()) {
            return $args;
        }

        foreach ((array) ($args['actions'] ?? []) as $idx => $action) {
            if (($action['action'] ?? '') === 'folders') {
                $args['actions'][$idx]['class'] = trim(($action['class'] ?? '') . ' hidden');
            }
        }

        return $args;
    }

    private function isOfflineCached(): bool
    {
        $temp = (string) $this->rc->config->get('temp_dir');

        if ($temp === '') {
            return false;
        }

        $file = rtrim($temp, '/\\') . DIRECTORY_SEPARATOR . 'offline-status.json';

        if (!is_file($file)) {
            return false;
        }

        $data = json_decode((string) @file_get_contents($file), true);

        return !empty($data['offline']);
    }

    public function on_addressbooks_list(array $args): array
    {
        $sources = $args['sources'] ?? [];

        if (!is_array($sources) || $sources === []) {
            return $args;
        }

        // A contact photo request walks every address book, and each LDAP book
        // connects and binds to its server on every call (per request, since PHP
        // does not keep connections). That makes each avatar take seconds and
        // blocks the mailbox. Photos for LDAP contacts come from the desktop
        // app's background cache instead, so drop LDAP books from this request
        // only; the address book UI still lists them.
        if (($_GET['_action'] ?? '') === 'photo' || ($_POST['_action'] ?? '') === 'photo') {
            $args['sources'] = array_filter(
                $sources,
                fn ($id) => !str_starts_with((string) $id, 'desktop_ldap_'),
                ARRAY_FILTER_USE_KEY,
            );

            return $args;
        }

        $ldap = [];
        $rest = [];

        foreach ($sources as $id => $source) {
            if (str_starts_with((string) $id, 'desktop_ldap')) {
                $ldap[$id] = $source;
            } else {
                $rest[$id] = $source;
            }
        }

        if ($ldap !== []) {
            $args['sources'] = $ldap + $rest;
        }

        return $args;
    }

    /**
     * Publish the account color and icon so the page can tint its regions and
     * use the account's icon as the preview-pane watermark.
     */
    public function on_render_page(array $args): array
    {
        $this->rc->output->set_env('desktop_test_notification', (bool) $this->rc->config->get('desktop_test_notification', false));
        $previewTheme = strtolower((string) ($_GET['_desktop_preview_theme'] ?? ''));
        $this->rc->output->set_env('desktop_preview_dark', $previewTheme === 'dark');

        if (($this->rc->task ?? '') === 'mail' && in_array((string) ($this->rc->action ?? ''), ['show', 'preview', 'get'], true)) {
            $flags = array_map('strtolower', array_map('strval', (array) $this->rc->output->get_env('message_flags')));
            $mailbox = $this->currentMailbox();
            $this->rc->output->set_env('desktop_tab_flagged', in_array('flagged', $flags, true));
            $this->rc->output->set_env(
                'desktop_tab_spam',
                in_array('junk', $flags, true) || in_array('spam', $flags, true) || $this->isJunkFolder($mailbox)
            );
        }

        $accountId = (int) ($_SESSION['desktop_account_id'] ?? 0);
        $iconUrl = $accountId > 0 ? $this->accountIconUrl($accountId) : '';

        if ($iconUrl !== '') {
            $this->rc->output->set_env('desktop_account_icon', $iconUrl);
        }

        $color = $this->rc->config->get('desktop_account_color');

        if (is_string($color) && preg_match('/^#[0-9a-fA-F]{6}$/', $color)) {
            $this->rc->output->set_env('desktop_account_color', strtolower($color));
            $this->rc->output->add_script(
                "document.documentElement.style.setProperty('--desktop-account-color', '" . strtolower($color) . "');"
                . "document.documentElement.classList.add('desktop-account-tint');",
                'foot'
            );
        }

        return $args;
    }

    /**
     * Provide decoded subject and sender per row so the shell can label message
     * tabs immediately (the list rows themselves are never modified).
     */
    public function on_messages_list(array $args): array
    {
        if (!empty($_GET['_extwin']) || ($this->rc->task ?? '') !== 'mail') {
            return $args;
        }

        $meta = [];
        $currentFolder = $this->currentMailbox();

        foreach (($args['messages'] ?? []) as $header) {
            $uid = (string) ($header->uid ?? '');

            if ($uid === '') {
                continue;
            }

            $sender = '';
            $email = '';
            $role = 'from';
            $recipientName = '';
            $recipientEmail = '';
            $folder = (string) ($header->folder ?? $currentFolder);

            // In Sent, the useful party is the recipient. Use it for tabs/avatars
            // when that option is on, and always expose it for test notifications.
            if ($this->isSentFolder($folder)) {
                $role = 'to';
                [$rawRecipientName, $rawRecipientEmail] = $this->recipientMeta($header);
                $recipientName = trim(rcube_mime::decode_header((string) $rawRecipientName, $header->charset ?? null));
                $recipientEmail = trim($rawRecipientEmail);

                if ($this->sentRecipient && $recipientEmail !== '') {
                    $sender = $rawRecipientName;
                    $email = $recipientEmail;
                }
            }

            if ($sender === '' && $email === '') {
                $from = $header->from ?? null;

                if (is_array($from) && $from !== []) {
                    $first = reset($from);

                    if (is_array($first)) {
                        $sender = (string) ($first['name'] ?? '');
                        $email = (string) ($first['mailto'] ?? $first['email'] ?? '');
                    } else {
                        $sender = (string) $first;
                    }
                }

                if ($email === '' && preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $sender, $match)) {
                    $email = $match[0];
                }
            }

            $meta[$uid] = [
                'subject' => trim(rcube_mime::decode_header((string) ($header->subject ?? ''), $header->charset ?? null)),
                'sender' => trim(rcube_mime::decode_header((string) $sender, $header->charset ?? null)),
                'email' => trim($email),
                'role' => $role,
                'recipient' => $recipientName,
                'recipient_email' => $recipientEmail,
                'flagged' => $this->headerHasFlag($header, 'flagged'),
                'spam' => $this->isJunkFolder($folder) || $this->headerHasFlag($header, 'junk') || $this->headerHasFlag($header, 'spam'),
            ];
        }

        if ($meta !== [] && $this->rc->output) {
            $this->rc->output->set_env('desktop_tab_meta', $meta);
        }

        return $args;
    }

    private function headerHasFlag($header, string $name): bool
    {
        $name = strtolower($name);

        foreach ((array) ($header->flags ?? []) as $flag => $value) {
            if ($value && strtolower((string) $flag) === $name) {
                return true;
            }
        }

        return false;
    }

    private function isJunkFolder(string $mbox): bool
    {
        if ($mbox === '' || strtoupper($mbox) === 'INBOX') {
            return false;
        }

        $delim = $this->rc->storage ? $this->rc->storage->get_hierarchy_delimiter() : '.';
        $configured = (string) $this->rc->config->get('junk_mbox', 'Junk');
        $names = array_filter([$configured]);

        try {
            if ($this->rc->storage) {
                $specials = $this->rc->storage->get_special_folders(true);

                if (!empty($specials['junk'])) {
                    $names[] = (string) $specials['junk'];
                }
            }
        } catch (\Throwable) {
            // Ignore special folder lookup failures.
        }

        foreach ($names as $junk) {
            if ($junk !== '' && str_starts_with($mbox . $delim, $junk . $delim)) {
                return true;
            }
        }

        return false;
    }

    private function currentMailbox(): string
    {
        $mbox = $this->rc->output ? $this->rc->output->get_env('mailbox') : '';

        if (!is_string($mbox) || $mbox === '') {
            $mbox = $this->rc->storage ? $this->rc->storage->get_folder() : '';
        }

        return (string) $mbox;
    }

    private function isSentFolder(string $mbox): bool
    {
        if ($mbox === '' || strtoupper($mbox) === 'INBOX') {
            return false;
        }

        $delim = $this->rc->storage ? $this->rc->storage->get_hierarchy_delimiter() : '.';

        foreach ($this->sentFolderNames() as $sent) {
            if ($sent !== '' && str_starts_with($mbox . $delim, $sent . $delim)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Configured Sent folder plus the server's SPECIAL-USE Sent folder (Gmail and
     * others keep a localized name). Resolved once per session.
     *
     * @return array<int, string>
     */
    private function sentFolderNames(): array
    {
        $configured = (string) $this->rc->config->get('sent_mbox', 'Sent');
        $key = 'desktop_sent_folders';

        if (!isset($_SESSION[$key]) || !is_array($_SESSION[$key])) {
            $detected = '';

            try {
                if ($this->rc->storage) {
                    $specials = $this->rc->storage->get_special_folders(true);

                    if (!empty($specials['sent'])) {
                        $detected = (string) $specials['sent'];
                    }
                }
            } catch (\Throwable) {
                $detected = '';
            }

            $_SESSION[$key] = $detected !== '' ? [$detected] : [];
        }

        return array_values(array_unique(array_filter(array_merge([$configured], $_SESSION[$key]))));
    }

    /**
     * @return array{0: string, 1: string} Recipient display name and email.
     */
    private function recipientMeta(object $header): array
    {
        $regex = '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i';

        foreach (['to', 'cc', 'bcc'] as $field) {
            $value = $header->{$field} ?? null;
            $email = '';
            $name = '';

            if (is_array($value) && $value !== []) {
                $first = reset($value);

                if (is_array($first)) {
                    $email = trim((string) ($first['mailto'] ?? $first['email'] ?? ''));
                    $name = trim((string) ($first['name'] ?? ''));
                } elseif (is_string($first)) {
                    $name = trim($first);
                }
            } elseif (is_string($value)) {
                $name = trim($value);
            } else {
                continue;
            }

            if ($email === '' && preg_match($regex, $name, $matches)) {
                $email = $matches[0];
            }

            if ($email === '') {
                continue;
            }

            if (preg_match('/^\s*"?([^"<]*)"?\s*<\s*' . preg_quote($email, '/') . '\s*>/i', $name, $matches)) {
                $name = trim($matches[1], " \"\t\n\r\0\x0B");
            } elseif (strcasecmp($name, $email) === 0) {
                $name = '';
            }

            return [$name, $email];
        }

        return ['', ''];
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

        // Remember the message that this iframe actually rendered so the shell
        // can return to it when leaving a message tab.
        if ((int) ($_GET['_uid'] ?? 0) > 0 && !empty($_SESSION['user_id'])) {
            $_SESSION['desktop_message'] = [
                'uid' => (int) $_GET['_uid'],
                'mailbox' => (string) ($_GET['_mbox'] ?? 'INBOX'),
            ];
        }

        return $args;
    }

    public function on_startup(array $args): array
    {
        $this->applyAppUrl();
        $this->applyTimezone();
        $this->applyThemeCookie();

        // Remember the requested view first: Roundcube rewrites $_GET (the task
        // switch to login) and drops _action/_uid otherwise.
        $target = $this->requestTarget();


        if ($target !== null) {
            $_SESSION['desktop_target'] = $target;
            $_GET['_desktop_target'] = $target;
        }

        // These requests may do slow remote work (external CSS fetch, photo
        // lookup, etc.). Release the PHP session lock immediately so they
        // cannot serialize/block the mailbox and other GUI requests. This must
        // happen before the desktop-token authorization check: regular GUI
        // requests rely on the Roundcube session cookie and have no token.
        $action = strtolower((string) ($_GET['_action'] ?? $_POST['_action'] ?? ''));
        if (in_array($action, ['modcss', 'photo', 'plugin.desktop_avatar_state'], true) && session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        if (!$this->isAuthorizedRequest()) {
            return $args;
        }

        $this->captureAccountId();

        // These env values are consumed by the layout template while it is
        // parsed, which happens before the render_page hook.
        $previewTheme = strtolower((string) ($_GET['_desktop_preview_theme'] ?? ''));
        $this->rc->output->set_env('desktop_preview_dark', $previewTheme === 'dark');

        $color = $this->rc->config->get('desktop_account_color');

        if (is_string($color) && preg_match('/^#[0-9a-fA-F]{6}$/', $color)) {
            $this->rc->output->set_env('desktop_account_color', strtolower($color));
        }

        // A desktop token means the session can be opened directly, without an
        // IMAP login handshake. Online this uses the real password; offline the
        // storage calls fail fast and show the connection error in the UI.
        if (!empty($_SESSION['user_id'])) {
            // Keep an existing session in step with the account password the
            // desktop passes to this process, so changed credentials apply
            // without waiting for the session to expire.
            $envPassword = getenv('DESKTOP_IMAP_PASSWORD');

            if (is_string($envPassword) && $envPassword !== '' && isset($this->rc->session)) {
                $_SESSION['password'] = $this->rc->encrypt($envPassword);
            }

            return $args;
        }

        if ($this->openDesktopSession()) {
            // Roundcube already forced the task to "login" because no session
            // existed. Restore the task the iframe actually asked for.
            $args['task'] = \rcube_utils::get_input_string('_task', \rcube_utils::INPUT_GPC) ?: 'mail';
            $args['action'] = \asciiwords(\rcube_utils::get_input_string('_action', \rcube_utils::INPUT_GPC));

            return $args;
        }

        $this->rememberToken();

        $args['task'] = 'login';
        $args['action'] = 'login';

        return $args;
    }

    /**
     * @return array{0: string, 1: int, 2: string|bool}
     */
    private function imapEndpoint(): array
    {
        $raw = (string) $this->rc->config->get('imap_host', '');
        [$host, $scheme, $port] = \rcube_utils::parse_host_uri($raw, 143, 993);
        $ssl = in_array($scheme, ['ssl', 'imaps', 'tls'], true) ? $scheme : false;

        return [(string) $host, (int) $port, $ssl];
    }

    /**
     * Create or reuse the local user and set the session the way rcmail::login()
     * does, using the account password from the environment when present. This
     * avoids the IMAP login round trip, so opening an account is fast and works
     * with a cached interface when the mail server is down.
     */
    private function openDesktopSession(): bool
    {
        $username = trim((string) ($this->auth['user'] ?? ''));

        // Roundcube stores usernames lowercased when login_lc is on (the default).
        if ($this->rc->config->get('login_lc', 2)) {
            $username = mb_strtolower($username);
        }

        [$host, $port, $scheme] = $this->imapEndpoint();

        if ($username === '' || $host === '') {
            return false;
        }

        try {
            $user = \rcube_user::query($username, $host);

            if (!$user && $this->rc->config->get('auto_create_user')) {
                $user = \rcube_user::create($username, $host);
            }

            if (!$user || !$user->ID) {
                return false;
            }

            $password = getenv('DESKTOP_IMAP_PASSWORD');
            $password = is_string($password) ? $password : (string) ($this->auth['pass'] ?? '');

            $this->rc->set_user($user);

            $_SESSION['user_id'] = $user->ID;
            $_SESSION['username'] = $user->data['username'];
            $_SESSION['storage_host'] = $host;
            $_SESSION['storage_port'] = $port;
            $_SESSION['storage_ssl'] = $scheme;

            // Offline there is no IMAP connection to learn the hierarchy delimiter
            // from, and an empty delimiter makes the folder tree crash. Seed the
            // common "/" only when nothing is known; an online login overwrites it
            // with the server's real delimiter.
            if (empty($_SESSION['imap_delimiter'])) {
                $_SESSION['imap_delimiter'] = '/';
                $_SESSION['imap_namespace'] = $_SESSION['imap_namespace'] ?? [
                    'personal' => [['', '/']],
                    'other' => null,
                    'shared' => null,
                    'prefix_in' => '',
                    'prefix_out' => '',
                ];
            }
            $_SESSION['password'] = $this->rc->encrypt($password);
            $_SESSION['login_time'] = time();

            // The session auth cookie is checked on every request; a manual
            // session must create it, otherwise Roundcube kills the session and
            // shows "session expired".
            if ($this->rc->session) {
                $this->rc->session->set_auth_cookie();
            }

            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * The original request the iframe should land on after auto-login.
     */
    private function requestTarget(): ?string
    {
        $requested = null;
        $action = (string) ($_GET['_action'] ?? $_POST['_action'] ?? '');

        if ($action === 'plugin.desktop_keepalive' || str_starts_with($action, 'plugin.desktop_auth.cache_')) {
            $requested = null;
        } elseif (!empty($_GET['_desktop_target']) && is_string($_GET['_desktop_target'])) {
            $requested = $_GET['_desktop_target'];
        } elseif (!empty($_GET['_extwin'])) {
            $requested = http_build_query([
                '_task' => 'mail',
                '_mbox' => $_GET['_mbox'] ?? 'INBOX',
                '_action' => $_GET['_action'] ?? '',
                '_uid' => (int) ($_GET['_uid'] ?? 0),
                '_extwin' => 1,
            ], '', '&', PHP_QUERY_RFC3986);
        }

        // Keep the richest target seen during this login (relogin requests lose
        // the task parameters, so the message request must win).
        $stored = $_SESSION['desktop_target'] ?? null;
        $score = static fn (?string $target): int => is_string($target) ? substr_count($target, '_') : -1;

        if (is_string($requested) && $score($requested) >= $score($stored)) {
            return $requested;
        }

        return is_string($stored) && $stored !== '' ? $stored : $requested;
    }

    /**
     * Pre-fill the auto-login form so Roundcube redirects to the tab's message.
     */
    public function on_login_form(array $args): array
    {
        $target = $_SESSION['desktop_target'] ?? null;

        if (is_string($target) && $target !== '') {
            $_POST['_url'] = $target;
            $_GET['_url'] = $target;
            $_REQUEST['_url'] = $target;

            if ($this->rc->output) {
                $this->rc->output->set_env('desktop_login_url', $target);
            }
        }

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
        // Roundcube expects a plain hostname here; a scheme makes its greeting
        // check fail. TLS is configured separately.
        $host = (string) ($this->auth['host'] ?? '');
        $host = preg_replace('#^[a-z][a-z0-9+.-]*://#i', '', $host);
        $args['host'] = (string) (preg_replace('#:\\d+$#', '', $host) ?? $host);
        $args['cookiecheck'] = false;
        $args['error'] = null;
        $args['valid'] = true;

        return $args;
    }

    public function on_login_after(array $args): array
    {
        $this->ensureDefaultPreferences();

        // The session is destroyed and regenerated during login, so the target
        // stored in the session by on_startup is gone here. The request copy
        // survives and carries the message the iframe asked for.
        $target = $_GET['_desktop_target'] ?? ($_SESSION['desktop_target'] ?? null);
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
     * Persist application default preferences for new Roundcube users / users
     * who have never saved them, so no manual visit to the Roundcube settings
     * page is required.
     */
    private function ensureDefaultPreferences(): void
    {
        $user = $this->rc->user ?? null;

        if (!$user || empty($user->ID)) {
            return;
        }

        try {
            $prefs = (array) $user->get_prefs();
            $dateFormat = (string) $this->rc->config->get('date_format', 'Y-m-d');
            $timeFormat = (string) $this->rc->config->get('time_format', 'H:i');
            $defaults = [
                'show_images' => 2,
                'skip_deleted' => true,
                'check_all_folders' => true,
                'reply_mode' => 1,
                'htmleditor' => 1,
                'date_format' => $dateFormat,
                'date_long' => (string) $this->rc->config->get('date_long', $dateFormat . ' ' . $timeFormat),
            ];
            $changed = false;

            foreach ($defaults as $key => $value) {
                if (!array_key_exists($key, $prefs)) {
                    $prefs[$key] = $value;
                    $changed = true;
                }
            }

            if (empty($prefs['desktop_htmleditor_v1'])) {
                if (array_key_exists('htmleditor', $prefs) && in_array((int) $prefs['htmleditor'], [3, 4], true)) {
                    $prefs['htmleditor'] = 1;
                }

                $prefs['desktop_htmleditor_v1'] = 1;
                $changed = true;
            }

            if ($changed) {
                $user->save_prefs($prefs);
                $this->rc->config->set_user_prefs($prefs);
            }
        } catch (Throwable $e) {
            // Preference seeding is best effort.
        }
    }

    /**
     * @return array<string, array<int, int>>
     */
    private function offlineCachedManifest(): array
    {
        $temp = (string) $this->rc->config->get('temp_dir');

        if ($temp === '') {
            return [];
        }

        $file = rtrim($temp, '/\\') . DIRECTORY_SEPARATOR . 'offline-cached.json';

        if (!is_file($file)) {
            return [];
        }

        $data = json_decode((string) @file_get_contents($file), true);

        return is_array($data) ? $data : [];
    }

    /**
     * @param  array<string, array<int, int>>  $manifest
     */
    private function saveOfflineCachedManifest(array $manifest): void
    {
        $temp = (string) $this->rc->config->get('temp_dir');

        if ($temp === '') {
            return;
        }

        $file = rtrim($temp, '/\\') . DIRECTORY_SEPARATOR . 'offline-cached.json';
        $tmp = $file . '.' . getmypid() . '.tmp';

        if (@file_put_contents($tmp, json_encode($manifest), LOCK_EX) !== false) {
            @rename($tmp, $file);
        } else {
            @unlink($tmp);
        }
    }

    /**
     * Replay email/folder operations queued while the IMAP server was offline.
     */
    private function replayOfflineOperations($storage): void
    {
        $temp = (string) $this->rc->config->get('temp_dir');

        if ($temp === '') {
            return;
        }

        $file = rtrim($temp, '/\\') . DIRECTORY_SEPARATOR . 'offline-ops.json';

        if (!is_file($file)) {
            return;
        }

        $ops = json_decode((string) @file_get_contents($file), true);

        if (!is_array($ops)) {
            return;
        }

        $remaining = [];

        foreach ($ops as $op) {
            if (!is_array($op)) {
                continue;
            }

            try {
                switch ($op['op'] ?? '') {
                    case 'flag':
                        $storage->set_flag(implode(',', (array) ($op['uids'] ?? [])), (string) ($op['flag'] ?? ''), (string) ($op['folder'] ?? ''));
                        break;
                    case 'delete':
                        $storage->delete_message(implode(',', (array) ($op['uids'] ?? [])), (string) ($op['folder'] ?? ''));
                        break;
                    case 'move':
                        $storage->move_message(implode(',', (array) ($op['uids'] ?? [])), (string) ($op['to'] ?? ''), (string) ($op['from'] ?? ''));
                        break;
                    case 'create_folder':
                        $storage->create_folder((string) ($op['folder'] ?? ''), !empty($op['subscribe']), $op['type'] ?? null, !empty($op['noselect']));
                        break;
                    case 'rename_folder':
                        $storage->rename_folder((string) ($op['folder'] ?? ''), (string) ($op['new_name'] ?? ''));
                        break;
                    case 'delete_folder':
                        $storage->delete_folder((string) ($op['folder'] ?? ''));
                        break;
                    case 'subscribe':
                        $storage->subscribe((array) ($op['folders'] ?? []));
                        break;
                    case 'unsubscribe':
                        $storage->unsubscribe((array) ($op['folders'] ?? []));
                        break;
                }
            } catch (\Throwable $e) {
                $remaining[] = $op;
            }
        }

        if ($remaining === []) {
            @unlink($file);
        } else {
            @file_put_contents($file, json_encode($remaining), LOCK_EX);
        }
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
     * Remember which desktop account this Roundcube instance belongs to, so the
     * preview watermark can use that account's icon. The id arrives in the URL
     * built by the desktop shell; the session carries it across subsequent
     * requests that Roundcube generates itself.
     */
    private function captureAccountId(): void
    {
        $id = $_GET['_desktop_account_id'] ?? null;

        if (is_string($id) && ctype_digit($id) && (int) $id > 0) {
            $_SESSION['desktop_account_id'] = (int) $id;
        }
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
