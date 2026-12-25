<?php

namespace App\Services\Desktop;

use Illuminate\Support\Facades\File;
use Throwable;

/**
 * Background LDAP address book snapshot cache. The worker syncs enabled LDAP
 * books into shared snapshot files so Roundcube address book requests can be
 * answered locally without connecting to LDAP.
 */
class LdapCacheSync
{
    public function __construct(
        protected LdapSettings $ldap,
        protected LdapCacheProgress $progress,
    ) {}

    public static function snapshotDir(): string
    {
        return storage_path('app/ldap-cache');
    }

    public static function forceSyncPath(): string
    {
        return self::snapshotDir() . DIRECTORY_SEPARATOR . 'force-sync.json';
    }

    public static function snapshotPath(string $bookId): string
    {
        $safe = preg_replace('/[^A-Za-z0-9._-]/', '_', $bookId) ?: 'book';

        return self::snapshotDir() . DIRECTORY_SEPARATOR . $safe . '-' . substr(sha1($bookId), 0, 8) . '.cache';
    }

    /**
     * @param  array<string, mixed>  $book
     * @return array<int, string>
     */
    public static function attributesFor(array $book): array
    {
        $attrs = [
            trim((string) ($book['name_attr'] ?? '')) ?: 'cn',
            trim((string) ($book['email_attr'] ?? '')) ?: 'mail',
            trim((string) ($book['photo_attr'] ?? '')) ?: 'jpegPhoto',
            'sn',
            'givenName',
            'telephoneNumber',
            'department',
            'description',
            'l',
            'objectClass',
        ];

        return array_values(array_unique(array_filter($attrs)));
    }

    /**
     * Signature of the current enabled books configuration. Used by the worker
     * to sync immediately after LDAP settings change.
     */
    public function signature(): string
    {
        $books = [];

        foreach ($this->ldap->all() as $book) {
            if (empty($book['enabled'])) {
                continue;
            }

            $books[] = $this->bookSignatureData($book);
        }

        return hash('sha256', json_encode($books));
    }

    /**
     * @param  array<string, mixed>  $book
     * @return array<string, mixed>
     */
    protected function bookSignatureData(array $book): array
    {
        return [
            'id' => (string) ($book['id'] ?? ''),
            'host' => (string) ($book['host'] ?? ''),
            'port' => (int) ($book['port'] ?? 389),
            'encryption' => (string) ($book['encryption'] ?? 'none'),
            'base_dn' => (string) ($book['base_dn'] ?? ''),
            'bind_dn' => (string) ($book['bind_dn'] ?? ''),
            'bind_pass' => hash('sha256', (string) ($book['bind_pass'] ?? '')),
            'filter' => (string) ($book['filter'] ?? '(objectClass=*)'),
            'attributes' => self::attributesFor($book),
            'ignore_ssl' => $this->ldap->ignoreSsl(),
        ];
    }

    /**
     * Sync all enabled LDAP books. Unchanged books are not rewritten.
     *
     * @return array<string, array<string, mixed>>
     */
    /**
     * Queue an immediate sync request from the Roundcube address book menu.
     */
    public function requestSync(?string $bookId = null): void
    {
        try {
            File::ensureDirectoryExists(self::snapshotDir(), 0700, true);
            $payload = json_encode(['book' => $bookId, 'requested_at' => time()]);
            $tmp = self::forceSyncPath() . '.' . bin2hex(random_bytes(4));
            @file_put_contents($tmp, $payload, LOCK_EX);
            @rename($tmp, self::forceSyncPath());
            @chmod(self::forceSyncPath(), 0600);
        } catch (Throwable) {
            // Best effort.
        }
    }

