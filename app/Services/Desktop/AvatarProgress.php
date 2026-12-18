<?php

namespace App\Services\Desktop;

use App\Models\Account;
use App\Services\Roundcube\AppPaths;

/**
 * Tracks avatar cache/fetch progress for the shell progress bar: how many
 * wanted markers are still pending, how many were handled in the current
 * batch, and the current operation (LDAP lookup, avatar download, site icon).
 */
class AvatarProgress
{
    public function __construct(protected AppPaths $paths) {}

    /**
     * Start a new tracked batch (used by the clear-and-rebuild action).
     */
    public function reset(string $type = '', string $value = ''): void
    {
        $this->write([
            'active' => true,
            'processed' => 0,
            'current_type' => $type,
            'current_value' => $value,
            'updated_at' => time(),
        ]);
    }

    /**
     * Record one handled marker. Starts a new batch when work was idle.
     */
    public function record(string $type, string $value = ''): void
    {
        $state = $this->read();

        if (empty($state['active'])) {
            $state = [
                'active' => true,
                'processed' => 0,
                'current_type' => '',
                'current_value' => '',
                'updated_at' => time(),
            ];
        }

        $state['active'] = true;
        $state['processed'] = (int) ($state['processed'] ?? 0) + 1;
        $state['current_type'] = $type;
        $state['current_value'] = $value;
        $state['updated_at'] = time();

        $this->write($state);
    }

    /**
     * Current progress snapshot, or null when nothing is being fetched.
     *
     * @return array{active: bool, percent: int, done: int, total: int, pending: int, type: string, value: string}|null
     */
    public function snapshot(): ?array
    {
        $pending = $this->pendingCount();
        $state = $this->read();
        $active = !empty($state['active']);
        $processed = (int) ($state['processed'] ?? 0);
        $updated = (int) ($state['updated_at'] ?? 0);

        if ($pending === 0) {
            // Keep 100% visible briefly after the last item finishes.
            if ($active && $processed > 0 && time() - $updated <= 3) {
                return [
                    'active' => true,
                    'percent' => 100,
                    'done' => $processed,
                    'total' => $processed,
                    'pending' => 0,
                    'type' => (string) ($state['current_type'] ?? ''),
                    'value' => (string) ($state['current_value'] ?? ''),
                ];
            }

            if ($active) {
                $state = [
                    'active' => false,
                    'processed' => 0,
                    'current_type' => '',
                    'current_value' => '',
                    'updated_at' => time(),
                ];
                $this->write($state);
            }

            return null;
        }

        if (!$active) {
            $state = [
                'active' => true,
                'processed' => 0,
                'current_type' => '',
                'current_value' => '',
                'updated_at' => time(),
            ];
            $this->write($state);
            $processed = 0;
        }

        $total = $processed + $pending;
        $percent = $total > 0 ? (int) floor($processed / $total * 100) : 0;

        return [
            'active' => true,
            'percent' => max(0, min(99, $percent)),
            'done' => $processed,
            'total' => $total,
            'pending' => $pending,
            'type' => (string) ($state['current_type'] ?? ''),
            'value' => (string) ($state['current_value'] ?? ''),
        ];
    }

    /**
     * Number of pending wanted markers across all accounts.
     */
    public function pendingCount(): int
    {
        $count = 0;

        foreach (Account::query()->pluck('id') as $id) {
            $temp = $this->paths->accountTempDir((int) $id);

            foreach (['desktop-avatars', 'desktop-avatar-domains', 'ldap-photos'] as $sub) {
                $wanted = $temp . DIRECTORY_SEPARATOR . $sub . DIRECTORY_SEPARATOR . 'wanted';

                if (!is_dir($wanted)) {
                    continue;
                }

                $files = glob($wanted . DIRECTORY_SEPARATOR . '*');

                if (is_array($files)) {
                    $count += count($files);
                }
            }
        }

        return $count;
    }

    protected function file(): string
    {
        return storage_path('app/avatar-progress.json');
    }

    /**
     * @return array<string, mixed>
     */
    protected function read(): array
    {
        $file = $this->file();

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
        $file = $this->file();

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
