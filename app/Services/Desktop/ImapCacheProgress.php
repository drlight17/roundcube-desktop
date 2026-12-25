<?php

namespace App\Services\Desktop;

use App\Models\Account;
use App\Services\Roundcube\AppPaths;

/**
 * Aggregates per-account foreground IMAP cache sync progress for the shell
 * progress panel. Each account worker writes its own progress file.
 */
class ImapCacheProgress
{
    /**
     * @return array{active: bool, percent: int, done: int, total: int, pending: int, workers: array<int, array<string, mixed>>}|null
     */
    public function snapshot(): ?array
    {
        $paths = app(AppPaths::class);
        $workers = [];
        $sumPercent = 0;
        $sumDone = 0;
        $sumTotal = 0;

        foreach (Account::query()->active()->orderBy('sort_order')->orderBy('id')->get(['id', 'name']) as $account) {
            $file = $paths->accountTempDir($account) . DIRECTORY_SEPARATOR . 'offline-cache-progress.json';

            if (!is_file($file)) {
                continue;
            }

            $state = json_decode((string) @file_get_contents($file), true);

            if (!is_array($state) || empty($state['in_progress'])) {
                continue;
            }

            $updated = (int) ($state['updated_at'] ?? 0);

            if (time() - $updated > 300) {
                continue;
            }

            $percent = max(0, min(100, (int) ($state['percent'] ?? 0)));
            $done = (int) ($state['offset'] ?? 0);
            $total = (int) ($state['folder_count'] ?? 0);

            if ($total > 0) {
                $done = min($done, $total);
            }

            $label = (string) ($state['label'] ?? '');
            $workers[] = [
                'account_id' => (int) $account->getKey(),
                'name' => (string) $account->name,
                'label' => $label,
                'percent' => $percent,
                'done' => $done,
                'total' => $total,
            ];
            $sumPercent += $percent;
            $sumDone += $done;
            $sumTotal += $total;
        }

        if ($workers === []) {
            return null;
        }

        return [
            'active' => true,
            'percent' => (int) round($sumPercent / count($workers)),
            'done' => $sumDone,
            'total' => $sumTotal,
            'pending' => max(0, $sumTotal - $sumDone),
            'workers' => $workers,
        ];
    }
}
