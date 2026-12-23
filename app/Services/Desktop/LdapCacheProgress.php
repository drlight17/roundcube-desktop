<?php

namespace App\Services\Desktop;

/**
 * Progress state for the background LDAP address book cache worker. Written by
 * the worker/helper and read by the shell status endpoint for the progress bar.
 */
class LdapCacheProgress
{
    public static function filePath(): string
    {
        return storage_path('app/ldap-cache-progress.json');
    }

    public function start(int $bookCount): void
    {
        $this->write([
            'active' => true,
            'book_index' => $bookCount > 0 ? 1 : 0,
            'book_count' => $bookCount,
            'book_name' => '',
            'entries_processed' => 0,
            'entries_total' => 0,
            'percent' => 0,
            'updated_at' => time(),
        ]);
    }

    public function update(int $bookIndex, int $bookCount, string $bookName, int $percent = 0): void
    {
        $this->write([
            'active' => true,
            'book_index' => $bookIndex,
            'book_count' => $bookCount,
            'book_name' => $bookName,
            'entries_processed' => 0,
            'entries_total' => 0,
            'percent' => max(0, min(100, $percent)),
            'updated_at' => time(),
        ]);
    }

    public function finish(): void
    {
        $state = $this->read();

        $this->write([
            'active' => true,
            'book_index' => (int) ($state['book_count'] ?? 0),
            'book_count' => (int) ($state['book_count'] ?? 0),
            'book_name' => '',
            'entries_processed' => (int) ($state['entries_processed'] ?? 0),
            'entries_total' => (int) ($state['entries_total'] ?? 0),
            'percent' => 100,
            'updated_at' => time(),
        ]);
    }

    public function clear(): void
    {
        $this->write([
            'active' => false,
            'book_index' => 0,
            'book_count' => 0,
            'book_name' => '',
            'entries_processed' => 0,
            'entries_total' => 0,
            'percent' => 0,
            'updated_at' => time(),
        ]);
    }

    /**
     * @return array{active: bool, percent: int, done: int, total: int, pending: int, type: string, value: string}|null
     */
    public function snapshot(): ?array
    {
        $state = $this->read();

        if (empty($state['active'])) {
            return null;
        }

        $updated = (int) ($state['updated_at'] ?? 0);

        if (time() - $updated > 300) {
            $this->clear();

            return null;
        }

        $percent = (int) ($state['percent'] ?? 0);

        if ($percent >= 100 && time() - $updated > 3) {
            $this->clear();

            return null;
        }

        $bookName = (string) ($state['book_name'] ?? '');

        return [
            'active' => true,
            'percent' => max(0, min(100, $percent)),
            'done' => (int) ($state['entries_processed'] ?? 0),
            'total' => (int) ($state['entries_total'] ?? 0),
            'pending' => max(0, (int) ($state['entries_total'] ?? 0) - (int) ($state['entries_processed'] ?? 0)),
            'type' => $bookName !== '' ? 'book' : 'preparing',
            'value' => $bookName,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function read(): array
    {
        $file = self::filePath();

        if (!is_file($file)) {
            return [];
        }

        $data = json_decode((string) @file_get_contents($file), true);

        return is_array($data) ? $data : [];
    }

    /**
     * @param  array<string, mixed>  $state
     */
    protected function write(array $state): void
    {
        $file = self::filePath();

        try {
            $dir = dirname($file);

            if (!is_dir($dir)) {
                @mkdir($dir, 0700, true);
            }

            $tmp = $file . '.' . bin2hex(random_bytes(4));
            @file_put_contents($tmp, json_encode($state), LOCK_EX);
            @rename($tmp, $file);
        } catch (\Throwable) {
            // Progress is best effort.
        }
    }
}
