<?php

require_once __DIR__ . '/rc_avatar_favicon.php';

/**
 * Sender avatar plugin for Roundcube.
 *
 * Gravatar/custom photos are supplied by the gravatar plugin. When neither
 * source has an image, this plugin returns a stable coloured circle with the
 * sender's initial.
 */
class rc_avatar extends rcube_plugin
{
    public $task = 'mail|addressbook';

    public static function info()
    {
        return [
            'name' => 'rc_avatar',
            'vendor' => 'drlight17',
            'version' => '1.0',
            'license' => 'MIT',
            'uri' => 'https://github.com/drlight17/rc_avatar',
        ];
    }

    private bool $enabled = true;

    private bool $gravatar = true;

    private string $customSource = '';

    private int $size = 128;

    private bool $letters = true;

    private bool $domainIcons = false;

    private bool $sentRecipient = false;

    private bool $fetchOnRequest = true;

    private int $domainTimeout = 8;

    private string $cacheRoot = '';

    private const CONFIG_KEYS = [
        'rc_avatar_enabled',
        'rc_avatar_gravatar',
        'rc_avatar_gravatar_rating',
        'rc_avatar_custom_source',
        'rc_avatar_size',
        'rc_avatar_letters',
        'rc_avatar_domain_icons',
        'rc_avatar_sent_recipient',
        'rc_avatar_fetch_on_request',
        'rc_avatar_domain_timeout',
        'rc_avatar_cache_dir',
    ];

    public function init()
    {
        $config = rcmail::get_instance()->config;

        if (is_file(__DIR__ . '/config.inc.php')) {
            // A local plugin config file takes precedence (standard Roundcube).
            $this->load_config();
        } else {
            // Support the distributed file when it was edited in place instead
            // of being copied to config.inc.php. Explicit main-config values win
            // over those defaults.
            $this->load_config();

            if (is_file(__DIR__ . '/config.inc.php.dist')) {
                $explicit = [];

                foreach (self::CONFIG_KEYS as $key) {
                    $value = $config->get($key, null);

                    if ($value !== null) {
                        $explicit[$key] = $value;
                    }
                }

                $this->load_config('config.inc.php.dist');

                foreach ($explicit as $key => $value) {
                    $config->set($key, $value);
                }
            }
        }

        $this->enabled = (bool) $config->get('rc_avatar_enabled', true);
        $this->gravatar = (bool) $config->get('rc_avatar_gravatar', true);
        $this->customSource = trim((string) $config->get('rc_avatar_custom_source', ''));
        $this->size = max(32, min(512, (int) $config->get('rc_avatar_size', 128)));
        $this->letters = (bool) $config->get('rc_avatar_letters', true);
        $this->domainIcons = (bool) $config->get('rc_avatar_domain_icons', false);
        $this->sentRecipient = (bool) $config->get('rc_avatar_sent_recipient', false);
        $this->fetchOnRequest = (bool) $config->get('rc_avatar_fetch_on_request', true);
        $this->domainTimeout = max(1, min(30, (int) $config->get('rc_avatar_domain_timeout', 8)));
        $this->cacheRoot = rtrim((string) $config->get('rc_avatar_cache_dir', ''), '/\\');

        if ($this->cacheRoot === '') {
            $this->cacheRoot = rtrim((string) $config->get('temp_dir', sys_get_temp_dir()), '/\\');
        }

        if ($this->enabled) {
            $this->include_script('rc_avatar.js');
            $this->include_stylesheet('rc_avatar.css');
        }

        $this->add_hook('contact_photo', [$this, 'on_contact_photo']);
        $this->add_hook('messages_list', [$this, 'on_messages_list']);
        $this->add_hook('startup', [$this, 'on_startup']);
        $this->add_hook('template_object_contactphoto', [$this, 'on_template_object_contactphoto']);
        $this->register_action('plugin.rc_avatar.state', [$this, 'avatar_state']);
        $this->register_action('plugin.desktop_avatar_state', [$this, 'avatar_state']);
    }

    private function cacheDir(string $sub): string
    {
        return $this->cacheRoot . '/' . trim($sub, '/');
    }

