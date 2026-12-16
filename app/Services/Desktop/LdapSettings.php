<?php

namespace App\Services\Desktop;

use App\Models\Setting;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Throwable;

/**
 * LDAP address books configuration, written into Roundcube's ldap_public config.
 * Books are stored as an ordered list: earlier books have higher priority for
 * contact photos (the addressbooks_list hook preserves this order).
 */
class LdapSettings
{
    public const SOURCE_PREFIX = 'desktop_ldap_';

    public const DEFAULTS = [
        'enabled' => true,
        'name' => 'LDAP',
        'host' => '',
        'port' => 389,
        'encryption' => 'none',
        'base_dn' => '',
        'bind_dn' => '',
        'bind_pass' => '',
        'filter' => '(objectClass=*)',
        'email_attr' => 'mail',
        'name_attr' => 'cn',
        'photo_attr' => 'jpegPhoto',
        'ignore_ssl' => false,
        'ca_cert' => '',
    ];

    public function available(): bool
    {
        return PhpRuntime::ldapAvailable();
    }

    /**
     * Stored books with decrypted bind passwords, in priority order.
     *
     * @return array<int, array<string, mixed>>
     */
    public function all(): array
    {
        return array_map(function (array $book) {
            if (($book['bind_pass'] ?? '') !== '') {
                try {
                    $book['bind_pass'] = Crypt::decryptString((string) $book['bind_pass']);
                } catch (Throwable) {
                    $book['bind_pass'] = '';
                }
            }

            return $book;
        }, $this->rawBooks());
    }

    public function find(string $id): ?array
    {
        foreach ($this->all() as $book) {
            if (($book['id'] ?? '') === $id) {
                return $book;
            }
        }

        return null;
    }

    /**
     * Raw books as stored in settings (bind_pass encrypted).
     *
     * @return array<int, array<string, mixed>>
     */
    protected function rawBooks(): array
    {
        try {
            $raw = Setting::get('ldap_books', null);
        } catch (Throwable) {
            $raw = null;
        }

        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);

