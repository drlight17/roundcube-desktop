<?php

namespace App\Services\Desktop;

/**
 * Remembers which mailbox/message tab the user is currently looking at, so the
 * avatar worker can fetch the avatars visible right now before older markers
 * queued by other folders or accounts.
 */
class AvatarPriority
{
    private const TTL_SECONDS = 120;

    private const MAX_EMAILS = 150;

    /**
     * @param  array<int, string>  $emails
     */
    public function setContext(int $accountId, array $emails = [], string $tabEmail = ''): void
    {
        $normalized = [];

        foreach ($emails as $email) {
            $email = strtolower(trim((string) $email));

            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $normalized[$email] = true;
            }
        }

        $tabEmail = strtolower(trim($tabEmail));

        if ($tabEmail !== '' && filter_var($tabEmail, FILTER_VALIDATE_EMAIL)) {
            $normalized[$tabEmail] = true;
        }

        $list = array_slice(array_keys($normalized), 0, self::MAX_EMAILS);
        $domains = [];

        foreach ($list as $email) {
            $domain = (string) (explode('@', $email, 2)[1] ?? '');

            if ($domain !== '') {
                $domains[$domain] = true;
            }
        }

        $md5s = [];

        foreach ($list as $email) {
            $md5s[] = md5($email);
        }

        $payload = [
            'account_id' => $accountId,
            'emails' => $list,
            'domains' => array_keys($domains),
            'md5s' => $md5s,
            'updated_at' => time(),
        ];

        $file = $this->file();
        $dir = dirname($file);
        $encoded = json_encode($payload);

        try {
            if (!is_dir($dir)) {
                @mkdir($dir, 0700, true);
            }

            $tmp = $file . '.' . bin2hex(random_bytes(4));
            @file_put_contents($tmp, $encoded, LOCK_EX);
            @rename($tmp, $file);
        } catch (\Throwable) {
            // Priority context is best effort.
        }
    }

    /**
     * @return array{account_id: int, emails: array<int, string>, domains: array<int, string>, md5s: array<int, string>}
     */
    public function context(): array
    {
        $file = $this->file();

        if (!is_file($file)) {
            return $this->emptyContext();
        }

        $data = json_decode((string) @file_get_contents($file), true);

        if (!is_array($data) || time() - (int) ($data['updated_at'] ?? 0) > self::TTL_SECONDS) {
            return $this->emptyContext();
        }

        return [
            'account_id' => (int) ($data['account_id'] ?? 0),
            'emails' => array_values(array_filter((array) ($data['emails'] ?? []), 'is_string')),
            'domains' => array_values(array_filter((array) ($data['domains'] ?? []), 'is_string')),
            'md5s' => array_values(array_filter((array) ($data['md5s'] ?? []), 'is_string')),
        ];
    }

    /**
     * @return array{account_id: int, emails: array<int, string>, domains: array<int, string>, md5s: array<int, string>}
     */
    protected function emptyContext(): array
    {
        return ['account_id' => 0, 'emails' => [], 'domains' => [], 'md5s' => []];
    }

    protected function file(): string
    {
        return storage_path('app/avatar-priority.json');
    }
}
