<?php

namespace App\Console\Commands;

use App\Services\Desktop\ImapCacheSync;
use Illuminate\Console\Command;
use Throwable;

class WatchImapCache extends Command
{
    protected $signature = 'imap:watch {--interval=0 : Override sync interval in seconds (0 uses the setting)}';

    protected $description = 'Keep Roundcube mailbox list and message caches warm in the foreground';

    public function handle(ImapCacheSync $sync): int
    {
        $lastRunByAccount = [];
        $lastProbe = 0;
        $lastSignature = null;
        $forcedInterval = max(0, (int) $this->option('interval'));

        while (true) {
            $sleep = 2;

            try {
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
                    $accountId = isset($force['account_id']) ? (int) $force['account_id'] : null;
                    $folder = isset($force['folder']) && is_string($force['folder']) ? $force['folder'] : null;
                    $sync->syncAll($accountId, $folder);
                    $now = time();

                    if ($folder === null) {
                        if ($accountId !== null) {
                            $lastRunByAccount[$accountId] = $now;
                        } else {
                            foreach (array_keys($sync->activeAccountSchedules()) as $id) {
                                $lastRunByAccount[$id] = $now;
                            }
                        }
                    }

                    $lastSignature = $sync->signature();
                    sleep(1);
                    continue;
                }

                $schedules = $sync->activeAccountSchedules();
                $signature = $sync->signature();
                $now = time();

                if ($lastSignature === null || $signature !== $lastSignature || ($lastRunByAccount === [] && $schedules !== [])) {
                    if ($schedules !== []) {
                        $sync->syncAll();
                        foreach (array_keys($schedules) as $id) {
                            $lastRunByAccount[$id] = time();
                        }
                    }

                    $lastRunByAccount = array_intersect_key($lastRunByAccount, $schedules);
                    $lastSignature = $signature;
                } else {
                    $lastRunByAccount = array_intersect_key($lastRunByAccount, $schedules);
                    $due = [];

                    foreach ($schedules as $id => $minutes) {
                        $interval = $forcedInterval > 0 ? $forcedInterval : max(5, $minutes * 60);

                        if (!isset($lastRunByAccount[$id]) || $now - $lastRunByAccount[$id] >= $interval) {
                            $due[] = $id;
                        }
                    }

                    foreach ($due as $id) {
                        $sync->syncAll($id);
                        $lastRunByAccount[$id] = time();
                    }
                }

                $sleep = 5;
                $now = time();

                foreach ($schedules as $id => $minutes) {
                    $interval = $forcedInterval > 0 ? $forcedInterval : max(5, $minutes * 60);
                    $last = $lastRunByAccount[$id] ?? $now;
                    $remaining = $interval - ($now - $last);
                    $sleep = min($sleep, max(1, $remaining));
                }

                $sleep = max(1, min(5, $sleep));
            } catch (Throwable) {
                $sleep = 5;
            }

            sleep($sleep);
        }
    }
}
