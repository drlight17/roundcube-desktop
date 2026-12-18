<?php

namespace App\Console\Commands;

use App\Jobs\WarmAvatarCacheJob;
use App\Services\Desktop\AvatarProgress;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

class WatchAvatars extends Command
{
    protected $signature = 'avatars:watch {--interval=2 : Seconds between checks for pending avatar markers}';

    protected $description = 'Continuously dispatch avatar cache warmup jobs while markers are pending';

    public function handle(AvatarProgress $progress): int
    {
        $interval = max(1, (int) $this->option('interval'));
        $this->components->info("Watching avatar cache every {$interval} seconds.");

        while (true) {
            try {
                if ($progress->pendingCount() > 0 && Cache::add('avatar-warm-dispatch', true, 30)) {
                    WarmAvatarCacheJob::dispatch();
                }
            } catch (Throwable) {
                // Best effort; try again on the next tick.
            }

            sleep($interval);
        }
    }
}