    /**
     * When recipient avatars are enabled for Sent, expose the message recipient
     * to the shell's message tab as it loads, so the tab keeps the recipient's
     * name and avatar instead of switching back to the account sender.
     */
    public function on_startup(array $args): array
    {
        if (!$this->enabled || !$this->sentRecipient) {
            return $args;
        }

        $rcmail = rcmail::get_instance();
        $action = (string) ($args['action'] ?? ($_GET['_action'] ?? ''));

        if (!in_array($action, ['show', 'preview', 'print'], true) || !$rcmail->output) {
            return $args;
        }

        $uid = (string) ($_GET['_uid'] ?? '');
        $mbox = (string) ($_GET['_mbox'] ?? '');
        $recipient = $this->rememberedRecipient($mbox, $uid);

        if ($recipient !== null) {
            $rcmail->output->set_env('desktop_recipient_email', $recipient['email']);
            $rcmail->output->set_env('desktop_recipient_name', $recipient['name']);
        }

        return $args;
    }

    /**
     * In Sent (when enabled) the message header photo is the recipient's, not
     * the account sender's. The core template builds the sender photo URL, so
     * rewrite its email parameter and version here.
     */
    public function on_template_object_contactphoto(array $args): array
    {
        if (!$this->enabled || !$this->sentRecipient) {
            return $args;
        }

        $rcmail = rcmail::get_instance();
        $mbox = $rcmail->output->get_env('mailbox');
        $mbox = is_string($mbox) && $mbox !== '' ? $mbox : (string) ($_GET['_mbox'] ?? '');
        $uid = (string) ($rcmail->output->get_env('uid') ?? ($_GET['_uid'] ?? ''));
        $recipient = $this->rememberedRecipient($mbox, $uid);

        if ($recipient === null) {
            return $args;
        }

        $content = (string) ($args['content'] ?? '');
        $args['content'] = $this->replacePhotoEmail($content, $recipient['email']);

        return $args;
    }

    /**
     * Current photo version for a list of senders. The mailbox polls this in the
     * background to swap a letter avatar for a photo that arrived later, without
     * reloading the list. Reads file stats only, never the network.
     */
    public function avatar_state()
    {
        $rcmail = rcmail::get_instance();

        if (!$this->enabled) {
            $rcmail->output->sendExit(json_encode(['versions' => (object) []]), [
                'Content-Type' => 'application/json; charset=UTF-8',
                'Cache-Control' => 'no-store',
            ]);
        }

        $emails = rcube_utils::get_input_value('_emails', rcube_utils::INPUT_GET);
        $emails = is_array($emails) ? array_slice($emails, 0, 100) : [];

        $versions = [];

        foreach ($emails as $email) {
            $email = strtolower(trim((string) $email));

            if ($email !== '' && strlen($email) <= 320 && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $versions[$email] = $this->photoVersion($email);
            }
        }

        $rcmail->output->sendExit(json_encode(['versions' => (object) $versions]), [
            'Content-Type: application/json; charset=UTF-8',
            'Cache-Control: no-store',
        ]);
    }

