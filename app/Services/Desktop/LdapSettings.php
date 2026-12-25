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
        'cache_interval' => 15,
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
        $this->migrateTruststore();
        $this->migrateCacheSettings();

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

    /**
     * Move per-book CA certificates and ignore-SSL flags from older versions
     * into the shared truststore and the global ignore setting.
     */
    protected function migrateTruststore(): void
    {
        try {
            if (Setting::get('ldap_truststore_migrated', null) !== null) {
                return;
            }

            $raw = Setting::get('ldap_books', null);
        } catch (Throwable) {
            return;
        }

        $decoded = is_string($raw) ? json_decode($raw, true) : null;

        if (!is_array($decoded)) {
            // Nothing stored yet: nothing to migrate.
            try {
                Setting::set('ldap_truststore_migrated', '1');
            } catch (Throwable) {
            }

            return;
        }

        $ignore = false;

        foreach ($decoded as $book) {
            if (!is_array($book)) {
                continue;
            }

            if (!empty($book['ignore_ssl'])) {
                $ignore = true;
            }

            $name = preg_replace('/[^a-zA-Z0-9._-]/', '', (string) ($book['ca_cert'] ?? ''));
            $path = $name !== '' ? $this->certDir() . DIRECTORY_SEPARATOR . $name : '';

            if ($path !== '' && is_file($path)) {
                $this->addCaCertificates((string) ($book['name'] ?? 'LDAP'), (string) @file_get_contents($path));
                @unlink($path);
            }
        }

        if ($ignore) {
            $this->setIgnoreSsl(true);
        }

        try {
            Setting::set('ldap_truststore_migrated', '1');
        } catch (Throwable) {
        }
    }

    /**
     * Move the old global LDAP cache sync interval into every book.
     */
    protected function migrateCacheSettings(): void
    {
        try {
            if (Setting::get('ldap_cache_migrated', null) !== null) {
                return;
            }

            $raw = Setting::get('ldap_cache_sync_interval', null);
        } catch (Throwable) {
            return;
        }

        if ($raw !== null) {
            $interval = max(1, min(1440, (int) $raw));
            $books = $this->rawBooks();

            foreach ($books as $index => $book) {
                $books[$index]['cache_interval'] = $interval;
            }

            $this->storeRaw($books);
        }

        try {
            Setting::set('ldap_cache_migrated', '1');
            Setting::query()->where('key', 'ldap_cache_sync_interval')->delete();
        } catch (Throwable) {
        }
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

        // STARTTLS (tls) is no longer offered; treat legacy books as LDAPS.
        if ($encryption === 'tls') {
            $encryption = 'ssl';

            if ($port === 389) {
                $port = 636;
            }
        }

        return [
            'id' => $id,
            'enabled' => (bool) ($book['enabled'] ?? true),
            'name' => trim((string) ($book['name'] ?? 'LDAP')) ?: 'LDAP',
            'host' => trim((string) ($book['host'] ?? '')),
            'port' => max(1, min(65535, $port ?: 389)),
            'encryption' => in_array($encryption, ['none', 'ssl'], true) ? $encryption : 'none',
            'base_dn' => trim((string) ($book['base_dn'] ?? '')),
            'bind_dn' => trim((string) ($book['bind_dn'] ?? '')),
            'bind_pass' => (string) ($book['bind_pass'] ?? ''),
            'filter' => trim((string) ($book['filter'] ?? '')) ?: '(objectClass=*)',
            'email_attr' => trim((string) ($book['email_attr'] ?? 'mail')) ?: 'mail',
            'name_attr' => trim((string) ($book['name_attr'] ?? 'cn')) ?: 'cn',
            'photo_attr' => trim((string) ($book['photo_attr'] ?? 'jpegPhoto')) ?: 'jpegPhoto',
            'cache_interval' => max(1, min(1440, (int) ($book['cache_interval'] ?? 15) ?: 15)),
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
            'cache_interval' => $input['cache_interval'] ?? ($existing['cache_interval'] ?? 15),
        ]);

        if ($index === null) {
            $raw[] = $book;
        } else {
            $raw[$index] = $book;
        }

        $this->storeRaw($raw);
        $this->clearStatus($newId);

        return $newId;
    }

    public function setEnabled(string $id, bool $enabled): void
    {
        $raw = $this->rawBooks();

        foreach ($raw as $i => $book) {
            if (($book['id'] ?? '') === $id) {
                $raw[$i]['enabled'] = $enabled;
                $this->storeRaw($raw);

                return;
            }
        }
    }

    /**
     * @return array{ok: bool, message: string, at: int}|null
     */
    public function status(string $id): ?array
    {
        try {
            $raw = Setting::get('ldap_statuses', '[]');
            $map = is_string($raw) ? json_decode($raw, true) : null;
        } catch (Throwable) {
            return null;
        }

        if (!is_array($map) || !isset($map[$id]) || !is_array($map[$id])) {
            return null;
        }

        return [
            'ok' => !empty($map[$id]['ok']),
            'message' => (string) ($map[$id]['message'] ?? ''),
            'at' => (int) ($map[$id]['at'] ?? 0),
        ];
    }

    public function setStatus(string $id, bool $ok, string $message = ''): void
    {
        $map = $this->allStatuses();
        $map[$id] = ['ok' => $ok, 'message' => Str::limit($message, 300), 'at' => time()];

        try {
            Setting::set('ldap_statuses', json_encode($map));
        } catch (Throwable) {
            // Settings unavailable.
        }
    }

    public function clearStatus(string $id): void
    {
        $map = $this->allStatuses();

        if (!array_key_exists($id, $map)) {
            return;
        }

        unset($map[$id]);

        try {
            Setting::set('ldap_statuses', json_encode($map));
        } catch (Throwable) {
            // Settings unavailable.
        }
    }

    /**
     * @return array<string, array{ok: bool, message: string, at: int}>
     */
    protected function allStatuses(): array
    {
        try {
            $raw = Setting::get('ldap_statuses', '[]');
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
        } catch (Throwable) {
            $decoded = null;
        }

        return is_array($decoded) ? $decoded : [];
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
                'cache_interval' => $incoming['cache_interval']
                    ?? (isset($positions[$id]) ? ($raw[$positions[$id]]['cache_interval'] ?? 15) : 15),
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

    /**
     * Global "ignore SSL errors" for all LDAP address books. When on, certificate
     * checks are skipped and the truststore cannot be changed.
     */
    public function ignoreSsl(): bool
    {
        try {
            return (bool) Setting::get('ldap_ignore_ssl', false);
        } catch (Throwable) {
            return false;
        }
    }

    public function setIgnoreSsl(bool $ignore): void
    {
        try {
            Setting::set('ldap_ignore_ssl', $ignore ? '1' : '0');
        } catch (Throwable) {
            // Settings unavailable.
        }
    }

    /**
     * Background LDAP cache sync interval for one book, in minutes.
     */
    public function cacheSyncInterval(array $book): int
    {
        return max(1, min(1440, (int) ($book['cache_interval'] ?? 15) ?: 15));
    }

    public function setBookCacheInterval(string $id, int $minutes): bool
    {
        $books = $this->rawBooks();
        $found = false;
        $interval = max(1, min(1440, $minutes));

        foreach ($books as $index => $book) {
            if ((string) ($book['id'] ?? '') === $id) {
                $books[$index]['cache_interval'] = $interval;
                $found = true;
                break;
            }
        }

        if ($found) {
            $this->storeRaw($books);
        }

        return $found;
    }

    /**
     * Enabled, valid books mapped to their sync interval in minutes.
     *
     * @return array<string, int>
     */
    public function cacheSchedules(): array
    {
        $schedules = [];

        foreach ($this->all() as $book) {
            $id = (string) ($book['id'] ?? '');

            if ($id === '' || empty($book['enabled'])) {
                continue;
            }

            if (trim((string) ($book['host'] ?? '')) === '' || trim((string) ($book['base_dn'] ?? '')) === '') {
                continue;
            }

            $schedules[$id] = $this->cacheSyncInterval($book);
        }

        return $schedules;
    }

    /**
     * Uploaded CA files in the shared truststore, in upload order.
     *
     * @return array<int, array{file: string, label: string}>
     */
    public function caFiles(): array
    {
        try {
            $raw = Setting::get('ldap_ca_files', '[]');
        } catch (Throwable) {
            return [];
        }

        $decoded = is_string($raw) ? json_decode($raw, true) : null;

        if (!is_array($decoded)) {
            return [];
        }

        $files = [];

        foreach ($decoded as $entry) {
            if (!is_array($entry) || empty($entry['file'])) {
                continue;
            }

            if (is_file($this->certDir() . DIRECTORY_SEPARATOR . $entry['file'])) {
                $files[] = ['file' => (string) $entry['file'], 'label' => (string) ($entry['label'] ?? $entry['file'])];
            }
        }

        return $files;
    }

    /**
     * Store one or more PEM certificates from an upload. Returns the number of
     * certificates added, or 0 when the upload holds no certificate.
     */
    public function addCaCertificates(string $label, string $bytes): int
    {
        preg_match_all('/-----BEGIN CERTIFICATE-----.*?-----END CERTIFICATE-----/s', $bytes, $matches);
        $certs = $matches[0] ?? [];

        if ($certs === []) {
            return 0;
        }

        try {
            \Illuminate\Support\Facades\File::ensureDirectoryExists($this->certDir(), 0700, true);
        } catch (Throwable) {
            return 0;
        }

        $entries = $this->caFiles();
        $added = 0;

        foreach ($certs as $cert) {
            $name = 'ca-' . sha1($cert) . '.pem';
            $path = $this->certDir() . DIRECTORY_SEPARATOR . $name;

            if (@file_put_contents($path, $cert . "\n") === false) {
                continue;
            }

            $exists = false;

            foreach ($entries as $entry) {
                if ($entry['file'] === $name) {
                    $exists = true;
                    break;
                }
            }

            if (!$exists) {
                $entries[] = ['file' => $name, 'label' => $label];
                $added++;
            }
        }

        $this->storeCaFiles($entries);
        $this->rebuildCombinedBundle();

        return $added;
    }

    /**
     * Remove one CA file from the truststore by its file name.
     */
    public function removeCaFile(string $file): void
    {
        $file = basename($file);
        $entries = array_values(array_filter($this->caFiles(), fn ($entry) => $entry['file'] !== $file));

        @unlink($this->certDir() . DIRECTORY_SEPARATOR . $file);
        $this->storeCaFiles($entries);
        $this->rebuildCombinedBundle();
    }

    /**
     * @param  array<int, array{file: string, label: string}>  $entries
     */
    protected function storeCaFiles(array $entries): void
    {
        try {
            Setting::set('ldap_ca_files', json_encode(array_values($entries)));
        } catch (Throwable) {
            // Settings unavailable.
        }
    }

    /**
     * Combined trust bundle: the system CA bundle plus every uploaded CA. libldap
     * fixes its trust store per process, so one file serves every book.
     * Returns the bundle path, or null when no system bundle exists.
     */
    public function rebuildCombinedBundle(): ?string
    {
        $system = $this->systemCaBundlePath();
        $pem = $system !== null ? ((string) @file_get_contents($system) . "\n") : '';

        foreach ($this->caFiles() as $entry) {
            $pem .= (string) @file_get_contents($this->certDir() . DIRECTORY_SEPARATOR . $entry['file']) . "\n";
        }

        if (trim($pem) === '') {
            return null;
        }

        try {
            \Illuminate\Support\Facades\File::ensureDirectoryExists($this->certDir(), 0700, true);
        } catch (Throwable) {
            return null;
        }

        $target = $this->combinedBundlePath();

        if (@file_put_contents($target, $pem) === false) {
            return null;
        }

        return str_replace(DIRECTORY_SEPARATOR, '/', $target);
    }

    /**
     * System CA bundle path, falling back to NativePHP's bundled CA file on
     * Windows where the Unix system bundle paths do not exist.
     */
    protected function systemCaBundlePath(): ?string
    {
        $candidates = [
            '/etc/ssl/certs/ca-certificates.crt',
            '/etc/pki/tls/certs/ca-bundle.crt',
            '/etc/ssl/cert.pem',
            '/usr/lib/ssl/cert.pem',
        ];

        foreach (['curl.cainfo', 'openssl.cafile'] as $ini) {
            $value = ini_get($ini);

            if (is_string($value) && $value !== '') {
                $candidates[] = $value;
            }
        }

        $candidates[] = dirname(base_path()) . DIRECTORY_SEPARATOR . 'cacert.pem';
        $candidates[] = base_path('vendor/nativephp/desktop/resources/cacert.pem');
        $candidates[] = base_path('vendor/nativephp/php-bin/cacert.pem');

        foreach ($candidates as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    public function combinedBundlePath(): string
    {
        return $this->certDir() . DIRECTORY_SEPARATOR . 'combined-ca.pem';
    }

    public function delete(string $id): void
    {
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
        $ignoreSsl = $this->ignoreSsl();
        $caBundle = $ignoreSsl ? null : $this->rebuildCombinedBundle();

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
                    'department' => 'department',
                    'notes' => 'description',
                    'locality' => 'l',
                ],
                'hidden' => false,
                'searchonly' => false,
                'writable' => false,
                'groups' => false,
                // Global mode: skip checks, or verify against the shared truststore.
                'desktop_ignore_ssl' => $ignoreSsl,
                'desktop_ca_cert' => $caBundle,
                // Cache search results and connect lazily for faster listings.
                'desktop_cache' => true,
                'desktop_snapshot' => LdapCacheSync::snapshotPath((string) $book['id']),
            ];
        }

        return $config;
    }
}
