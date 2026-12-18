<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Services\Mail\MailboxPoller;
use Illuminate\Console\Command;
use App\Services\Mail\MailActivityLog;
use App\Services\Mail\MailPollLock;
use Throwable;

class WatchMail extends Command
{
    protected $signature = 'mail:watch {--interval=15 : Seconds between IMAP checks}';

    protected $description = 'Continuously monitor accounts so unread counters and notifications stay current';

    public function handle(MailboxPoller $poller): int
    {
        $interval = max(5, (int) $this->option('interval'));

        $activity = app(MailActivityLog::class);
        $activity->log('watcher.started', ['interval' => $interval]);
        $this->components->info("Watching mail every {$interval} seconds.");

        while (true) {
            $lock = new MailPollLock();

            if ($lock->acquire()) {
                try {
                    $accounts = Account::query()->active()->orderBy('sort_order')->orderBy('id')->get();
                    $activity->log('watcher.cycle', ['account_ids' => $accounts->pluck('id')->all()]);

                    // Fetch the avatars the mailbox views asked for, off the request
                    // path, before the (possibly slow) IMAP polls.
                    \App\Jobs\WarmAvatarCacheJob::dispatch();

                    $accounts->each(fn (Account $account) => $poller->poll($account));
                } catch (Throwable $e) {
                    $activity->log('watcher.error', ['error' => $e->getMessage()]);
                    report($e);
                } finally {
                    $lock->release();
                }
            } else {
                $activity->log('watcher.lock_busy');
            }

            sleep($interval);
        }
    }
}
