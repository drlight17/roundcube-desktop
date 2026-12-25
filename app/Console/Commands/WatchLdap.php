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
        $lastRunByBook = [];
        $lastSignature = null;
        $forcedInterval = max(0, (int) $this->option('interval'));

        while (true) {
            $sleep = 2;

            try {
                $force = $sync->consumeForceRequest();

                if ($force !== null) {
                    $book = isset($force['book']) && is_string($force['book']) && $force['book'] !== '' ? $force['book'] : null;
                    $sync->syncAll($book);
                    $now = time();

                    if ($book !== null) {
                        $lastRunByBook[$book] = $now;
                    } else {
                        foreach (array_keys($ldap->cacheSchedules()) as $id) {
                            $lastRunByBook[$id] = $now;
                        }
                    }

                    $lastSignature = $sync->signature();
                    sleep(1);
                    continue;
                }

                $schedules = $ldap->cacheSchedules();
                $signature = $sync->signature();
                $now = time();
                $lastRunByBook = array_intersect_key($lastRunByBook, $schedules);

                if ($lastSignature === null || $signature !== $lastSignature || ($lastRunByBook === [] && $schedules !== [])) {
                    if ($schedules !== []) {
                        $sync->syncAll();
                        foreach (array_keys($schedules) as $id) {
                            $lastRunByBook[$id] = time();
                        }
                    }

                    $lastSignature = $signature;
                } else {
                    foreach ($schedules as $id => $minutes) {
                        $interval = $forcedInterval > 0 ? $forcedInterval : max(5, $minutes * 60);

                        if (!isset($lastRunByBook[$id]) || $now - $lastRunByBook[$id] >= $interval) {
                            $sync->syncAll($id);
                            $lastRunByBook[$id] = time();
                        }
                    }
                }

                $sleep = 5;
                $now = time();

                foreach ($schedules as $id => $minutes) {
                    $interval = $forcedInterval > 0 ? $forcedInterval : max(5, $minutes * 60);
                    $last = $lastRunByBook[$id] ?? $now;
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
