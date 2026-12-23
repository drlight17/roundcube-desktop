<?php

namespace App\Console\Commands;

use App\Services\Desktop\UpdateChecker;
use Illuminate\Console\Command;
use Throwable;

class WatchUpdates extends Command
{
    protected $signature = 'updates:watch {--start-delay=30 : Seconds before the first check} {--interval=3600 : Seconds between checks}';

    protected $description = 'Check GitHub for a newer application release and notify the user';

    public function handle(UpdateChecker $checker): int
    {
        $startDelay = max(0, (int) $this->option('start-delay'));
        $interval = max(60, (int) $this->option('interval'));

        if ($startDelay > 0) {
            sleep($startDelay);
        }

        while (true) {
            try {
                $checker->notifyIfNeeded();
            } catch (Throwable $e) {
                report($e);
            }

            sleep($interval);
        }
    }
}