    public function on_messages_list(array $args): array
    {
        if (!$this->enabled) {
            return $args;
        }

        $cols = (array) ($args['cols'] ?? []);
        $messages = $args['messages'] ?? [];
        $layout = $_GET['_layout'] ?? $_SESSION['layout'] ?? 'widescreen';
        $widescreen = $layout === 'widescreen';

        if (!$widescreen && !in_array('photo', $cols, true)) {
            $position = array_search('status', $cols, true);

            if ($position === false) {
                $position = array_search('subject', $cols, true);
            }

            array_splice($cols, $position === false ? 0 : $position, 0, ['photo']);
        }

        $rcmail = rcmail::get_instance();
        $currentFolder = $this->currentMailbox();
        $avatarStyle = 'display:inline-block;border-radius:50%;object-fit:cover;vertical-align:middle';
        $wrapStyle = $widescreen ? ' style="margin-right:6px"' : '';

        foreach ($messages as $header) {
            $folder = (string) ($header->folder ?? $currentFolder);
            $email = '';

            if ($this->sentRecipient && $this->isSentFolder($folder)) {
                $recipient = $this->recipientDetails($header);

                if ($recipient['email'] !== '') {
                    $email = $recipient['email'];
                    $this->rememberRecipient($folder, (string) ($header->uid ?? ''), $recipient);
                }
            }

            if ($email === '') {
                $email = $this->senderEmail($header);
            }

            $image = '';

            if ($email !== '') {
                // The version changes when the sender's cached photo changes, so the
                // browser refetches the row avatar instead of showing the letter
                // avatar it cached before the photo was available.
                $url = $rcmail->url([
                    '_task' => 'addressbook',
                    '_action' => 'photo',
                    '_email' => $email,
                    '_error' => 1,
                    '_v' => $this->photoVersion($email),
                ]);

                $image = '<span class="sender-avatar-wrap"' . $wrapStyle . '><img class="sender-avatar" src="'
                    . rcube::Q($url)
                    . '" alt="" loading="lazy" width="24" height="24" style="' . $avatarStyle . '"></span>';
            }

            if ($widescreen) {
                // The widescreen row template does not support custom columns,
                // so place the avatar in the subject cell next to the status.
                $subject = trim(rcube_mime::decode_header((string) ($header->subject ?? ''), $header->charset ?? null));

                if ($subject === '') {
                    $subject = $rcmail->gettext('nosubject');
                }

                $header->list_cols['subject'] = $image . rcube::Q($subject);
            } else {
                $header->list_cols['photo'] = $image !== '' ? $image : '&nbsp;';
            }
        }

        $args['cols'] = $cols;

        return $args;
    }

    public function on_contact_photo(array $args): array
    {
        if (!empty($args['url']) || !empty($args['data'])) {
            return $args;
        }

        $record = is_array($args['record'] ?? null) ? $args['record'] : [];
        $email = $this->firstValue($args['email'] ?? null);

        if ($email === '') {
            $email = $this->firstValue($record['email'] ?? null);
        }

        if (!$this->enabled) {
            return $args;
        }

        $photo = null;

        if ($email !== '') {
            try {
                $photo = $this->resolvePhoto($email);
            } catch (\Throwable $e) {
                // Fetch errors must fall through to the generated fallback.
                $photo = null;
            }
        }

        if ($photo !== null) {
            if (!empty($args['attrib'])) {
                $args['url'] = 'data:' . $photo['mime'] . ';base64,' . base64_encode($photo['data']);
            } else {
                $args['data'] = $photo['data'];
            }

            return $args;
        }

        $needsFallback = $this->letters || !empty($_GET['_error']);

        if (!$needsFallback) {
            return $args;
        }

        if (!function_exists('imagecreatetruecolor')) {
            if (!empty($_GET['_error'])) {
                // A transparent 1x1 PNG avoids a broken-image icon when GD is unavailable.
                $blank = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');

                if (!empty($args['attrib'])) {
                    $args['url'] = 'data:image/png;base64,' . base64_encode($blank);
                } else {
                    $args['data'] = $blank;
                }
            }

            return $args;
        }

        $name = trim((string) ($record['name'] ?? ''));
        $letter = $this->initial($name !== '' ? $name : $email);

        if ($letter === '') {
            return $args;
        }

        $png = $this->render($email !== '' ? $email : $name, $letter);

        if ($png === null) {
            return $args;
        }

        if (!empty($args['attrib'])) {
            // Contact page renders this value directly in an <img>.
            $args['url'] = 'data:image/png;base64,' . base64_encode($png);
        } else {
            // addressbook/photo endpoint sends the binary.
            $args['data'] = $png;
        }

        return $args;
    }

    /**
     * Resolve a sender photo from cache, fetching remotely when configured.
     *
     * @return array{data: string, mime: string}|null
     */
    private function resolvePhoto(string $email): ?array
    {
        $email = strtolower(trim($email));

        if ($email === '') {
            return null;
        }

        $ldap = $this->cachedLdapPhoto($email);

        if ($ldap !== null) {
            return $ldap;
        }

        $photo = $this->gravatarPhoto($email);

        if ($photo !== null) {
            return $photo;
        }

        if ($this->domainIcons) {
            return $this->fetchDomainIcon($email);
        }

        return null;
    }

