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
                $url = $rcmail->url([
                    '_task' => 'addressbook',
                    '_action' => 'photo',
                    '_email' => $email,
                    '_error' => 1,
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

        foreach ([
            'https://' . $domain . '/apple-touch-icon.png',
            'https://' . $domain . '/apple-touch-icon-precomposed.png',
            'https://' . $domain . '/favicon.ico',
        ] as $url) {
            $data = $this->download($url, $context);

            if ($data === null || $data === '') {
                continue;
            }

            $mime = $this->imageMime($data);

            if ($mime === null) {
                continue;
            }

            if (is_dir($cacheDir)) {
                $tmp = $cache . '.' . bin2hex(random_bytes(4));
                @file_put_contents($tmp, $data, LOCK_EX);
                @rename($tmp, $cache);
                @unlink($miss);
            }

            return ['data' => $data, 'mime' => $mime];
        }

        if (is_dir($cacheDir)) {
            @touch($miss);
        }

        return null;
    }

    protected function download(string $url, mixed $context): ?string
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
