<?php

namespace App\Services\Desktop;

/**
 * Progress state for the foreground IMAP cache worker.
 */
class ImapCacheProgress
{
    public static function filePath(): string
    {
        return storage_path('app/imap-cache-progress.json');
    }

    public function start(int $total): void
    {
        $this->write([
            'active' => true,
            'current' => 0,
            'total' => $total,
            'label' => '',
            'percent' => 0,
            'updated_at' => time(),
        ]);
    }

    public function update(int $current, int $total, string $label, int $percent): void
    {
        $this->write([
            'active' => true,
            'current' => max(0, $current),
            'total' => max(0, $total),
            'label' => $label,
            'percent' => max(0, min(100, $percent)),
            'updated_at' => time(),
        ]);
    }

    public function finish(): void
    {
        $state = $this->read();

        $this->write([
            'active' => true,
            'current' => (int) ($state['total'] ?? 0),
            'total' => (int) ($state['total'] ?? 0),
            'label' => '',
            'percent' => 100,
            'updated_at' => time(),
        ]);
    }

    public function clear(): void
    {
        $this->write([
            'active' => false,
            'current' => 0,
            'total' => 0,
            'label' => '',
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

        $label = (string) ($state['label'] ?? '');

        return [
            'active' => true,
            'percent' => max(0, min(100, $percent)),
            'done' => (int) ($state['current'] ?? 0),
            'total' => (int) ($state['total'] ?? 0),
            'pending' => max(0, (int) ($state['total'] ?? 0) - (int) ($state['current'] ?? 0)),
            'type' => $label !== '' ? 'book' : 'preparing',
            'value' => $label,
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
