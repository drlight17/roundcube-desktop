<?php

/**
 * Letter-avatar fallback for the desktop shell.
 *
 * Gravatar/custom photos are supplied by the gravatar plugin. When neither
 * source has an image, this plugin returns a stable coloured circle with the
 * sender's initial.
 */
class desktop_avatars extends rcube_plugin
{
    public $task = 'mail|addressbook';

    private bool $domainIcons = false;

    public function init()
    {
        $this->domainIcons = (bool) rcmail::get_instance()->config->get('desktop_avatars_domain_icons', false);
        $this->add_hook('contact_photo', [$this, 'on_contact_photo']);
        $this->add_hook('messages_list', [$this, 'on_messages_list']);
        $this->register_action('plugin.desktop_avatar_state', [$this, 'avatar_state']);
    }

    /**
     * Current photo version for a list of senders. The mailbox polls this in the
     * background to swap a letter avatar for a photo that arrived later, without
     * reloading the list. Reads file stats only, never the network.
     */
    public function avatar_state()
    {
        $rcmail = rcmail::get_instance();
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

        foreach ($messages as $header) {
            $email = $this->senderEmail($header);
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

                $image = '<img class="sender-avatar" src="'
                    . rcube::Q($url)
                    . '" alt="" loading="lazy" width="24" height="24">';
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

        // LDAP contact photos are fetched in the background by the desktop app
        // (the photo request no longer queries LDAP, which blocks on the server).
        if ($email !== '') {
            $ldap = $this->cachedLdapPhoto($email);

            if ($ldap !== null) {
                if (!empty($args['attrib'])) {
                    $args['url'] = 'data:' . $ldap['mime'] . ';base64,' . base64_encode($ldap['data']);
                } else {
                    $args['data'] = $ldap['data'];
                }

                return $args;
            }
        }

        if ($this->domainIcons && $email !== '') {
            $icon = $this->fetchDomainIcon($email);

            if ($icon !== null) {
                if (!empty($args['attrib'])) {
                    $args['url'] = 'data:' . $icon['mime'] . ';base64,' . base64_encode($icon['data']);
                } else {
                    $args['data'] = $icon['data'];
                }

                return $args;
            }
        }

        if (!function_exists('imagecreatetruecolor')) {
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

        $cacheDir = rtrim((string) rcmail::get_instance()->config->get('temp_dir', sys_get_temp_dir()), '/\\')
            . '/desktop-avatar-domains';

        if (!is_dir($cacheDir)) {
            @mkdir($cacheDir, 0700, true);
        }

        $cache = $cacheDir . '/' . sha1('domain-v2|' . $domain);
        $miss = $cache . '.miss';

        if (is_file($cache) && filemtime($cache) > time() - 86400) {
            $data = @file_get_contents($cache);

            if ($data !== false) {
                $icon = $this->imageMime($data);

                if ($icon !== null) {
                    return ['data' => $data, 'mime' => $icon];
                }
            }
        }

        // Never fetch remotely during a request: the iframe's PHP worker serves
        // every other request too, so a slow host would freeze the mailbox.
        // Ask the desktop app to fetch the icon in the background instead; the
        // next render picks it up from the cache.
        if (is_file($miss) && filemtime($miss) > time() - 3600) {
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
        $temp = rtrim((string) rcmail::get_instance()->config->get('temp_dir', sys_get_temp_dir()), '/\\');
        $domain = strtolower((string) substr(strrchr($email, '@') ?: '', 1));

        $candidates = [
            $temp . '/ldap-photos/' . sha1($email),
            $temp . '/desktop-avatars/' . sha1($email),
            $temp . '/desktop-avatar-domains/' . sha1('domain-v2|' . $domain),
        ];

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
        $dir = rtrim((string) rcmail::get_instance()->config->get('temp_dir', sys_get_temp_dir()), '/\\') . '/ldap-photos';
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

        return match ($info[2]) {
            IMAGETYPE_PNG => 'image/png',
            IMAGETYPE_GIF => 'image/gif',
            IMAGETYPE_JPEG => 'image/jpeg',
            IMAGETYPE_ICO => 'image/x-icon',
            default => null,
        };
    }

    private function render(string $seed, string $letter): ?string
    {
        $size = (int) rcmail::get_instance()->config->get('desktop_avatar_size', 128);
        $size = max(32, min(512, $size));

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

    private function firstValue(mixed $value): string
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

        [$r, $g, $b] = match ($i % 6) {
            0 => [$value, $t, $p],
            1 => [$q, $value, $p],
            2 => [$p, $value, $t],
            3 => [$p, $q, $value],
            4 => [$t, $p, $value],
            default => [$value, $p, $q],
        };

        return [(int) round($r * 255), (int) round($g * 255), (int) round($b * 255)];
    }
}
