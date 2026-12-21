<?php

namespace App\Services\Desktop;

use Throwable;

/**
 * LDAP avatar lookup for the shell (tabs, notifications). The Laravel process
 * runs on NativePHP's static PHP without ldap, so the lookup runs in a small
 * helper script under a system PHP that has the ldap extension. Results are
 * cached per email and LDAP configuration signature.
 */
class LdapDirectory
{
    public function __construct(protected LdapSettings $ldap) {}

    /**
     * @return array{data: string, mime: string}|null
     */
    public function avatarForEmail(string $email): ?array
    {
        $email = strtolower(trim($email));

        if ($email === '' || !$this->ldap->available()) {
            return null;
        }

        $books = array_values(array_filter($this->ldap->all(), fn ($book) => !empty($book['enabled'])));

        if ($books === []) {
            return null;
        }

        $ignoreSsl = $this->ldap->ignoreSsl();
        $caBundle = $ignoreSsl ? null : $this->ldap->rebuildCombinedBundle();

        // Only fields needed for the lookup; include passwords for the bind.
        $payloadBooks = array_map(fn ($book) => [
            'name' => $book['name'] ?? '',
            'host' => $book['host'] ?? '',
            'port' => $book['port'] ?? 389,
            'encryption' => $book['encryption'] ?? 'none',
            'base_dn' => $book['base_dn'] ?? '',
            'bind_dn' => $book['bind_dn'] ?? '',
            'bind_pass' => $book['bind_pass'] ?? '',
            'filter' => $book['filter'] ?? '(objectClass=*)',
            'email_attr' => $book['email_attr'] ?? 'mail',
            'name_attr' => $book['name_attr'] ?? 'cn',
            'photo_attr' => $book['photo_attr'] ?? 'jpegPhoto',
            'ignore_ssl' => $ignoreSsl,
            'ca_cert' => $caBundle ?? '',
        ], $books);

        $signature = sha1(json_encode($payloadBooks));
        $dir = storage_path('app/ldap-avatars');

        try {
            \Illuminate\Support\Facades\File::ensureDirectoryExists($dir, 0700, true);
        } catch (Throwable) {
            $dir = '';
        }

        $cacheFile = $dir !== '' ? $dir . '/' . sha1($email . '|' . $signature) : '';
        $cached = $this->readCache($cacheFile);

        if ($cached !== null) {
            return $cached['found'] ? ['data' => base64_decode($cached['photo']), 'mime' => $cached['mime']] : null;
        }

        $result = $this->lookup($email, $payloadBooks);
        $this->writeCache($cacheFile, $result);

        if (!$result['found']) {
            return null;
        }

        return ['data' => base64_decode($result['photo']), 'mime' => $result['mime']];
    }

    /**
     * Test one book's connectivity and count matching contacts.
     *
     * @param  array<string, mixed>  $book
     * @return array{ok: bool, count: int, message: string}
     */
    public function testBook(array $book): array
    {
        if (!$this->ldap->available()) {
            return ['ok' => false, 'count' => 0, 'message' => __('app.ldap.test_no_ext')];
        }

        $payload = [
            'host' => $book['host'] ?? '',
            'port' => $book['port'] ?? 389,
            'encryption' => $book['encryption'] ?? 'none',
            'base_dn' => $book['base_dn'] ?? '',
            'bind_dn' => $book['bind_dn'] ?? '',
            'bind_pass' => $book['bind_pass'] ?? '',
            'filter' => $book['filter'] ?? '(objectClass=*)',
            'email_attr' => $book['email_attr'] ?? 'mail',
            'name_attr' => $book['name_attr'] ?? 'cn',
            'ignore_ssl' => $this->ldap->ignoreSsl(),
            'ca_cert' => $this->ldap->ignoreSsl() ? '' : ($this->ldap->rebuildCombinedBundle() ?? ''),
        ];

        $binary = PhpRuntime::forRoundcube();
        $script = resource_path('ldap/test.php');

        try {
            $process = @proc_open(array_merge([$binary], PhpRuntime::iniArgs($binary), ['-d', 'display_errors=0', $script]), [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ], $pipes);

            if (!is_resource($process)) {
                return ['ok' => false, 'count' => 0, 'message' => __('app.ldap.test_failed')];
            }

            fwrite($pipes[0], json_encode($payload));
            fclose($pipes[0]);
            $output = stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);

            $decoded = json_decode((string) $output, true);

            if (is_array($decoded)) {
                return [
                    'ok' => !empty($decoded['ok']),
                    'count' => (int) ($decoded['count'] ?? 0),
                    'message' => (string) ($decoded['message'] ?? ''),
                ];
            }
        } catch (Throwable) {
            // Fall through.
        }

        return ['ok' => false, 'count' => 0, 'message' => __('app.ldap.test_failed')];
    }

    /**
     * @return array<string, mixed>
     */
    protected function lookup(string $email, array $books): array
    {
        $binary = PhpRuntime::forRoundcube();
        $script = resource_path('ldap/lookup.php');

        if (!is_file($script)) {
            return ['found' => false];
        }

        try {
            $process = @proc_open(array_merge([$binary], PhpRuntime::iniArgs($binary), ['-d', 'display_errors=0', $script]), [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ], $pipes);

            if (!is_resource($process)) {
                return ['found' => false];
            }

            fwrite($pipes[0], json_encode(['email' => $email, 'books' => $books]));
            fclose($pipes[0]);
            $output = stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);

            $decoded = json_decode((string) $output, true);

            if (is_array($decoded) && !empty($decoded['found']) && !empty($decoded['photo'])) {
                $data = base64_decode((string) $decoded['photo'], true);

                if ($data !== false && $data !== '') {
                    return [
                        'found' => true,
                        'photo' => base64_encode($data),
                        'mime' => (string) ($decoded['mime'] ?? 'image/jpeg'),
                        'at' => time(),
                    ];
                }
            }
        } catch (Throwable) {
            // Fall back to no LDAP avatar.
        }

        return ['found' => false, 'at' => time()];
    }

    protected function readCache(string $file): ?array
    {
        if ($file === '' || !is_file($file)) {
            return null;
        }

        $data = @unserialize((string) @file_get_contents($file));

        if (!is_array($data)) {
            return null;
        }

        $age = time() - (int) ($data['at'] ?? 0);
        $ttl = !empty($data['found']) ? 86400 * 7 : 900;

        return $age < $ttl ? $data : null;
    }

    protected function writeCache(string $file, array $result): void
    {
        if ($file === '') {
            return;
        }

        $result['at'] = time();
        @file_put_contents($file, serialize($result), LOCK_EX);
    }
}
