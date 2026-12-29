<?php

namespace App\Console\Commands;

use App\Services\Desktop\ImapCacheSync;
use App\Services\Desktop\ImapCacheWorkerRunner;
use Illuminate\Console\Command;
use Throwable;

class WatchImapCache extends Command
{
    protected $signature = 'imap:watch {--interval=0 : Override sync interval in seconds (0 uses the setting)}';

    protected $description = 'Keep Roundcube mailbox list and message caches warm in the foreground';

    private const MAX_BACKGROUND_WORKERS = 2;

    public function handle(ImapCacheSync $sync, ImapCacheWorkerRunner $runner): int
    {
        $lastRunByAccount = [];
        $lastProbe = 0;
        $lastSignature = null;
        $forcedInterval = max(0, (int) $this->option('interval'));
        $jobs = [];
        $retryAfter = [];

        while (true) {
            $sleep = 2;

            try {
                $schedules = $sync->activeAccountSchedules();

                foreach ($jobs as $id => $job) {
                    if (!isset($schedules[$id])) {
                        $runner->stop($job);
                        unset($jobs[$id], $lastRunByAccount[$id], $retryAfter[$id]);
                        $sync->clearProgressById((int) $id);

                        continue;
                    }

                    $result = $runner->reap($job);

                    if ($result !== null) {
                        unset($jobs[$id]);

                        if (!$result['success']) {
                            unset($lastRunByAccount[$id]);
                            $retryAfter[$id] = time() + 15;
                        }
                    }
                }

                if (time() - $lastProbe >= 5) {
                    $online = $sync->probeAll();
                    $lastProbe = time();

                    if ($online !== []) {
                        foreach ($online as $accountId) {
                            try {
                                $sync->refreshFolders($accountId);
                            } finally {
                                $sync->markOnline($accountId);
                            }
                        }

                        $lastSignature = null;
                    }
                }

                $force = $sync->consumeForceRequest();

                if ($force !== null) {
                    $accountId = isset($force['account_id']) && (int) $force['account_id'] > 0
                        ? (int) $force['account_id']
                        : null;
                    $folder = isset($force['folder']) && is_string($force['folder']) && $force['folder'] !== ''
                        ? $force['folder']
                        : null;
                    $targets = $accountId !== null ? [$accountId] : array_keys($schedules);

                    $restart = !empty($force['restart']);

                    foreach ($targets as $id) {
                        if ($id <= 0 || ($accountId !== null && !isset($schedules[$id]))) {
                            continue;
                        }

                        if (isset($jobs[$id])) {
                            if (!$restart) {
                                continue;
                            }

                            $runner->stop($jobs[$id]);
                            unset($jobs[$id]);

                            if ($folder !== null && $sync->isFullCacheAccount($id)) {
                                // Full sync will restart below on its normal path.
                            }
                        }

                        if (isset($retryAfter[$id]) && time() < $retryAfter[$id]) {
                            continue;
                        }

                        // Full offline-copy accounts sync the whole tree on their
                        // own checkpointed schedule; folder/account switching must
                        // not spawn or restart a single-folder worker.
                        if ($folder !== null && $sync->isFullCacheAccount($id)) {
                            continue;
                        }

                        try {
                            $jobs[$id] = $runner->start($id, $folder);
                            unset($retryAfter[$id]);

                            if ($folder === null) {
                                $lastRunByAccount[$id] = time();
                            }
                        } catch (Throwable) {
                            // Try again on the next pass.
                        }
                    }

                    $lastSignature = $sync->signature();
                    sleep(1);
                    continue;
                }

                $signature = $sync->signature();
                $now = time();
                $lastRunByAccount = array_intersect_key($lastRunByAccount, $schedules);

                if ($lastSignature === null || $signature !== $lastSignature || ($lastRunByAccount === [] && $schedules !== [])) {
                    foreach (array_keys($schedules) as $id) {
                        if (isset($jobs[$id])) {
                            unset($lastRunByAccount[$id]);

                            continue;
                        }

                        if (count($jobs) >= self::MAX_BACKGROUND_WORKERS) {
                            continue;
                        }

                        if (isset($retryAfter[$id]) && time() < $retryAfter[$id]) {
                            continue;
                        }

                        try {
                            $jobs[$id] = $runner->start($id);
                            $lastRunByAccount[$id] = $now;
                            unset($retryAfter[$id]);
                        } catch (Throwable) {
                            // Try again on the next pass.
                        }
                    }

                    $lastSignature = $signature;
                } else {
                    foreach ($schedules as $id => $minutes) {
                        if (isset($jobs[$id])) {
                            continue;
                        }

                        if (count($jobs) >= self::MAX_BACKGROUND_WORKERS) {
                            continue;
                        }

                        if (isset($retryAfter[$id]) && time() < $retryAfter[$id]) {
                            continue;
                        }

                        $interval = $forcedInterval > 0 ? $forcedInterval : max(5, $minutes * 60);

                        if (!isset($lastRunByAccount[$id]) || $now - $lastRunByAccount[$id] >= $interval) {
                            try {
                                $jobs[$id] = $runner->start($id);
                                $lastRunByAccount[$id] = $now;
                                unset($retryAfter[$id]);
                            } catch (Throwable) {
                                // Try again on the next pass.
                            }
                        }
                    }
                }

                if ($jobs !== []) {
                    $sleep = 1;
                } else {
                    $sleep = 5;
                    $now = time();

                    foreach ($schedules as $id => $minutes) {
                        $interval = $forcedInterval > 0 ? $forcedInterval : max(5, $minutes * 60);
                        $last = $lastRunByAccount[$id] ?? $now;
                        $remaining = $interval - ($now - $last);
                        $sleep = min($sleep, max(1, $remaining));
                    }

                    $sleep = max(1, min(5, $sleep));
                }
            } catch (Throwable) {
                $sleep = 5;
            }

            sleep($sleep);
        }
    }
}