    /**
     * @return array{data: string, mime: string}|null
     */
    private function gravatarPhoto(string $email): ?array
    {
        $vars = [
            '%%' => '%',
            '%z' => (string) $this->size,
            '%r' => (string) rcmail::get_instance()->config->get('rc_avatar_gravatar_rating', rcmail::get_instance()->config->get('gravatar_rating', 'g')),
            '%s' => 'https',
            '%e' => rawurlencode($email),
            '%m' => md5($email),
            '%a' => sha1($email),
            '%d' => rawurlencode((string) (explode('@', $email, 2)[1] ?? '')),
        ];
        $urls = [];

        if ($this->customSource !== '') {
            $urls[] = strtr($this->customSource, $vars);
        }

        if ($this->gravatar) {
            $urls[] = strtr('%s://www.gravatar.com/avatar/%m?s=%z&r=%r&d=404', $vars);
        }

        $dir = $this->cacheDir('desktop-avatars');

        foreach ($urls as $url) {
            $file = $dir . '/' . sha1($url);
            $cached = $this->readImage($file, 86400);

            if ($cached !== null) {
                return $cached;
            }

            if (!$this->fetchOnRequest) {
                $this->queueFetch($url, $dir);

                continue;
            }

            $fetched = $this->fetchImage($url);

            if ($fetched !== null) {
                $this->storeImage($file, $fetched['data']);

                return $fetched;
            }
        }

        return null;
    }

    /**
     * @return array{data: string, mime: string}|null
     */
    private function readImage(string $file, ?int $maxAge = 86400): ?array
    {
        if (!is_file($file) || ($maxAge !== null && filemtime($file) <= time() - $maxAge)) {
            return null;
        }

        $data = @file_get_contents($file);
        $mime = $data !== false ? $this->imageMime($data) : null;

        return $mime !== null ? ['data' => $data, 'mime' => $mime] : null;
    }

    /**
     * @return array{data: string, mime: string}|null
     */
    private function fetchImage(string $url): ?array
    {
        if (!preg_match('#^https?://#i', $url)) {
            return null;
        }

        $context = stream_context_create([
            'http' => ['timeout' => 4, 'follow_location' => 1, 'max_redirects' => 3, 'ignore_errors' => true, 'user_agent' => 'rc_avatar/1.0'],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);
        $data = @file_get_contents($url, false, $context);
        $mime = $data !== false ? $this->imageMime($data) : null;

        return $mime !== null ? ['data' => $data, 'mime' => $mime] : null;
    }

    private function storeImage(string $file, string $data): void
    {
        $dir = dirname($file);

        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return;
        }

        $tmp = $file . '.' . bin2hex(random_bytes(4));
        @file_put_contents($tmp, $data, LOCK_EX);
        @rename($tmp, $file);
    }

    private function queueFetch(string $url, string $cacheDir): void
    {
        $wanted = $cacheDir . '/wanted';

        if (!is_dir($wanted) && !@mkdir($wanted, 0700, true) && !is_dir($wanted)) {
            return;
        }

        @file_put_contents($wanted . '/' . sha1($url), $url . "\n", LOCK_EX);
    }

