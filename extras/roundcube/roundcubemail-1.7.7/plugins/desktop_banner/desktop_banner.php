<?php

/**
 * Desktop banner warnings for external mail, spam headers, and SPF failures.
 */
class desktop_banner extends rcube_plugin
{
    public $task = 'mail';

    private string $orgRegex = '';

    private string $spamStatusHeader = 'x-spam-status';

    private string $spamLevelHeader = 'x-spam-level';

    private string $spfHeader = 'received-spf';

    private int $spamThreshold = 4;

    private bool $warnExternal = true;

    private bool $warnSpam = true;

    private bool $warnSpf = true;

    private rcmail $rc;

    public function init()
    {
        $rcmail = rcmail::get_instance();
        $this->rc = $rcmail;
        $this->orgRegex = (string) $rcmail->config->get('desktop_banner_org_regex', '');
        $this->spamStatusHeader = strtolower((string) $rcmail->config->get('desktop_banner_spam_status_header', $this->spamStatusHeader));
        $this->spamLevelHeader = strtolower((string) $rcmail->config->get('desktop_banner_spam_level_header', $this->spamLevelHeader));
        $this->spfHeader = strtolower((string) $rcmail->config->get('desktop_banner_spf_header', $this->spfHeader));
        $this->spamThreshold = (int) $rcmail->config->get('desktop_banner_spam_threshold', $this->spamThreshold);
        $this->warnExternal = (bool) $rcmail->config->get('desktop_banner_external', true);
        $this->warnSpam = (bool) $rcmail->config->get('desktop_banner_spam', true);
        $this->warnSpf = (bool) $rcmail->config->get('desktop_banner_spf', true);

        $this->add_hook('storage_init', [$this, 'storage_init']);
        $this->add_hook('message_objects', [$this, 'warn']);
        $this->register_action('plugin.desktop_banner_trust', [$this, 'trust_sender']);
        $this->include_script('desktop_banner.js');
        $this->include_stylesheet('desktop_banner.css');
    }

    public function storage_init(array $args): array
    {
        $args['fetch_headers'] = trim(($args['fetch_headers'] ?? '')
            . ' ' . strtoupper($this->spamStatusHeader)
            . ' ' . strtoupper($this->spamLevelHeader)
            . ' ' . strtoupper($this->spfHeader));

        return $args;
    }

    public function warn(array $args): array
    {
        $this->add_texts('localization/');

        $message = $args['message'] ?? null;
        $content = (array) ($args['content'] ?? []);

        if (!$message || empty($message->headers)) {
            return ['content' => $content];
        }

        $sender = $message->sender['mailto'] ?? null;

        if ($this->warnExternal && $sender && $this->isExternal($sender) && !$this->isTrusted($sender)) {
            $content[] = '<div class="notice warning desktop-banner-external">'
                . $this->gettext('from_outside')
                . ' <button type="button" class="btn btn-primary btn-sm desktop-trust-sender" data-email="' . rcube::Q($sender) . '">'
                . $this->gettext('trust_sender')
                . '</button></div>';
        }

        if ($this->warnSpam && $this->isSpam($message->headers)) {
            $content[] = '<div class="notice error">' . $this->gettext('possible_spam') . '</div>';
        }

        if ($this->warnSpf && $this->spfFails($message->headers)) {
            $content[] = '<div class="notice error">' . $this->gettext('spf_fail') . '</div>';
        }

        return ['content' => $content];
    }

    public function trust_sender(): void
    {
        $email = strtolower(trim((string) rcube_utils::get_input_string('_email', rcube_utils::INPUT_POST)));

        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->rc->output->command('display_message', 'Invalid sender address.', 'error');
            $this->rc->output->send();

            return;
        }

        $trusted = $this->trustedSenders();
        $trusted[$email] = time();

        $file = $this->trustedFile();
        $tmp = $file . '.' . bin2hex(random_bytes(4));
        @file_put_contents($tmp, json_encode($trusted, JSON_PRETTY_PRINT), LOCK_EX);
        @rename($tmp, $file);
        @chmod($file, 0600);

        $this->rc->output->set_env('desktop_trusted_sender', $email);
        $this->rc->output->send();
    }

    private function trustedFile(): string
    {
        return rtrim(RCUBE_CONFIG_DIR, '/\\') . '/trusted_senders.json';
    }

    /**
     * @return array<string, int>
     */
    private function trustedSenders(): array
    {
        $file = $this->trustedFile();

        if (!is_file($file)) {
            return [];
        }

        $decoded = json_decode((string) @file_get_contents($file), true);

        return is_array($decoded) ? $decoded : [];
    }

    private function isTrusted(string $email): bool
    {
        return array_key_exists(strtolower(trim($email)), $this->trustedSenders());
    }

    private function isExternal(string $address): bool
    {
        if ($this->orgRegex === '') {
            return false;
        }

        $result = @preg_match($this->orgRegex, $address);

        return $result === 0;
    }

    private function first(mixed $value): ?string
    {
        if (is_array($value)) {
            $value = $value[0] ?? null;
        }

        return is_string($value) ? $value : null;
    }

    private function spfFails(object $headers): bool
    {
        $status = $this->first($headers->others[$this->spfHeader] ?? null);

        return $status !== null && strpos(strtolower($status), 'pass') !== 0;
    }

    private function isSpam(object $headers): bool
    {
        $status = $this->first($headers->others[$this->spamStatusHeader] ?? null);

        if ($status !== null && strpos(strtolower($status), 'yes') === 0) {
            return true;
        }

        $level = $this->first($headers->others[$this->spamLevelHeader] ?? null);

        return $level !== null && substr_count($level, '*') >= $this->spamThreshold;
    }
}
