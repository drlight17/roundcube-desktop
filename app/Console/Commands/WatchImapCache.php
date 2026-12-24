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
        $lastRun = 0;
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
                    $lastRun = time();
                    $lastSignature = $sync->signature();
                    sleep(1);
                    continue;
                }

                $interval = $forcedInterval > 0 ? $forcedInterval : max(5, $sync->intervalMinutes() * 60);
                $signature = $sync->signature();
                $now = time();

                if ($lastRun === 0 || $signature !== $lastSignature || $now - $lastRun >= $interval) {
                    $sync->syncAll();
                    $lastRun = time();
                    $lastSignature = $signature;
                }

                $sleep = max(1, min(5, $interval - (time() - $lastRun)));
            } catch (Throwable) {
                $sleep = 5;
            }

            sleep($sleep);
        }
    }
}