    /**
     * Fetch the sender domain's site icon (apple-touch-icon or favicon).
     *
     * @return array{data: string, mime: string}|null
     */
    private function fetchDomainIcon(string $email): ?array
    {
        $domain = strtolower((string) substr(strrchr($email, '@') ?: '', 1));

        if (!preg_match('/^(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/i', $domain)) {
            return null;
        }

        $cacheDir = $this->cacheDir('desktop-avatar-domains');

        if (!is_dir($cacheDir)) {
            @mkdir($cacheDir, 0700, true);
        }

        $cache = $cacheDir . '/' . sha1('domain-v2|' . $domain);
        $miss = $cache . '.miss5';

        if (is_file($cache) && filemtime($cache) > time() - 86400) {
            $data = @file_get_contents($cache);
            $mime = $data !== false ? $this->imageMime($data) : null;

            if ($mime !== null) {
                return ['data' => $data, 'mime' => $mime];
            }
        }

        if (is_file($miss) && filemtime($miss) > time() - 3600) {
            return null;
        }

        if ($this->fetchOnRequest) {
            $finder = new rc_avatar_favicon();
            $icon = $finder->first($domain, microtime(true) + $this->domainTimeout);

            if ($icon !== null) {
                $this->storeImage($cache, $icon['data']);
                @unlink($miss);

                return ['data' => $icon['data'], 'mime' => $icon['mime']];
            }

            @mkdir($cacheDir, 0700, true);
            @touch($miss);

            return null;
        }

        $this->requestDomainIcon($domain, $cacheDir);

        return null;
    }

    /**
     * Token that changes when any cached photo for this address changes (LDAP
     * photo, or a Gravatar/domain icon the background worker stored). 0 when no
     * photo is cached yet.
     */
    private function photoVersion(string $email): int
    {
        $email = strtolower(trim($email));
        $domain = strtolower((string) substr(strrchr($email, '@') ?: '', 1));
        $candidates = [
            $this->cacheDir('ldap-photos') . '/' . sha1($email),
            $this->cacheDir('desktop-avatar-domains') . '/' . sha1('domain-v2|' . $domain),
        ];

        $vars = [
            '%%' => '%',
            '%z' => (string) $this->size,
            '%r' => (string) rcmail::get_instance()->config->get('rc_avatar_gravatar_rating', rcmail::get_instance()->config->get('gravatar_rating', 'g')),
            '%s' => 'https',
            '%e' => rawurlencode($email),
            '%m' => md5($email),
            '%a' => sha1($email),
            '%d' => rawurlencode($domain),
        ];

        if ($this->customSource !== '') {
            $candidates[] = $this->cacheDir('desktop-avatars') . '/' . sha1(strtr($this->customSource, $vars));
        }

        if ($this->gravatar) {
            $candidates[] = $this->cacheDir('desktop-avatars') . '/' . sha1(strtr('%s://www.gravatar.com/avatar/%m?s=%z&r=%r&d=404', $vars));
        }

        $version = 0;

        foreach ($candidates as $file) {
            if (is_file($file)) {
                $version = max($version, (int) @filemtime($file));
            }
        }

        return $version;
    }

    /**
     * LDAP photo for an address from the desktop app's cache. A miss queues the
     * address for the background LDAP lookup (unless it missed recently).
     *
     * @return array{data: string, mime: string}|null
     */
    private function cachedLdapPhoto(string $email): ?array
    {
        $email = strtolower(trim($email));
        $dir = $this->cacheDir('ldap-photos');
        $file = $dir . '/' . sha1($email);

        if (is_file($file)) {
            $data = @file_get_contents($file);
            $mime = $data !== false ? $this->imageMime($data) : null;

            if ($mime !== null) {
                return ['data' => $data, 'mime' => $mime];
            }
        }

        $miss = $file . '.miss';

        if (!(is_file($miss) && filemtime($miss) > time() - 3600)) {
            $wanted = $dir . '/wanted';

            if (is_dir($wanted) || @mkdir($wanted, 0700, true) || is_dir($wanted)) {
                @file_put_contents($wanted . '/' . sha1($email), $email . "\n", LOCK_EX);
            }
        }

        return null;
    }

    /**
     * Record that a domain icon is wanted. The desktop app's background worker
     * (App\Jobs\WarmAvatarCacheJob) drains these markers and fills the cache.
     */
    private function requestDomainIcon(string $domain, string $cacheDir): void
    {
        $wanted = $cacheDir . '/wanted';

        if (!is_dir($wanted) && !@mkdir($wanted, 0700, true) && !is_dir($wanted)) {
            return;
        }

        @file_put_contents($wanted . '/' . sha1($domain), $domain . "\n", LOCK_EX);
    }

