<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Services\Mail\MailboxPoller;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

class WatchMail extends Command
{
    protected $signature = 'mail:watch {--interval=15 : Seconds between IMAP checks}';

    protected $description = 'Continuously monitor accounts so unread counters and notifications stay current';

    public function handle(MailboxPoller $poller): int
    {
        $interval = max(5, (int) $this->option('interval'));

        $this->components->info("Watching mail every {$interval} seconds.");

        while (true) {
            $lock = Cache::lock('mail-poll', 120);

            if ($lock->get()) {
                try {
                    Account::query()->active()->orderBy('sort_order')->orderBy('id')->get()
                        ->each(fn (Account $account) => $poller->poll($account));
                } catch (Throwable $e) {
                    report($e);
                } finally {
                    $lock->release();
                }
            }

            sleep($interval);
        }
    }
}