            if (is_array($decoded)) {
                return array_values(array_map(fn ($book) => $this->normalize($book), $decoded));
            }
        }

        return $this->migrateLegacy();
    }

    /**
     * Convert the old single-addressbook settings into the first book.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function migrateLegacy(): array
    {
        try {
            $host = (string) Setting::get('ldap_host', '');
            $enabledRaw = Setting::get('ldap_enabled', null);
        } catch (Throwable) {
            return [];
        }

        if ($host === '' && $enabledRaw === null) {
            return [];
        }

        $book = $this->normalize([
            'id' => self::SOURCE_PREFIX . 'legacy',
            'enabled' => (bool) $enabledRaw,
            'name' => (string) Setting::get('ldap_name', 'LDAP'),
            'host' => $host,
            'port' => (int) Setting::get('ldap_port', 389),
            'encryption' => (string) Setting::get('ldap_encryption', 'none'),
            'base_dn' => (string) Setting::get('ldap_base_dn', ''),
            'bind_dn' => (string) Setting::get('ldap_bind_dn', ''),
            'bind_pass' => (string) Setting::get('ldap_bind_pass', ''),
            'filter' => (string) Setting::get('ldap_filter', '(objectClass=*)'),
            'email_attr' => (string) Setting::get('ldap_email_attr', 'mail'),
            'name_attr' => (string) Setting::get('ldap_name_attr', 'cn'),
            'photo_attr' => (string) Setting::get('ldap_photo_attr', 'jpegPhoto'),
        ]);

        $books = [$book];
        $this->storeRaw($books);

        return $books;
    }

    /**
     * @param  array<string, mixed>  $book
     * @return array<string, mixed>
     */
    protected function normalize($book): array
    {
        $book = is_array($book) ? $book : [];
        $id = (string) ($book['id'] ?? '');

        if ($id === '') {
            $id = self::SOURCE_PREFIX . strtolower(Str::random(8));
        }

        $port = (int) ($book['port'] ?? 389);
        $encryption = (string) ($book['encryption'] ?? 'none');

        return [
            'id' => $id,
            'enabled' => (bool) ($book['enabled'] ?? true),
            'name' => trim((string) ($book['name'] ?? 'LDAP')) ?: 'LDAP',
            'host' => trim((string) ($book['host'] ?? '')),
            'port' => max(1, min(65535, $port ?: 389)),
            'encryption' => in_array($encryption, ['none', 'tls', 'ssl'], true) ? $encryption : 'none',
            'base_dn' => trim((string) ($book['base_dn'] ?? '')),
            'bind_dn' => trim((string) ($book['bind_dn'] ?? '')),
            'bind_pass' => (string) ($book['bind_pass'] ?? ''),
            'filter' => trim((string) ($book['filter'] ?? '')) ?: '(objectClass=*)',
            'email_attr' => trim((string) ($book['email_attr'] ?? 'mail')) ?: 'mail',
            'name_attr' => trim((string) ($book['name_attr'] ?? 'cn')) ?: 'cn',
            'photo_attr' => trim((string) ($book['photo_attr'] ?? 'jpegPhoto')) ?: 'jpegPhoto',
            'ignore_ssl' => (bool) ($book['ignore_ssl'] ?? false),
            'ca_cert' => preg_replace('/[^a-zA-Z0-9._-]/', '', (string) ($book['ca_cert'] ?? '')),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $books
     */
    protected function storeRaw(array $books): void
    {
        try {
            Setting::set('ldap_books', json_encode(array_values($books)));
        } catch (Throwable) {
            // Settings may be unavailable during early boot.
        }
    }

    /**
     * Create or update a book.
     *
     * @param  array<string, mixed>  $input
     * @return string  The book id.
     */
    public function saveBook(?string $id, array $input): string
    {
        $raw = $this->rawBooks();
        $index = null;

        if ($id !== null && $id !== '') {
            foreach ($raw as $i => $book) {
                if (($book['id'] ?? '') === $id) {
                    $index = $i;
                    break;
                }
            }
        }

        $existing = $index !== null ? $raw[$index] : null;
        $newId = $existing['id'] ?? self::SOURCE_PREFIX . strtolower(Str::random(8));
        $encryptedPass = (string) ($existing['bind_pass'] ?? '');

        if (!empty($input['clear_pass'])) {
            $encryptedPass = '';
        }

        $plain = (string) ($input['bind_pass'] ?? '');

        if ($plain !== '') {
            $encryptedPass = Crypt::encryptString($plain);
        }

        $book = $this->normalize([
            'id' => $newId,
            'enabled' => !empty($input['enabled']),
            'name' => $input['name'] ?? 'LDAP',
            'host' => $input['host'] ?? '',
            'port' => $input['port'] ?? 389,
            'encryption' => $input['encryption'] ?? 'none',
            'base_dn' => $input['base_dn'] ?? '',
            'bind_dn' => $input['bind_dn'] ?? '',
            'bind_pass' => $encryptedPass,
            'filter' => $input['filter'] ?? '(objectClass=*)',
            'email_attr' => $input['email_attr'] ?? 'mail',
            'name_attr' => $input['name_attr'] ?? 'cn',
            'photo_attr' => $input['photo_attr'] ?? 'jpegPhoto',
            'ignore_ssl' => !empty($input['ignore_ssl']),
            'ca_cert' => (string) ($input['ca_cert'] ?? ($existing['ca_cert'] ?? '')),
        ]);

        if ($index === null) {
            $raw[] = $book;
        } else {
            $raw[$index] = $book;
        }

        $this->storeRaw($raw);

        return $newId;
    }

    /**
     * Merge imported books (plain bind passwords encrypted here). Matching ids
     * replace existing books in place; new books are appended.
     *
     * @param  array<int, array<string, mixed>>  $books
     */
    public function importBooks(array $books): void
    {
        $raw = $this->rawBooks();
        $positions = [];

        foreach ($raw as $index => $book) {
            $positions[$book['id'] ?? ''] = $index;
        }

        foreach ($books as $incoming) {
            if (!is_array($incoming)) {
                continue;
            }

            $id = (string) ($incoming['id'] ?? '');
            if ($id === '') {
                $id = self::SOURCE_PREFIX . strtolower(Str::random(8));
            }
            $password = (string) ($incoming['bind_pass'] ?? '');
            $existingEncrypted = isset($positions[$id]) ? (string) ($raw[$positions[$id]]['bind_pass'] ?? '') : '';
            $encrypted = $password !== '' ? Crypt::encryptString($password) : $existingEncrypted;
            $existingCert = isset($positions[$id]) ? (string) ($raw[$positions[$id]]['ca_cert'] ?? '') : '';
            $caCert = $existingCert;

            if (!empty($incoming['ca_cert_data']) && is_string($incoming['ca_cert_data'])) {
                $bytes = base64_decode($incoming['ca_cert_data'], true);

                if ($bytes !== false && $bytes !== '') {
                    $stored = $this->storeCaCert($id, $bytes);
                    $caCert = $stored ?? $existingCert;
                }
            }

            $book = $this->normalize([
                'id' => $id,
                'enabled' => !empty($incoming['enabled']),
                'name' => $incoming['name'] ?? 'LDAP',
                'host' => $incoming['host'] ?? '',
                'port' => $incoming['port'] ?? 389,
                'encryption' => $incoming['encryption'] ?? 'none',
                'base_dn' => $incoming['base_dn'] ?? '',
                'bind_dn' => $incoming['bind_dn'] ?? '',
                'bind_pass' => $encrypted,
                'filter' => $incoming['filter'] ?? '(objectClass=*)',
                'email_attr' => $incoming['email_attr'] ?? 'mail',
                'name_attr' => $incoming['name_attr'] ?? 'cn',
                'photo_attr' => $incoming['photo_attr'] ?? 'jpegPhoto',
                'ignore_ssl' => !empty($incoming['ignore_ssl']),
                'ca_cert' => $caCert,
            ]);

            if (isset($positions[$book['id']])) {
                $raw[$positions[$book['id']]] = $book;
            } else {
                $raw[] = $book;
            }
        }

        $this->storeRaw($raw);
    }

    public function certDir(): string
    {
        return storage_path('app/ldap-certs');
    }

    public function certPath(array $book): ?string
    {
        $name = (string) ($book['ca_cert'] ?? '');

        if ($name === '') {
            return null;
        }

        $path = $this->certDir() . DIRECTORY_SEPARATOR . $name;

        return is_file($path) ? $path : null;
    }

    /**
     * Store uploaded CA certificate bytes for a book.
     */
    public function storeCaCert(string $id, string $bytes): ?string
    {
        try {
            \Illuminate\Support\Facades\File::ensureDirectoryExists($this->certDir(), 0700, true);
        } catch (Throwable) {
            return null;
        }

        $name = preg_replace('/[^a-zA-Z0-9._-]/', '', $id) . '.pem';
        $path = $this->certDir() . DIRECTORY_SEPARATOR . $name;

        if (@file_put_contents($path, $bytes) === false) {
            return null;
        }

        return $name;
    }

    /**
     * Set or clear the CA certificate for a book.
     */
    public function setCaCert(string $id, ?string $filename): void
    {
        $raw = $this->rawBooks();

        foreach ($raw as $index => $book) {
            if (($book['id'] ?? '') === $id) {
                if (!empty($book['ca_cert']) && $book['ca_cert'] !== $filename) {
                    @unlink($this->certDir() . DIRECTORY_SEPARATOR . $book['ca_cert']);
                }

                $raw[$index]['ca_cert'] = (string) ($filename ?? '');
                break;
            }
        }

        $this->storeRaw($raw);
    }

    public function removeCaCertFile(string $id): void
    {
        $book = $this->find($id);

        if ($book && !empty($book['ca_cert'])) {
            @unlink($this->certDir() . DIRECTORY_SEPARATOR . $book['ca_cert']);
        }
    }

    public function delete(string $id): void
    {
        $this->removeCaCertFile($id);
        $raw = array_values(array_filter($this->rawBooks(), fn ($book) => ($book['id'] ?? '') !== $id));
        $this->storeRaw($raw);
    }

    /**
     * Reorder books by id list (earlier = higher priority).
     *
     * @param  array<int, string>  $ids
     */
    public function reorder(array $ids): void
    {
        $raw = $this->rawBooks();
        $byId = [];

        foreach ($raw as $book) {
            $byId[$book['id']] = $book;
        }

        $ordered = [];

        foreach ($ids as $id) {
            if (isset($byId[$id])) {
                $ordered[] = $byId[$id];
                unset($byId[$id]);
            }
        }

        foreach ($raw as $book) {
            if (isset($byId[$book['id']])) {
                $ordered[] = $byId[$book['id']];
                unset($byId[$book['id']]);
            }
        }

        $this->storeRaw($ordered);
    }

    /**
     * Roundcube ldap_public configuration, or [] when disabled/unavailable.
     */
    public function roundcubeConfig(): array
    {
        if (!$this->available()) {
            return [];
        }

        $config = [];

        foreach ($this->all() as $book) {
            $host = trim((string) $book['host']);
            $base = trim((string) $book['base_dn']);

            if (empty($book['enabled']) || $host === '' || $base === '') {
                continue;
            }

            $port = (int) $book['port'];
            $hostEntry = match ($book['encryption']) {
                'ssl' => 'ldaps://' . $host . ':' . $port,
                'tls' => 'tls://' . $host . ':' . $port,
                default => $host . ':' . $port,
            };

            $emailAttr = $book['email_attr'] ?: 'mail';
            $nameAttr = $book['name_attr'] ?: 'cn';
            $photoAttr = $book['photo_attr'] ?: 'jpegPhoto';

            $caCertPath = $this->certPath($book);

            $config[$book['id']] = [
                'name' => $book['name'] ?: 'LDAP',
                'hosts' => [$hostEntry],
                'ldap_version' => 3,
                'network_timeout' => 10,
                'user_specific' => false,
                'base_dn' => $base,
                'bind_dn' => $book['bind_dn'],
                'bind_pass' => $book['bind_pass'],
                'filter' => $book['filter'] ?: '(objectClass=*)',
                'search_fields' => [$emailAttr, $nameAttr],
                'fieldmap' => [
                    'name' => $nameAttr,
                    'surname' => 'sn',
                    'firstname' => 'givenName',
                    'email' => $emailAttr . ':*',
                    'photo' => $photoAttr,
                    'phone:work' => 'telephoneNumber',
                ],
                'hidden' => false,
                'searchonly' => false,
                'writable' => false,
                'groups' => false,
                // Our plugin uses this to disable LDAP TLS certificate checks.
                'desktop_ignore_ssl' => !empty($book['ignore_ssl']),
                'desktop_ca_cert' => $caCertPath,
            ];
        }

        return $config;
    }
}