    private function imageMime(string $data): ?string
    {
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
            default:
                return null;
        }
    }

    private function render(string $seed, string $letter): ?string
    {
        $size = $this->size;

        [$r, $g, $b] = $this->color($seed);

        $image = imagecreatetruecolor($size, $size);

        if ($image === false) {
            return null;
        }

        imagealphablending($image, false);
        imagesavealpha($image, true);
        $transparent = imagecolorallocatealpha($image, 0, 0, 0, 127);
        imagefill($image, 0, 0, $transparent);
        imagealphablending($image, true);

        $background = imagecolorallocate($image, $r, $g, $b);
        imagefilledellipse($image, (int) ($size / 2), (int) ($size / 2), $size, $size, $background);

        $white = imagecolorallocate($image, 255, 255, 255);
        $font = __DIR__ . '/fonts/DejaVuSans-Bold.ttf';
        $fontSize = (int) round($size * 0.46);

        if (is_file($font) && function_exists('imagettftext')) {
            $box = imagettfbbox($fontSize, 0, $font, $letter);
            $width = abs($box[2] - $box[0]);
            $height = abs($box[7] - $box[1]);
            $x = (int) (($size - $width) / 2);
            $y = (int) (($size - $height) / 2 + $height);

            imagettftext($image, $fontSize, 0, $x, $y, $white, $font, $letter);
        } else {
            $fontHeight = 5;
            $fontWidth = imagefontwidth($fontHeight);
            $x = (int) (($size - $fontWidth * strlen($letter)) / 2);
            $y = (int) (($size - imagefontheight($fontHeight)) / 2);
            imagestring($image, $fontHeight, $x, $y, $letter, $white);
        }

        ob_start();
        imagepng($image);
        $data = ob_get_clean();
        imagedestroy($image);

        return is_string($data) ? $data : null;
    }

    private function currentMailbox(): string
    {
        $rcmail = rcmail::get_instance();
        $mbox = $rcmail->output ? $rcmail->output->get_env('mailbox') : '';

        if (!is_string($mbox) || $mbox === '') {
            $mbox = $rcmail->storage ? $rcmail->storage->get_folder() : '';
        }

        return (string) $mbox;
    }

    private function isSentFolder(string $mbox): bool
    {
        if ($mbox === '' || strtoupper($mbox) === 'INBOX') {
            return false;
        }

        $rcmail = rcmail::get_instance();
        $delim = $rcmail->storage ? $rcmail->storage->get_hierarchy_delimiter() : '.';

        foreach ($this->sentFolderNames($rcmail) as $sent) {
            if ($sent !== '' && strpos($mbox . $delim, $sent . $delim) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Configured Sent folder plus the server's SPECIAL-USE Sent folder (Gmail and
     * others keep a localized name such as "[Gmail]/Отправленные"). Resolved once
     * per session to avoid an IMAP LIST on every request.
     *
     * @return array<int, string>
     */
    private function sentFolderNames(object $rcmail): array
    {
        $configured = (string) $rcmail->config->get('sent_mbox', 'Sent');
        $key = 'desktop_sent_folders';

        if (!isset($_SESSION[$key]) || !is_array($_SESSION[$key])) {
            $detected = '';

            try {
                if ($rcmail->storage) {
                    $specials = $rcmail->storage->get_special_folders(true);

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
     * First recipient (To, then Cc, then Bcc) of a message list header.
     *
     * @return array{email: string, name: string}
     */
    private function recipientDetails(object $header): array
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

            return ['email' => $email, 'name' => $name];
        }

        return ['email' => '', 'name' => ''];
    }

    private function rememberRecipient(string $folder, string $uid, array $recipient): void
    {
        if ($folder === '' || $uid === '' || empty($recipient['email'])) {
            return;
        }

        $folder = (string) $folder;
        $uid = (string) $uid;
        $_SESSION['desktop_sent_recipients'][$folder][$uid] = [
            'email' => (string) $recipient['email'],
            'name' => (string) ($recipient['name'] ?? ''),
        ];
    }

    /**
     * @return array{email: string, name: string}|null
     */
    private function rememberedRecipient(string $folder, string $uid): ?array
    {
        if ($folder === '' || $uid === '' || !$this->isSentFolder($folder)) {
            return null;
        }

        $entry = $_SESSION['desktop_sent_recipients'][$folder][$uid] ?? null;

        // A combined uid-folder identifier carries the bare uid first.
        if (!is_array($entry) && strpos($uid, '-') !== false) {
            $entry = $_SESSION['desktop_sent_recipients'][$folder][explode('-', $uid, 2)[0]] ?? null;
        }

        if (!is_array($entry) || empty($entry['email'])) {
            return null;
        }

        return [
            'email' => (string) $entry['email'],
            'name' => (string) ($entry['name'] ?? ''),
        ];
    }

    /**
     * Point an avatar <img> URL at another email, keeping its other parameters.
     */
    private function replacePhotoEmail(string $content, string $email): string
    {
        if (!preg_match('/\bsrc="([^"]*)"/i', $content, $matches)) {
            return $content;
        }

        $src = html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $parts = parse_url($src);

        if (!is_array($parts)) {
            return $content;
        }

        parse_str((string) ($parts['query'] ?? ''), $query);

        if (($query['_action'] ?? '') !== 'photo') {
            return $content;
        }

        $query['_email'] = $email;
        $query['_v'] = $this->photoVersion($email);

        $new = (isset($parts['scheme']) ? $parts['scheme'] . '://' : '')
            . ($parts['host'] ?? '')
            . (isset($parts['port']) ? ':' . $parts['port'] : '')
            . ($parts['path'] ?? '')
            . '?' . http_build_query($query)
            . (isset($parts['fragment']) ? '#' . $parts['fragment'] : '');

        $escaped = htmlspecialchars($new, ENT_QUOTES, 'UTF-8');

        return preg_replace_callback('/\bsrc="[^"]*"/i', function () use ($escaped) {
            return 'src="' . $escaped . '"';
        }, $content, 1);
    }

    private function senderEmail(object $header): string
    {
        $from = $header->from ?? null;

        if (is_array($from)) {
            $first = reset($from);

            if (is_array($first)) {
                $from = (string) ($first['mailto'] ?? $first['email'] ?? '');
            } elseif (is_string($first)) {
                $from = $first;
            } else {
                return '';
            }
        }

        if (!is_string($from)) {
            return '';
        }

        // Headers may contain the full display name, e.g. "Name <user@example.com>".
        if (preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $from, $matches)) {
            return trim($matches[0]);
        }

        return '';
    }

    private function initial(string $value): string
    {
        $value = trim($value);

        if ($value === '') {
            return '';
        }

        $letter = mb_substr($value, 0, 1, 'UTF-8');

        return mb_strtoupper($letter, 'UTF-8');
    }

    private function firstValue($value): string
    {
        if (is_array($value)) {
            $value = reset($value);
        }

        return is_string($value) ? trim($value) : '';
    }

    /**
     * Stable, readable colour derived from the sender address.
     *
     * @return array{0:int,1:int,2:int}
     */
    private function color(string $seed): array
    {
        $hash = sha1(mb_strtolower(trim($seed), 'UTF-8'));
        $hue = hexdec(substr($hash, 0, 6)) / 0xFFFFFF;
        $saturation = 0.58;
        $value = 0.72;

        $h = $hue * 6;
        $i = (int) floor($h);
        $f = $h - $i;
        $p = $value * (1 - $saturation);
        $q = $value * (1 - $f * $saturation);
        $t = $value * (1 - (1 - $f) * $saturation);

        switch ($i % 6) {
            case 0:
                [$r, $g, $b] = [$value, $t, $p];
                break;
            case 1:
                [$r, $g, $b] = [$q, $value, $p];
                break;
            case 2:
                [$r, $g, $b] = [$p, $value, $t];
                break;
            case 3:
                [$r, $g, $b] = [$p, $q, $value];
                break;
            case 4:
                [$r, $g, $b] = [$t, $p, $value];
                break;
            default:
                [$r, $g, $b] = [$value, $p, $q];
                break;
        }

        return [(int) round($r * 255), (int) round($g * 255), (int) round($b * 255)];
    }
}