    /**
     * Remove one book's cached snapshot so the next sync rebuilds it.
     */
    public function clearBook(string $bookId): void
    {
        @unlink(self::snapshotPath($bookId));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function consumeForceRequest(): ?array
    {
        $file = self::forceSyncPath();

        if (!is_file($file)) {
            return null;
        }

        $raw = @file_get_contents($file);
        @unlink($file);
        $data = json_decode((string) $raw, true);

        return is_array($data) ? $data : [];
    }

    public function syncAll(?string $onlyBookId = null): array
    {
        $results = [];

        try {
            File::ensureDirectoryExists(self::snapshotDir(), 0700, true);
        } catch (Throwable) {
            return $results;
        }

        if (!$this->ldap->available()) {
            $this->progress->clear();

            return $results;
        }

        $ignoreSsl = $this->ldap->ignoreSsl();
        $caBundle = $ignoreSsl ? null : $this->ldap->rebuildCombinedBundle();
        $enabledFiles = [];
        $books = array_values(array_filter($this->ldap->all(), fn ($book) => !empty($book['enabled'])
            && trim((string) ($book['id'] ?? '')) !== ''
            && trim((string) ($book['host'] ?? '')) !== ''
            && trim((string) ($book['base_dn'] ?? '')) !== ''
            && ($onlyBookId === null || (string) ($book['id'] ?? '') === $onlyBookId)));

        if ($books === []) {
            $this->progress->clear();
        } else {
            $this->progress->start(count($books));
        }

        $bookIndex = 0;

        foreach ($books as $book) {
            $bookIndex++;
            $id = (string) ($book['id'] ?? '');
            $name = (string) ($book['name'] ?? '');
            $snapshot = self::snapshotPath($id);
            $enabledFiles[basename($snapshot)] = true;
            $this->progress->update($bookIndex, count($books), $name, (int) floor(($bookIndex - 1) / count($books) * 100));
            $payload = [
                'book' => [
                    'name' => $name,
                    'host' => (string) ($book['host'] ?? ''),
                    'port' => (int) ($book['port'] ?? 389),
                    'encryption' => (string) ($book['encryption'] ?? 'none'),
                    'base_dn' => (string) ($book['base_dn'] ?? ''),
                    'bind_dn' => (string) ($book['bind_dn'] ?? ''),
                    'bind_pass' => (string) ($book['bind_pass'] ?? ''),
                    'filter' => (string) ($book['filter'] ?? '(objectClass=*)'),
                    'ignore_ssl' => $ignoreSsl,
                    'ca_cert' => $caBundle ?? '',
                ],
                'attributes' => self::attributesFor($book),
                'snapshot' => $snapshot,
                'signature' => hash('sha256', json_encode($this->bookSignatureData($book))),
                'progress_file' => LdapCacheProgress::filePath(),
                'book_index' => $bookIndex,
                'book_count' => count($books),
                'book_name' => $name,
            ];

            $results[$id] = $this->syncBook($payload);
            $this->progress->update($bookIndex, count($books), $name, (int) floor($bookIndex / count($books) * 100));
        }

        if ($books !== []) {
            $this->progress->finish();
        }

        // Remove snapshots of disabled or deleted books on a full sync.
        if ($onlyBookId === null) {
            foreach (glob(self::snapshotDir() . DIRECTORY_SEPARATOR . '*.cache') ?: [] as $file) {
                if (!isset($enabledFiles[basename($file)])) {
                    @unlink($file);
                }
            }
        }

        return $results;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    protected function syncBook(array $payload): array
    {
        $binary = PhpRuntime::forRoundcube();
        $script = resource_path('ldap/sync.php');

        if (!is_file($script)) {
            return ['ok' => false, 'message' => 'LDAP sync helper is missing.'];
        }

        try {
            $process = @proc_open(array_merge([$binary], PhpRuntime::iniArgs($binary), ['-d', 'display_errors=0', $script]), [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ], $pipes);

            if (!is_resource($process)) {
                return ['ok' => false, 'message' => 'Could not start LDAP sync helper.'];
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
                return $decoded;
            }
        } catch (Throwable) {
            // Fall through.
        }

        return ['ok' => false, 'message' => 'LDAP sync failed.'];
    }
}
