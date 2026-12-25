<?php

namespace App\Services\Desktop;

use App\Models\Account;
use App\Models\SeenMessage;
use App\Models\Setting;
use App\Models\WindowTab;
use App\Services\Roundcube\AppPaths;
use Illuminate\Support\Facades\File;
use Throwable;

/**
 * Removes per-account data left behind for accounts that no longer exist:
 * Roundcube account directories (config, temp, logs, database, offline caches),
 * account metadata rows/settings, uploaded icons and provider icon caches.
 */
class OrphanAccountCleanup
{
    public function __construct(protected AppPaths $paths) {}

    /**
     * @return array{directories: int, files: int, settings: int, rows: int}
     */
    public function cleanup(): array
    {
        $known = Account::query()->pluck('id')->map(fn ($id) => (int) $id)->all();
        $knownSet = array_flip(array_map('strval', $known));
        $result = ['directories' => 0, 'files' => 0, 'settings' => 0, 'rows' => 0];

        $accountsDir = $this->paths->root() . DIRECTORY_SEPARATOR . 'accounts';

        if (is_dir($accountsDir)) {
            foreach (scandir($accountsDir) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..' || isset($knownSet[(string) $entry])) {
                    continue;
                }

                $path = $accountsDir . DIRECTORY_SEPARATOR . $entry;

                if (is_dir($path) && !is_link($path)) {
                    try {
                        File::deleteDirectory($path);
                        $result['directories']++;
                    } catch (Throwable) {
                        // Best effort.
                    }
                } elseif (is_file($path) || is_link($path)) {
                    if (@unlink($path)) {
                        $result['files']++;
                    }
                }
            }
        }

        foreach (glob($this->paths->root() . DIRECTORY_SEPARATOR . 'provider-icons' . DIRECTORY_SEPARATOR . 'provider-v3-account-*.json') ?: [] as $file) {
            if (preg_match('/provider-v3-account-(\d+)-/', basename($file), $m) && !isset($knownSet[$m[1]])) {
                if (@unlink($file)) {
                    $result['files']++;
                }
            }
        }

        foreach (glob(storage_path('app/account-icons') . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
            if (is_file($file) && preg_match('/^(\d+)\./', basename($file), $m) && !isset($knownSet[$m[1]])) {
                if (@unlink($file)) {
                    $result['files']++;
                }
            }
        }

        $prefixes = ['mailbox_state.', 'notification.latest.'];

        try {
            $settings = Setting::query()->where(function ($query) use ($prefixes) {
                foreach ($prefixes as $prefix) {
                    $query->orWhere('key', 'like', $prefix . '%');
                }
            })->get();

            foreach ($settings as $setting) {
                $key = (string) $setting->key;
                $id = null;

                foreach ($prefixes as $prefix) {
                    if (str_starts_with($key, $prefix)) {
                        $id = substr($key, strlen($prefix));
                        break;
                    }
                }

                if ($id !== null && ctype_digit($id) && !isset($knownSet[$id])) {
                    $setting->delete();
                    $result['settings']++;
                }
            }
        } catch (Throwable) {
            // Settings table may be unavailable.
        }

        foreach ([WindowTab::class, SeenMessage::class] as $model) {
            try {
                $query = $model::query();

                if ($known === []) {
                    $result['rows'] += $query->delete();
                } else {
                    $result['rows'] += $query->whereNotIn('account_id', $known)->delete();
                }
            } catch (Throwable) {
                // Table may not exist yet.
            }
        }

        try {
            $priority = app(AvatarPriority::class);
            $context = $priority->context();
            $contextId = (int) ($context['account_id'] ?? 0);

            if ($contextId > 0 && !isset($knownSet[(string) $contextId])) {
                $priority->setContext(0, []);
                $result['settings']++;
            }
        } catch (Throwable) {
            // Best effort.
        }

        return $result;
    }

    public function cleanupAccount(int $accountId): void
    {
        $id = (string) $accountId;
        $root = $this->paths->root();

        try {
            $accountRoot = $this->paths->accountRoot($accountId);

            if (is_dir($accountRoot)) {
                File::deleteDirectory($accountRoot);
            }
        } catch (Throwable) {
            // Best effort.
        }

        foreach (glob($root . DIRECTORY_SEPARATOR . 'provider-icons' . DIRECTORY_SEPARATOR . 'provider-v3-account-' . $accountId . '-*.json') ?: [] as $file) {
            @unlink($file);
        }

        foreach (glob(storage_path('app/account-icons') . DIRECTORY_SEPARATOR . $accountId . '.*') ?: [] as $file) {
            @unlink($file);
        }

        foreach (['mailbox_state.' . $id, 'notification.latest.' . $id] as $key) {
            try {
                Setting::query()->where('key', $key)->delete();
            } catch (Throwable) {
                // Best effort.
            }
        }

        foreach ([WindowTab::class, SeenMessage::class] as $model) {
            try {
                $model::query()->where('account_id', $accountId)->delete();
            } catch (Throwable) {
                // Best effort.
            }
        }
    }
}
