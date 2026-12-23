<?php

namespace App\Console\Commands;

use App\Services\Desktop\LdapCacheSync;
use App\Services\Desktop\LdapSettings;
use Illuminate\Console\Command;
use Throwable;

class WatchLdap extends Command
{
    protected $signature = 'ldap:watch {--interval=0 : Override sync interval in seconds (0 uses the setting)}';

    protected $description = 'Sync LDAP address book cache snapshots in the background';

    public function handle(LdapSettings $ldap, LdapCacheSync $sync): int
    {
        $lastRun = 0;
        $lastSignature = null;
        $forcedInterval = max(0, (int) $this->option('interval'));

        while (true) {
            $sleep = 2;

            try {
                $force = $sync->consumeForceRequest();

                if ($force !== null) {
                    $book = isset($force['book']) && is_string($force['book']) && $force['book'] !== '' ? $force['book'] : null;
                    $sync->syncAll($book);
                    $lastRun = time();
                    $lastSignature = $sync->signature();
                    sleep(1);
                    continue;
                }

                $interval = $forcedInterval > 0 ? $forcedInterval : max(5, $ldap->cacheSyncInterval() * 60);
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
